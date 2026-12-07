<?php
/**
 * Administration — Agenda & Événements du CSLMDB (Étape 3)
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/plateforme.php';
require_once __DIR__ . '/../includes/modules/etape3_formation_agenda.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape3($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
cslmdb_exiger_permission('events');

$types_evt = cslmdb_evenement_types();
$admin_id = (int)($_SESSION['admin_id'] ?? ($_SESSION['utilisateur_id'] ?? 0));

$msg_succes = '';
$msg_erreur = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $msg_erreur = "Jeton CSRF invalide.";
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'creer_evt' || $action === 'modifier_evt') {
            $eid = (int)($_POST['evenement_id'] ?? 0);
            $titre = trim((string)($_POST['titre'] ?? ''));
            $type_evt = array_key_exists($_POST['type_evenement'] ?? '', $types_evt) ? $_POST['type_evenement'] : 'reunion';
            $description = trim((string)($_POST['description'] ?? ''));
            $date_debut = trim((string)($_POST['date_debut'] ?? ''));
            $date_fin = trim((string)($_POST['date_fin'] ?? ''));
            $lieu = trim((string)($_POST['lieu'] ?? 'Lycée Maba Diakhou Ba — Nioro du Rip'));
            $est_en_ligne = isset($_POST['est_en_ligne']) ? 1 : 0;
            $lien_visio = trim((string)($_POST['lien_visio'] ?? ''));
            $capacite = max(0, (int)($_POST['capacite_max'] ?? 0));
            $ouvert_public = isset($_POST['ouvert_public']) ? 1 : 0;
            $statut = in_array($_POST['statut'] ?? '', ['planifie', 'modifie', 'annule', 'termine'], true) ? $_POST['statut'] : 'planifie';

            if ($titre === '' || $date_debut === '') {
                $msg_erreur = "Le titre et la date de début sont obligatoires.";
            } else {
                $df_sql = $date_fin !== '' ? date('Y-m-d H:i:s', strtotime($date_fin)) : null;
                $dd_sql = date('Y-m-d H:i:s', strtotime($date_debut));
                if ($lien_visio !== '' && !preg_match('#^https?://#i', $lien_visio)) {
                    $lien_visio = '';
                }

                if ($action === 'creer_evt') {
                    $slug = cslmdb_slug_etape3($mysqli, 'evenements', $titre);
                    $st = $mysqli->prepare("INSERT INTO evenements (titre, slug, type_evenement, description, date_debut, date_fin, lieu, est_en_ligne, lien_visio, capacite_max, ouvert_public, statut, cree_par) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $st->bind_param('sssssssisissi', $titre, $slug, $type_evt, $description, $dd_sql, $df_sql, $lieu, $est_en_ligne, $lien_visio, $capacite, $ouvert_public, $statut, $admin_id);
                    $st->execute();
                    $new_id = (int)$mysqli->insert_id;
                    $st->close();
                    cslmdb_log_audit($mysqli, 'evenement_cree', 'evenements', $new_id, "Création événement : $titre");
                    $msg_succes = "Événement « $titre » publié dans l'agenda.";
                } else {
                    $st = $mysqli->prepare("UPDATE evenements SET titre=?, type_evenement=?, description=?, date_debut=?, date_fin=?, lieu=?, est_en_ligne=?, lien_visio=?, capacite_max=?, ouvert_public=?, statut=? WHERE id=?");
                    $st->bind_param('ssssssisissi', $titre, $type_evt, $description, $dd_sql, $df_sql, $lieu, $est_en_ligne, $lien_visio, $capacite, $ouvert_public, $statut, $eid);
                    $st->execute();
                    $st->close();
                    cslmdb_log_audit($mysqli, 'evenement_modifie', 'evenements', $eid, "Mise à jour événement ($statut) : $titre");

                    // Notification automatique des membres inscrits si statut modifie ou annule
                    if (in_array($statut, ['modifie', 'annule'], true)) {
                        $st_ins = $mysqli->prepare("SELECT DISTINCT membre_id FROM evenement_inscriptions WHERE evenement_id = ? AND membre_id IS NOT NULL AND statut != 'annule'");
                        if ($st_ins) {
                            $st_ins->bind_param('i', $eid);
                            $st_ins->execute();
                            $res_ins = $st_ins->get_result();
                            $notified = 0;
                            while ($r_i = $res_ins->fetch_assoc()) {
                                $titre_n = $statut === 'annule' ? "Événement annulé" : "Événement modifié";
                                $msg_n = $statut === 'annule'
                                    ? "L'événement « $titre » a été annulé par l'organisation."
                                    : "L'événement « $titre » a été mis à jour (date/lieu : " . date('d/m/Y H:i', strtotime($dd_sql)) . " — $lieu).";
                                cslmdb_notifier($mysqli, 'membre', (int)$r_i['membre_id'], 'agenda', $titre_n, $msg_n, 'agenda.php');
                                $notified++;
                            }
                            $st_ins->close();
                            $msg_succes = "Événement mis à jour et $notified membre(s) inscrit(s) notifié(s).";
                        }
                    } else {
                        $msg_succes = "Événement « $titre » mis à jour.";
                    }
                }
            }
        } elseif ($action === 'supprimer_evt') {
            $eid = (int)($_POST['evenement_id'] ?? 0);
            $st = $mysqli->prepare("DELETE FROM evenements WHERE id = ?");
            $st->bind_param('i', $eid);
            $st->execute();
            $st->close();
            cslmdb_log_audit($mysqli, 'evenement_supprime', 'evenements', $eid, "Suppression événement #$eid");
            $msg_succes = "Événement supprimé.";
        }
    }
}

$evenements = [];
$res = $mysqli->query("SELECT e.*, (SELECT COUNT(*) FROM evenement_inscriptions ei WHERE ei.evenement_id = e.id AND ei.statut != 'annule') AS nb_inscrits FROM evenements e ORDER BY e.date_debut DESC");
if ($res) {
    while ($r = $res->fetch_assoc()) $evenements[] = $r;
}

$edit_evt = null;
if (isset($_GET['edit'])) {
    $ed_id = (int)$_GET['edit'];
    foreach ($evenements as $ev) {
        if ((int)$ev['id'] === $ed_id) {
            $edit_evt = $ev;
            break;
        }
    }
}

$inscriptions_voir = [];
$voir_id = (int)($_GET['inscrits'] ?? 0);
if ($voir_id > 0) {
    $st_v = $mysqli->prepare("SELECT ei.*, m.prenom, m.nom, cm.numero_membre, m.classe FROM evenement_inscriptions ei LEFT JOIN membres m ON m.id = ei.membre_id LEFT JOIN cartes_membres cm ON cm.membre_id = m.id WHERE ei.evenement_id = ? ORDER BY ei.created_at DESC");
    if ($st_v) {
        $st_v->bind_param('i', $voir_id);
        $st_v->execute();
        $rv = $st_v->get_result();
        while ($r = $rv->fetch_assoc()) $inscriptions_voir[] = $r;
        $st_v->close();
    }
}

$titre_page = "Gestion Agenda & Événements — Admin CSLMDB";
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h1 class="h3 fw-bold text-white mb-1"><i class="fas fa-calendar-check text-info me-2"></i>Gestion de l'Agenda & Événements</h1>
            <p class="text-secondary small mb-0">Planifiez les séances, JDAS, conférences et suivez les inscriptions.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="../agenda.php" class="btn btn-outline-info btn-sm"><i class="fas fa-eye me-1"></i>Voir l'agenda public</a>
            <a href="index.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-left me-1"></i>Tableau de bord</a>
        </div>
    </div>

    <?php if ($msg_succes): ?>
        <div class="alert alert-success border-0 mb-4"><?= e($msg_succes) ?></div>
    <?php endif; ?>
    <?php if ($msg_erreur): ?>
        <div class="alert alert-danger border-0 mb-4"><?= e($msg_erreur) ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-5">
            <div class="card card-glass">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3">
                        <?= $edit_evt ? 'Modifier l\'événement #' . (int)$edit_evt['id'] : 'Nouvel événement' ?>
                    </h2>
                    <form method="POST">
                        <?= cslmdb_csrf_input() ?>
                        <input type="hidden" name="action" value="<?= $edit_evt ? 'modifier_evt' : 'creer_evt' ?>">
                        <?php if ($edit_evt): ?>
                            <input type="hidden" name="evenement_id" value="<?= (int)$edit_evt['id'] ?>">
                        <?php endif; ?>

                        <div class="mb-3">
                            <label class="form-label text-light small">Titre *</label>
                            <input type="text" name="titre" required class="form-control bg-dark text-white border-secondary" value="<?= e($edit_evt['titre'] ?? '') ?>">
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label class="form-label text-light small">Type</label>
                                <select name="type_evenement" class="form-select bg-dark text-white border-secondary">
                                    <?php foreach ($types_evt as $k => $info): ?>
                                        <option value="<?= e($k) ?>" <?= ($edit_evt['type_evenement'] ?? 'reunion') === $k ? 'selected' : '' ?>><?= e($info['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label text-light small">Statut</label>
                                <select name="statut" class="form-select bg-dark text-white border-secondary">
                                    <?php foreach (['planifie' => 'Planifié', 'modifie' => 'Modifié (notifie les inscrits)', 'termine' => 'Terminé', 'annule' => 'Annulé (notifie les inscrits)'] as $sk => $sl): ?>
                                        <option value="<?= e($sk) ?>" <?= ($edit_evt['statut'] ?? 'planifie') === $sk ? 'selected' : '' ?>><?= e($sl) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label class="form-label text-light small">Début *</label>
                                <input type="datetime-local" name="date_debut" required class="form-control bg-dark text-white border-secondary" value="<?= !empty($edit_evt['date_debut']) ? e(date('Y-m-d\TH:i', strtotime($edit_evt['date_debut']))) : '' ?>">
                            </div>
                            <div class="col-6">
                                <label class="form-label text-light small">Fin</label>
                                <input type="datetime-local" name="date_fin" class="form-control bg-dark text-white border-secondary" value="<?= !empty($edit_evt['date_fin']) ? e(date('Y-m-d\TH:i', strtotime($edit_evt['date_fin']))) : '' ?>">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label text-light small">Lieu</label>
                            <input type="text" name="lieu" class="form-control bg-dark text-white border-secondary" value="<?= e($edit_evt['lieu'] ?? 'Lycée Maba Diakhou Ba — Nioro du Rip') ?>">
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label class="form-label text-light small">Capacité max (0 = illimité)</label>
                                <input type="number" min="0" name="capacite_max" class="form-control bg-dark text-white border-secondary" value="<?= (int)($edit_evt['capacite_max'] ?? 0) ?>">
                            </div>
                            <div class="col-6">
                                <label class="form-label text-light small">Lien visio (optionnel)</label>
                                <input type="url" name="lien_visio" class="form-control bg-dark text-white border-secondary" value="<?= e($edit_evt['lien_visio'] ?? '') ?>" placeholder="https://...">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label text-light small">Description</label>
                            <textarea name="description" rows="3" class="form-control bg-dark text-white border-secondary"><?= e($edit_evt['description'] ?? '') ?></textarea>
                        </div>
                        <div class="d-flex flex-wrap gap-3 mb-3">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="ouvert_public" id="ouvertPublic" <?= (!isset($edit_evt) || (int)$edit_evt['ouvert_public']) ? 'checked' : '' ?>>
                                <label class="form-check-label text-light small" for="ouvertPublic">Ouvert aux visiteurs externes</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="est_en_ligne" id="estEnLigne" <?= !empty($edit_evt['est_en_ligne']) ? 'checked' : '' ?>>
                                <label class="form-check-label text-light small" for="estEnLigne">En ligne</label>
                            </div>
                        </div>
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-info text-dark fw-bold flex-grow-1">
                                <i class="fas fa-save me-1"></i><?= $edit_evt ? 'Enregistrer' : 'Publier l\'événement' ?>
                            </button>
                            <?php if ($edit_evt): ?>
                                <a href="gestion-agenda.php" class="btn btn-outline-light">Annuler</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-7">
            <?php if ($voir_id > 0): ?>
                <div class="card card-glass border-info border-opacity-25 mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h2 class="h6 text-info fw-bold mb-0">Inscrits à l'événement #<?= $voir_id ?> (<?= count($inscriptions_voir) ?>)</h2>
                            <a href="gestion-agenda.php" class="btn btn-sm btn-outline-light">Fermer</a>
                        </div>
                        <?php if (empty($inscriptions_voir)): ?>
                            <p class="text-secondary small mb-0">Aucun inscrit pour le moment.</p>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-dark table-sm align-middle mb-0">
                                    <thead><tr class="text-info"><th>Participant</th><th>Type / Classe</th><th>Statut</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($inscriptions_voir as $in): ?>
                                            <tr>
                                                <td>
                                                    <?= $in['membre_id'] ? e($in['prenom'] . ' ' . $in['nom']) : e($in['nom_visiteur']) ?>
                                                </td>
                                                <td class="small text-secondary">
                                                    <?= $in['membre_id'] ? e($in['numero_membre'] . ' · ' . $in['classe']) : 'Visiteur externe' ?>
                                                </td>
                                                <td><span class="badge bg-success"><?= e($in['statut']) ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="card card-glass">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3">Événements enregistrés (<?= count($evenements) ?>)</h2>
                    <?php if (empty($evenements)): ?>
                        <p class="text-secondary mb-0">Aucun événement enregistré.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-dark table-hover align-middle mb-0">
                                <thead>
                                    <tr class="text-info small">
                                        <th>Événement</th>
                                        <th>Date</th>
                                        <th>Inscrits</th>
                                        <th>Statut</th>
                                        <th class="text-end">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($evenements as $ev): ?>
                                        <tr>
                                            <td>
                                                <div class="fw-semibold text-white"><?= e($ev['titre']) ?></div>
                                                <small class="text-secondary"><?= e($types_evt[$ev['type_evenement']]['label'] ?? $ev['type_evenement']) ?></small>
                                            </td>
                                            <td class="small text-light"><?= e(date('d/m/Y H:i', strtotime($ev['date_debut']))) ?></td>
                                            <td><a href="gestion-agenda.php?inscrits=<?= (int)$ev['id'] ?>" class="badge bg-info text-dark text-decoration-none"><?= (int)$ev['nb_inscrits'] ?></a></td>
                                            <td><span class="badge bg-secondary"><?= e($ev['statut']) ?></span></td>
                                            <td class="text-end">
                                                <a href="gestion-agenda.php?edit=<?= (int)$ev['id'] ?>" class="btn btn-sm btn-outline-info" title="Modifier"><i class="fas fa-edit"></i></a>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Supprimer cet événement ?');">
                                                    <?= cslmdb_csrf_input() ?>
                                                    <input type="hidden" name="action" value="supprimer_evt">
                                                    <input type="hidden" name="evenement_id" value="<?= (int)$ev['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Supprimer"><i class="fas fa-trash"></i></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
