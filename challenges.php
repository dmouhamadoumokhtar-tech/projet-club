<?php
/**
 * CSLMDB Challenges — Quiz scientifiques, Mini-Hackathons & Olympiades (Étape 3)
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
$types_ch = cslmdb_challenge_types();
$domaines = cslmdb_domaines_scientifiques();

$msg_succes = '';
$msg_erreur = '';

// Soumission d'une participation (membre connecté requis + anti-doublon UNIQUE)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'participer') {
    if (!$membre_id) {
        rediriger('connexion.php?redirect=challenges.php');
    }
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $msg_erreur = "Requête invalide (CSRF).";
    } else {
        $cid = (int)($_POST['challenge_id'] ?? 0);
        $st_c = $mysqli->prepare("SELECT * FROM challenges WHERE id = ? LIMIT 1");
        $st_c->bind_param('i', $cid);
        $st_c->execute();
        $ch = $st_c->get_result()->fetch_assoc();
        $st_c->close();

        if (!$ch) {
            $msg_erreur = "Challenge introuvable.";
        } elseif ($ch['statut'] !== 'ouvert') {
            $msg_erreur = "Ce challenge n'est pas ouvert aux soumissions.";
        } elseif (!empty($ch['date_fin']) && strtotime($ch['date_fin']) < time()) {
            $msg_erreur = "La date limite de soumission est dépassée.";
        } else {
            // Vérification anti-doublon explicite
            $st_chk = $mysqli->prepare("SELECT id FROM challenge_soumissions WHERE challenge_id = ? AND membre_id = ? LIMIT 1");
            $st_chk->bind_param('ii', $cid, $membre_id);
            $st_chk->execute();
            $deja = $st_chk->get_result()->num_rows > 0;
            $st_chk->close();

            if ($deja) {
                $msg_erreur = "Vous avez déjà participé à ce challenge (participation unique).";
            } else {
                $questions = cslmdb_parser_quiz_questions($ch['questions_json'] ?? '');
                $reponses_json = null;
                $reponse_texte = trim((string)($_POST['reponse_texte'] ?? ''));
                $lien_proto = trim((string)($_POST['lien_prototype'] ?? ''));
                $score_obtenu = null;
                $score_max = (int)$ch['points_max'];
                $statut_s = 'soumis';

                if (!empty($questions)) {
                    $rep = $_POST['rep'] ?? [];
                    $clean_rep = [];
                    $bonnes = 0;
                    foreach ($questions as $idx => $q) {
                        $val = strtoupper(trim((string)($rep[$idx] ?? '')));
                        $clean_rep[$idx] = $val;
                        if ($val !== '' && $val === $q['bonne_reponse']) {
                            $bonnes++;
                        }
                    }
                    $reponses_json = json_encode($clean_rep, JSON_UNESCAPED_UNICODE);
                    $nb_q = count($questions);
                    $score_obtenu = ($nb_q > 0 && $score_max > 0) ? (int)round(($bonnes / $nb_q) * $score_max) : $bonnes;
                    $statut_s = 'corrige';
                } elseif ($reponse_texte === '' && $lien_proto === '') {
                    $msg_erreur = "Veuillez fournir votre réponse ou le lien vers votre livrable.";
                }

                if ($msg_erreur === '') {
                    if ($lien_proto !== '' && !preg_match('#^https?://#i', $lien_proto)) {
                        $lien_proto = '';
                    }
                    $st_ins = $mysqli->prepare("INSERT INTO challenge_soumissions (challenge_id, membre_id, reponses_json, reponse_texte, lien_prototype, score_obtenu, score_max, statut) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $st_ins->bind_param('iisssiis', $cid, $membre_id, $reponses_json, $reponse_texte, $lien_proto, $score_obtenu, $score_max, $statut_s);
                    $st_ins->execute();
                    $st_ins->close();

                    if ($score_obtenu !== null) {
                        $msg_succes = "Participation enregistrée ! Score calculé côté serveur : $score_obtenu / $score_max pts.";
                    } else {
                        $msg_succes = "Votre soumission a bien été enregistrée et sera évaluée par le jury.";
                    }
                }
            }
        }
    }
}

$filtre_type = trim((string)($_GET['type'] ?? ''));
$detail_id = (int)($_GET['id'] ?? 0);

$where = ["statut != 'brouillon'"];
$params = [];
$types = '';
if ($filtre_type !== '' && isset($types_ch[$filtre_type])) {
    $where[] = "type_challenge = ?";
    $params[] = $filtre_type;
    $types .= 's';
}

$challenges = [];
$st = $mysqli->prepare("SELECT c.*, (SELECT COUNT(*) FROM challenge_soumissions cs WHERE cs.challenge_id = c.id) AS nb_participants FROM challenges c WHERE " . implode(' AND ', $where) . " ORDER BY FIELD(c.statut, 'ouvert', 'cloture'), c.id DESC");
if ($st) {
    if ($types !== '') $st->bind_param($types, ...$params);
    $st->execute();
    $res = $st->get_result();
    while ($row = $res->fetch_assoc()) $challenges[] = $row;
    $st->close();
}

$mes_soumissions = [];
if ($membre_id) {
    $st_m = $mysqli->prepare("SELECT * FROM challenge_soumissions WHERE membre_id = ?");
    $st_m->bind_param('i', $membre_id);
    $st_m->execute();
    $rm = $st_m->get_result();
    while ($r = $rm->fetch_assoc()) $mes_soumissions[(int)$r['challenge_id']] = $r;
    $st_m->close();
}

$detail_ch = null;
$classement = [];
if ($detail_id > 0) {
    $st_d = $mysqli->prepare("SELECT * FROM challenges WHERE id = ? AND statut != 'brouillon' LIMIT 1");
    $st_d->bind_param('i', $detail_id);
    $st_d->execute();
    $detail_ch = $st_d->get_result()->fetch_assoc();
    $st_d->close();

    if ($detail_ch) {
        // Classement public sans aucune donnée sensible (jamais email/téléphone)
        $st_cl = $mysqli->prepare("SELECT cs.score_obtenu, cs.score_max, cs.statut, cs.created_at, m.prenom, m.nom, m.classe
                                   FROM challenge_soumissions cs
                                   JOIN membres m ON m.id = cs.membre_id
                                   WHERE cs.challenge_id = ? AND cs.score_obtenu IS NOT NULL
                                   ORDER BY cs.score_obtenu DESC, cs.created_at ASC
                                   LIMIT 20");
        if ($st_cl) {
            $st_cl->bind_param('i', $detail_id);
            $st_cl->execute();
            $rc = $st_cl->get_result();
            while ($r = $rc->fetch_assoc()) $classement[] = $r;
            $st_cl->close();
        }
    }
}

$titre_page = "CSLMDB Challenges — Défis & Olympiades";
include __DIR__ . '/includes/header.php';
?>

<div class="container py-5">
    <div class="row align-items-center mb-4 g-3">
        <div class="col-lg-8">
            <span class="badge bg-warning bg-opacity-10 text-warning border border-warning border-opacity-25 px-3 py-2 mb-2">
                <i class="fas fa-trophy me-2"></i>CSLMDB Challenges
            </span>
            <h1 class="display-6 fw-bold text-white mb-2">Quiz Scientifiques, Mini-Hackathons & Olympiades</h1>
            <p class="text-secondary mb-0">
                Testez vos connaissances, relevez des défis techniques hebdomadaires et cumulez des points dans votre Passeport Scientifique.
            </p>
        </div>
        <div class="col-lg-4 text-lg-end">
            <a href="palmares.php" class="btn btn-outline-warning"><i class="fas fa-medal me-2"></i>Voir le Palmarès</a>
        </div>
    </div>

    <?php if ($msg_succes): ?>
        <div class="alert alert-success border-0 shadow-sm mb-4"><i class="fas fa-check-circle me-2"></i><?= e($msg_succes) ?></div>
    <?php endif; ?>
    <?php if ($msg_erreur): ?>
        <div class="alert alert-danger border-0 shadow-sm mb-4"><i class="fas fa-exclamation-triangle me-2"></i><?= e($msg_erreur) ?></div>
    <?php endif; ?>

    <?php if ($detail_ch):
        $cid = (int)$detail_ch['id'];
        $ma_soum = $mes_soumissions[$cid] ?? null;
        $questions = cslmdb_parser_quiz_questions($detail_ch['questions_json'] ?? '');
    ?>
        <div class="mb-3"><a href="challenges.php" class="btn btn-sm btn-outline-light"><i class="fas fa-arrow-left me-2"></i>Tous les challenges</a></div>

        <div class="row g-4 mb-5">
            <div class="col-lg-8">
                <div class="card card-glass border-warning border-opacity-25 h-100">
                    <div class="card-body p-4">
                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <span class="badge bg-warning text-dark"><?= e($types_ch[$detail_ch['type_challenge']] ?? $detail_ch['type_challenge']) ?></span>
                            <span class="badge bg-info bg-opacity-25 text-info"><?= e($domaines[$detail_ch['domaine']] ?? $detail_ch['domaine']) ?></span>
                            <span class="badge bg-secondary"><?= (int)$detail_ch['points_max'] ?> pts max</span>
                        </div>
                        <h2 class="h3 text-white fw-bold mb-3"><?= e($detail_ch['titre']) ?></h2>
                        <p class="text-light opacity-75 mb-4"><?= nl2br(e($detail_ch['description'] ?? '')) ?></p>

                        <?php if (!empty($detail_ch['reglement'])): ?>
                            <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 mb-4">
                                <div class="text-warning small fw-bold mb-1"><i class="fas fa-gavel me-1"></i>Règlement & critères</div>
                                <div class="small text-light"><?= nl2br(e($detail_ch['reglement'])) ?></div>
                            </div>
                        <?php endif; ?>

                        <?php if ($ma_soum): ?>
                            <div class="p-4 rounded bg-success bg-opacity-10 border border-success border-opacity-25">
                                <h3 class="h6 text-success fw-bold mb-2"><i class="fas fa-check-circle me-2"></i>Participation enregistrée</h3>
                                <p class="small text-light mb-1">Statut : <strong><?= e(ucfirst($ma_soum['statut'])) ?></strong></p>
                                <?php if ($ma_soum['score_obtenu'] !== null): ?>
                                    <p class="h5 text-warning mb-1">Score : <?= (int)$ma_soum['score_obtenu'] ?> / <?= (int)$ma_soum['score_max'] ?> pts</p>
                                <?php endif; ?>
                                <?php if (!empty($ma_soum['commentaire_jury'])): ?>
                                    <p class="small text-secondary mb-0 mt-2">Avis du jury : <?= e($ma_soum['commentaire_jury']) ?></p>
                                <?php endif; ?>
                            </div>
                        <?php elseif ($detail_ch['statut'] !== 'ouvert'): ?>
                            <div class="alert alert-secondary mb-0">Ce challenge est clôturé.</div>
                        <?php elseif (!$membre_id): ?>
                            <a href="connexion.php?redirect=challenges.php?id=<?= $cid ?>" class="btn btn-warning text-dark fw-bold">
                                <i class="fas fa-sign-in-alt me-2"></i>Connectez-vous pour participer
                            </a>
                        <?php else: ?>
                            <form method="POST">
                                <?= cslmdb_csrf_input() ?>
                                <input type="hidden" name="action" value="participer">
                                <input type="hidden" name="challenge_id" value="<?= $cid ?>">

                                <?php if (!empty($questions)): ?>
                                    <p class="small text-warning mb-3"><i class="fas fa-shield-alt me-1"></i>Une seule soumission autorisée par membre. Correction automatique côté serveur.</p>
                                    <?php foreach ($questions as $idx => $q): ?>
                                        <div class="mb-3 p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25">
                                            <div class="text-white fw-semibold mb-2"><?= ($idx + 1) ?>. <?= e($q['question']) ?></div>
                                            <?php foreach ($q['options'] as $lettre => $opt_txt): ?>
                                                <div class="form-check">
                                                    <input class="form-check-input" type="radio" name="rep[<?= $idx ?>]" id="ch<?= $cid ?>_<?= $idx ?>_<?= e($lettre) ?>" value="<?= e($lettre) ?>" required>
                                                    <label class="form-check-label text-light small" for="ch<?= $cid ?>_<?= $idx ?>_<?= e($lettre) ?>">
                                                        <strong><?= e($lettre) ?>)</strong> <?= e($opt_txt) ?>
                                                    </label>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="mb-3">
                                        <label class="form-label text-light small">Votre solution / démarche scientifique</label>
                                        <textarea name="reponse_texte" rows="4" class="form-control bg-dark text-white border-secondary" required placeholder="Expliquez votre démarche, calculs, algorithme ou prototype..."></textarea>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label text-light small">Lien vers dépôt / prototype / document (optionnel)</label>
                                        <input type="url" name="lien_prototype" class="form-control bg-dark text-white border-secondary" placeholder="https://...">
                                    </div>
                                <?php endif; ?>

                                <button type="submit" class="btn btn-warning text-dark fw-bold px-4">
                                    <i class="fas fa-paper-plane me-2"></i>Envoyer ma participation
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="col-lg-4">
                <div class="card card-glass h-100">
                    <div class="card-body p-4">
                        <h3 class="h5 text-white fw-bold mb-3"><i class="fas fa-ranking-star text-warning me-2"></i>Classement</h3>
                        <?php if (empty($classement)): ?>
                            <p class="text-secondary small mb-0">Aucun score publié pour ce challenge pour le moment.</p>
                        <?php else: ?>
                            <div class="list-group list-group-flush">
                                <?php foreach ($classement as $rank => $cl): ?>
                                    <div class="list-group-item bg-transparent text-light border-secondary border-opacity-25 px-0 d-flex justify-content-between align-items-center">
                                        <div>
                                            <span class="badge <?= $rank === 0 ? 'bg-warning text-dark' : 'bg-secondary' ?> me-2">#<?= $rank + 1 ?></span>
                                            <span class="fw-semibold"><?= e($cl['prenom'] . ' ' . $cl['nom']) ?></span>
                                            <?php if (!empty($cl['classe'])): ?>
                                                <small class="text-secondary d-block ms-4"><?= e($cl['classe']) ?></small>
                                            <?php endif; ?>
                                        </div>
                                        <span class="text-info fw-bold"><?= (int)$cl['score_obtenu'] ?> / <?= (int)$cl['score_max'] ?></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Filtres -->
    <div class="d-flex flex-wrap gap-2 mb-4">
        <a href="challenges.php" class="btn btn-sm <?= $filtre_type === '' ? 'btn-warning text-dark fw-semibold' : 'btn-outline-light' ?>">Tous</a>
        <?php foreach ($types_ch as $k => $lbl): ?>
            <a href="challenges.php?type=<?= e($k) ?>" class="btn btn-sm <?= $filtre_type === $k ? 'btn-warning text-dark fw-semibold' : 'btn-outline-light' ?>"><?= e($lbl) ?></a>
        <?php endforeach; ?>
    </div>

    <?php if (empty($challenges)): ?>
        <div class="card card-glass text-center p-5">
            <i class="fas fa-trophy fa-3x text-warning opacity-50 mb-3"></i>
            <h2 class="h5 text-white">Aucun challenge publié pour le moment</h2>
            <p class="text-secondary mb-0">Revenez prochainement pour les nouveaux quiz scientifiques et olympiades du CSLMDB.</p>
        </div>
    <?php else: ?>
        <div class="row g-4">
            <?php foreach ($challenges as $c):
                $cid = (int)$c['id'];
                $ma = $mes_soumissions[$cid] ?? null;
            ?>
                <div class="col-md-6 col-lg-4">
                    <div class="card card-glass h-100 d-flex flex-column">
                        <div class="card-body d-flex flex-column p-4">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="badge bg-warning bg-opacity-10 text-warning border border-warning border-opacity-25">
                                    <?= e($types_ch[$c['type_challenge']] ?? $c['type_challenge']) ?>
                                </span>
                                <span class="badge <?= $c['statut'] === 'ouvert' ? 'bg-success' : 'bg-secondary' ?>">
                                    <?= $c['statut'] === 'ouvert' ? 'Ouvert' : 'Clôturé' ?>
                                </span>
                            </div>
                            <h2 class="h5 fw-bold text-white mb-2"><?= e($c['titre']) ?></h2>
                            <p class="text-secondary small flex-grow-1"><?= e(tronquerTexte($c['description'] ?? '', 120)) ?></p>

                            <div class="small text-light opacity-75 mb-3">
                                <div><i class="fas fa-star text-warning me-2"></i><?= (int)$c['points_max'] ?> points</div>
                                <div><i class="fas fa-users text-info me-2"></i><?= (int)$c['nb_participants'] ?> participant(s)</div>
                                <?php if (!empty($c['date_fin'])): ?>
                                    <div><i class="fas fa-hourglass-end text-danger me-2"></i>Clôture : <?= e(date('d/m/Y H:i', strtotime($c['date_fin']))) ?></div>
                                <?php endif; ?>
                            </div>

                            <?php if ($ma): ?>
                                <div class="small text-success fw-semibold mb-2">
                                    <i class="fas fa-check-circle me-1"></i>Participé<?= $ma['score_obtenu'] !== null ? ' — ' . (int)$ma['score_obtenu'] . '/' . (int)$ma['score_max'] : '' ?>
                                </div>
                            <?php endif; ?>

                            <a href="challenges.php?id=<?= $cid ?>" class="btn btn-outline-warning btn-sm mt-auto">
                                Ouvrir le challenge <i class="fas fa-arrow-right ms-1"></i>
                            </a>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
