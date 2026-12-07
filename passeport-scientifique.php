<?php
/**
 * Mon Passeport Scientifique — CSLMDB — Science & Innovation Ecosystem
 * Récapitulatif authentique et vérifiable des compétences validées, de la carte officielle,
 * de la commission, du statut Alumni et des contributions réelles du membre.
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/cartes_membres.php';
require_once 'includes/plateforme.php';
require_once 'includes/modules/etape3_formation_agenda.php';
require_once 'includes/modules/etape5_presences_palmares.php';

session_start();

if (!estConnecte()) {
    $_SESSION['message'] = "Connectez-vous pour consulter votre passeport scientifique.";
    $_SESSION['type_message'] = "info";
    rediriger('connexion.php?redirect=passeport-scientifique.php');
}

if (estAdmin() && empty($_SESSION['utilisateur_id'])) {
    $_SESSION['message'] = "Le passeport scientifique est lié à un compte membre.";
    $_SESSION['type_message'] = "info";
    rediriger('admin/index.php');
}

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape3($mysqli);
cslmdb_assurer_schema_etape5($mysqli);
$membre_id = (int) $_SESSION['utilisateur_id'];

$membre = cslmdb_obtenir_carte_par_membre($mysqli, $membre_id);
if (!$membre) {
    $_SESSION['message'] = "Profil membre introuvable.";
    $_SESSION['type_message'] = "error";
    rediriger('mon-espace.php');
}

$infos_eco = [
    'bio' => '',
    'domaines_interet' => '',
    'disponibilite' => '',
    'lien_portfolio' => '',
    'commission_nom' => '',
    'fonction_club' => '',
    'promotion' => '',
    'annee_adhesion' => null,
    'est_alumni' => 0,
];
$competences_valides = [];
$competences_attente = [];
$alumni_valide = null;
$mes_projets_eco = [];
$mes_defis_eco = [];
$mes_formations_acad = [];
$mes_challenges_eco = [];
$mes_distinctions_eco = [];
$stats_presence = ['presents' => 0, 'retards' => 0, 'total_seances' => 0];

try {
    $stmtI = $mysqli->prepare("
        SELECT m.bio, m.domaines_interet, m.disponibilite, m.lien_portfolio,
               m.fonction_club, m.promotion, m.annee_adhesion, m.est_alumni,
               c.nom AS commission_nom
        FROM membres m
        LEFT JOIN commissions c ON c.id = m.commission_id
        WHERE m.id = ?
        LIMIT 1
    ");
    $stmtI->bind_param("i", $membre_id);
    $stmtI->execute();
    if ($rI = $stmtI->get_result()->fetch_assoc()) {
        $infos_eco = array_merge($infos_eco, $rI);
    }
    $stmtI->close();

    $stmtC = $mysqli->prepare("SELECT * FROM membre_competences WHERE membre_id = ? ORDER BY domaine ASC, competence ASC");
    $stmtC->bind_param("i", $membre_id);
    $stmtC->execute();
    foreach ($stmtC->get_result()->fetch_all(MYSQLI_ASSOC) as $mc) {
        if ($mc['statut_validation'] === 'valide') {
            $competences_valides[] = $mc;
        } elseif ($mc['statut_validation'] === 'en_attente') {
            $competences_attente[] = $mc;
        }
    }
    $stmtC->close();

    $stmtA = $mysqli->prepare("SELECT promotion, ancienne_fonction, profession, realisations FROM alumni_profiles WHERE membre_id = ? AND statut = 'valide' LIMIT 1");
    $stmtA->bind_param("i", $membre_id);
    $stmtA->execute();
    $alumni_valide = $stmtA->get_result()->fetch_assoc();
    $stmtA->close();

    $stmtPr = $mysqli->prepare("
        SELECT p.id, p.titre, p.domaine, p.statut_workflow, pm.role_equipe
        FROM projet_membres pm
        INNER JOIN projets p ON p.id = pm.projet_id
        WHERE pm.membre_id = ? AND pm.statut = 'accepte' AND COALESCE(p.statut_validation, 'valide') = 'valide'
        ORDER BY p.date_creation DESC
    ");
    $stmtPr->bind_param("i", $membre_id);
    $stmtPr->execute();
    $mes_projets_eco = $stmtPr->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtPr->close();

    $stmtDf = $mysqli->prepare("
        SELECT s.nom_equipe, s.statut, s.test_verifie_admin, d.id AS defi_id, d.numero_defi, d.annee, d.titre
        FROM defi_soumissions s
        INNER JOIN defis_senegal d ON d.id = s.defi_id
        WHERE s.porteur_membre_id = ?
        ORDER BY d.annee DESC, d.numero_defi ASC
    ");
    $stmtDf->bind_param("i", $membre_id);
    $stmtDf->execute();
    $mes_defis_eco = $stmtDf->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtDf->close();

    // Formations Academy
    $stmtAc = $mysqli->prepare("
        SELECT ai.statut, ai.progression_pct, ai.quiz_score, ai.quiz_total, ai.attestation_code, f.id AS formation_id, f.titre, f.domaine
        FROM academy_inscriptions ai
        INNER JOIN formations f ON f.id = ai.formation_id
        WHERE ai.membre_id = ? AND ai.statut != 'annulee'
        ORDER BY ai.date_inscription DESC
    ");
    if ($stmtAc) {
        $stmtAc->bind_param("i", $membre_id);
        $stmtAc->execute();
        $mes_formations_acad = $stmtAc->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmtAc->close();
    }

    // Challenges
    $stmtCh = $mysqli->prepare("
        SELECT cs.score_obtenu, cs.score_max, cs.statut, c.id AS challenge_id, c.titre, c.badge_recompense
        FROM challenge_soumissions cs
        INNER JOIN challenges c ON c.id = cs.challenge_id
        WHERE cs.membre_id = ?
        ORDER BY cs.created_at DESC
    ");
    if ($stmtCh) {
        $stmtCh->bind_param("i", $membre_id);
        $stmtCh->execute();
        $mes_challenges_eco = $stmtCh->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmtCh->close();
    }

    // Présences QR réelles
    $stmtPrs = $mysqli->prepare("
        SELECT SUM(statut_presence = 'present') AS nb_present,
               SUM(statut_presence = 'retard') AS nb_retard,
               COUNT(*) AS nb_total
        FROM presences WHERE membre_id = ?
    ");
    if ($stmtPrs) {
        $stmtPrs->bind_param("i", $membre_id);
        $stmtPrs->execute();
        if ($rp = $stmtPrs->get_result()->fetch_assoc()) {
            $stats_presence['presents'] = (int)($rp['nb_present'] ?? 0);
            $stats_presence['retards'] = (int)($rp['nb_retard'] ?? 0);
            $stats_presence['total_seances'] = (int)($rp['nb_total'] ?? 0);
        }
        $stmtPrs->close();
    }

    // Distinctions vérifiées attribuées au membre
    $stmtDis = $mysqli->prepare("
        SELECT titre, evenement_nom, annee, rang_ou_prix
        FROM distinctions
        WHERE membre_id = ? AND est_verifie = 1
        ORDER BY annee DESC, id DESC
    ");
    if ($stmtDis) {
        $stmtDis->bind_param("i", $membre_id);
        $stmtDis->execute();
        $mes_distinctions_eco = $stmtDis->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmtDis->close();
    }
} catch (Throwable $e) {
    error_log('CSLMDB passeport load error: ' . $e->getMessage());
}

$photo_url = cslmdb_url_photo_membre($membre['photo'] ?? null, '') ?: 'assets/default-avatar.svg';
$niveaux = cslmdb_niveaux_competence();
$badge_p = cslmdb_badge_profile_type($membre['profile_type'] ?? 'eleve');
$a_carte = !empty($membre['carte_id']);

$titre_page = "Mon Passeport Scientifique";
require_once 'includes/header.php';
?>

<div class="container py-5" style="margin-top: 30px;">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 no-print">
        <div>
            <span class="text-mono text-accent small">CSLMDB — SCIENCE &amp; INNOVATION ECOSYSTEM</span>
            <h1 class="h2 text-white mb-0">Mon Passeport Scientifique</h1>
        </div>
        <div class="d-flex gap-2">
            <a href="mon-espace.php?tab=competences" class="btn btn-sm btn-glass rounded-pill px-3">
                <i class="fas fa-edit me-1"></i>Compléter mon profil
            </a>
            <button type="button" onclick="window.print()" class="btn btn-sm btn-accent rounded-pill px-3">
                <i class="fas fa-print me-1"></i>Imprimer / PDF
            </button>
        </div>
    </div>

    <div class="passport-sheet shadow-lg">
        <!-- En-tête identité officielle -->
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-4 border-bottom border-secondary pb-4 mb-4">
            <div class="d-flex align-items-center gap-3">
                <img src="<?php echo e($photo_url); ?>" onerror="this.src='assets/default-avatar.svg'" alt="Photo" class="rounded-circle border border-2 border-info" style="width:88px;height:88px;object-fit:cover;object-position:center top;">
                <div>
                    <span class="badge bg-<?php echo e($badge_p['bs_class']); ?> mb-1"><?php echo e($badge_p['label']); ?></span>
                    <?php if ($alumni_valide || !empty($infos_eco['est_alumni'])): ?>
                        <span class="badge bg-warning text-dark mb-1 ms-1">Alumni validé</span>
                    <?php endif; ?>
                    <h2 class="h3 text-white mb-1"><?php echo e($membre['prenom'] . ' ' . $membre['nom']); ?></h2>
                    <div class="text-accent small"><?php echo e(cslmdb_resumer_profil_membre($membre)); ?></div>
                    <?php if ($a_carte): ?>
                        <div class="mt-1">
                            <span class="badge bg-dark border border-info text-accent font-monospace"><?php echo e($membre['numero_membre']); ?></span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="text-md-end small text-secondary">
                <div><strong class="text-white">Établissement :</strong> Lycée Maba Diakhou Ba (Nioro du Rip)</div>
                <?php if (!empty($infos_eco['commission_nom'])): ?>
                    <div><strong class="text-white">Commission :</strong> <?php echo e($infos_eco['commission_nom']); ?></div>
                <?php endif; ?>
                <?php if (!empty($infos_eco['fonction_club'])): ?>
                    <div><strong class="text-white">Fonction :</strong> <?php echo e($infos_eco['fonction_club']); ?></div>
                <?php endif; ?>
                <?php if (!empty($infos_eco['annee_adhesion'])): ?>
                    <div><strong class="text-white">Adhésion :</strong> <?php echo (int) $infos_eco['annee_adhesion']; ?><?php echo !empty($infos_eco['promotion']) ? ' • Promo ' . e($infos_eco['promotion']) : ''; ?></div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Bio & Domaines -->
        <?php if (!empty($infos_eco['bio']) || !empty($infos_eco['domaines_interet']) || !empty($infos_eco['lien_portfolio'])): ?>
        <div class="mb-4">
            <h3 class="h5 text-accent mb-2"><i class="fas fa-user-astronaut me-2"></i>Profil &amp; Domaines d'intérêt</h3>
            <?php if (!empty($infos_eco['bio'])): ?>
                <p class="text-secondary small mb-2"><?php echo nl2br(e($infos_eco['bio'])); ?></p>
            <?php endif; ?>
            <?php if (!empty($infos_eco['domaines_interet'])): ?>
                <div class="d-flex flex-wrap gap-2 mb-2">
                    <?php foreach (explode(',', $infos_eco['domaines_interet']) as $d): ?>
                        <span class="badge bg-dark border border-info text-info"><?php echo e(trim($d)); ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if (!empty($infos_eco['lien_portfolio'])): ?>
                <div class="small">
                    <strong class="text-white">Portfolio :</strong>
                    <a href="<?php echo e($infos_eco['lien_portfolio']); ?>" target="_blank" rel="noopener noreferrer" class="text-accent"><?php echo e($infos_eco['lien_portfolio']); ?></a>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Compétences vérifiées -->
        <div class="mb-4">
            <h3 class="h5 text-accent mb-3"><i class="fas fa-award me-2"></i>Compétences validées par l'administration</h3>
            <?php if (empty($competences_valides)): ?>
                <div class="p-3 rounded border border-secondary text-secondary small">
                    Aucune compétence encore validée. <?php echo !empty($competences_attente) ? count($competences_attente) . ' compétence(s) en attente de validation.' : 'Ajoutez vos compétences dans votre Espace Membre.'; ?>
                </div>
            <?php else: ?>
                <div class="row g-2">
                    <?php foreach ($competences_valides as $cv): ?>
                        <div class="col-md-6">
                            <div class="p-3 rounded border border-info border-opacity-25 bg-dark bg-opacity-50 d-flex justify-content-between align-items-center">
                                <div>
                                    <div class="small text-accent"><?php echo e($cv['domaine']); ?></div>
                                    <div class="fw-bold text-white"><?php echo e($cv['competence']); ?></div>
                                </div>
                                <div class="text-end">
                                    <span class="badge bg-success"><?php echo e($niveaux[$cv['niveau']] ?? $cv['niveau']); ?></span>
                                    <?php if (!empty($cv['peut_mentorer'])): ?>
                                        <div><span class="badge bg-info text-dark mt-1">Mentor validé</span></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Suivi des contributions vérifiées -->
        <div class="row g-3 mb-4">
            <div class="col-md-6">
                <div class="p-3 rounded border border-secondary h-100">
                    <h4 class="h6 text-white mb-2"><i class="fas fa-flask text-accent me-2"></i>Projets Innovation Lab (<?php echo count($mes_projets_eco); ?>)</h4>
                    <?php if (empty($mes_projets_eco)): ?>
                        <p class="small text-secondary mb-0">Aucune participation validée dans un projet pour le moment.</p>
                    <?php else:
                        $wfLab = cslmdb_workflow_projet_labels();
                    ?>
                        <ul class="list-unstyled small mb-0 d-flex flex-column gap-1">
                            <?php foreach ($mes_projets_eco as $mp): ?>
                                <li>
                                    <a href="projets.php?id=<?php echo (int) $mp['id']; ?>" class="text-accent text-decoration-none fw-bold"><?php echo e($mp['titre']); ?></a>
                                    <span class="text-secondary">— <?php echo e($mp['role_equipe']); ?> (<?php echo e($wfLab[$mp['statut_workflow']]['label'] ?? $mp['statut_workflow']); ?>)</span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-md-6">
                <div class="p-3 rounded border border-secondary h-100">
                    <h4 class="h6 text-white mb-2"><i class="fas fa-flag text-accent me-2"></i>Défis des 12 problèmes &amp; Academy</h4>
                    <?php if (empty($mes_defis_eco)): ?>
                        <p class="small text-secondary mb-1">Aucune soumission enregistrée aux défis du Sénégal.</p>
                    <?php else: ?>
                        <ul class="list-unstyled small mb-2 d-flex flex-column gap-1">
                            <?php foreach ($mes_defis_eco as $md): ?>
                                <li>
                                    <a href="defis-senegal.php?id=<?php echo (int) $md['defi_id']; ?>" class="text-accent text-decoration-none">Défi #<?php echo (int) $md['numero_defi']; ?> (<?php echo (int) $md['annee']; ?>)</a>
                                    — Équipe <?php echo e($md['nom_equipe']); ?><?php echo !empty($md['test_verifie_admin']) ? ' • Test vérifié' : ''; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <hr class="border-secondary opacity-25 my-2">
                    <h5 class="h6 text-white mb-2"><i class="fas fa-graduation-cap text-accent me-2"></i>CSLMDB Academy (<?php echo count($mes_formations_acad); ?>)</h5>
                    <?php if (empty($mes_formations_acad)): ?>
                        <p class="small text-secondary mb-2">Aucune formation suivie pour le moment.</p>
                    <?php else: ?>
                        <ul class="list-unstyled small mb-2 d-flex flex-column gap-1">
                            <?php foreach ($mes_formations_acad as $fa): ?>
                                <li>
                                    <a href="academy.php?id=<?php echo (int) $fa['formation_id']; ?>" class="text-accent text-decoration-none"><?php echo e($fa['titre']); ?></a>
                                    — <?php echo (int) $fa['progression_pct']; ?>%
                                    <?php if (!empty($fa['attestation_code'])): ?>
                                        <span class="badge bg-success ms-1">Validée (<?php echo e($fa['attestation_code']); ?>)</span>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <div class="small text-light">
                        <strong>Assiduité QR :</strong> <?php echo $stats_presence['presents']; ?> présence(s), <?php echo $stats_presence['retards']; ?> retard(s) sur <?php echo $stats_presence['total_seances']; ?> séance(s) pointée(s).
                    </div>
                </div>
            </div>
        </div>

        <!-- Challenges & Distinctions vérifiées -->
        <div class="row g-3 mb-4">
            <div class="col-md-6">
                <div class="p-3 rounded border border-secondary h-100">
                    <h4 class="h6 text-white mb-2"><i class="fas fa-trophy text-warning me-2"></i>Challenges scientifiques (<?php echo count($mes_challenges_eco); ?>)</h4>
                    <?php if (empty($mes_challenges_eco)): ?>
                        <p class="small text-secondary mb-0">Aucune participation enregistrée aux challenges.</p>
                    <?php else: ?>
                        <ul class="list-unstyled small mb-0 d-flex flex-column gap-1">
                            <?php foreach ($mes_challenges_eco as $mc): ?>
                                <li>
                                    <a href="challenges.php?id=<?php echo (int) $mc['challenge_id']; ?>" class="text-accent text-decoration-none"><?php echo e($mc['titre']); ?></a>
                                    <?php if ($mc['score_obtenu'] !== null): ?> — <strong><?php echo (int)$mc['score_obtenu']; ?>/<?php echo (int)$mc['score_max']; ?> pts</strong><?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-md-6">
                <div class="p-3 rounded border border-secondary h-100">
                    <h4 class="h6 text-white mb-2"><i class="fas fa-medal text-warning me-2"></i>Distinctions &amp; Palmarès (<?php echo count($mes_distinctions_eco); ?>)</h4>
                    <?php if (empty($mes_distinctions_eco)): ?>
                        <p class="small text-secondary mb-0">Aucune distinction personnelle vérifiée enregistrée.</p>
                    <?php else: ?>
                        <ul class="list-unstyled small mb-0 d-flex flex-column gap-1">
                            <?php foreach ($mes_distinctions_eco as $mdis): ?>
                                <li><span class="badge bg-warning text-dark me-1"><?php echo (int)$mdis['annee']; ?></span> <strong><?php echo e($mdis['rang_ou_prix']); ?></strong> — <?php echo e($mdis['titre']); ?> (<?php echo e($mdis['evenement_nom']); ?>)</li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php
        $attestations_acad = array_filter($mes_formations_acad, static function ($fa) { return !empty($fa['attestation_code']); });
        $attestation_active = ($a_carte && (!empty($competences_valides) || !empty($attestations_acad) || !empty($mes_distinctions_eco) || $stats_presence['presents'] >= 3));
        ?>
        <div class="alert <?php echo $attestation_active ? 'alert-success bg-success bg-opacity-10 border border-success border-opacity-25 text-light' : 'glass-alert'; ?> small mb-0">
            <i class="fas fa-certificate <?php echo $attestation_active ? 'text-success' : 'text-accent'; ?> me-2"></i>
            <?php if ($attestation_active): ?>
                <strong>Attestation d'engagement scientifique active :</strong> Membre titulaire de la carte officielle <?php echo e($membre['numero_membre']); ?>, avec <?php echo count($competences_valides); ?> compétence(s) validée(s), <?php echo count($attestations_acad); ?> formation(s) Academy certifiée(s) et <?php echo $stats_presence['presents']; ?> présence(s) vérifiée(s) au CSLMDB.
            <?php else: ?>
                <strong>Garantie d'authenticité :</strong> ce passeport scientifique n'affiche que les compétences et statuts réellement vérifiés dans la base du CSLMDB. L'attestation officielle s'active dès qu'une carte est émise et qu'au moins une compétence/formation/distinction est validée (ou 3 présences QR pointées).
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
