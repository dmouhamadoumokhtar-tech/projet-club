<?php
/**
 * Administration — CSLMDB Academy & Challenges (Étape 3)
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

if (!cslmdb_a_permission('academy') && !cslmdb_a_permission('challenges')) {
    cslmdb_exiger_permission('academy');
}

$domaines_acad = cslmdb_academy_domaines();
$niveaux = cslmdb_academy_niveaux();
$types_ch = cslmdb_challenge_types();
$domaines_sci = cslmdb_domaines_scientifiques();
$admin_id = (int)($_SESSION['admin_id'] ?? ($_SESSION['utilisateur_id'] ?? 0));

$tab = ($_GET['tab'] ?? '') === 'challenges' || !cslmdb_a_permission('academy') ? 'challenges' : 'academy';
$msg_succes = '';
$msg_erreur = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $msg_erreur = "Jeton CSRF invalide.";
    } else {
        $action = (string)($_POST['action'] ?? '');

        if (in_array($action, ['creer_formation', 'modifier_formation', 'supprimer_formation'], true)) {
            cslmdb_exiger_permission('academy');
            $tab = 'academy';

            if ($action === 'supprimer_formation') {
                $fid = (int)($_POST['formation_id'] ?? 0);
                $st = $mysqli->prepare("DELETE FROM formations WHERE id = ?");
                $st->bind_param('i', $fid);
                $st->execute();
                $st->close();
                cslmdb_log_audit($mysqli, 'formation_supprimee', 'formations', $fid, "Suppression formation #$fid");
                $msg_succes = "Formation supprimée.";
            } else {
                $fid = (int)($_POST['formation_id'] ?? 0);
                $titre = trim((string)($_POST['titre'] ?? ''));
                $dom = array_key_exists($_POST['domaine'] ?? '', $domaines_acad) ? $_POST['domaine'] : 'programmation';
                $niv = array_key_exists($_POST['niveau'] ?? '', $niveaux) ? $_POST['niveau'] : 'debutant';
                $desc = trim((string)($_POST['description'] ?? ''));
                $obj = trim((string)($_POST['objectifs'] ?? ''));
                $prog = trim((string)($_POST['programme'] ?? ''));
                $formateur = trim((string)($_POST['formateur_nom'] ?? ''));
                $duree = trim((string)($_POST['duree'] ?? ''));
                $lieu = trim((string)($_POST['lieu'] ?? ''));
                $dd = trim((string)($_POST['date_debut'] ?? ''));
                $res_url = trim((string)($_POST['ressource_url'] ?? ''));
                $quiz_raw = trim((string)($_POST['quiz_raw'] ?? ''));
                $places = max(0, (int)($_POST['places_max'] ?? 0));
                $statut = in_array($_POST['statut'] ?? '', ['ouverte', 'en_cours', 'terminee', 'archivee'], true) ? $_POST['statut'] : 'ouverte';

                if ($titre === '') {
                    $msg_erreur = "Le titre de la formation est obligatoire.";
                } else {
                    $dd_sql = $dd !== '' ? date('Y-m-d H:i:s', strtotime($dd)) : null;
                    if ($res_url !== '' && !preg_match('#^https?://#i', $res_url)) {
                        $res_url = '';
                    }
                    $quiz_parsed = cslmdb_parser_quiz_questions($quiz_raw);
                    $quiz_json = !empty($quiz_parsed) ? json_encode($quiz_parsed, JSON_UNESCAPED_UNICODE) : null;

                    $res_fichier = trim((string)($_POST['ancien_ressource_fichier'] ?? ''));
                    if (!empty($_FILES['ressource_fichier']['tmp_name']) && is_uploaded_file($_FILES['ressource_fichier']['tmp_name'])) {
                        $ext = strtolower(pathinfo($_FILES['ressource_fichier']['name'], PATHINFO_EXTENSION));
                        $nom_f = 'cours_' . time() . '_' . mt_rand(100, 999) . '.' . ($ext ?: 'pdf');
                        $dest = __DIR__ . '/../uploads/academy/' . $nom_f;
                        $mimes = [
                            'application/pdf', 'text/plain', 'application/zip',
                            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
                        ];
                        if (stocker_upload($_FILES['ressource_fichier']['tmp_name'], $dest, $nom_f, $mimes)) {
                            $res_fichier = $nom_f;
                        } else {
                            $msg_erreur = "Format de fichier non autorisé (PDF, TXT, ZIP, DOCX, PPTX uniquement).";
                        }
                    }

                    if ($msg_erreur === '') {
                        if ($action === 'creer_formation') {
                            $slug = cslmdb_slug_etape3($mysqli, 'formations', $titre);
                            $st = $mysqli->prepare("INSERT INTO formations (titre, slug, domaine, niveau, description, objectifs, programme, formateur_nom, duree, lieu, date_debut, ressource_url, ressource_fichier, quiz_json, places_max, statut, cree_par) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                            $st->bind_param('ssssssssssssssisi', $titre, $slug, $dom, $niv, $desc, $obj, $prog, $formateur, $duree, $lieu, $dd_sql, $res_url, $res_fichier, $quiz_json, $places, $statut, $admin_id);
                            $st->execute();
                            $new_id = (int)$mysqli->insert_id;
                            $st->close();
                            cslmdb_log_audit($mysqli, 'formation_creee', 'formations', $new_id, "Création formation Academy : $titre");
                            $msg_succes = "Formation « $titre » publiée.";
                        } else {
                            $st = $mysqli->prepare("UPDATE formations SET titre=?, domaine=?, niveau=?, description=?, objectifs=?, programme=?, formateur_nom=?, duree=?, lieu=?, date_debut=?, ressource_url=?, ressource_fichier=?, quiz_json=?, places_max=?, statut=? WHERE id=?");
                            $st->bind_param('sssssssssssssisi', $titre, $dom, $niv, $desc, $obj, $prog, $formateur, $duree, $lieu, $dd_sql, $res_url, $res_fichier, $quiz_json, $places, $statut, $fid);
                            $st->execute();
                            $st->close();
                            cslmdb_log_audit($mysqli, 'formation_modifiee', 'formations', $fid, "Modification formation Academy : $titre");
                            $msg_succes = "Formation « $titre » mise à jour.";
                        }
                    }
                }
            }
        } elseif (in_array($action, ['creer_challenge', 'evaluer_soumission', 'supprimer_challenge'], true)) {
            cslmdb_exiger_permission('challenges');
            $tab = 'challenges';

            if ($action === 'creer_challenge') {
                $titre = trim((string)($_POST['titre'] ?? ''));
                $type_c = array_key_exists($_POST['type_challenge'] ?? '', $types_ch) ? $_POST['type_challenge'] : 'quiz';
                $dom = array_key_exists($_POST['domaine'] ?? '', $domaines_sci) ? $_POST['domaine'] : 'informatique';
                $desc = trim((string)($_POST['description'] ?? ''));
                $regl = trim((string)($_POST['reglement'] ?? ''));
                $pts = max(1, (int)($_POST['points_max'] ?? 20));
                $badge = trim((string)($_POST['badge_recompense'] ?? ''));
                $df = trim((string)($_POST['date_fin'] ?? ''));
                $statut = in_array($_POST['statut'] ?? '', ['brouillon', 'ouvert', 'cloture'], true) ? $_POST['statut'] : 'ouvert';
                $q_parsed = cslmdb_parser_quiz_questions($_POST['questions_raw'] ?? '');
                $q_json = !empty($q_parsed) ? json_encode($q_parsed, JSON_UNESCAPED_UNICODE) : null;

                if ($titre === '') {
                    $msg_erreur = "Le titre du challenge est obligatoire.";
                } else {
                    $slug = cslmdb_slug_etape3($mysqli, 'challenges', $titre);
                    $df_sql = $df !== '' ? date('Y-m-d H:i:s', strtotime($df)) : null;
                    $st = $mysqli->prepare("INSERT INTO challenges (titre, slug, type_challenge, domaine, description, reglement, questions_json, points_max, badge_recompense, date_fin, statut, cree_par) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $st->bind_param('sssssssisssi', $titre, $slug, $type_c, $dom, $desc, $regl, $q_json, $pts, $badge, $df_sql, $statut, $admin_id);
                    $st->execute();
                    $new_id = (int)$mysqli->insert_id;
                    $st->close();
                    cslmdb_log_audit($mysqli, 'challenge_cree', 'challenges', $new_id, "Création challenge : $titre");
                    $msg_succes = "Challenge « $titre » publié.";
                }
            } elseif ($action === 'evaluer_soumission') {
                $sid = (int)($_POST['soumission_id'] ?? 0);
                $score = max(0, (int)($_POST['score_obtenu'] ?? 0));
                $comm = trim((string)($_POST['commentaire_jury'] ?? ''));
                $st = $mysqli->prepare("UPDATE challenge_soumissions SET score_obtenu = ?, commentaire_jury = ?, statut = 'valide' WHERE id = ?");
                $st->bind_param('isi', $score, $comm, $sid);
                $st->execute();
                $st->close();
                cslmdb_log_audit($mysqli, 'challenge_evalue', 'challenge_soumissions', $sid, "Attribution note $score pts");
                $msg_succes = "Évaluation enregistrée.";
            } elseif ($action === 'supprimer_challenge') {
                $cid = (int)($_POST['challenge_id'] ?? 0);
                $st = $mysqli->prepare("DELETE FROM challenges WHERE id = ?");
                $st->bind_param('i', $cid);
                $st->execute();
                $st->close();
                cslmdb_log_audit($mysqli, 'challenge_supprime', 'challenges', $cid, "Suppression challenge #$cid");
                $msg_succes = "Challenge supprimé.";
            }
        }
    }
}

$formations = [];
$rf = $mysqli->query("SELECT f.*, (SELECT COUNT(*) FROM academy_inscriptions ai WHERE ai.formation_id = f.id) AS nb_inscrits FROM formations f ORDER BY f.id DESC");
if ($rf) while ($r = $rf->fetch_assoc()) $formations[] = $r;

$challenges = [];
$rc = $mysqli->query("SELECT c.*, (SELECT COUNT(*) FROM challenge_soumissions cs WHERE cs.challenge_id = c.id) AS nb_soum FROM challenges c ORDER BY c.id DESC");
if ($rc) while ($r = $rc->fetch_assoc()) $challenges[] = $r;

$soumissions_a_evaluer = [];
$rs = $mysqli->query("SELECT cs.*, c.titre AS challenge_titre, m.prenom, m.nom, m.classe FROM challenge_soumissions cs JOIN challenges c ON c.id = cs.challenge_id JOIN membres m ON m.id = cs.membre_id ORDER BY cs.created_at DESC LIMIT 30");
if ($rs) while ($r = $rs->fetch_assoc()) $soumissions_a_evaluer[] = $r;

$titre_page = "Gestion Academy & Challenges — Admin CSLMDB";
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h1 class="h3 fw-bold text-white mb-1"><i class="fas fa-graduation-cap text-info me-2"></i>Gestion Academy & Challenges</h1>
            <p class="text-secondary small mb-0">Publiez les formations, quiz d'évaluation et challenges scientifiques.</p>
        </div>
        <a href="index.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-left me-1"></i>Tableau de bord</a>
    </div>

    <?php if ($msg_succes): ?><div class="alert alert-success border-0 mb-4"><?= e($msg_succes) ?></div><?php endif; ?>
    <?php if ($msg_erreur): ?><div class="alert alert-danger border-0 mb-4"><?= e($msg_erreur) ?></div><?php endif; ?>

    <ul class="nav nav-pills mb-4 gap-2">
        <?php if (cslmdb_a_permission('academy')): ?>
            <li class="nav-item"><a class="nav-link <?= $tab === 'academy' ? 'active bg-info text-dark fw-bold' : 'text-light border border-secondary' ?>" href="gestion-academy.php?tab=academy">CSLMDB Academy (<?= count($formations) ?>)</a></li>
        <?php endif; ?>
        <?php if (cslmdb_a_permission('challenges')): ?>
            <li class="nav-item"><a class="nav-link <?= $tab === 'challenges' ? 'active bg-warning text-dark fw-bold' : 'text-light border border-secondary' ?>" href="gestion-academy.php?tab=challenges">Challenges & Quiz (<?= count($challenges) ?>)</a></li>
        <?php endif; ?>
    </ul>

    <?php if ($tab === 'academy' && cslmdb_a_permission('academy')): ?>
        <div class="row g-4">
            <div class="col-lg-5">
                <div class="card card-glass">
                    <div class="card-body p-4">
                        <h2 class="h5 text-white fw-bold mb-3">Publier une formation</h2>
                        <form method="POST" enctype="multipart/form-data">
                            <?= cslmdb_csrf_input() ?>
                            <input type="hidden" name="action" value="creer_formation">
                            <div class="mb-2">
                                <label class="form-label text-light small">Titre *</label>
                                <input type="text" name="titre" required class="form-control bg-dark text-white border-secondary">
                            </div>
                            <div class="row g-2 mb-2">
                                <div class="col-6">
                                    <label class="form-label text-light small">Domaine</label>
                                    <select name="domaine" class="form-select bg-dark text-white border-secondary">
                                        <?php foreach ($domaines_acad as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-light small">Niveau</label>
                                    <select name="niveau" class="form-select bg-dark text-white border-secondary">
                                        <?php foreach ($niveaux as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="row g-2 mb-2">
                                <div class="col-6">
                                    <label class="form-label text-light small">Formateur</label>
                                    <input type="text" name="formateur_nom" class="form-control bg-dark text-white border-secondary">
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-light small">Durée</label>
                                    <input type="text" name="duree" class="form-control bg-dark text-white border-secondary" placeholder="Ex: 4h (2 séances)">
                                </div>
                            </div>
                            <div class="row g-2 mb-2">
                                <div class="col-6">
                                    <label class="form-label text-light small">Date de début</label>
                                    <input type="datetime-local" name="date_debut" class="form-control bg-dark text-white border-secondary">
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-light small">Places max (0 = illimité)</label>
                                    <input type="number" name="places_max" min="0" value="0" class="form-control bg-dark text-white border-secondary">
                                </div>
                            </div>
                            <div class="mb-2">
                                <label class="form-label text-light small">Description & Objectifs</label>
                                <textarea name="description" rows="2" class="form-control bg-dark text-white border-secondary mb-2" placeholder="Présentation"></textarea>
                                <textarea name="objectifs" rows="2" class="form-control bg-dark text-white border-secondary mb-2" placeholder="Objectifs pédagogiques"></textarea>
                                <textarea name="programme" rows="2" class="form-control bg-dark text-white border-secondary" placeholder="Modules du programme"></textarea>
                            </div>
                            <div class="mb-2">
                                <label class="form-label text-light small">Support de cours (PDF/PPTX/DOCX/ZIP) ou URL</label>
                                <input type="file" name="ressource_fichier" class="form-control form-control-sm bg-dark text-white border-secondary mb-2">
                                <input type="url" name="ressource_url" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="https://...">
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-light small">Quiz d'évaluation (optionnel)</label>
                                <textarea name="quiz_raw" rows="4" class="form-control bg-dark text-white border-secondary small" placeholder="Q: Question ?&#10;A) Choix 1&#10;B) Choix 2&#10;R: A"></textarea>
                            </div>
                            <button type="submit" class="btn btn-info text-dark fw-bold w-100"><i class="fas fa-plus-circle me-1"></i>Publier la formation</button>
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="card card-glass">
                    <div class="card-body p-4">
                        <h2 class="h5 text-white fw-bold mb-3">Catalogue actuel (<?= count($formations) ?>)</h2>
                        <div class="table-responsive">
                            <table class="table table-dark table-hover align-middle mb-0">
                                <thead><tr class="text-info small"><th>Formation</th><th>Niveau</th><th>Inscrits</th><th class="text-end">Action</th></tr></thead>
                                <tbody>
                                    <?php foreach ($formations as $f): ?>
                                        <tr>
                                            <td><div class="fw-semibold"><?= e($f['titre']) ?></div><small class="text-secondary"><?= e($f['formateur_nom'] ?: '-') ?></small></td>
                                            <td><span class="badge bg-secondary"><?= e($f['niveau']) ?></span></td>
                                            <td><?= (int)$f['nb_inscrits'] ?></td>
                                            <td class="text-end">
                                                <a href="../academy.php?id=<?= (int)$f['id'] ?>" class="btn btn-sm btn-outline-info"><i class="fas fa-eye"></i></a>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Supprimer cette formation ?');">
                                                    <?= cslmdb_csrf_input() ?>
                                                    <input type="hidden" name="action" value="supprimer_formation">
                                                    <input type="hidden" name="formation_id" value="<?= (int)$f['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php elseif (cslmdb_a_permission('challenges')): ?>
        <div class="row g-4">
            <div class="col-lg-5">
                <div class="card card-glass">
                    <div class="card-body p-4">
                        <h2 class="h5 text-white fw-bold mb-3">Nouveau Challenge / Quiz</h2>
                        <form method="POST">
                            <?= cslmdb_csrf_input() ?>
                            <input type="hidden" name="action" value="creer_challenge">
                            <div class="mb-2"><label class="form-label text-light small">Titre *</label><input type="text" name="titre" required class="form-control bg-dark text-white border-secondary"></div>
                            <div class="row g-2 mb-2">
                                <div class="col-6">
                                    <label class="form-label text-light small">Type</label>
                                    <select name="type_challenge" class="form-select bg-dark text-white border-secondary">
                                        <?php foreach ($types_ch as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-light small">Domaine</label>
                                    <select name="domaine" class="form-select bg-dark text-white border-secondary">
                                        <?php foreach ($domaines_sci as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="row g-2 mb-2">
                                <div class="col-6"><label class="form-label text-light small">Points max</label><input type="number" name="points_max" value="20" min="1" class="form-control bg-dark text-white border-secondary"></div>
                                <div class="col-6"><label class="form-label text-light small">Clôture</label><input type="datetime-local" name="date_fin" class="form-control bg-dark text-white border-secondary"></div>
                            </div>
                            <div class="mb-2"><label class="form-label text-light small">Description</label><textarea name="description" rows="2" class="form-control bg-dark text-white border-secondary"></textarea></div>
                            <div class="mb-2"><label class="form-label text-light small">Règlement</label><textarea name="reglement" rows="2" class="form-control bg-dark text-white border-secondary"></textarea></div>
                            <div class="mb-3"><label class="form-label text-light small">Questions QCM (laisser vide pour un hackathon/défi libre)</label><textarea name="questions_raw" rows="4" class="form-control bg-dark text-white border-secondary small" placeholder="Q: Question ?&#10;A) Option A&#10;B) Option B&#10;R: B"></textarea></div>
                            <button type="submit" class="btn btn-warning text-dark fw-bold w-100">Publier le challenge</button>
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="card card-glass mb-4">
                    <div class="card-body p-4">
                        <h2 class="h5 text-white fw-bold mb-3">Challenges publiés (<?= count($challenges) ?>)</h2>
                        <div class="table-responsive">
                            <table class="table table-dark table-sm align-middle mb-0">
                                <thead><tr class="text-warning small"><th>Challenge</th><th>Participants</th><th>Statut</th><th class="text-end">Action</th></tr></thead>
                                <tbody>
                                    <?php foreach ($challenges as $c): ?>
                                        <tr>
                                            <td><?= e($c['titre']) ?></td>
                                            <td><?= (int)$c['nb_soum'] ?></td>
                                            <td><span class="badge bg-secondary"><?= e($c['statut']) ?></span></td>
                                            <td class="text-end">
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Supprimer ce challenge ?');">
                                                    <?= cslmdb_csrf_input() ?>
                                                    <input type="hidden" name="action" value="supprimer_challenge">
                                                    <input type="hidden" name="challenge_id" value="<?= (int)$c['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="card card-glass">
                    <div class="card-body p-4">
                        <h2 class="h5 text-white fw-bold mb-3">Soumissions à évaluer (jury)</h2>
                        <?php if (empty($soumissions_a_evaluer)): ?>
                            <p class="text-secondary small mb-0">Aucune soumission pour le moment.</p>
                        <?php else: ?>
                            <?php foreach ($soumissions_a_evaluer as $s): ?>
                                <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 mb-2">
                                    <div class="d-flex justify-content-between small mb-1">
                                        <strong class="text-white"><?= e($s['prenom'] . ' ' . $s['nom']) ?> (<?= e($s['classe'] ?: '-') ?>)</strong>
                                        <span class="text-warning"><?= e($s['challenge_titre']) ?></span>
                                    </div>
                                    <?php if (!empty($s['reponse_texte'])): ?><p class="small text-light opacity-75 mb-1"><?= e(tronquerTexte($s['reponse_texte'], 180)) ?></p><?php endif; ?>
                                    <form method="POST" class="row g-2 align-items-center mt-1">
                                        <?= cslmdb_csrf_input() ?>
                                        <input type="hidden" name="action" value="evaluer_soumission">
                                        <input type="hidden" name="soumission_id" value="<?= (int)$s['id'] ?>">
                                        <div class="col-3"><input type="number" name="score_obtenu" min="0" max="<?= (int)$s['score_max'] ?>" value="<?= (int)($s['score_obtenu'] ?? 0) ?>" class="form-control form-control-sm bg-dark text-white border-secondary"></div>
                                        <div class="col-6"><input type="text" name="commentaire_jury" value="<?= e($s['commentaire_jury'] ?? '') ?>" placeholder="Avis du jury" class="form-control form-control-sm bg-dark text-white border-secondary"></div>
                                        <div class="col-3"><button type="submit" class="btn btn-sm btn-success w-100">Noter</button></div>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
