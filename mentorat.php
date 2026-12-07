<?php
/**
 * Mentorat Bilatéral & Encadré du CSLMDB (Étape 4)
 * - Accès exclusif aux membres connectés
 * - Mentors vérifiés uniquement (compétence validée peut_mentorer=1, professeur ou alumni validé)
 * - Accord bilatéral explicite du mentoré avant jumelage
 * - Lieux autorisés uniquement + historique des séances + signalement modération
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

if (!estConnecte() || empty($_SESSION['utilisateur_id'])) {
    rediriger('connexion.php?redirect=mentorat.php');
}

$membre_id = (int)$_SESSION['utilisateur_id'];
$domaines = cslmdb_domaines_scientifiques();
$lieux_autorises = cslmdb_mentorat_lieux_autorises();
$est_mentor_verifie = cslmdb_membre_est_mentor_verifie($mysqli, $membre_id);

$msg_succes = '';
$msg_erreur = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $msg_erreur = "Requête invalide (CSRF).";
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'creer_demande') {
            $dom = array_key_exists($_POST['domaine'] ?? '', $domaines) ? $_POST['domaine'] : 'informatique';
            $titre = trim((string)($_POST['titre'] ?? ''));
            $objectif = trim((string)($_POST['objectif'] ?? ''));
            $dispo = trim((string)($_POST['disponibilites'] ?? ''));
            $mode = in_array($_POST['mode_souhaite'] ?? '', ['club_lycee', 'en_ligne_supervise', 'atelier_groupe'], true) ? $_POST['mode_souhaite'] : 'club_lycee';
            if (mb_strlen($titre) < 5 || mb_strlen($objectif) < 10) {
                $msg_erreur = "Veuillez décrire votre besoin de mentorat.";
            } else {
                $st = $mysqli->prepare("INSERT INTO mentorat_demandes (mentore_membre_id, domaine, titre, objectif, disponibilites, mode_souhaite) VALUES (?, ?, ?, ?, ?, ?)");
                $st->bind_param('isssss', $membre_id, $dom, $titre, $objectif, $dispo, $mode);
                $st->execute();
                $st->close();
                $msg_succes = "Votre demande de mentorat a été publiée. Les mentors vérifiés peuvent maintenant vous faire une proposition.";
            }
        } elseif ($action === 'proposer_mentorat') {
            if (!$est_mentor_verifie) {
                $msg_erreur = "Seuls les mentors vérifiés (compétence validée, professeur ou alumni validé) peuvent proposer leur accompagnement.";
            } else {
                $did = (int)($_POST['demande_id'] ?? 0);
                $msg_p = trim((string)($_POST['message'] ?? ''));
                $st_d = $mysqli->prepare("SELECT mentore_membre_id, titre, statut FROM mentorat_demandes WHERE id = ? LIMIT 1");
                $st_d->bind_param('i', $did);
                $st_d->execute();
                $dem = $st_d->get_result()->fetch_assoc();
                $st_d->close();

                if (!$dem || $dem['statut'] !== 'ouverte') {
                    $msg_erreur = "Demande non disponible.";
                } elseif ((int)$dem['mentore_membre_id'] === $membre_id) {
                    $msg_erreur = "Vous ne pouvez pas être mentor sur votre propre demande.";
                } elseif (mb_strlen($msg_p) < 10) {
                    $msg_erreur = "Veuillez rédiger une proposition d'accompagnement détaillée.";
                } else {
                    $st = $mysqli->prepare("INSERT INTO mentorat_propositions (demande_id, mentor_membre_id, message) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE message = VALUES(message)");
                    $st->bind_param('iis', $did, $membre_id, $msg_p);
                    $st->execute();
                    $st->close();
                    cslmdb_notifier($mysqli, 'membre', (int)$dem['mentore_membre_id'], 'mentorat', 'Nouvelle proposition de mentorat', "Un mentor vérifié propose de vous accompagner sur « " . $dem['titre'] . " ».", 'mentorat.php');
                    $msg_succes = "Proposition envoyée. Le jumelage sera actif dès que le mentoré l'aura acceptée.";
                }
            }
        } elseif ($action === 'decider_proposition') {
            $pid = (int)($_POST['proposition_id'] ?? 0);
            $decision = ($_POST['decision'] ?? '') === 'accepter' ? 'acceptee' : 'refusee';
            $st_p = $mysqli->prepare("SELECT mp.*, md.mentore_membre_id, md.titre FROM mentorat_propositions mp JOIN mentorat_demandes md ON md.id = mp.demande_id WHERE mp.id = ? LIMIT 1");
            $st_p->bind_param('i', $pid);
            $st_p->execute();
            $prop = $st_p->get_result()->fetch_assoc();
            $st_p->close();

            if ($prop && (int)$prop['mentore_membre_id'] === $membre_id) {
                $st_u = $mysqli->prepare("UPDATE mentorat_propositions SET statut = ?, accord_mentore_at = IF(? = 'acceptee', NOW(), NULL) WHERE id = ?");
                $st_u->bind_param('ssi', $decision, $decision, $pid);
                $st_u->execute();
                $st_u->close();

                if ($decision === 'acceptee') {
                    $st_du = $mysqli->prepare("UPDATE mentorat_demandes SET statut = 'pourvue' WHERE id = ?");
                    $did_u = (int)$prop['demande_id'];
                    $st_du->bind_param('i', $did_u);
                    $st_du->execute();
                    $st_du->close();
                    cslmdb_notifier($mysqli, 'membre', (int)$prop['mentor_membre_id'], 'mentorat', 'Jumelage mentorat accepté', "Votre proposition pour « " . $prop['titre'] . " » a été acceptée.", 'mentorat.php');
                    $msg_succes = "Accord bilatéral confirmé ! Vous pouvez maintenant planifier vos séances encadrées.";
                } else {
                    $msg_succes = "Proposition déclinée.";
                }
            }
        } elseif ($action === 'ajouter_seance') {
            $pid = (int)($_POST['proposition_id'] ?? 0);
            $date_s = trim((string)($_POST['date_seance'] ?? ''));
            $lieu = in_array($_POST['lieu_autorise'] ?? '', $lieux_autorises, true) ? $_POST['lieu_autorise'] : $lieux_autorises[0];
            $resume = trim((string)($_POST['resume_progression'] ?? ''));
            $prochaine = trim((string)($_POST['prochaine_etape'] ?? ''));

            $st_v = $mysqli->prepare("SELECT mp.mentor_membre_id, md.mentore_membre_id FROM mentorat_propositions mp JOIN mentorat_demandes md ON md.id = mp.demande_id WHERE mp.id = ? AND mp.statut = 'acceptee' LIMIT 1");
            $st_v->bind_param('i', $pid);
            $st_v->execute();
            $pair = $st_v->get_result()->fetch_assoc();
            $st_v->close();

            if ($pair && ((int)$pair['mentor_membre_id'] === $membre_id || (int)$pair['mentore_membre_id'] === $membre_id) && $date_s !== '' && $resume !== '') {
                $dt_sql = date('Y-m-d H:i:s', strtotime($date_s));
                $st = $mysqli->prepare("INSERT INTO mentorat_seances (proposition_id, date_seance, lieu_autorise, resume_progression, prochaine_etape, cree_par) VALUES (?, ?, ?, ?, ?, ?)");
                $st->bind_param('issssi', $pid, $dt_sql, $lieu, $resume, $prochaine, $membre_id);
                $st->execute();
                $st->close();
                $msg_succes = "Séance de suivi enregistrée dans le journal de mentorat.";
            } else {
                $msg_erreur = "Séance impossible à enregistrer (vérifiez la date et le compte-rendu).";
            }
        } elseif ($action === 'evaluer_seance') {
            $sid = (int)($_POST['seance_id'] ?? 0);
            $note = max(1, min(5, (int)($_POST['avis_mentore'] ?? 5)));
            $comm = trim((string)($_POST['commentaire_mentore'] ?? ''));
            $st_e = $mysqli->prepare("UPDATE mentorat_seances ms JOIN mentorat_propositions mp ON mp.id = ms.proposition_id JOIN mentorat_demandes md ON md.id = mp.demande_id SET ms.avis_mentore = ?, ms.commentaire_mentore = ? WHERE ms.id = ? AND md.mentore_membre_id = ?");
            $st_e->bind_param('isii', $note, $comm, $sid, $membre_id);
            $st_e->execute();
            $st_e->close();
            $msg_succes = "Votre avis sur la séance a été enregistré.";
        } elseif ($action === 'signaler_mentorat') {
            $pid = (int)($_POST['proposition_id'] ?? 0);
            $motif = trim((string)($_POST['motif'] ?? 'Signalement mentorat'));
            $st = $mysqli->prepare("INSERT INTO signalements (signale_par_membre_id, cible_type, cible_id, motif) VALUES (?, 'mentorat_seance', ?, ?)");
            $st->bind_param('iis', $membre_id, $pid, $motif);
            $st->execute();
            $st->close();
            cslmdb_notifier_admins_par_permission($mysqli, 'moderation', 'moderation', 'Signalement mentorat', "Signalement reçu sur la paire de mentorat #$pid.", 'admin/gestion-communaute.php');
            $msg_succes = "Signalement envoyé aux modérateurs.";
        }
    }
}

// Demandes ouvertes (sans exposer email/téléphone)
$demandes_ouvertes = [];
$rd = $mysqli->query("SELECT md.*, m.prenom, m.nom, m.classe FROM mentorat_demandes md JOIN membres m ON m.id = md.mentore_membre_id WHERE md.statut = 'ouverte' ORDER BY md.created_at DESC");
if ($rd) while ($r = $rd->fetch_assoc()) $demandes_ouvertes[] = $r;

// Mes propositions reçues (en tant que mentoré)
$mes_propositions_recues = [];
$st_pr = $mysqli->prepare("SELECT mp.*, md.titre AS demande_titre, m.prenom AS mentor_prenom, m.nom AS mentor_nom, m.profile_type AS mentor_type FROM mentorat_propositions mp JOIN mentorat_demandes md ON md.id = mp.demande_id JOIN membres m ON m.id = mp.mentor_membre_id WHERE md.mentore_membre_id = ? ORDER BY mp.created_at DESC");
if ($st_pr) {
    $st_pr->bind_param('i', $membre_id);
    $st_pr->execute();
    $res_pr = $st_pr->get_result();
    while ($r = $res_pr->fetch_assoc()) $mes_propositions_recues[] = $r;
    $st_pr->close();
}

// Mes jumelages actifs (en tant que mentor ou mentoré)
$mes_jumelages = [];
$st_j = $mysqli->prepare("SELECT mp.*, md.titre AS demande_titre, md.domaine, md.mentore_membre_id,
                          m_mentore.prenom AS mentore_prenom, m_mentore.nom AS mentore_nom,
                          m_mentor.prenom AS mentor_prenom, m_mentor.nom AS mentor_nom
                          FROM mentorat_propositions mp
                          JOIN mentorat_demandes md ON md.id = mp.demande_id
                          JOIN membres m_mentore ON m_mentore.id = md.mentore_membre_id
                          JOIN membres m_mentor ON m_mentor.id = mp.mentor_membre_id
                          WHERE mp.statut = 'acceptee' AND (md.mentore_membre_id = ? OR mp.mentor_membre_id = ?)
                          ORDER BY mp.accord_mentore_at DESC");
if ($st_j) {
    $st_j->bind_param('ii', $membre_id, $membre_id);
    $st_j->execute();
    $rj = $st_j->get_result();
    while ($r = $rj->fetch_assoc()) $mes_jumelages[] = $r;
    $st_j->close();
}

$titre_page = "Mentorat Scientifique — CSLMDB";
include __DIR__ . '/includes/header.php';
?>

<div class="container py-5">
    <div class="row align-items-center mb-4 g-3">
        <div class="col-lg-8">
            <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-3 py-2 mb-2">
                <i class="fas fa-hands-helping me-2"></i>Mentorat Bilatéral
            </span>
            <h1 class="display-6 fw-bold text-white mb-2">Programme de Mentorat Scientifique</h1>
            <p class="text-secondary mb-0">
                Accompagnement encadré entre mentors vérifiés (élèves avancés validés, professeurs, alumni) et membres demandeurs.
            </p>
        </div>
        <div class="col-lg-4 text-lg-end">
            <?php if ($est_mentor_verifie): ?>
                <span class="badge bg-success px-3 py-2"><i class="fas fa-user-check me-2"></i>Statut : Mentor vérifié</span>
            <?php else: ?>
                <a href="mon-espace.php" class="btn btn-outline-info btn-sm"><i class="fas fa-certificate me-1"></i>Déclarer mes compétences pour mentorer</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="alert alert-dark border border-info border-opacity-25 text-light small mb-4">
        <i class="fas fa-shield-alt text-info me-2"></i>
        <strong>Cadre protecteur :</strong> Accord bilatéral obligatoire du mentoré, aucune messagerie privée libre adulte↔mineur, et séances réalisées uniquement dans les lieux autorisés du lycée ou en session visio officielle encadrée.
    </div>

    <?php if ($msg_succes): ?><div class="alert alert-success border-0 mb-4"><?= e($msg_succes) ?></div><?php endif; ?>
    <?php if ($msg_erreur): ?><div class="alert alert-danger border-0 mb-4"><?= e($msg_erreur) ?></div><?php endif; ?>

    <!-- Mes propositions reçues -->
    <?php if (!empty($mes_propositions_recues)): ?>
        <div class="card card-glass border-warning border-opacity-25 mb-4">
            <div class="card-body p-4">
                <h2 class="h5 text-warning fw-bold mb-3"><i class="fas fa-envelope-open-text me-2"></i>Propositions reçues pour vos demandes</h2>
                <?php foreach ($mes_propositions_recues as $pr): ?>
                    <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 mb-2">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <div>
                                <strong class="text-white"><?= e($pr['mentor_prenom'] . ' ' . $pr['mentor_nom']) ?></strong>
                                <span class="badge bg-secondary ms-2"><?= e($pr['mentor_type']) ?></span>
                                <span class="small text-info ms-2">sur « <?= e($pr['demande_titre']) ?> »</span>
                            </div>
                            <span class="badge <?= $pr['statut'] === 'acceptee' ? 'bg-success' : ($pr['statut'] === 'refusee' ? 'bg-danger' : 'bg-warning text-dark') ?>"><?= e($pr['statut']) ?></span>
                        </div>
                        <p class="small text-light opacity-75 mb-2"><?= nl2br(e($pr['message'])) ?></p>
                        <?php if ($pr['statut'] === 'proposee'): ?>
                            <form method="POST" class="d-flex gap-2">
                                <?= cslmdb_csrf_input() ?>
                                <input type="hidden" name="action" value="decider_proposition">
                                <input type="hidden" name="proposition_id" value="<?= (int)$pr['id'] ?>">
                                <button type="submit" name="decision" value="accepter" class="btn btn-sm btn-success">Accepter ce mentor</button>
                                <button type="submit" name="decision" value="refuser" class="btn btn-sm btn-outline-danger">Décliner</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- Mes jumelages actifs & suivi des séances -->
    <?php if (!empty($mes_jumelages)): ?>
        <div class="card card-glass border-success border-opacity-25 mb-4">
            <div class="card-body p-4">
                <h2 class="h5 text-success fw-bold mb-3"><i class="fas fa-handshake me-2"></i>Mes accompagnements actifs</h2>
                <?php foreach ($mes_jumelages as $j):
                    $pid = (int)$j['id'];
                    $seances = [];
                    $st_s = $mysqli->prepare("SELECT * FROM mentorat_seances WHERE proposition_id = ? ORDER BY date_seance DESC");
                    $st_s->bind_param('i', $pid);
                    $st_s->execute();
                    $rs = $st_s->get_result();
                    while ($sr = $rs->fetch_assoc()) $seances[] = $sr;
                    $st_s->close();
                ?>
                    <div class="p-3 rounded bg-dark bg-opacity-50 border border-success border-opacity-25 mb-3">
                        <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
                            <div>
                                <h3 class="h6 text-white fw-bold mb-0"><?= e($j['demande_titre']) ?></h3>
                                <small class="text-secondary">Mentor : <?= e($j['mentor_prenom'] . ' ' . $j['mentor_nom']) ?> · Mentoré : <?= e($j['mentore_prenom'] . ' ' . $j['mentore_nom']) ?></small>
                            </div>
                            <form method="POST">
                                <?= cslmdb_csrf_input() ?>
                                <input type="hidden" name="action" value="signaler_mentorat">
                                <input type="hidden" name="proposition_id" value="<?= $pid ?>">
                                <input type="hidden" name="motif" value="Demande de vérification modération">
                                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-flag me-1"></i>Signaler</button>
                            </form>
                        </div>

                        <form method="POST" class="row g-2 mb-3">
                            <?= cslmdb_csrf_input() ?>
                            <input type="hidden" name="action" value="ajouter_seance">
                            <input type="hidden" name="proposition_id" value="<?= $pid ?>">
                            <div class="col-md-3"><input type="datetime-local" name="date_seance" required class="form-control form-control-sm bg-dark text-white border-secondary"></div>
                            <div class="col-md-4">
                                <select name="lieu_autorise" class="form-select form-select-sm bg-dark text-white border-secondary">
                                    <?php foreach ($lieux_autorises as $l): ?><option value="<?= e($l) ?>"><?= e($l) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-5"><input type="text" name="resume_progression" required class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="Avancée de la séance & objectifs"></div>
                            <div class="col-12"><button type="submit" class="btn btn-sm btn-outline-info">Enregistrer la séance</button></div>
                        </form>

                        <?php foreach ($seances as $sc): ?>
                            <div class="p-2 rounded bg-black bg-opacity-25 small mb-1">
                                <div class="text-info fw-semibold"><?= e(date('d/m/Y H:i', strtotime($sc['date_seance']))) ?> — <?= e($sc['lieu_autorise']) ?></div>
                                <div class="text-light"><?= e($sc['resume_progression']) ?></div>
                                <?php if ((int)$j['mentore_membre_id'] === $membre_id && $sc['avis_mentore'] === null): ?>
                                    <form method="POST" class="d-flex gap-2 mt-1">
                                        <?= cslmdb_csrf_input() ?>
                                        <input type="hidden" name="action" value="evaluer_seance">
                                        <input type="hidden" name="seance_id" value="<?= (int)$sc['id'] ?>">
                                        <select name="avis_mentore" class="form-select form-select-sm bg-dark text-white border-secondary" style="width:auto;">
                                            <option value="5">5/5</option><option value="4">4/5</option><option value="3">3/5</option><option value="2">2/5</option><option value="1">1/5</option>
                                        </select>
                                        <input type="text" name="commentaire_mentore" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="Votre retour sur la séance">
                                        <button type="submit" class="btn btn-sm btn-success">Noter</button>
                                    </form>
                                <?php elseif ($sc['avis_mentore'] !== null): ?>
                                    <div class="text-warning mt-1">Avis du mentoré : <?= (int)$sc['avis_mentore'] ?>/5 <?= $sc['commentaire_mentore'] ? '— ' . e($sc['commentaire_mentore']) : '' ?></div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-5">
            <div class="card card-glass">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3">Demander un accompagnement</h2>
                    <form method="POST">
                        <?= cslmdb_csrf_input() ?>
                        <input type="hidden" name="action" value="creer_demande">
                        <div class="mb-2">
                            <label class="form-label text-light small">Domaine scientifique</label>
                            <select name="domaine" class="form-select bg-dark text-white border-secondary">
                                <?php foreach ($domaines as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label text-light small">Sujet / Besoin précis *</label>
                            <input type="text" name="titre" required class="form-control bg-dark text-white border-secondary" placeholder="Ex: Préparation olympiade maths / Python">
                        </div>
                        <div class="mb-2">
                            <label class="form-label text-light small">Objectifs souhaités *</label>
                            <textarea name="objectif" rows="3" required class="form-control bg-dark text-white border-secondary"></textarea>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label class="form-label text-light small">Disponibilités</label>
                                <input type="text" name="disponibilites" class="form-control bg-dark text-white border-secondary" placeholder="Mercredi après-midi">
                            </div>
                            <div class="col-6">
                                <label class="form-label text-light small">Cadre souhaité</label>
                                <select name="mode_souhaite" class="form-select bg-dark text-white border-secondary">
                                    <option value="club_lycee">Au lycée (club)</option>
                                    <option value="atelier_groupe">Atelier de groupe</option>
                                    <option value="en_ligne_supervise">Visio officielle encadrée</option>
                                </select>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-info text-dark fw-bold w-100">Publier ma demande</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-7">
            <div class="card card-glass">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3">Demandes en attente de mentor (<?= count($demandes_ouvertes) ?>)</h2>
                    <?php if (empty($demandes_ouvertes)): ?>
                        <p class="text-secondary small mb-0">Aucune demande ouverte actuellement.</p>
                    <?php else: ?>
                        <?php foreach ($demandes_ouvertes as $d): ?>
                            <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 mb-3">
                                <div class="d-flex justify-content-between align-items-start mb-1">
                                    <span class="badge bg-info bg-opacity-10 text-info"><?= e($domaines[$d['domaine']] ?? $d['domaine']) ?></span>
                                    <small class="text-secondary"><?= e($d['prenom'] . ' ' . $d['nom']) ?> <?= $d['classe'] ? '(' . e($d['classe']) . ')' : '' ?></small>
                                </div>
                                <h3 class="h6 text-white fw-bold mt-2 mb-1"><?= e($d['titre']) ?></h3>
                                <p class="small text-light opacity-75 mb-2"><?= nl2br(e($d['objectif'])) ?></p>
                                <?php if ($est_mentor_verifie && (int)$d['mentore_membre_id'] !== $membre_id): ?>
                                    <form method="POST" class="row g-2 mt-2">
                                        <?= cslmdb_csrf_input() ?>
                                        <input type="hidden" name="action" value="proposer_mentorat">
                                        <input type="hidden" name="demande_id" value="<?= (int)$d['id'] ?>">
                                        <div class="col-8"><input type="text" name="message" required minlength="10" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="Proposez votre approche et vos créneaux..."></div>
                                        <div class="col-4"><button type="submit" class="btn btn-sm btn-success w-100">Proposer d'accompagner</button></div>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
