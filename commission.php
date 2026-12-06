<?php
/**
 * Page détaillée d'une commission du CSLMDB
 * Affiche : présentation, missions, responsable, membres, activités, projets & actualités.
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';

session_start();

cslmdb_assurer_schema_phase1($mysqli);
$settings = cslmdb_get_settings($mysqli);

$slug = trim((string) ($_GET['slug'] ?? ''));
$commission = null;

if ($slug !== '') {
    try {
        $stmt = $mysqli->prepare("
            SELECT co.*,
                   m.prenom AS resp_prenom, m.nom AS resp_nom, m.photo AS resp_photo,
                   m.profile_type AS resp_type, m.classe AS resp_classe, m.serie AS resp_serie, m.profession AS resp_profession
            FROM commissions co
            LEFT JOIN membres m ON m.id = co.responsable_membre_id
            WHERE co.slug = ? AND co.actif = 1
            LIMIT 1
        ");
        $stmt->bind_param("s", $slug);
        $stmt->execute();
        $commission = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('CSLMDB commission lookup error: ' . $e->getMessage());
    }
}

if (!$commission) {
    http_response_code(404);
    $titre_page = "Commission introuvable";
    require_once 'includes/header.php';
    ?>
    <div class="container py-5 text-center" style="margin-top: 80px;">
        <div class="card-glass p-5 mx-auto" style="max-width: 600px;">
            <i class="fas fa-sitemap fa-3x text-accent mb-3"></i>
            <h1 class="h3 text-white mb-3">Commission introuvable</h1>
            <p class="text-secondary mb-4">Cette commission n'existe pas ou n'est plus active.</p>
            <a href="organisation.php" class="btn btn-accent rounded-pill px-4">
                <i class="fas fa-arrow-left me-2"></i>Retour à l'organisation
            </a>
        </div>
    </div>
    <?php
    require_once 'includes/footer.php';
    exit();
}

// Charger les membres de cette commission uniquement si l'utilisateur est connecté (projection sans email ni téléphone)
$est_membre_connecte = estConnecte();
$membres_commission = [];
$nb_membres_commission = 0;
$projets_recents = [];
$infos_recentes = [];

try {
    $cid = (int) $commission['id'];
    if ($est_membre_connecte) {
        $stmtM = $mysqli->prepare("
            SELECT m.id, m.prenom, m.nom, m.profile_type, m.classe, m.serie, m.profession, m.photo,
                   m.fonction_club, m.afficher_photo_annuaire, m.afficher_classe_annuaire, c.numero_membre
            FROM membres m
            LEFT JOIN cartes_membres c ON c.membre_id = m.id
            WHERE m.commission_id = ?
              AND m.statut = 'valide'
              AND COALESCE(m.afficher_dans_annuaire, 1) = 1
            ORDER BY m.nom ASC, m.prenom ASC
        ");
        $stmtM->bind_param("i", $cid);
        $stmtM->execute();
        $membres_commission = $stmtM->get_result()->fetch_all(MYSQLI_ASSOC);
        $nb_membres_commission = count($membres_commission);
        $stmtM->close();
    } else {
        $stmtCntM = $mysqli->prepare("
            SELECT COUNT(*) FROM membres
            WHERE commission_id = ?
              AND statut = 'valide'
              AND COALESCE(afficher_dans_annuaire, 1) = 1
        ");
        $stmtCntM->bind_param("i", $cid);
        $stmtCntM->execute();
        $nb_membres_commission = (int) $stmtCntM->get_result()->fetch_row()[0];
        $stmtCntM->close();
    }

    $resP = $mysqli->query("SELECT id, titre, description, date_creation FROM projets ORDER BY date_creation DESC LIMIT 3");
    if ($resP) {
        $projets_recents = $resP->fetch_all(MYSQLI_ASSOC);
    }

    $resI = $mysqli->query("SELECT id, titre, contenu, date_publication FROM informations ORDER BY date_publication DESC LIMIT 3");
    if ($resI) {
        $infos_recentes = $resI->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
    error_log('CSLMDB commission details error: ' . $e->getMessage());
}

$resp_nom = !empty($commission['resp_prenom'])
    ? trim($commission['resp_prenom'] . ' ' . $commission['resp_nom'])
    : ($commission['responsable_nom'] ?? '');
$resp_photo = !empty($commission['resp_photo'])
    ? (cslmdb_url_photo_membre($commission['resp_photo'], '') ?: 'assets/default-avatar.svg')
    : 'assets/default-avatar.svg';

$titre_page = $commission['nom'];
require_once 'includes/header.php';
?>

<div class="container py-5" style="margin-top: 40px;">
    <nav aria-label="breadcrumb" class="mb-4">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php">Accueil</a></li>
            <li class="breadcrumb-item"><a href="organisation.php">Organisation</a></li>
            <li class="breadcrumb-item active"><?php echo e($commission['nom']); ?></li>
        </ol>
    </nav>

    <!-- En-tête Commission -->
    <div class="card-glass p-4 p-md-5 mb-5">
        <div class="row align-items-center g-4">
            <div class="col-lg-8">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <div class="rounded-circle d-flex align-items-center justify-content-center flex-shrink-0"
                         style="width:64px;height:64px;background:rgba(100,255,218,0.14);border:2px solid <?php echo e($commission['couleur'] ?: '#64ffda'); ?>;color:<?php echo e($commission['couleur'] ?: '#64ffda'); ?>;font-size:1.7rem;">
                        <i class="fas <?php echo e($commission['icone'] ?: 'fa-atom'); ?>"></i>
                    </div>
                    <div>
                        <span class="text-mono text-accent small text-uppercase">Commission du CSLMDB</span>
                        <h1 class="h2 text-white mb-0"><?php echo e($commission['nom']); ?></h1>
                    </div>
                </div>
                <p class="lead text-secondary mb-0">
                    <?php echo nl2br(e($commission['description'] ?: 'Pôle scientifique actif au sein du Lycée Maba Diakhou Ba.')); ?>
                </p>
            </div>

            <div class="col-lg-4">
                <div class="p-3 rounded-4" style="background: rgba(2,12,27,0.65); border: 1px solid rgba(100,255,218,0.28);">
                    <div class="text-mono text-accent small text-uppercase mb-2">Responsable de commission</div>
                    <?php if ($resp_nom !== ''): ?>
                        <div class="d-flex align-items-center gap-3">
                            <div class="directory-avatar-wrap flex-shrink-0" style="width:58px;height:58px;">
                                <img src="<?php echo e($resp_photo); ?>" onerror="this.src='assets/default-avatar.svg'" alt="<?php echo e($resp_nom); ?>">
                            </div>
                            <div>
                                <div class="fw-bold text-white"><?php echo e($resp_nom); ?></div>
                                <div class="small text-secondary"><?php echo count($membres_commission); ?> membre(s) rattaché(s)</div>
                            </div>
                        </div>
                    <?php else: ?>
                        <p class="text-secondary small mb-0">Responsable en cours de désignation par le bureau exécutif.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Missions & Activités -->
    <div class="row g-4 mb-5">
        <div class="col-lg-6">
            <div class="card-glass h-100 p-4">
                <h2 class="h4 text-white mb-3"><i class="fas fa-bullseye text-accent me-2"></i>Missions</h2>
                <?php if (!empty($commission['missions'])): ?>
                    <p class="text-secondary mb-0"><?php echo nl2br(e($commission['missions'])); ?></p>
                <?php else: ?>
                    <p class="text-secondary mb-0">Promouvoir la recherche, la pratique scientifique et le partage de compétences entre élèves et encadreurs.</p>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card-glass h-100 p-4">
                <h2 class="h4 text-white mb-3"><i class="fas fa-tasks text-accent me-2"></i>Activités principales</h2>
                <?php if (!empty($commission['activites'])): ?>
                    <p class="text-secondary mb-0"><?php echo nl2br(e($commission['activites'])); ?></p>
                <?php else: ?>
                    <p class="text-secondary mb-0">Ateliers pratiques, préparation aux concours scientifiques, projets collectifs et tutorat.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Membres de la commission -->
    <section class="mb-5">
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
            <h2 class="h3 text-white mb-0">
                <i class="fas fa-users text-accent me-2"></i>Membres de la commission
                <span class="badge bg-info text-dark ms-2"><?php echo (int) $nb_membres_commission; ?></span>
            </h2>
            <a href="annuaire.php?commission=<?php echo (int) $commission['id']; ?>" class="btn btn-sm btn-glass rounded-pill">
                Filtrer dans l'annuaire <i class="fas fa-arrow-right ms-1"></i>
            </a>
        </div>

        <?php if (!$est_membre_connecte): ?>
            <div class="card-glass p-4 text-center">
                <i class="fas fa-lock fa-2x text-accent mb-3"></i>
                <h3 class="h5 text-white mb-2">Liste réservée aux membres connectés</h3>
                <p class="text-secondary small mb-3">
                    Pour protéger la vie privée de nos membres, connectez-vous avec votre compte CSLMDB pour consulter la liste des membres de cette commission.
                </p>
                <a href="connexion.php?redirect=<?php echo urlencode('commission.php?slug=' . $commission['slug']); ?>" class="btn btn-accent btn-sm rounded-pill px-4">
                    <i class="fas fa-sign-in-alt me-2"></i>Se connecter
                </a>
            </div>
        <?php elseif (empty($membres_commission)): ?>
            <div class="card-glass p-4 text-center text-secondary">
                Aucun membre n'est encore rattaché publiquement à cette commission.
            </div>
        <?php else: ?>
            <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
                <?php foreach ($membres_commission as $m):
                    $ptype = cslmdb_normaliser_profile_type($m['profile_type'] ?? 'eleve');
                    $badgeP = cslmdb_badge_profile_type($ptype);
                    $voir_photo = ($settings['annuaire_afficher_photo'] === '1') && ((int) ($m['afficher_photo_annuaire'] ?? 1) === 1);
                    $photoM = $voir_photo ? (cslmdb_url_photo_membre($m['photo'] ?? null, '') ?: 'assets/default-avatar.svg') : 'assets/default-avatar.svg';
                ?>
                <div class="col">
                    <div class="card-glass p-3 h-100 d-flex align-items-center gap-3">
                        <div class="directory-avatar-wrap flex-shrink-0" style="width:62px;height:62px;">
                            <img src="<?php echo e($photoM); ?>" onerror="this.src='assets/default-avatar.svg'" alt="<?php echo e($m['prenom'] . ' ' . $m['nom']); ?>">
                        </div>
                        <div class="min-w-0">
                            <span class="badge bg-<?php echo e($badgeP['bs_class']); ?> mb-1"><?php echo e($badgeP['label']); ?></span>
                            <div class="fw-bold text-white text-truncate"><?php echo e($m['prenom'] . ' ' . $m['nom']); ?></div>
                            <?php if (!empty($m['fonction_club'])): ?>
                                <div class="small text-accent"><?php echo e($m['fonction_club']); ?></div>
                            <?php endif; ?>
                            <?php if ($settings['annuaire_afficher_classe'] === '1' && ((int) ($m['afficher_classe_annuaire'] ?? 1) === 1)): ?>
                                <div class="small text-secondary">
                                    <?php echo e($ptype === 'eleve' ? (cslmdb_formater_classe($m['classe'] ?? '') . ' ' . ($m['serie'] ?? '')) : ($m['profession'] ?? '')); ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- Projets & Actualités du club -->
    <div class="row g-4">
        <div class="col-lg-6">
            <div class="card-glass h-100 p-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h4 text-white mb-0"><i class="fas fa-flask text-accent me-2"></i>Projets du club</h2>
                    <a href="projets.php" class="small text-accent">Tout voir</a>
                </div>
                <?php if (empty($projets_recents)): ?>
                    <p class="text-secondary small mb-0">Aucun projet publié pour le moment.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($projets_recents as $pr): ?>
                        <a href="projets.php?id=<?php echo (int) $pr['id']; ?>" class="p-3 rounded-3 text-decoration-none d-block" style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08);">
                            <div class="text-mono text-accent small"><?php echo formaterDate($pr['date_creation']); ?></div>
                            <div class="fw-bold text-white"><?php echo e($pr['titre']); ?></div>
                            <div class="small text-secondary"><?php echo e(tronquerTexte($pr['description'], 95)); ?></div>
                        </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card-glass h-100 p-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h4 text-white mb-0"><i class="fas fa-newspaper text-accent me-2"></i>Actualités récentes</h2>
                    <a href="informations.php" class="small text-accent">Tout voir</a>
                </div>
                <?php if (empty($infos_recentes)): ?>
                    <p class="text-secondary small mb-0">Aucune actualité publiée pour le moment.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($infos_recentes as $inf): ?>
                        <a href="informations.php?id=<?php echo (int) $inf['id']; ?>" class="p-3 rounded-3 text-decoration-none d-block" style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08);">
                            <div class="text-mono text-accent small"><?php echo formaterDate($inf['date_publication']); ?></div>
                            <div class="fw-bold text-white"><?php echo e($inf['titre']); ?></div>
                            <div class="small text-secondary"><?php echo e(tronquerTexte($inf['contenu'], 95)); ?></div>
                        </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
