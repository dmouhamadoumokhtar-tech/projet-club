<?php
/**
 * Binômes & Équipes — CSLMDB — Science & Innovation Ecosystem
 * Réservé aux membres connectés : recherche de projets qui recrutent et de coéquipiers selon domaines & compétences.
 * Aucun numéro de téléphone ni e-mail privé n'est jamais exposé.
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';

session_start();

if (!estConnecte()) {
    $_SESSION['message'] = "Connectez-vous avec votre compte membre pour rechercher un binôme ou rejoindre une équipe.";
    $_SESSION['type_message'] = "info";
    rediriger('connexion.php?redirect=equipes.php');
}

cslmdb_assurer_schema_phase1($mysqli);

$domaines_liste = cslmdb_domaines_scientifiques();
$workflows      = cslmdb_workflow_projet_labels();
$filtre_domaine = trim((string) ($_GET['domaine'] ?? ''));
$q              = trim((string) ($_GET['q'] ?? ''));

$projets_recrutent = [];
$coequipiers       = [];

try {
    $whereP = " WHERE COALESCE(p.statut_validation, 'valide') = 'valide' AND p.recrute_collaborateurs = 1 ";
    $tP = '';
    $pP = [];
    if ($filtre_domaine !== '' && in_array($filtre_domaine, $domaines_liste, true)) {
        $whereP .= " AND p.domaine = ? ";
        $tP .= 's';
        $pP[] = $filtre_domaine;
    }
    if ($q !== '') {
        $whereP .= " AND (p.titre LIKE ? OR COALESCE(p.competences_recherchees,'') LIKE ? OR p.description LIKE ?) ";
        $like = '%' . $q . '%';
        $tP .= 'sss';
        $pP = array_merge($pP, [$like, $like, $like]);
    }
    $stmtP = $mysqli->prepare("
        SELECT p.id, p.titre, p.domaine, p.statut_workflow, p.competences_recherchees,
               mp.prenom AS porteur_prenom, mp.nom AS porteur_nom,
               (SELECT COUNT(*) FROM projet_membres pm WHERE pm.projet_id = p.id AND pm.statut = 'accepte') AS nb_membres
        FROM projets p
        LEFT JOIN membres mp ON mp.id = p.porteur_membre_id
        {$whereP}
        ORDER BY p.date_creation DESC
        LIMIT 24
    ");
    if ($tP !== '') {
        $stmtP->bind_param($tP, ...$pP);
    }
    $stmtP->execute();
    $projets_recrutent = $stmtP->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtP->close();

    // Membres validés disponibles pour collaboration (sans email ni téléphone)
    $whereM = " WHERE m.statut = 'valide' AND COALESCE(m.afficher_dans_annuaire, 1) = 1 ";
    $tM = '';
    $pM = [];
    if ($filtre_domaine !== '' && in_array($filtre_domaine, $domaines_liste, true)) {
        $whereM .= " AND (COALESCE(m.domaines_interet,'') LIKE ? OR EXISTS (SELECT 1 FROM membre_competences mc WHERE mc.membre_id = m.id AND mc.domaine = ?)) ";
        $likeD = '%' . $filtre_domaine . '%';
        $tM .= 'ss';
        $pM = array_merge($pM, [$likeD, $filtre_domaine]);
    }
    if ($q !== '') {
        $whereM .= " AND (m.prenom LIKE ? OR m.nom LIKE ? OR COALESCE(m.bio,'') LIKE ? OR COALESCE(m.domaines_interet,'') LIKE ? OR EXISTS (SELECT 1 FROM membre_competences mc WHERE mc.membre_id = m.id AND mc.competence LIKE ?)) ";
        $likeQ = '%' . $q . '%';
        $tM .= 'sssss';
        $pM = array_merge($pM, [$likeQ, $likeQ, $likeQ, $likeQ, $likeQ]);
    }
    $stmtM = $mysqli->prepare("
        SELECT m.id, m.prenom, m.nom, m.profile_type, m.classe, m.serie, m.profession, m.photo,
               m.afficher_photo_annuaire, m.domaines_interet, m.disponibilite, m.bio, c.nom AS commission_nom
        FROM membres m
        LEFT JOIN commissions c ON c.id = m.commission_id
        {$whereM}
        ORDER BY (m.domaines_interet IS NOT NULL AND m.domaines_interet <> '') DESC, m.nom ASC
        LIMIT 36
    ");
    if ($tM !== '') {
        $stmtM->bind_param($tM, ...$pM);
    }
    $stmtM->execute();
    $coequipiers = $stmtM->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtM->close();
} catch (Throwable $e) {
    error_log('CSLMDB equipes load error: ' . $e->getMessage());
}

$titre_page = "Binômes & Équipes";
require_once 'includes/header.php';
?>

<div class="container py-5" style="margin-top: 40px;">
    <div class="text-center mb-5">
        <div class="ecosystem-pill mb-3"><i class="fas fa-users"></i> COLLABORATION INNOVATION LAB</div>
        <h1 class="page-title-glass mb-3">Binômes &amp; <span class="text-accent">Équipes</span></h1>
        <p class="lead text-secondary mx-auto" style="max-width: 760px;">
            Trouvez un projet scientifique qui recrute des collaborateurs ou identifiez des coéquipiers selon leurs domaines d'intérêt, compétences et disponibilités.
        </p>
    </div>

    <div class="card-glass p-4 mb-5">
        <form method="get" action="equipes.php" class="row g-3 align-items-end">
            <div class="col-md-5">
                <label class="form-label text-accent small fw-bold">Mot-clé / Compétence</label>
                <input type="text" name="q" class="form-control form-control-glass" value="<?php echo e($q); ?>" placeholder="Python, Arduino, Énergie, SIG...">
            </div>
            <div class="col-md-5">
                <label class="form-label text-accent small fw-bold">Domaine scientifique</label>
                <select name="domaine" class="form-select form-control-glass">
                    <option value="">Tous les domaines</option>
                    <?php foreach ($domaines_liste as $dom): ?>
                        <option value="<?php echo e($dom); ?>" <?php echo ($filtre_domaine === $dom) ? 'selected' : ''; ?>><?php echo e($dom); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-accent flex-grow-1 rounded-pill"><i class="fas fa-search"></i></button>
                <?php if ($q !== '' || $filtre_domaine !== ''): ?>
                    <a href="equipes.php" class="btn btn-glass rounded-pill"><i class="fas fa-times"></i></a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- Projets qui recrutent -->
    <section class="mb-5">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <h2 class="h3 text-white mb-0"><i class="fas fa-user-plus text-accent me-2"></i>Projets qui recrutent (<?php echo count($projets_recrutent); ?>)</h2>
            <a href="projets.php" class="btn btn-sm btn-glass rounded-pill">Tout l'Innovation Lab</a>
        </div>

        <?php if (empty($projets_recrutent)): ?>
            <div class="card-glass p-4 text-center text-secondary">
                Aucun projet ouvert au recrutement ne correspond à votre recherche pour le moment.
            </div>
        <?php else: ?>
            <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
                <?php foreach ($projets_recrutent as $pr):
                    $wf = $workflows[$pr['statut_workflow']] ?? $workflows['developpement'];
                ?>
                <div class="col">
                    <div class="card-glass h-100 p-4 d-flex flex-column">
                        <div class="d-flex flex-wrap gap-1 mb-2">
                            <span class="badge bg-dark border border-info text-accent"><?php echo e($pr['domaine']); ?></span>
                            <span class="badge bg-<?php echo e($wf['badge']); ?>"><?php echo e($wf['label']); ?></span>
                        </div>
                        <h3 class="h5 text-white"><?php echo e($pr['titre']); ?></h3>
                        <?php if (!empty($pr['competences_recherchees'])): ?>
                            <div class="small text-secondary mb-2"><strong class="text-white">Recherché :</strong> <?php echo e($pr['competences_recherchees']); ?></div>
                        <?php endif; ?>
                        <div class="small text-muted mb-3">
                            <?php echo max(1, (int) $pr['nb_membres']); ?> membre(s)
                            <?php if (!empty($pr['porteur_prenom'])): ?> • Porteur : <?php echo e($pr['porteur_prenom'] . ' ' . $pr['porteur_nom']); ?><?php endif; ?>
                        </div>
                        <a href="projets.php?id=<?php echo (int) $pr['id']; ?>#rejoindre-equipe" class="btn btn-sm btn-accent rounded-pill mt-auto">
                            Candidater à l'équipe <i class="fas fa-arrow-right ms-1"></i>
                        </a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- Coéquipiers / Binômes -->
    <section>
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <h2 class="h3 text-white mb-0"><i class="fas fa-handshake text-accent me-2"></i>Membres &amp; Binômes potentiels (<?php echo count($coequipiers); ?>)</h2>
            <a href="mon-espace.php?tab=competences" class="btn btn-sm btn-glass rounded-pill">Mettre à jour mes disponibilités</a>
        </div>

        <?php if (empty($coequipiers)): ?>
            <div class="card-glass p-4 text-center text-secondary">Aucun coéquipier trouvé pour ce filtre.</div>
        <?php else: ?>
            <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
                <?php foreach ($coequipiers as $co):
                    $ph = ((int) ($co['afficher_photo_annuaire'] ?? 1) === 1)
                        ? cslmdb_resoudre_photo_profil('membres', null, $co['photo'] ?? null, '')
                        : 'assets/default-avatar.svg';
                    $badgeP = cslmdb_badge_profile_type($co['profile_type'] ?? 'eleve');
                ?>
                <div class="col">
                    <div class="card-glass h-100 p-4 d-flex flex-column">
                        <div class="d-flex align-items-center gap-3 mb-3">
                            <div class="directory-avatar-wrap flex-shrink-0" style="width:60px;height:60px;">
                                <img src="<?php echo e($ph); ?>" onerror="this.src='assets/default-avatar.svg'" alt="Photo">
                            </div>
                            <div class="min-w-0">
                                <span class="badge bg-<?php echo e($badgeP['bs_class']); ?> mb-1"><?php echo e($badgeP['label']); ?></span>
                                <h3 class="h6 text-white mb-0 text-truncate"><?php echo e($co['prenom'] . ' ' . $co['nom']); ?></h3>
                                <div class="small text-muted text-truncate"><?php echo e(cslmdb_resumer_profil_membre($co)); ?></div>
                            </div>
                        </div>
                        <?php if (!empty($co['domaines_interet'])): ?>
                            <div class="small text-accent mb-2"><i class="fas fa-atom me-1"></i><?php echo e($co['domaines_interet']); ?></div>
                        <?php endif; ?>
                        <?php if (!empty($co['disponibilite'])): ?>
                            <div class="small text-secondary mb-2"><i class="fas fa-clock text-accent me-1"></i><?php echo e($co['disponibilite']); ?></div>
                        <?php endif; ?>
                        <?php if (!empty($co['bio'])): ?>
                            <p class="small text-secondary mb-0 flex-grow-1"><?php echo e(tronquerTexte($co['bio'], 100)); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php require_once 'includes/footer.php'; ?>
