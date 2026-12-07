<?php
/**
 * Page d'accueil — CSLMDB — Science & Innovation Ecosystem
 * Préserve le canvas 3D Dark Science et n'affiche que des indicateurs calculés depuis la base réelle.
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
session_start();

$projets = [];
$actualites = [];
$stats_eco = [
    'membres_actifs' => 0,
    'projets'        => 0,
    'commissions'    => 0,
    'alumni'         => 0,
];

try {
    $stats_eco['membres_actifs'] = (int) $mysqli->query("SELECT COUNT(*) FROM membres WHERE statut = 'valide' AND COALESCE(est_alumni, 0) = 0")->fetch_row()[0];
    $stats_eco['projets']        = (int) $mysqli->query("SELECT COUNT(*) FROM projets WHERE COALESCE(statut_validation, 'valide') = 'valide'")->fetch_row()[0];
    $stats_eco['commissions']    = (int) $mysqli->query("SELECT COUNT(*) FROM commissions WHERE actif = 1")->fetch_row()[0];
    $stats_eco['alumni']         = (int) $mysqli->query("SELECT COUNT(*) FROM alumni_profiles WHERE statut = 'valide'")->fetch_row()[0];

    $stmtP = $mysqli->prepare("SELECT id, titre, domaine, statut_workflow, problematique, description, date_creation FROM projets WHERE COALESCE(statut_validation, 'valide') = 'valide' ORDER BY mis_en_avant DESC, date_creation DESC LIMIT 3");
    $stmtP->execute();
    $projets = $stmtP->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtP->close();

    $stmtI = $mysqli->prepare("SELECT id, titre, contenu, date_publication FROM informations ORDER BY date_publication DESC LIMIT 3");
    $stmtI->execute();
    $actualites = $stmtI->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtI->close();
} catch (Throwable $e) {
    error_log('CSLMDB index ecosystem load error: ' . $e->getMessage());
}

$titre_page = "CSLMDB — Science & Innovation Ecosystem";
require_once 'includes/header.php';
?>

<!-- 1. HERO SECTION AVEC CANVAS 3D -->
<section id="hero-canvas-container">
    <canvas id="bg-canvas"></canvas>
    <div class="hero-content">
        <div class="ecosystem-pill mb-3">
            <i class="fas fa-atom fa-spin"></i>
            <span>NIORO DU RIP • VISION SÉNÉGAL 2030</span>
        </div>
        <h1 class="hero-title">
            CSLMDB <br>
            <span class="text-accent">SCIENCE &amp; INNOVATION</span>
        </h1>
        <p class="text-mono text-accent fw-bold mb-2" style="letter-spacing: 0.14em; font-size: 0.95rem;">
            OBSERVER • IMAGINER • CONSTRUIRE • PARTAGER
        </p>
        <p class="hero-subtitle">
            L'écosystème scientifique et technologique du Lycée Maba Diakhou Ba : former une nouvelle génération de jeunes innovateurs au Sénégal à travers la recherche, les projets concrets et l'entraide.
        </p>
        <div class="d-flex justify-content-center gap-2 gap-md-3 flex-wrap w-100 px-2">
            <?php if (estConnecte() && !estAdmin()): ?>
                <a href="mon-espace.php" class="btn btn-accent px-4 py-3 rounded-pill">
                    <i class="fas fa-user-astronaut me-2"></i>Mon espace
                </a>
                <a href="passeport-scientifique.php" class="btn btn-glass px-4 py-3 rounded-pill">
                    <i class="fas fa-passport me-2"></i>Passeport scientifique
                </a>
            <?php else: ?>
                <a href="devenir-membre.php" class="btn btn-accent px-4 py-3 rounded-pill">
                    <i class="fas fa-user-plus me-2"></i>Rejoindre l'écosystème
                </a>
            <?php endif; ?>
            <a href="projets.php" class="btn btn-glass px-4 py-3 rounded-pill">
                <i class="fas fa-flask me-2"></i>Innovation Lab
            </a>
            <a href="defis-senegal.php" class="btn btn-glass px-4 py-3 rounded-pill">
                <i class="fas fa-flag me-2"></i>12 Défis du Sénégal
            </a>
        </div>
    </div>
</section>

<!-- 2. INDICATEURS RÉELS DE L'ÉCOSYSTÈME -->
<div class="container" style="margin-top: -70px; position: relative; z-index: 10;">
    <div class="row g-3 g-md-4">
        <div class="col-6 col-lg-3">
            <div class="ecosystem-stat-card h-100">
                <div class="ecosystem-stat-val"><?php echo (int) $stats_eco['membres_actifs']; ?></div>
                <div class="small text-secondary text-uppercase mt-1">Membres actifs validés</div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="ecosystem-stat-card h-100">
                <div class="ecosystem-stat-val"><?php echo (int) $stats_eco['projets']; ?></div>
                <div class="small text-secondary text-uppercase mt-1">Projets scientifiques</div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="ecosystem-stat-card h-100">
                <div class="ecosystem-stat-val"><?php echo (int) $stats_eco['commissions']; ?></div>
                <div class="small text-secondary text-uppercase mt-1">Pôles &amp; Commissions</div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="ecosystem-stat-card h-100">
                <div class="ecosystem-stat-val"><?php echo (int) $stats_eco['alumni']; ?></div>
                <div class="small text-secondary text-uppercase mt-1">Alumni validés</div>
            </div>
        </div>
    </div>
</div>

<!-- 3. PILIERS OPÉRATIONNELS DE L'ÉCOSYSTÈME -->
<section class="container" style="margin-top: 85px;">
    <div class="text-center mb-5">
        <span class="text-mono text-accent small">ARCHITECTURE DE LA PLATEFORME</span>
        <h2 class="h1 text-white mt-2">Un écosystème complet pour <span class="text-accent">innover</span></h2>
        <p class="text-secondary mx-auto" style="max-width: 720px;">
            De la découverte scientifique au prototypage, chaque membre évolue dans un cadre structuré autour de nos commissions, de l'annuaire interne et du réseau des anciens.
        </p>
    </div>

    <div class="row g-4">
        <div class="col-md-6 col-lg-3">
            <div class="card-glass h-100 p-4 d-flex flex-column">
                <div class="card-icon mb-3"><i class="fas fa-flask"></i></div>
                <h3 class="h5 text-white">Projets &amp; Recherche</h3>
                <p class="text-secondary small flex-grow-1">
                    Explorez les travaux scientifiques du club et suivez les réalisations portées par nos équipes.
                </p>
                <a href="projets.php" class="text-accent text-decoration-none small fw-bold mt-2">
                    Voir les projets <i class="fas fa-arrow-right ms-1"></i>
                </a>
            </div>
        </div>
        <div class="col-md-6 col-lg-3">
            <div class="card-glass h-100 p-4 d-flex flex-column">
                <div class="card-icon mb-3"><i class="fas fa-sitemap"></i></div>
                <h3 class="h5 text-white">Pôles &amp; Commissions</h3>
                <p class="text-secondary small flex-grow-1">
                    Découvrez le bureau exécutif, nos professeurs encadreurs et les commissions scientifiques actives.
                </p>
                <a href="organisation.php" class="text-accent text-decoration-none small fw-bold mt-2">
                    Découvrir l'organisation <i class="fas fa-arrow-right ms-1"></i>
                </a>
            </div>
        </div>
        <div class="col-md-6 col-lg-3">
            <div class="card-glass h-100 p-4 d-flex flex-column">
                <div class="card-icon mb-3"><i class="fas fa-user-graduate"></i></div>
                <h3 class="h5 text-white">Réseau Alumni</h3>
                <p class="text-secondary small flex-grow-1">
                    Retrouvez les anciennes générations du CSLMDB, leurs parcours et la frise historique du club.
                </p>
                <a href="alumni.php" class="text-accent text-decoration-none small fw-bold mt-2">
                    Explorer les Alumni <i class="fas fa-arrow-right ms-1"></i>
                </a>
            </div>
        </div>
        <div class="col-md-6 col-lg-3">
            <div class="card-glass h-100 p-4 d-flex flex-column">
                <div class="card-icon mb-3"><i class="fas fa-id-card"></i></div>
                <h3 class="h5 text-white">Carte &amp; Passeport</h3>
                <p class="text-secondary small flex-grow-1">
                    Chaque membre validé dispose d'une carte QR vérifiable, de ses compétences et de son passeport scientifique.
                </p>
                <a href="<?php echo estConnecte() && !estAdmin() ? 'passeport-scientifique.php' : 'devenir-membre.php'; ?>" class="text-accent text-decoration-none small fw-bold mt-2">
                    <?php echo estConnecte() && !estAdmin() ? 'Mon passeport' : 'Créer mon compte'; ?> <i class="fas fa-arrow-right ms-1"></i>
                </a>
            </div>
        </div>
    </div>
</section>

<!-- 4. PROJETS MIS EN AVANT -->
<section class="container" style="margin-top: 90px;">
    <div class="d-flex justify-content-between align-items-end mb-4 flex-wrap gap-2">
        <div>
            <span class="text-mono text-accent small">TRAVAUX SCIENTIFIQUES</span>
            <h2 class="mb-0">Derniers Projets du CSLMDB</h2>
        </div>
        <a href="projets.php" class="btn btn-sm btn-glass">Voir tout <i class="fas fa-arrow-right ms-2"></i></a>
    </div>

    <?php if (count($projets) > 0): ?>
        <div class="row g-4">
            <?php
            $wfLabelsIdx = cslmdb_workflow_projet_labels();
            foreach ($projets as $projet):
                $wfIdx = $wfLabelsIdx[$projet['statut_workflow'] ?? 'developpement'] ?? $wfLabelsIdx['developpement'];
            ?>
                <div class="col-md-4">
                    <div class="card-glass h-100 p-0 overflow-hidden group-hover-effect">
                        <div class="card-body p-4 d-flex flex-column">
                            <div class="d-flex flex-wrap gap-1 mb-2">
                                <span class="badge bg-dark border border-info text-accent"><?php echo e($projet['domaine'] ?? 'Programmation'); ?></span>
                                <span class="badge bg-<?php echo e($wfIdx['badge']); ?>"><?php echo e($wfIdx['label']); ?></span>
                            </div>
                            <h3 class="h4 card-title text-white"><?php echo e($projet['titre']); ?></h3>
                            <p class="text-secondary flex-grow-1">
                                <?php echo e(tronquerTexte($projet['problematique'] ?: $projet['description'], 120)); ?>
                            </p>
                            <a href="projets.php?id=<?php echo (int) $projet['id']; ?>" class="text-accent mt-3 d-inline-block text-decoration-none fw-semibold">
                                En savoir plus <i class="fas fa-chevron-right small ms-1"></i>
                            </a>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="card-glass text-center p-5">
            <i class="fas fa-rocket fa-3x text-secondary mb-3"></i>
            <h3 class="h4 text-white">Aucun projet publié pour le moment</h3>
            <p class="text-secondary mb-0">Les projets validés par l'administration apparaîtront automatiquement ici.</p>
        </div>
    <?php endif; ?>
</section>

<!-- 5. ACTUALITÉS & ANNONCES -->
<section class="container" style="margin-top: 85px;">
    <div class="d-flex justify-content-between align-items-end mb-4 flex-wrap gap-2">
        <div>
            <span class="text-mono text-accent small">VIE DU CLUB</span>
            <h2 class="mb-0">Dernières Actualités</h2>
        </div>
        <a href="informations.php" class="btn btn-sm btn-glass">Toutes les infos <i class="fas fa-arrow-right ms-2"></i></a>
    </div>

    <?php if (count($actualites) > 0): ?>
        <div class="row g-4">
            <?php foreach ($actualites as $actu): ?>
                <div class="col-md-4">
                    <div class="card-glass h-100 p-4 d-flex flex-column">
                        <div class="text-mono text-accent small mb-2">
                            <i class="fas fa-newspaper me-1"></i><?php echo formaterDate($actu['date_publication']); ?>
                        </div>
                        <h3 class="h5 text-white"><?php echo e($actu['titre']); ?></h3>
                        <p class="text-secondary small flex-grow-1"><?php echo e(tronquerTexte($actu['contenu'], 130)); ?></p>
                        <a href="informations.php?id=<?php echo (int) $actu['id']; ?>" class="text-accent small text-decoration-none fw-semibold mt-2">
                            Lire l'article <i class="fas fa-chevron-right ms-1"></i>
                        </a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="card-glass text-center p-4 text-secondary">
            Aucune actualité publiée pour l'instant.
        </div>
    <?php endif; ?>
</section>

<!-- 6. APPEL À PARTICIPATION & VISION 2030 -->
<section class="container mb-5" style="margin-top: 90px;">
    <div class="card-glass p-4 p-md-5 text-center position-relative overflow-hidden">
        <div style="position: absolute; top: -50%; left: -20%; width: 500px; height: 500px; background: radial-gradient(circle, rgba(100,255,218,0.1) 0%, transparent 70%); border-radius: 50%; pointer-events: none;"></div>
        <div class="position-relative">
            <span class="ecosystem-pill mb-3"><i class="fas fa-globe-africa"></i> AMBITION NATIONALE 2030</span>
            <h2 class="mb-3">Construisons l'innovation scientifique depuis <span class="text-accent">Nioro du Rip</span></h2>
            <p class="lead text-secondary mb-4 mx-auto" style="max-width: 780px;">
                Élèves du lycée, professeurs encadreurs, anciens membres ou partenaires institutionnels : contribuez au développement d'une communauté d'innovateurs ancrée dans la rigueur scientifique.
            </p>
            <div class="d-flex justify-content-center flex-wrap gap-3">
                <a href="devenir-membre.php" class="btn btn-accent btn-lg px-4 rounded-pill">
                    <i class="fas fa-user-plus me-2"></i>Devenir membre
                </a>
                <a href="academy.php" class="btn btn-glass btn-lg px-4 rounded-pill">
                    <i class="fas fa-graduation-cap me-2"></i>CSLMDB Academy
                </a>
                <a href="impact.php" class="btn btn-glass btn-lg px-4 rounded-pill">
                    <i class="fas fa-chart-line me-2"></i>Observatoire Impact 2030
                </a>
                <a href="partenaires.php" class="btn btn-glass btn-lg px-4 rounded-pill">
                    <i class="fas fa-handshake me-2"></i>Rejoindre le Réseau
                </a>
            </div>
        </div>
    </div>
</section>

<?php
$scripts_supplementaires = <<<'HTML'
<script>
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.card-glass').forEach(card => {
        card.addEventListener('mousemove', e => {
            const rect = card.getBoundingClientRect();
            card.style.setProperty('--mouse-x', `${e.clientX - rect.left}px`);
            card.style.setProperty('--mouse-y', `${e.clientY - rect.top}px`);
        });
    });

    const canvas = document.getElementById('bg-canvas');
    const heroContainer = document.getElementById('hero-canvas-container');
    if (!canvas || !heroContainer) return;

    const ctx = canvas.getContext('2d');
    let width, height;
    let particles = [];
    const particleCount = 60;
    const connectionDistance = 140;
    const mouseDistance = 180;

    function resize() {
        width = canvas.width = window.innerWidth;
        height = canvas.height = heroContainer.offsetHeight;
    }

    class Particle {
        constructor() {
            this.x = Math.random() * width;
            this.y = Math.random() * height;
            this.vx = (Math.random() - 0.5) * 1.2;
            this.vy = (Math.random() - 0.5) * 1.2;
            this.size = Math.random() * 2 + 1;
        }
        update() {
            this.x += this.vx;
            this.y += this.vy;
            if (this.x < 0 || this.x > width) this.vx *= -1;
            if (this.y < 0 || this.y > height) this.vy *= -1;
        }
        draw() {
            ctx.fillStyle = 'rgba(100, 255, 218, 0.7)';
            ctx.beginPath();
            ctx.arc(this.x, this.y, this.size, 0, Math.PI * 2);
            ctx.fill();
        }
    }

    function initParticles() {
        particles = [];
        for (let i = 0; i < particleCount; i++) {
            particles.push(new Particle());
        }
    }

    let mouse = { x: null, y: null };
    window.addEventListener('mousemove', e => {
        const rect = canvas.getBoundingClientRect();
        mouse.x = e.clientX - rect.left;
        mouse.y = e.clientY - rect.top;
    });
    window.addEventListener('mouseleave', () => { mouse.x = null; mouse.y = null; });

    function animate() {
        ctx.clearRect(0, 0, width, height);
        particles.forEach(p => { p.update(); p.draw(); });

        for (let i = 0; i < particles.length; i++) {
            for (let j = i + 1; j < particles.length; j++) {
                const dx = particles[i].x - particles[j].x;
                const dy = particles[i].y - particles[j].y;
                const distance = Math.sqrt(dx * dx + dy * dy);
                if (distance < connectionDistance) {
                    ctx.strokeStyle = `rgba(100, 255, 218, ${1 - distance / connectionDistance})`;
                    ctx.lineWidth = 1;
                    ctx.beginPath();
                    ctx.moveTo(particles[i].x, particles[i].y);
                    ctx.lineTo(particles[j].x, particles[j].y);
                    ctx.stroke();
                }
            }
            if (mouse.x !== null) {
                const dx = particles[i].x - mouse.x;
                const dy = particles[i].y - mouse.y;
                const distance = Math.sqrt(dx * dx + dy * dy);
                if (distance < mouseDistance) {
                    ctx.strokeStyle = `rgba(87, 203, 255, ${1 - distance / mouseDistance})`;
                    ctx.lineWidth = 1.4;
                    ctx.beginPath();
                    ctx.moveTo(particles[i].x, particles[i].y);
                    ctx.lineTo(mouse.x, mouse.y);
                    ctx.stroke();
                }
            }
        }
        requestAnimationFrame(animate);
    }

    window.addEventListener('resize', () => { resize(); initParticles(); });
    resize();
    initParticles();
    animate();
});
</script>
HTML;

require_once 'includes/footer.php';
?>
