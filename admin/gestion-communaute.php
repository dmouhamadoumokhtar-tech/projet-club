<?php
/**
 * Administration — Modération Communauté, Signalements & Validation Mentors (Étape 4)
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/plateforme.php';
require_once __DIR__ . '/../includes/modules/etape4_communaute_mentorat.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape4($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
cslmdb_exiger_permission('moderation');

$admin_id = (int)($_SESSION['admin_id'] ?? ($_SESSION['utilisateur_id'] ?? 0));
$msg_succes = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'traiter_signalement') {
        $sig_id = (int)($_POST['signalement_id'] ?? 0);
        $decision_type = (string)($_POST['decision_type'] ?? 'rejete');
        $note = trim((string)($_POST['decision_admin'] ?? ''));

        $st_s = $mysqli->prepare("SELECT * FROM signalements WHERE id = ? LIMIT 1");
        $st_s->bind_param('i', $sig_id);
        $st_s->execute();
        $sig = $st_s->get_result()->fetch_assoc();
        $st_s->close();

        if ($sig) {
            if ($decision_type === 'masquer_cible') {
                if ($sig['cible_type'] === 'forum_sujet') {
                    $st_m = $mysqli->prepare("UPDATE forum_sujets SET statut = 'masque' WHERE id = ?");
                    $st_m->bind_param('i', $sig['cible_id']);
                    $st_m->execute();
                    $st_m->close();
                } elseif ($sig['cible_type'] === 'forum_reponse') {
                    $st_m = $mysqli->prepare("UPDATE forum_reponses SET statut = 'masque' WHERE id = ?");
                    $st_m->bind_param('i', $sig['cible_id']);
                    $st_m->execute();
                    $st_m->close();
                } elseif ($sig['cible_type'] === 'mentorat_seance') {
                    $st_m = $mysqli->prepare("UPDATE mentorat_propositions SET statut = 'cloturee' WHERE id = ?");
                    $st_m->bind_param('i', $sig['cible_id']);
                    $st_m->execute();
                    $st_m->close();
                }
                $statut_sig = 'traite';
            } else {
                $statut_sig = 'rejete';
            }

            $st_u = $mysqli->prepare("UPDATE signalements SET statut = ?, traite_par = ?, decision_admin = ? WHERE id = ?");
            $st_u->bind_param('sisi', $statut_sig, $admin_id, $note, $sig_id);
            $st_u->execute();
            $st_u->close();
            cslmdb_log_audit($mysqli, 'signalement_traite', 'signalements', $sig_id, "Décision : $decision_type");
            $msg_succes = "Signalement #$sig_id traité.";
        }
    } elseif ($action === 'valider_competence') {
        $cid = (int)($_POST['competence_id'] ?? 0);
        $statut_c = ($_POST['statut_validation'] ?? '') === 'valide' ? 'valide' : 'refuse';
        $peut_m = isset($_POST['peut_mentorer']) && $statut_c === 'valide' ? 1 : 0;

        $st = $mysqli->prepare("UPDATE membre_competences SET statut_validation = ?, peut_mentorer = ?, valide_par_admin_id = ?, validated_at = NOW() WHERE id = ?");
        $st->bind_param('siii', $statut_c, $peut_m, $admin_id, $cid);
        $st->execute();
        $st->close();
        cslmdb_log_audit($mysqli, 'competence_moderee', 'membre_competences', $cid, "Validation compétence : $statut_c (mentor=$peut_m)");
        $msg_succes = "Statut de la compétence mis à jour.";
    }
}

$signalements = [];
$rs = $mysqli->query("SELECT s.*, m.prenom, m.nom FROM signalements s JOIN membres m ON m.id = s.signale_par_membre_id ORDER BY FIELD(s.statut, 'ouvert', 'en_cours', 'traite', 'rejete'), s.created_at DESC LIMIT 40");
if ($rs) while ($r = $rs->fetch_assoc()) $signalements[] = $r;

$competences_attente = [];
$rc = $mysqli->query("SELECT mc.*, m.prenom, m.nom, m.classe FROM membre_competences mc JOIN membres m ON m.id = mc.membre_id ORDER BY FIELD(mc.statut_validation, 'en_attente', 'valide', 'refuse'), mc.created_at DESC LIMIT 40");
if ($rc) while ($r = $rc->fetch_assoc()) $competences_attente[] = $r;

$titre_page = "Modération Communauté & Mentors — Admin CSLMDB";
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h1 class="h3 fw-bold text-white mb-1"><i class="fas fa-shield-alt text-info me-2"></i>Modération Communauté, Forum & Mentors</h1>
            <p class="text-secondary small mb-0">Traitement des signalements (protection des mineurs) et validation des compétences mentors.</p>
        </div>
        <a href="index.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-left me-1"></i>Tableau de bord</a>
    </div>

    <?php if ($msg_succes): ?><div class="alert alert-success border-0 mb-4"><?= e($msg_succes) ?></div><?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-6">
            <div class="card card-glass h-100">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3"><i class="fas fa-flag text-danger me-2"></i>Signalements (<?= count($signalements) ?>)</h2>
                    <?php if (empty($signalements)): ?>
                        <p class="text-secondary small mb-0">Aucun signalement enregistré.</p>
                    <?php else: ?>
                        <?php foreach ($signalements as $s): ?>
                            <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 mb-3">
                                <div class="d-flex justify-content-between small mb-1">
                                    <span class="badge bg-danger bg-opacity-25 text-danger"><?= e($s['cible_type'] . ' #' . $s['cible_id']) ?></span>
                                    <span class="badge bg-secondary"><?= e($s['statut']) ?></span>
                                </div>
                                <div class="text-white fw-semibold small"><?= e($s['motif']) ?></div>
                                <div class="text-secondary small mb-2">Par <?= e($s['prenom'] . ' ' . $s['nom']) ?> · <?= e($s['details'] ?: '') ?></div>
                                <?php if ($s['statut'] === 'ouvert'): ?>
                                    <form method="POST" class="row g-2">
                                        <?= cslmdb_csrf_input() ?>
                                        <input type="hidden" name="action" value="traiter_signalement">
                                        <input type="hidden" name="signalement_id" value="<?= (int)$s['id'] ?>">
                                        <div class="col-12"><input type="text" name="decision_admin" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="Note de modération"></div>
                                        <div class="col-6"><button type="submit" name="decision_type" value="masquer_cible" class="btn btn-sm btn-danger w-100">Masquer / Clôturer</button></div>
                                        <div class="col-6"><button type="submit" name="decision_type" value="rejete" class="btn btn-sm btn-outline-light w-100">Classer sans suite</button></div>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card card-glass h-100">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3"><i class="fas fa-user-check text-info me-2"></i>Validation Compétences & Mentors</h2>
                    <?php if (empty($competences_attente)): ?>
                        <p class="text-secondary small mb-0">Aucune compétence déclarée.</p>
                    <?php else: ?>
                        <?php foreach ($competences_attente as $c): ?>
                            <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 mb-2">
                                <div class="d-flex justify-content-between small mb-1">
                                    <strong class="text-white"><?= e($c['prenom'] . ' ' . $c['nom']) ?></strong>
                                    <span class="badge <?= $c['statut_validation'] === 'valide' ? 'bg-success' : ($c['statut_validation'] === 'refuse' ? 'bg-danger' : 'bg-warning text-dark') ?>"><?= e($c['statut_validation']) ?></span>
                                </div>
                                <div class="small text-info mb-2"><?= e($c['domaine']) ?> — <strong><?= e($c['competence'] ?? '') ?></strong> (Niveau : <?= e($c['niveau']) ?>)</div>
                                <form method="POST" class="d-flex flex-wrap align-items-center gap-2">
                                    <?= cslmdb_csrf_input() ?>
                                    <input type="hidden" name="action" value="valider_competence">
                                    <input type="hidden" name="competence_id" value="<?= (int)$c['id'] ?>">
                                    <div class="form-check me-2">
                                        <input class="form-check-input" type="checkbox" name="peut_mentorer" id="pm<?= (int)$c['id'] ?>" <?= (int)$c['peut_mentorer'] ? 'checked' : '' ?>>
                                        <label class="form-check-label small text-light" for="pm<?= (int)$c['id'] ?>">Autoriser mentorat</label>
                                    </div>
                                    <button type="submit" name="statut_validation" value="valide" class="btn btn-sm btn-success">Valider</button>
                                    <button type="submit" name="statut_validation" value="refuse" class="btn btn-sm btn-outline-danger">Refuser</button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
