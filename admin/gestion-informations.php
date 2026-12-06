<?php
/**
 * Gestion des informations du Club Scientifique (Admin) — CSLMDB
 */

require_once '../includes/db.php';
require_once '../includes/stockage.php';
require_once '../includes/fonctions.php';

session_start();

if (!estAdmin()) {
    $_SESSION['message'] = "Vous devez être connecté en tant qu'administrateur pour accéder à cette page.";
    $_SESSION['type_message'] = "error";
    rediriger('connexion.php');
}

// Traitement POST sécurisé de la suppression d'une information
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'supprimer') {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger('gestion-informations.php');
    }

    $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
    if ($id > 0) {
        try {
            // Récupérer l'éventuelle image associée pour nettoyer le fichier / Vercel Blob
            $stmtImg = $mysqli->prepare("SELECT image FROM informations WHERE id = ?");
            $stmtImg->bind_param("i", $id);
            $stmtImg->execute();
            $infoRow = $stmtImg->get_result()->fetch_assoc();

            $stmt = $mysqli->prepare("DELETE FROM informations WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();

            if ($infoRow && !empty($infoRow['image'])) {
                supprimer_media('../uploads/informations/' . basename($infoRow['image']), $infoRow['image']);
            }

            $_SESSION['message'] = "L'article d'information a été supprimé avec succès.";
            $_SESSION['type_message'] = "success";
        } catch (Throwable $e) {
            error_log('CSLMDB delete information error: ' . $e->getMessage());
            $_SESSION['message'] = "Une erreur est survenue lors de la suppression de l'article d'information.";
            $_SESSION['type_message'] = "error";
        }
    }

    rediriger('gestion-informations.php');
}

$informations = [];
try {
    $res = $mysqli->query("SELECT * FROM informations ORDER BY date_publication DESC");
    $informations = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
} catch (Throwable $e) {
    error_log('CSLMDB list informations error: ' . $e->getMessage());
}

$titre_page = "Gestion des informations";
require_once '../includes/header.php';
?>

<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
    <h1 class="h2 mb-0">Gestion des informations</h1>
    <div>
        <a href="index.php" class="btn btn-outline-secondary me-2">
            <i class="fas fa-arrow-left me-1"></i> Retour au tableau de bord
        </a>
        <a href="ajouter-information.php" class="btn btn-success">
            <i class="fas fa-plus me-1"></i> Ajouter une nouvelle information
        </a>
    </div>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body p-0">
        <?php if (count($informations) > 0): ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Titre</th>
                        <th>Date de publication</th>
                        <th>Document</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($informations as $info): ?>
                    <tr>
                        <td class="fw-semibold"><?php echo e($info['titre']); ?></td>
                        <td><?php echo formaterDate($info['date_publication']); ?></td>
                        <td>
                            <?php if (!empty($info['document_url']) && estUrlHttpValide($info['document_url'])): ?>
                                <a href="<?php echo htmlspecialchars($info['document_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary">
                                    <i class="fas fa-file-download me-1"></i> Document
                                </a>
                            <?php else: ?>
                                <span class="badge bg-secondary">Aucun</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="d-flex gap-1">
                                <a href="../informations.php?id=<?php echo (int) $info['id']; ?>" class="btn btn-sm btn-secondary" target="_blank" rel="noopener noreferrer" title="Voir">
                                    <i class="fas fa-eye"></i>
                                </a>
                                <a href="modifier-information.php?id=<?php echo (int) $info['id']; ?>" class="btn btn-sm btn-primary" title="Modifier">
                                    <i class="fas fa-edit"></i>
                                </a>
                                <form method="post" action="gestion-informations.php" class="d-inline" onsubmit="return confirm('Supprimer définitivement cet article ?');">
                                    <?php echo cslmdb_csrf_input(); ?>
                                    <input type="hidden" name="action" value="supprimer">
                                    <input type="hidden" name="id" value="<?php echo (int) $info['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-danger" title="Supprimer">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="alert alert-info m-3">
            Aucun article d'information n'a été ajouté. Commencez par <a href="ajouter-information.php" class="alert-link">créer votre premier article</a>.
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>
