<?php
/**
 * Communauté CSLMDB — Forum d'entraide scientifique modéré (Étape 4)
 * Protection des mineurs : espace public modéré, aucun DM libre, bouton de signalement.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/fonctions.php';
require_once __DIR__ . '/includes/plateforme.php';
require_once __DIR__ . '/includes/modules/etape4_communaute_mentorat.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape4($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$membre_id = (!empty($_SESSION['utilisateur_id'])) ? (int)$_SESSION['utilisateur_id'] : 0;
$categories = cslmdb_forum_categories();
$est_moderateur = estAdmin() && cslmdb_a_permission('moderation');

$msg_succes = '';
$msg_erreur = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$membre_id) {
        rediriger('connexion.php?redirect=forum.php');
    }
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $msg_erreur = "Requête invalide (CSRF).";
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'creer_sujet') {
            if (!($rl = cslmdb_rate_limit_check($mysqli, 'forum_sujet', (string)$membre_id, 5, 900))['ok']) {
                $msg_erreur = "Trop de sujets créés récemment. Merci de patienter.";
            } else {
                $cat = array_key_exists($_POST['categorie'] ?? '', $categories) ? $_POST['categorie'] : 'entraide';
                $titre = trim((string)($_POST['titre'] ?? ''));
                $contenu = trim((string)($_POST['contenu'] ?? ''));
                if (mb_strlen($titre) < 5 || mb_strlen($contenu) < 10) {
                    $msg_erreur = "Veuillez saisir un titre (5 car. min) et un message détaillé (10 car. min).";
                } else {
                    $st = $mysqli->prepare("INSERT INTO forum_sujets (membre_id, categorie, titre, contenu) VALUES (?, ?, ?, ?)");
                    $st->bind_param('isss', $membre_id, $cat, $titre, $contenu);
                    $st->execute();
                    $new_id = (int)$mysqli->insert_id;
                    $st->close();
                    rediriger("forum.php?id=$new_id&ok=sujet");
                }
            }
        } elseif ($action === 'repondre') {
            if (!($rl = cslmdb_rate_limit_check($mysqli, 'forum_reponse', (string)$membre_id, 12, 900))['ok']) {
                $msg_erreur = "Trop de réponses envoyées récemment. Merci de patienter.";
            } else {
                $sid = (int)($_POST['sujet_id'] ?? 0);
                $contenu = trim((string)($_POST['contenu'] ?? ''));
                $st_s = $mysqli->prepare("SELECT id, membre_id, titre, statut FROM forum_sujets WHERE id = ? AND statut != 'masque' LIMIT 1");
                $st_s->bind_param('i', $sid);
                $st_s->execute();
                $suj = $st_s->get_result()->fetch_assoc();
                $st_s->close();

                if (!$suj || $suj['statut'] === 'ferme') {
                    $msg_erreur = "Sujet fermé ou introuvable.";
                } elseif (mb_strlen($contenu) < 3) {
                    $msg_erreur = "Votre réponse est trop courte.";
                } else {
                    $st = $mysqli->prepare("INSERT INTO forum_reponses (sujet_id, membre_id, contenu) VALUES (?, ?, ?)");
                    $st->bind_param('iis', $sid, $membre_id, $contenu);
                    $st->execute();
                    $st->close();
                    if ((int)$suj['membre_id'] !== $membre_id) {
                        cslmdb_notifier($mysqli, 'membre', (int)$suj['membre_id'], 'forum', 'Nouvelle réponse sur le forum', "Une réponse a été publiée sur « " . $suj['titre'] . " ».", "forum.php?id=$sid");
                    }
                    rediriger("forum.php?id=$sid&ok=reponse");
                }
            }
        } elseif ($action === 'marquer_meilleure') {
            $sid = (int)($_POST['sujet_id'] ?? 0);
            $rid = (int)($_POST['reponse_id'] ?? 0);
            $st_s = $mysqli->prepare("SELECT membre_id FROM forum_sujets WHERE id = ? LIMIT 1");
            $st_s->bind_param('i', $sid);
            $st_s->execute();
            $suj = $st_s->get_result()->fetch_assoc();
            $st_s->close();

            if ($suj && ((int)$suj['membre_id'] === $membre_id || $est_moderateur)) {
                $st1 = $mysqli->prepare("UPDATE forum_reponses SET est_meilleure = 0 WHERE sujet_id = ?");
                $st1->bind_param('i', $sid);
                $st1->execute();
                $st1->close();

                $st2 = $mysqli->prepare("UPDATE forum_reponses SET est_meilleure = 1 WHERE id = ? AND sujet_id = ?");
                $st2->bind_param('ii', $rid, $sid);
                $st2->execute();
                $st2->close();

                $st3 = $mysqli->prepare("UPDATE forum_sujets SET meilleure_reponse_id = ?, statut = 'resolu' WHERE id = ?");
                $st3->bind_param('ii', $rid, $sid);
                $st3->execute();
                $st3->close();
                $msg_succes = "Meilleure réponse validée — sujet marqué comme résolu.";
            }
        } elseif ($action === 'signaler') {
            if (!($rl = cslmdb_rate_limit_check($mysqli, 'signalement', (string)$membre_id, 6, 900))['ok']) {
                $msg_erreur = "Trop de signalements envoyés.";
            } else {
                $ctype = in_array($_POST['cible_type'] ?? '', ['forum_sujet', 'forum_reponse'], true) ? $_POST['cible_type'] : 'forum_sujet';
                $cid = (int)($_POST['cible_id'] ?? 0);
                $motif = trim((string)($_POST['motif'] ?? 'Contenu inapproprié'));
                $details = trim((string)($_POST['details'] ?? ''));
                if ($cid > 0 && $motif !== '') {
                    $st = $mysqli->prepare("INSERT INTO signalements (signale_par_membre_id, cible_type, cible_id, motif, details) VALUES (?, ?, ?, ?, ?)");
                    $st->bind_param('isiss', $membre_id, $ctype, $cid, $motif, $details);
                    $st->execute();
                    $st->close();
                    cslmdb_notifier_admins_par_permission($mysqli, 'moderation', 'moderation', 'Nouveau signalement forum', "Un membre a signalé un contenu ($ctype #$cid) : $motif.", 'admin/gestion-communaute.php');
                    $msg_succes = "Signalement transmis à l'équipe de modération.";
                }
            }
        }
    }
}

if (isset($_GET['ok'])) {
    if ($_GET['ok'] === 'sujet') $msg_succes = "Votre question a été publiée sur le forum.";
    if ($_GET['ok'] === 'reponse') $msg_succes = "Votre réponse a été publiée.";
}

$filtre_cat = trim((string)($_GET['cat'] ?? ''));
$filtre_q = trim((string)($_GET['q'] ?? ''));
$detail_id = (int)($_GET['id'] ?? 0);

$sujet_detail = null;
$reponses_detail = [];
if ($detail_id > 0) {
    $st_d = $mysqli->prepare("SELECT fs.*, m.prenom, m.nom, m.profile_type, m.classe
                              FROM forum_sujets fs
                              JOIN membres m ON m.id = fs.membre_id
                              WHERE fs.id = ? AND fs.statut != 'masque' LIMIT 1");
    if ($st_d) {
        $st_d->bind_param('i', $detail_id);
        $st_d->execute();
        $sujet_detail = $st_d->get_result()->fetch_assoc();
        $st_d->close();
    }
    if ($sujet_detail) {
        $mysqli->query("UPDATE forum_sujets SET vues = vues + 1 WHERE id = " . (int)$detail_id);
        $st_r = $mysqli->prepare("SELECT fr.*, m.prenom, m.nom, m.profile_type, m.classe
                                  FROM forum_reponses fr
                                  JOIN membres m ON m.id = fr.membre_id
                                  WHERE fr.sujet_id = ? AND fr.statut = 'publie'
                                  ORDER BY fr.est_meilleure DESC, fr.created_at ASC");
        if ($st_r) {
            $st_r->bind_param('i', $detail_id);
            $st_r->execute();
            $rr = $st_r->get_result();
            while ($r = $rr->fetch_assoc()) $reponses_detail[] = $r;
            $st_r->close();
        }
    }
}

$where = ["fs.statut != 'masque'"];
$params = [];
$types = '';
if ($filtre_cat !== '' && isset($categories[$filtre_cat])) {
    $where[] = "fs.categorie = ?";
    $params[] = $filtre_cat;
    $types .= 's';
}
if ($filtre_q !== '') {
    $where[] = "(fs.titre LIKE ? OR fs.contenu LIKE ?)";
    $like = '%' . $filtre_q . '%';
    $params[] = $like;
    $params[] = $like;
    $types .= 'ss';
}

$sujets = [];
$st_l = $mysqli->prepare("SELECT fs.*, m.prenom, m.nom, m.profile_type,
                          (SELECT COUNT(*) FROM forum_reponses fr WHERE fr.sujet_id = fs.id AND fr.statut = 'publie') AS nb_reponses
                          FROM forum_sujets fs
                          JOIN membres m ON m.id = fs.membre_id
                          WHERE " . implode(' AND ', $where) . "
                          ORDER BY fs.created_at DESC LIMIT 40");
if ($st_l) {
    if ($types !== '') $st_l->bind_param($types, ...$params);
    $st_l->execute();
    $rl = $st_l->get_result();
    while ($r = $rl->fetch_assoc()) $sujets[] = $r;
    $st_l->close();
}

$titre_page = "Forum d'entraide scientifique — CSLMDB";
include __DIR__ . '/includes/header.php';
?>

<div class="container py-5">
    <div class="row align-items-center mb-4 g-3">
        <div class="col-lg-8">
            <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-3 py-2 mb-2">
                <i class="fas fa-comments me-2"></i>Communauté & Entraide
            </span>
            <h1 class="display-6 fw-bold text-white mb-2">Forum Scientifique du CSLMDB</h1>
            <p class="text-secondary mb-0">
                Posez vos questions techniques, partagez vos blocages et entraidez-vous en toute sécurité.
            </p>
        </div>
        <div class="col-lg-4 text-lg-end">
            <?php if ($membre_id): ?>
                <button class="btn btn-info text-dark fw-bold" data-bs-toggle="collapse" data-bs-target="#formNouveauSujet">
                    <i class="fas fa-plus me-2"></i>Poser une question
                </button>
            <?php else: ?>
                <a href="connexion.php?redirect=forum.php" class="btn btn-primary"><i class="fas fa-sign-in-alt me-2"></i>Se connecter pour participer</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="alert alert-dark border border-info border-opacity-25 text-light small mb-4">
        <i class="fas fa-shield-alt text-info me-2"></i>
        <strong>Charte de sécurité CSLMDB :</strong> Cet espace est public et modéré pour protéger les élèves mineurs. Aucune messagerie privée libre ni coordonnée personnelle (téléphone/e-mail) ne doit être partagée ici.
    </div>

    <?php if ($msg_succes): ?><div class="alert alert-success border-0 mb-4"><?= e($msg_succes) ?></div><?php endif; ?>
    <?php if ($msg_erreur): ?><div class="alert alert-danger border-0 mb-4"><?= e($msg_erreur) ?></div><?php endif; ?>

    <?php if ($membre_id): ?>
        <div class="collapse mb-4" id="formNouveauSujet">
            <div class="card card-glass border-info border-opacity-25">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3">Nouvelle question scientifique ou technique</h2>
                    <form method="POST">
                        <?= cslmdb_csrf_input() ?>
                        <input type="hidden" name="action" value="creer_sujet">
                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label class="form-label text-light small">Catégorie</label>
                                <select name="categorie" class="form-select bg-dark text-white border-secondary">
                                    <?php foreach ($categories as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-8">
                                <label class="form-label text-light small">Titre clair de votre question *</label>
                                <input type="text" name="titre" required minlength="5" class="form-control bg-dark text-white border-secondary" placeholder="Ex: Comment calibrer un capteur d'humidité Arduino ?">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label text-light small">Exposé détaillé *</label>
                            <textarea name="contenu" rows="4" required minlength="10" class="form-control bg-dark text-white border-secondary" placeholder="Décrivez votre contexte, ce que vous avez déjà essayé et l'erreur rencontrée..."></textarea>
                        </div>
                        <button type="submit" class="btn btn-info text-dark fw-bold">Publier la question</button>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($sujet_detail): ?>
        <div class="mb-3"><a href="forum.php" class="btn btn-sm btn-outline-light"><i class="fas fa-arrow-left me-1"></i>Retour aux sujets</a></div>

        <div class="card card-glass border-info border-opacity-25 mb-4">
            <div class="card-body p-4">
                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                    <div>
                        <span class="badge bg-info text-dark me-2"><?= e($categories[$sujet_detail['categorie']] ?? $sujet_detail['categorie']) ?></span>
                        <?php if ($sujet_detail['statut'] === 'resolu'): ?>
                            <span class="badge bg-success"><i class="fas fa-check me-1"></i>Résolu</span>
                        <?php endif; ?>
                    </div>
                    <?php if ($membre_id): ?>
                        <button class="btn btn-sm btn-outline-danger" data-bs-toggle="collapse" data-bs-target="#sigSujet<?= (int)$sujet_detail['id'] ?>">
                            <i class="fas fa-flag me-1"></i>Signaler
                        </button>
                    <?php endif; ?>
                </div>
                <h2 class="h4 text-white fw-bold mb-2"><?= e($sujet_detail['titre']) ?></h2>
                <div class="small text-secondary mb-3">
                    Par <strong class="text-light"><?= e($sujet_detail['prenom'] . ' ' . $sujet_detail['nom']) ?></strong>
                    (<?= e(ucfirst($sujet_detail['profile_type'])) ?>) · <?= e(date('d/m/Y H:i', strtotime($sujet_detail['created_at']))) ?> · <?= (int)$sujet_detail['vues'] ?> vue(s)
                </div>
                <div class="p-3 rounded bg-dark bg-opacity-50 text-light"><?= nl2br(e($sujet_detail['contenu'])) ?></div>

                <?php if ($membre_id): ?>
                    <div class="collapse mt-3" id="sigSujet<?= (int)$sujet_detail['id'] ?>">
                        <form method="POST" class="p-3 rounded bg-danger bg-opacity-10 border border-danger border-opacity-25">
                            <?= cslmdb_csrf_input() ?>
                            <input type="hidden" name="action" value="signaler">
                            <input type="hidden" name="cible_type" value="forum_sujet">
                            <input type="hidden" name="cible_id" value="<?= (int)$sujet_detail['id'] ?>">
                            <div class="row g-2">
                                <div class="col-md-4"><input type="text" name="motif" required class="form-control form-control-sm bg-dark text-white border-secondary" value="Contenu inapproprié"></div>
                                <div class="col-md-6"><input type="text" name="details" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="Précisions pour les modérateurs"></div>
                                <div class="col-md-2"><button type="submit" class="btn btn-sm btn-danger w-100">Envoyer</button></div>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <h3 class="h5 text-white fw-bold mb-3"><?= count($reponses_detail) ?> Réponse(s)</h3>
        <?php foreach ($reponses_detail as $r): ?>
            <div class="card card-glass mb-3 <?= (int)$r['est_meilleure'] ? 'border-success' : '' ?>">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <div class="small">
                            <strong class="text-white"><?= e($r['prenom'] . ' ' . $r['nom']) ?></strong>
                            <span class="text-secondary ms-2"><?= e(date('d/m/Y H:i', strtotime($r['created_at']))) ?></span>
                            <?php if ((int)$r['est_meilleure']): ?>
                                <span class="badge bg-success ms-2"><i class="fas fa-award me-1"></i>Meilleure réponse</span>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex gap-2">
                            <?php if ($membre_id && ((int)$sujet_detail['membre_id'] === $membre_id || $est_moderateur) && !(int)$r['est_meilleure']): ?>
                                <form method="POST">
                                    <?= cslmdb_csrf_input() ?>
                                    <input type="hidden" name="action" value="marquer_meilleure">
                                    <input type="hidden" name="sujet_id" value="<?= (int)$sujet_detail['id'] ?>">
                                    <input type="hidden" name="reponse_id" value="<?= (int)$r['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-success">Valider comme solution</button>
                                </form>
                            <?php endif; ?>
                            <?php if ($membre_id): ?>
                                <form method="POST">
                                    <?= cslmdb_csrf_input() ?>
                                    <input type="hidden" name="action" value="signaler">
                                    <input type="hidden" name="cible_type" value="forum_reponse">
                                    <input type="hidden" name="cible_id" value="<?= (int)$r['id'] ?>">
                                    <input type="hidden" name="motif" value="Signalement réponse">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Signaler aux modérateurs"><i class="fas fa-flag"></i></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="text-light small"><?= nl2br(e($r['contenu'])) ?></div>
                </div>
            </div>
        <?php endforeach; ?>

        <?php if ($membre_id && $sujet_detail['statut'] !== 'ferme'): ?>
            <div class="card card-glass mt-4 mb-5">
                <div class="card-body p-4">
                    <h4 class="h6 text-white fw-bold mb-3">Apporter une réponse</h4>
                    <form method="POST">
                        <?= cslmdb_csrf_input() ?>
                        <input type="hidden" name="action" value="repondre">
                        <input type="hidden" name="sujet_id" value="<?= (int)$sujet_detail['id'] ?>">
                        <textarea name="contenu" rows="3" required minlength="3" class="form-control bg-dark text-white border-secondary mb-3" placeholder="Partagez votre explication ou piste de résolution..."></textarea>
                        <button type="submit" class="btn btn-info text-dark fw-bold">Publier la réponse</button>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <!-- Filtres + Liste -->
    <form method="GET" class="row g-2 mb-4">
        <div class="col-md-5"><input type="text" name="q" value="<?= e($filtre_q) ?>" class="form-control bg-dark text-white border-secondary" placeholder="Rechercher un sujet..."></div>
        <div class="col-md-5">
            <select name="cat" class="form-select bg-dark text-white border-secondary">
                <option value="">Toutes les catégories</option>
                <?php foreach ($categories as $k => $l): ?><option value="<?= e($k) ?>" <?= $filtre_cat === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2 d-grid"><button type="submit" class="btn btn-outline-info">Rechercher</button></div>
    </form>

    <?php if (empty($sujets)): ?>
        <div class="card card-glass text-center p-5">
            <i class="fas fa-comments fa-3x text-info opacity-50 mb-3"></i>
            <h2 class="h5 text-white">Aucune discussion pour le moment</h2>
            <p class="text-secondary mb-0">Soyez le premier membre à poser une question scientifique à la communauté.</p>
        </div>
    <?php else: ?>
        <div class="list-group gap-2">
            <?php foreach ($sujets as $s): ?>
                <a href="forum.php?id=<?= (int)$s['id'] ?>" class="list-group-item list-group-item-action card-glass text-light border border-secondary border-opacity-25 p-3">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <span class="badge bg-info bg-opacity-10 text-info me-2"><?= e($categories[$s['categorie']] ?? $s['categorie']) ?></span>
                            <?php if ($s['statut'] === 'resolu'): ?><span class="badge bg-success me-2">Résolu</span><?php endif; ?>
                            <span class="fw-bold text-white"><?= e($s['titre']) ?></span>
                            <div class="small text-secondary mt-1">
                                Par <?= e($s['prenom'] . ' ' . $s['nom']) ?> · <?= e(date('d/m/Y H:i', strtotime($s['created_at']))) ?>
                            </div>
                        </div>
                        <span class="badge bg-secondary"><?= (int)$s['nb_reponses'] ?> rép.</span>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
