<?php
/**
 * Page des informations — CSLMDB
 */

require_once 'includes/db.php';
require_once 'includes/stockage.php';
require_once 'includes/fonctions.php';

session_start();

$informations = [];
$information = null;
$mode = 'liste';
$titre_page = "Informations";

try {
    if (isset($_GET['id']) && is_numeric($_GET['id'])) {
        $id = (int) $_GET['id'];
        $stmt = $mysqli->prepare("SELECT * FROM informations WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            $information = $result->fetch_assoc();
            $titre_page = html_entity_decode((string) $information['titre'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $mode = 'detail';
        } else {
            $_SESSION['message'] = "L'information demandée n'existe pas.";
            $_SESSION['type_message'] = "error";
            rediriger('informations.php');
        }
    } else {
        $res = $mysqli->query("SELECT * FROM informations ORDER BY date_publication DESC");
        $informations = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    }
} catch (Throwable $e) {
    error_log('CSLMDB informations page error: ' . $e->getMessage());
}

require_once 'includes/header.php';
?>

<?php if ($mode === 'liste'): ?>
    <div class="container py-5" style="margin-top: 80px;">
        <h1 class="page-title-glass mb-4">Dernières <span class="text-accent">Informations</span></h1>

        <div class="mb-5 d-flex justify-content-center">
            <p class="lead text-center text-secondary" style="max-width: 700px;">
                Retrouvez toutes les actualités et informations importantes concernant le Club Scientifique.
            </p>
        </div>

        <?php if (count($informations) > 0): ?>
            <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
                <?php foreach ($informations as $info): ?>
                    <div class="col">
                        <div class="card-glass h-100 p-0 overflow-hidden d-flex flex-column group-hover-effect">
                            <div class="card-body p-4 d-flex flex-column h-100">
                                <div class="text-accent mb-3 text-mono small">
                                    <i class="fas fa-calendar-alt me-1"></i> Publié le <?php echo formaterDate($info['date_publication']); ?>
                                </div>
                                <h4 class="card-title text-white"><?php echo e($info['titre']); ?></h4>

                                <?php if (!empty($info['image'])): ?>
                                <div class="mb-3 rounded overflow-hidden" style="height: 200px;">
                                    <img src="<?php echo htmlspecialchars(media_url('informations', $info['image']), ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo e($info['titre']); ?>" class="w-100 h-100 object-fit-cover">
                                </div>
                                <?php endif; ?>

                                <p class="text-secondary flex-grow-1">
                                    <?php echo e(tronquerTexte($info['contenu'], 150)); ?>
                                </p>
                                <a href="informations.php?id=<?php echo (int) $info['id']; ?>" class="btn btn-glass w-100 mt-3 align-self-end">
                                    Lire la suite <i class="fas fa-arrow-right ms-2"></i>
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="alert glass-alert text-center">
                <i class="fas fa-info-circle me-2"></i> Aucune information n'a été ajoutée pour le moment.
            </div>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="container py-5" style="margin-top: 80px;">
        <nav aria-label="breadcrumb" class="mb-4">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="informations.php" class="text-accent text-decoration-none">Informations</a></li>
                <li class="breadcrumb-item active text-secondary" aria-current="page"><?php echo e($information['titre']); ?></li>
            </ol>
        </nav>

        <div class="content-glass-box">
            <div class="d-flex align-items-center justify-content-between mb-4 border-bottom border-secondary pb-3 flex-wrap gap-2" style="border-color: rgba(255,255,255,0.1) !important;">
                <h1 class="h2 text-white mb-0"><?php echo e($information['titre']); ?></h1>
                <span class="text-accent text-mono"><i class="fas fa-calendar-alt me-2"></i><?php echo formaterDate($information['date_publication']); ?></span>
            </div>

            <div class="text-secondary" style="font-size: 1.1rem; line-height: 1.8;">
                <?php if (!empty($information['image'])): ?>
                <div class="mb-4 text-center">
                    <img src="<?php echo htmlspecialchars(media_url('informations', $information['image']), ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo e($information['titre']); ?>" class="img-fluid rounded shadow-sm" style="max-height: 400px;">
                </div>
                <?php endif; ?>

                <?php
                $paragraphes = explode("\n", (string) $information['contenu']);
                foreach ($paragraphes as $paragraphe) {
                    if (trim($paragraphe) !== '') {
                        echo '<p>' . e($paragraphe) . '</p>';
                    }
                }
                ?>
            </div>

            <?php if (!empty($information['document_url']) && estUrlHttpValide($information['document_url'])): ?>
            <div class="mt-4 pt-4 border-top" style="border-color: rgba(255,255,255,0.1) !important;">
                <a href="<?php echo htmlspecialchars($information['document_url'], ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-accent" target="_blank" rel="noopener noreferrer">
                    <i class="fas fa-file-download me-2"></i> Télécharger le document associé
                </a>
            </div>
            <?php endif; ?>
        </div>

        <div class="text-center mt-4">
            <a href="informations.php" class="btn btn-glass">
                <i class="fas fa-arrow-left me-2"></i> Retour à la liste
            </a>
        </div>
    </div>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>
