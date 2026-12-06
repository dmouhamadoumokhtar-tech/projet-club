<?php
/**
 * Page des projets scientifiques — CSLMDB
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';

session_start();

$projets = [];
$projet = null;
$mode = 'liste';
$titre_page = "Nos projets scientifiques";

try {
    if (isset($_GET['id']) && is_numeric($_GET['id'])) {
        $id = (int) $_GET['id'];
        $stmt = $mysqli->prepare("SELECT * FROM projets WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            $projet = $result->fetch_assoc();
            $titre_page = html_entity_decode((string) $projet['titre'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $mode = 'detail';
        } else {
            $_SESSION['message'] = "Le projet demandé n'existe pas.";
            $_SESSION['type_message'] = "error";
            rediriger('projets.php');
        }
    } else {
        $res = $mysqli->query("SELECT * FROM projets ORDER BY date_creation DESC");
        $projets = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    }
} catch (Throwable $e) {
    error_log('CSLMDB projets page error: ' . $e->getMessage());
}

require_once 'includes/header.php';
?>

<?php if ($mode === 'liste'): ?>
    <div class="container py-5" style="margin-top: 60px;">
        <h1 class="page-title-glass mb-4">Nos <span class="text-accent">Projets</span></h1>

        <p class="lead text-center text-secondary mb-5" style="max-width: 700px; margin: 0 auto;">
            Découvrez les projets scientifiques innovants sur lesquels travaillent nos membres.
        </p>

        <?php if (count($projets) > 0): ?>
            <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
                <?php foreach ($projets as $p): ?>
                    <div class="col">
                        <div class="card-glass h-100 p-0 overflow-hidden d-flex flex-column group-hover-effect">
                            <div class="card-body p-4 d-flex flex-column h-100">
                                <div class="text-accent mb-3 text-mono small">
                                    <i class="fas fa-calendar-alt me-1"></i> <?php echo formaterDate($p['date_creation']); ?>
                                </div>
                                <h4 class="card-title text-white"><?php echo e($p['titre']); ?></h4>
                                <p class="text-secondary flex-grow-1">
                                    <?php echo e(tronquerTexte($p['description'], 150)); ?>
                                </p>
                                <a href="projets.php?id=<?php echo (int) $p['id']; ?>" class="btn btn-glass w-100 mt-3 align-self-end">
                                    En savoir plus <i class="fas fa-arrow-right ms-2"></i>
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="alert glass-alert text-center">
                <i class="fas fa-rocket me-2"></i> Aucun projet n'a été ajouté pour le moment.
            </div>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="container py-5" style="margin-top: 60px;">
        <nav aria-label="breadcrumb" class="mb-4">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="projets.php" class="text-accent text-decoration-none">Nos projets</a></li>
                <li class="breadcrumb-item active text-secondary" aria-current="page"><?php echo e($projet['titre']); ?></li>
            </ol>
        </nav>

        <div class="content-glass-box">
            <div class="d-flex align-items-center justify-content-between mb-4 border-bottom border-secondary pb-3 flex-wrap gap-2" style="border-color: rgba(255,255,255,0.1) !important;">
                <h1 class="h2 text-white mb-0"><?php echo e($projet['titre']); ?></h1>
                <span class="text-accent text-mono"><i class="fas fa-calendar-alt me-2"></i><?php echo formaterDate($projet['date_creation']); ?></span>
            </div>

            <div class="text-secondary" style="font-size: 1.1rem; line-height: 1.8;">
                <?php
                $paragraphes = explode("\n", (string) $projet['description']);
                foreach ($paragraphes as $paragraphe) {
                    if (trim($paragraphe) !== '') {
                        echo '<p>' . e($paragraphe) . '</p>';
                    }
                }
                ?>
            </div>

            <div class="mt-5 pt-3 border-top" style="border-color: rgba(255,255,255,0.1) !important;">
                <h4 class="text-white mb-3">Participer à ce projet ?</h4>
                <a href="contact.php?sujet=<?php echo urlencode('Projet : ' . html_entity_decode((string) $projet['titre'], ENT_QUOTES | ENT_HTML5, 'UTF-8')); ?>" class="btn btn-accent">Nous contacter</a>
            </div>
        </div>

        <div class="text-center mt-4">
            <a href="projets.php" class="btn btn-glass">
                <i class="fas fa-arrow-left me-2"></i> Retour à la liste
            </a>
        </div>
    </div>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>
