<?php
/**
 * CSLMDB Academy — Formations, Ateliers, Ressources & Quiz (Étape 3)
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/fonctions.php';
require_once __DIR__ . '/includes/plateforme.php';
require_once __DIR__ . '/includes/modules/etape3_formation_agenda.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape3($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$membre_id = (!empty($_SESSION['utilisateur_id'])) ? (int)$_SESSION['utilisateur_id'] : 0;
$domaines = cslmdb_academy_domaines();
$niveaux = cslmdb_academy_niveaux();

$msg_succes = '';
$msg_erreur = '';

// Traitement POST (membre connecté requis)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$membre_id) {
        rediriger('connexion.php?redirect=academy.php');
    }
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $msg_erreur = "Session expirée ou requête invalide. Veuillez réessayer.";
    } else {
        $action = (string)($_POST['action'] ?? '');
        $fid = (int)($_POST['formation_id'] ?? 0);

        $st_f = $mysqli->prepare("SELECT * FROM formations WHERE id = ? LIMIT 1");
        $st_f->bind_param('i', $fid);
        $st_f->execute();
        $formation_cible = $st_f->get_result()->fetch_assoc();
        $st_f->close();

        if (!$formation_cible) {
            $msg_erreur = "Formation introuvable.";
        } elseif ($action === 'inscrire') {
            if (!in_array($formation_cible['statut'], ['ouverte', 'en_cours'], true)) {
                $msg_erreur = "Les inscriptions pour cette session sont clôturées.";
            } else {
                // Vérifier capacité
                $places_ok = true;
                if ((int)$formation_cible['places_max'] > 0) {
                    $st_cnt = $mysqli->prepare("SELECT COUNT(*) AS c FROM academy_inscriptions WHERE formation_id = ? AND statut != 'annulee'");
                    $st_cnt->bind_param('i', $fid);
                    $st_cnt->execute();
                    $cnt = (int)$st_cnt->get_result()->fetch_assoc()['c'];
                    $st_cnt->close();
                    if ($cnt >= (int)$formation_cible['places_max']) {
                        $places_ok = false;
                    }
                }
                if (!$places_ok) {
                    $msg_erreur = "Toutes les places pour cette session sont déjà occupées.";
                } else {
                    $st_in = $mysqli->prepare("INSERT INTO academy_inscriptions (formation_id, membre_id, statut, progression_pct) VALUES (?, ?, 'inscrit', 10) ON DUPLICATE KEY UPDATE statut = IF(statut = 'annulee', 'inscrit', statut)");
                    $st_in->bind_param('ii', $fid, $membre_id);
                    $st_in->execute();
                    $st_in->close();
                    $msg_succes = "Votre inscription à « " . $formation_cible['titre'] . " » est confirmée.";
                }
            }
        } elseif ($action === 'progression') {
            $prog = max(0, min(100, (int)($_POST['progression_pct'] ?? 0)));
            $quiz_questions = cslmdb_parser_quiz_questions($formation_cible['quiz_json'] ?? '');
            $nouveau_statut = $prog >= 100 && empty($quiz_questions) ? 'validee' : ($prog > 0 ? 'en_cours' : 'inscrit');
            $code_att = null;
            if ($nouveau_statut === 'validee') {
                $code_att = 'ACAD-' . date('Y') . '-' . str_pad((string)$fid, 3, '0', STR_PAD_LEFT) . '-' . str_pad((string)$membre_id, 4, '0', STR_PAD_LEFT);
            }
            $st_up = $mysqli->prepare("UPDATE academy_inscriptions SET progression_pct = ?, statut = IF(statut='validee', 'validee', ?), attestation_code = COALESCE(attestation_code, ?), date_completion = IF(? = 'validee' AND date_completion IS NULL, NOW(), date_completion) WHERE formation_id = ? AND membre_id = ?");
            $st_up->bind_param('isssii', $prog, $nouveau_statut, $code_att, $nouveau_statut, $fid, $membre_id);
            $st_up->execute();
            $st_up->close();
            $msg_succes = "Progression mise à jour ($prog %).";
        } elseif ($action === 'soumettre_quiz') {
            $quiz_questions = cslmdb_parser_quiz_questions($formation_cible['quiz_json'] ?? '');
            if (empty($quiz_questions)) {
                $msg_erreur = "Aucun quiz configuré pour cette formation.";
            } else {
                $reponses = $_POST['rep'] ?? [];
                $score = 0;
                $total = count($quiz_questions);
                foreach ($quiz_questions as $idx => $q) {
                    $choix = strtoupper(trim((string)($reponses[$idx] ?? '')));
                    if ($choix !== '' && $choix === $q['bonne_reponse']) {
                        $score++;
                    }
                }
                $reussi = ($total > 0 && ($score / $total) >= 0.6);
                $statut_q = $reussi ? 'validee' : 'en_cours';
                $prog_q = $reussi ? 100 : 75;
                $code_att = $reussi ? ('ACAD-' . date('Y') . '-' . str_pad((string)$fid, 3, '0', STR_PAD_LEFT) . '-' . str_pad((string)$membre_id, 4, '0', STR_PAD_LEFT)) : null;

                $st_q = $mysqli->prepare("UPDATE academy_inscriptions SET quiz_score = ?, quiz_total = ?, progression_pct = GREATEST(progression_pct, ?), statut = IF(statut='validee', 'validee', ?), attestation_code = COALESCE(attestation_code, ?), date_completion = IF(? = 'validee' AND date_completion IS NULL, NOW(), date_completion) WHERE formation_id = ? AND membre_id = ?");
                $st_q->bind_param('iiisssii', $score, $total, $prog_q, $statut_q, $code_att, $statut_q, $fid, $membre_id);
                $st_q->execute();
                $st_q->close();

                if ($reussi) {
                    $msg_succes = "Félicitations ! Score obtenu : $score / $total. Formation validée et ajoutée à votre Passeport Scientifique.";
                    cslmdb_notifier($mysqli, 'membre', $membre_id, 'academy', 'Formation validée', "Vous avez réussi le quiz de « " . $formation_cible['titre'] . " » ($score/$total).", 'passeport-scientifique.php');
                } else {
                    $msg_erreur = "Score obtenu : $score / $total (seuil de validation : 60 %). Révisez les ressources et réessayez.";
                }
            }
        }
    }
}

// Filtres
$filtre_domaine = trim((string)($_GET['domaine'] ?? ''));
$filtre_niveau = trim((string)($_GET['niveau'] ?? ''));
$filtre_q = trim((string)($_GET['q'] ?? ''));
$detail_id = (int)($_GET['id'] ?? 0);

$where = ["f.statut != 'archivee'"];
$params = [];
$types = '';
if ($filtre_domaine !== '' && isset($domaines[$filtre_domaine])) {
    $where[] = "f.domaine = ?";
    $params[] = $filtre_domaine;
    $types .= 's';
}
if ($filtre_niveau !== '' && isset($niveaux[$filtre_niveau])) {
    $where[] = "f.niveau = ?";
    $params[] = $filtre_niveau;
    $types .= 's';
}
if ($filtre_q !== '') {
    $where[] = "(f.titre LIKE ? OR f.description LIKE ? OR f.formateur_nom LIKE ?)";
    $like = '%' . $filtre_q . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= 'sss';
}

$sql = "SELECT f.*,
        (SELECT COUNT(*) FROM academy_inscriptions ai WHERE ai.formation_id = f.id AND ai.statut != 'annulee') AS nb_inscrits
        FROM formations f
        WHERE " . implode(' AND ', $where) . "
        ORDER BY FIELD(f.statut, 'ouverte', 'en_cours', 'terminee'), f.date_debut ASC, f.id DESC";

$formations = [];
$st = $mysqli->prepare($sql);
if ($st) {
    if ($types !== '') {
        $st->bind_param($types, ...$params);
    }
    $st->execute();
    $res = $st->get_result();
    while ($row = $res->fetch_assoc()) {
        $formations[] = $row;
    }
    $st->close();
}

// Inscriptions du membre connecté
$mes_inscriptions = [];
if ($membre_id) {
    $st_m = $mysqli->prepare("SELECT * FROM academy_inscriptions WHERE membre_id = ?");
    if ($st_m) {
        $st_m->bind_param('i', $membre_id);
        $st_m->execute();
        $rm = $st_m->get_result();
        while ($row = $rm->fetch_assoc()) {
            $mes_inscriptions[(int)$row['formation_id']] = $row;
        }
        $st_m->close();
    }
}

$detail_formation = null;
if ($detail_id > 0) {
    $st_d = $mysqli->prepare("SELECT f.*, (SELECT COUNT(*) FROM academy_inscriptions ai WHERE ai.formation_id = f.id AND ai.statut != 'annulee') AS nb_inscrits FROM formations f WHERE f.id = ? LIMIT 1");
    if ($st_d) {
        $st_d->bind_param('i', $detail_id);
        $st_d->execute();
        $detail_formation = $st_d->get_result()->fetch_assoc();
        $st_d->close();
    }
}

$titre_page = "CSLMDB Academy — Formations & Ateliers";
include __DIR__ . '/includes/header.php';
?>

<div class="container py-5">
    <div class="row align-items-center mb-4 g-3">
        <div class="col-lg-8">
            <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-3 py-2 mb-2">
                <i class="fas fa-graduation-cap me-2"></i>CSLMDB Academy
            </span>
            <h1 class="display-6 fw-bold text-white mb-2">Formations, Ateliers & Montée en Compétences</h1>
            <p class="text-secondary mb-0">
                Développez vos compétences scientifiques et techniques : programmation, IA, cybersécurité, robotique, SIG, sciences expérimentales et entrepreneuriat.
            </p>
        </div>
        <div class="col-lg-4 text-lg-end">
            <?php if ($membre_id): ?>
                <a href="passeport-scientifique.php" class="btn btn-outline-info">
                    <i class="fas fa-passport me-2"></i>Mon Passeport Scientifique
                </a>
            <?php else: ?>
                <a href="connexion.php?redirect=academy.php" class="btn btn-primary">
                    <i class="fas fa-sign-in-alt me-2"></i>Se connecter pour s'inscrire
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($msg_succes): ?>
        <div class="alert alert-success border-0 shadow-sm mb-4"><i class="fas fa-check-circle me-2"></i><?= e($msg_succes) ?></div>
    <?php endif; ?>
    <?php if ($msg_erreur): ?>
        <div class="alert alert-danger border-0 shadow-sm mb-4"><i class="fas fa-exclamation-triangle me-2"></i><?= e($msg_erreur) ?></div>
    <?php endif; ?>

    <?php if ($detail_formation):
        $fid = (int)$detail_formation['id'];
        $insc = $mes_inscriptions[$fid] ?? null;
        $quiz = cslmdb_parser_quiz_questions($detail_formation['quiz_json'] ?? '');
        $res_path = $detail_formation['ressource_fichier'] ? media_url('academy', $detail_formation['ressource_fichier']) : '';
    ?>
        <div class="mb-4">
            <a href="academy.php" class="btn btn-sm btn-outline-light"><i class="fas fa-arrow-left me-2"></i>Retour au catalogue</a>
        </div>

        <div class="card card-glass border-info border-opacity-25 mb-5">
            <div class="card-body p-4 p-lg-5">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
                    <div>
                        <span class="badge bg-info text-dark me-2"><?= e($domaines[$detail_formation['domaine']] ?? $detail_formation['domaine']) ?></span>
                        <span class="badge bg-secondary bg-opacity-50"><?= e($niveaux[$detail_formation['niveau']] ?? $detail_formation['niveau']) ?></span>
                        <span class="badge bg-outline border border-light text-light ms-1"><?= e(ucfirst(str_replace('_', ' ', $detail_formation['statut']))) ?></span>
                    </div>
                    <div class="text-secondary small">
                        <i class="fas fa-users me-1 text-info"></i><?= (int)$detail_formation['nb_inscrits'] ?> inscrit(s)
                        <?php if ((int)$detail_formation['places_max'] > 0): ?> / <?= (int)$detail_formation['places_max'] ?> places<?php endif; ?>
                    </div>
                </div>

                <h2 class="h3 fw-bold text-white mb-3"><?= e($detail_formation['titre']) ?></h2>
                <p class="text-light opacity-75 mb-4"><?= nl2br(e($detail_formation['description'] ?? '')) ?></p>

                <div class="row g-3 mb-4">
                    <div class="col-md-4">
                        <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 h-100">
                            <div class="text-info small fw-semibold mb-1"><i class="fas fa-chalkboard-teacher me-2"></i>Formateur / Encadreur</div>
                            <div class="text-white"><?= e($detail_formation['formateur_nom'] ?: 'Équipe pédagogique CSLMDB') ?></div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 h-100">
                            <div class="text-info small fw-semibold mb-1"><i class="fas fa-clock me-2"></i>Durée & Calendrier</div>
                            <div class="text-white">
                                <?= e($detail_formation['duree'] ?: 'À définir') ?>
                                <?php if (!empty($detail_formation['date_debut'])): ?>
                                    <div class="small text-secondary mt-1">Début : <?= e(date('d/m/Y H:i', strtotime($detail_formation['date_debut']))) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 h-100">
                            <div class="text-info small fw-semibold mb-1"><i class="fas fa-map-marker-alt me-2"></i>Lieu</div>
                            <div class="text-white"><?= e($detail_formation['lieu'] ?: 'Lycée Maba Diakhou Ba') ?></div>
                        </div>
                    </div>
                </div>

                <div class="row g-4 mb-4">
                    <?php if (!empty($detail_formation['objectifs'])): ?>
                        <div class="col-md-6">
                            <h3 class="h6 text-info text-uppercase fw-bold mb-2">Objectifs pédagogiques</h3>
                            <div class="p-3 rounded bg-dark bg-opacity-50 text-light small"><?= nl2br(e($detail_formation['objectifs'])) ?></div>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($detail_formation['programme'])): ?>
                        <div class="col-md-6">
                            <h3 class="h6 text-info text-uppercase fw-bold mb-2">Programme / Modules</h3>
                            <div class="p-3 rounded bg-dark bg-opacity-50 text-light small"><?= nl2br(e($detail_formation['programme'])) ?></div>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($detail_formation['ressource_url']) || $res_path): ?>
                    <div class="p-3 rounded bg-info bg-opacity-10 border border-info border-opacity-25 mb-4 d-flex flex-wrap gap-3 align-items-center">
                        <span class="fw-semibold text-info"><i class="fas fa-book-open me-2"></i>Ressources de cours :</span>
                        <?php if ($res_path): ?>
                            <a href="<?= e($res_path) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-info text-dark fw-semibold">
                                <i class="fas fa-download me-1"></i>Télécharger le support
                            </a>
                        <?php endif; ?>
                        <?php if (!empty($detail_formation['ressource_url'])): ?>
                            <a href="<?= e($detail_formation['ressource_url']) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info">
                                <i class="fas fa-external-link-alt me-1"></i>Lien ressource externe
                            </a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <hr class="border-secondary border-opacity-25 my-4">

                <?php if (!$membre_id): ?>
                    <a href="connexion.php?redirect=academy.php?id=<?= $fid ?>" class="btn btn-primary">
                        <i class="fas fa-sign-in-alt me-2"></i>Connectez-vous pour suivre cette formation
                    </a>
                <?php elseif (!$insc || $insc['statut'] === 'annulee'): ?>
                    <form method="POST">
                        <?= cslmdb_csrf_input() ?>
                        <input type="hidden" name="action" value="inscrire">
                        <input type="hidden" name="formation_id" value="<?= $fid ?>">
                        <button type="submit" class="btn btn-info text-dark fw-bold px-4">
                            <i class="fas fa-user-plus me-2"></i>S'inscrire à cette session
                        </button>
                    </form>
                <?php else: ?>
                    <div class="p-4 rounded bg-dark bg-opacity-50 border border-info border-opacity-25">
                        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                            <div>
                                <span class="badge bg-success me-2">Inscrit</span>
                                <span class="text-white fw-semibold">Statut : <?= e(ucfirst($insc['statut'])) ?></span>
                            </div>
                            <?php if (!empty($insc['attestation_code'])): ?>
                                <span class="badge bg-warning text-dark"><i class="fas fa-certificate me-1"></i>Attestation : <?= e($insc['attestation_code']) ?></span>
                            <?php endif; ?>
                        </div>

                        <div class="progress mb-3" style="height: 10px;">
                            <div class="progress-bar bg-info" style="width: <?= (int)$insc['progression_pct'] ?>%;"></div>
                        </div>

                        <form method="POST" class="d-flex flex-wrap align-items-center gap-3 mb-4">
                            <?= cslmdb_csrf_input() ?>
                            <input type="hidden" name="action" value="progression">
                            <input type="hidden" name="formation_id" value="<?= $fid ?>">
                            <label class="text-light small mb-0">Ma progression :</label>
                            <select name="progression_pct" class="form-select form-select-sm bg-dark text-white border-secondary" style="width: auto;">
                                <?php foreach ([25, 50, 75, 100] as $p): ?>
                                    <option value="<?= $p ?>" <?= ((int)$insc['progression_pct'] === $p) ? 'selected' : '' ?>><?= $p ?> %</option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-sm btn-outline-info">Mettre à jour</button>
                        </form>

                        <?php if (!empty($quiz)): ?>
                            <div class="border-top border-secondary border-opacity-25 pt-4">
                                <h3 class="h5 text-white fw-bold mb-2">
                                    <i class="fas fa-tasks text-info me-2"></i>Quiz d'évaluation (validation à 60 %)
                                </h3>
                                <?php if ($insc['quiz_total'] !== null): ?>
                                    <p class="small text-info mb-3">
                                        Dernier résultat enregistré : <strong><?= (int)$insc['quiz_score'] ?> / <?= (int)$insc['quiz_total'] ?></strong>
                                    </p>
                                <?php endif; ?>
                                <form method="POST">
                                    <?= cslmdb_csrf_input() ?>
                                    <input type="hidden" name="action" value="soumettre_quiz">
                                    <input type="hidden" name="formation_id" value="<?= $fid ?>">
                                    <?php foreach ($quiz as $idx => $q): ?>
                                        <div class="mb-3 p-3 rounded bg-black bg-opacity-25">
                                            <div class="text-white fw-semibold mb-2"><?= ($idx + 1) ?>. <?= e($q['question']) ?></div>
                                            <?php foreach ($q['options'] as $lettre => $opt_txt): ?>
                                                <div class="form-check">
                                                    <input class="form-check-input" type="radio" name="rep[<?= $idx ?>]" id="q<?= $fid ?>_<?= $idx ?>_<?= e($lettre) ?>" value="<?= e($lettre) ?>" required>
                                                    <label class="form-check-label text-light small" for="q<?= $fid ?>_<?= $idx ?>_<?= e($lettre) ?>">
                                                        <strong><?= e($lettre) ?>)</strong> <?= e($opt_txt) ?>
                                                    </label>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endforeach; ?>
                                    <button type="submit" class="btn btn-success fw-semibold">
                                        <i class="fas fa-check-double me-2"></i>Soumettre le quiz
                                    </button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- Filtres -->
    <form method="GET" class="card card-glass mb-4">
        <div class="card-body row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label text-light small">Recherche</label>
                <input type="text" name="q" value="<?= e($filtre_q) ?>" class="form-control bg-dark text-white border-secondary" placeholder="Titre, formateur, thème...">
            </div>
            <div class="col-md-3">
                <label class="form-label text-light small">Domaine</label>
                <select name="domaine" class="form-select bg-dark text-white border-secondary">
                    <option value="">Tous les domaines</option>
                    <?php foreach ($domaines as $k => $lbl): ?>
                        <option value="<?= e($k) ?>" <?= $filtre_domaine === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label text-light small">Niveau</label>
                <select name="niveau" class="form-select bg-dark text-white border-secondary">
                    <option value="">Tous les niveaux</option>
                    <?php foreach ($niveaux as $k => $lbl): ?>
                        <option value="<?= e($k) ?>" <?= $filtre_niveau === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-grid">
                <button type="submit" class="btn btn-info text-dark fw-semibold"><i class="fas fa-filter me-1"></i>Filtrer</button>
            </div>
        </div>
    </form>

    <!-- Grille des formations -->
    <?php if (empty($formations)): ?>
        <div class="card card-glass text-center p-5">
            <i class="fas fa-chalkboard fa-3x text-info opacity-50 mb-3"></i>
            <h2 class="h5 text-white">Aucune session de formation disponible pour le moment</h2>
            <p class="text-secondary mb-0">Les responsables pédagogiques publieront bientôt les prochains ateliers CSLMDB Academy.</p>
        </div>
    <?php else: ?>
        <div class="row g-4">
            <?php foreach ($formations as $f):
                $fid = (int)$f['id'];
                $insc = $mes_inscriptions[$fid] ?? null;
            ?>
                <div class="col-md-6 col-lg-4">
                    <div class="card card-glass h-100 d-flex flex-column">
                        <div class="card-body d-flex flex-column p-4">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25">
                                    <?= e($domaines[$f['domaine']] ?? $f['domaine']) ?>
                                </span>
                                <span class="badge bg-secondary bg-opacity-50"><?= e($niveaux[$f['niveau']] ?? $f['niveau']) ?></span>
                            </div>
                            <h2 class="h5 fw-bold text-white mb-2"><?= e($f['titre']) ?></h2>
                            <p class="text-secondary small flex-grow-1"><?= e(tronquerTexte($f['description'] ?? '', 120)) ?></p>

                            <div class="small text-light opacity-75 mb-3">
                                <div><i class="fas fa-user-tie text-info me-2"></i><?= e($f['formateur_nom'] ?: 'Équipe CSLMDB') ?></div>
                                <div><i class="fas fa-clock text-info me-2"></i><?= e($f['duree'] ?: 'Format atelier') ?></div>
                                <div><i class="fas fa-users text-info me-2"></i><?= (int)$f['nb_inscrits'] ?> inscrit(s)</div>
                            </div>

                            <?php if ($insc && $insc['statut'] !== 'annulee'): ?>
                                <div class="mb-3">
                                    <div class="d-flex justify-content-between small text-info mb-1">
                                        <span>Progression</span>
                                        <span><?= (int)$insc['progression_pct'] ?> %</span>
                                    </div>
                                    <div class="progress" style="height: 6px;">
                                        <div class="progress-bar bg-info" style="width: <?= (int)$insc['progression_pct'] ?>%;"></div>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <a href="academy.php?id=<?= $fid ?>" class="btn btn-outline-info btn-sm mt-auto">
                                Voir le programme & s'inscrire <i class="fas fa-arrow-right ms-1"></i>
                            </a>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
