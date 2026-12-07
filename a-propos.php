<?php
/**
 * Page À propos — CSLMDB — Science & Innovation Ecosystem
 * N'affiche que des informations institutionnelles vérifiées, la frise réelle (`club_historique`),
 * les commissions/bureaux existants et les rapports annuels publiés (`rapports_annuels`).
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
session_start();

$commissions = [];
$historique = [];
$rapports = [];
$bureau_actuel = [];
$annee_actuelle = '';

try {
    if ($resC = $mysqli->query("SELECT id, nom, slug, icone, couleur, description FROM commissions WHERE actif = 1 ORDER BY ordre_affichage ASC, nom ASC")) {
        $commissions = $resC->fetch_all(MYSQLI_ASSOC);
    }
    if ($resH = $mysqli->query("SELECT * FROM club_historique WHERE publie = 1 ORDER BY annee ASC, ordre_affichage ASC, id ASC")) {
        $historique = $resH->fetch_all(MYSQLI_ASSOC);
    }
    if ($resR = $mysqli->query("SELECT * FROM rapports_annuels WHERE publie = 1 ORDER BY annee_academique DESC, id DESC")) {
        $rapports = $resR->fetch_all(MYSQLI_ASSOC);
    }
    if ($resB = $mysqli->query("SELECT annee_academique, poste, nom_complet, categorie_poste FROM bureaux_mandats WHERE est_actuel = 1 ORDER BY ordre_affichage ASC, id ASC LIMIT 8")) {
        $bureau_actuel = $resB->fetch_all(MYSQLI_ASSOC);
        if (!empty($bureau_actuel)) {
            $annee_actuelle = $bureau_actuel[0]['annee_academique'];
        }
    }
} catch (Throwable $e) {
    error_log('CSLMDB a-propos load error: ' . $e->getMessage());
}

$cats_hist = cslmdb_categories_historique();
$titre_page = "À propos & Vision 2030";
require_once 'includes/header.php';
?>

<div class="container py-5" style="margin-top: 40px;">
    <!-- En-tête institutionnel -->
    <div class="text-center mb-5">
        <div class="ecosystem-pill mb-3">
            <i class="fas fa-compass"></i>
            <span>CSLMDB — SCIENCE &amp; INNOVATION ECOSYSTEM</span>
        </div>
        <h1 class="page-title-glass mb-3">À propos du <span class="text-accent">CSLMDB</span></h1>
        <p class="lead text-secondary mx-auto" style="max-width: 800px;">
            Fondé au sein du <strong>Lycée Maba Diakhou Ba</strong> à <strong>Nioro du Rip</strong>, le CSLMDB réunit élèves, professeurs encadreurs et anciens membres autour d'une priorité claire : l'innovation scientifique et technologique au service du Sénégal.
        </p>
        <p class="text-mono text-accent fw-bold mt-2">Observer. Imaginer. Construire. Partager.</p>
    </div>

    <!-- Mission, Vision 2030 & Valeurs -->
    <div class="row g-4 mb-5">
        <div class="col-md-4">
            <div class="card-glass h-100 p-4">
                <div class="card-icon mb-3"><i class="fas fa-bullseye"></i></div>
                <h2 class="h4 text-white">Notre Mission</h2>
                <p class="text-secondary small mb-0">
                    Initier les jeunes à la démarche scientifique rigoureuse, accompagner la transformation d'idées locales en prototypes concrets et favoriser le travail en équipe multidisciplinaire.
                </p>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card-glass h-100 p-4">
                <div class="card-icon mb-3"><i class="fas fa-rocket"></i></div>
                <h2 class="h4 text-white">Vision Sénégal 2030</h2>
                <p class="text-secondary small mb-0">
                    Construire à partir de Nioro du Rip un pôle d'excellence de jeunes innovateurs scientifiques et technologiques capable de rayonner à l'échelle nationale à l'horizon 2030.
                </p>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card-glass h-100 p-4">
                <div class="card-icon mb-3"><i class="fas fa-shield-alt"></i></div>
                <h2 class="h4 text-white">Nos Valeurs</h2>
                <p class="text-secondary small mb-0">
                    Curiosité intellectuelle, intégrité des résultats, entraide intergénérationnelle avec les Alumni, responsabilité citoyenne et partage des connaissances.
                </p>
            </div>
        </div>
    </div>

    <!-- Organisation & Commissions -->
    <section class="mb-5">
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
            <h2 class="h3 text-white mb-0"><i class="fas fa-sitemap text-accent me-2"></i>Organisation &amp; Commissions</h2>
            <a href="organisation.php" class="btn btn-sm btn-glass rounded-pill">
                Voir le bureau et les mandats <i class="fas fa-arrow-right ms-1"></i>
            </a>
        </div>

        <?php if (!empty($bureau_actuel)): ?>
        <div class="card-glass p-4 mb-4">
            <h3 class="h5 text-white mb-3">Bureau actuel (<?php echo e($annee_actuelle); ?>)</h3>
            <div class="row g-3">
                <?php foreach ($bureau_actuel as $ba): ?>
                    <div class="col-sm-6 col-lg-3">
                        <div class="p-3 rounded-3 h-100" style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08);">
                            <div class="badge bg-info text-dark mb-1"><?php echo e($ba['poste']); ?></div>
                            <div class="fw-bold text-white"><?php echo e($ba['nom_complet']); ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($commissions)): ?>
        <div class="row g-3">
            <?php foreach ($commissions as $c): ?>
                <div class="col-md-6 col-lg-4">
                    <a href="commission.php?slug=<?php echo urlencode($c['slug']); ?>" class="card-glass p-3 h-100 d-flex align-items-center gap-3 text-decoration-none">
                        <span class="rounded-circle d-flex align-items-center justify-content-center flex-shrink-0" style="width:44px;height:44px;background:rgba(100,255,218,0.12);color:<?php echo e($c['couleur'] ?: '#64ffda'); ?>;">
                            <i class="fas <?php echo e($c['icone'] ?: 'fa-atom'); ?>"></i>
                        </span>
                        <div class="min-w-0">
                            <div class="fw-bold text-white text-truncate"><?php echo e($c['nom']); ?></div>
                            <div class="small text-secondary text-truncate"><?php echo e($c['description'] ?: 'Découvrir cette commission'); ?></div>
                        </div>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
            <div class="card-glass p-4 text-center text-secondary small">
                Les commissions scientifiques publiées par l'administration apparaîtront ici.
            </div>
        <?php endif; ?>
    </section>

    <!-- Chronologie vérifiée -->
    <section class="mb-5">
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
            <h2 class="h3 text-white mb-0"><i class="fas fa-history text-accent me-2"></i>Chronologie officielle du Club</h2>
            <a href="alumni.php#frise-historique" class="btn btn-sm btn-glass rounded-pill">Voir l'espace Alumni</a>
        </div>

        <?php if (empty($historique)): ?>
            <div class="card-glass p-4 text-center text-secondary">
                Les jalons historiques vérifiés sont gérés par l'administration et s'afficheront ici dès leur publication.
            </div>
        <?php else: ?>
            <div class="cslmdb-timeline">
                <?php foreach ($historique as $ev):
                    $cMeta = $cats_hist[$ev['categorie']] ?? $cats_hist['evenement'];
                ?>
                <div class="cslmdb-timeline-item">
                    <span class="cslmdb-timeline-dot" aria-hidden="true"></span>
                    <div class="card-glass p-4">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                            <span class="badge bg-<?php echo e($cMeta['badge']); ?>"><?php echo e($cMeta['label']); ?></span>
                            <span class="text-mono text-accent fw-bold"><?php echo (int) $ev['annee']; ?></span>
                        </div>
                        <h3 class="h5 text-white mb-2"><?php echo e($ev['titre']); ?></h3>
                        <p class="text-secondary small mb-0"><?php echo nl2br(e($ev['description'])); ?></p>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- Rapports annuels vérifiés -->
    <section>
        <h2 class="h3 text-white mb-4"><i class="fas fa-file-alt text-accent me-2"></i>Rapports annuels</h2>
        <?php if (empty($rapports)): ?>
            <div class="card-glass p-4 text-center text-secondary">
                Aucun rapport annuel publié pour le moment. Les bilans validés par l'administration seront mis en téléchargement ici.
            </div>
        <?php else: ?>
            <div class="row g-3">
                <?php foreach ($rapports as $rap): ?>
                    <div class="col-md-6">
                        <div class="card-glass p-4 h-100 d-flex flex-column">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="badge bg-info text-dark"><?php echo e($rap['annee_academique']); ?></span>
                            </div>
                            <h3 class="h5 text-white"><?php echo e($rap['titre']); ?></h3>
                            <?php if (!empty($rap['resume'])): ?>
                                <p class="text-secondary small flex-grow-1"><?php echo nl2br(e($rap['resume'])); ?></p>
                            <?php endif; ?>
                            <?php if (!empty($rap['fichier_url'])): ?>
                                <a href="<?php echo e($rap['fichier_url']); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-accent rounded-pill align-self-start mt-2">
                                    <i class="fas fa-download me-1"></i>Consulter le rapport
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php require_once 'includes/footer.php'; ?>
