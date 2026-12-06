<?php
/**
 * Gestion des projets du Club Scientifique (Admin) — CSLMDB
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';

session_start();

if (!estAdmin()) {
    $_SESSION['message'] = "Vous devez être connecté en tant qu'administrateur pour accéder à cette page.";
    $_SESSION['type_message'] = "error";
    rediriger('connexion.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'supprimer') {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger('gestion-projets.php');
    }

    $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
    if ($id > 0) {
        try {
            $stmt = $mysqli->prepare("DELETE FROM projets WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();

            $_SESSION['message'] = "Le projet a été supprimé avec succès.";
            $_SESSION['type_message'] = "success";
        } catch (Throwable $e) {
            error_log('CSLMDB delete projet error: ' . $e->getMessage());
            $_SESSION['message'] = "Une erreur est survenue lors de la suppression du projet.";
            $_SESSION['type_message'] = "error";
        }
    }

    rediriger('gestion-projets.php');
}

$projets = [];
try {
    $res = $mysqli->query("SELECT * FROM projets ORDER BY date_creation DESC");
    $projets = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
} catch (Throwable $e) {
    error_log('CSLMDB list projets error: ' . $e->getMessage());
}

$titre_page = "Gestion des projets";
require_once '../includes/header.php';
?>

<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
    <h1 class="h2 mb-0">Gestion des projets</h1>
    <div>
        <a href="index.php" class="btn btn-outline-secondary me-2">
            <i class="fas fa-arrow-left me-1"></i> Retour au tableau de bord
        </a>
        <a href="ajouter-projet.php" class="btn btn-success">
            <i class="fas fa-plus me-1"></i> Ajouter un nouveau projet
        </a>
    </div>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body p-0">
        <?php if (count($projets) > 0): ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Titre</th>
                        <th>Date de création</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($projets as $projet): ?>
                    <tr>
                        <td class="fw-semibold"><?php echo e($projet['titre']); ?></td>
                        <td><?php echo formaterDate($projet['date_creation']); ?></td>
                        <td>
                            <div class="d-flex gap-1">
                                <a href="../projets.php?id=<?php echo (int) $projet['id']; ?>" class="btn btn-sm btn-secondary" target="_blank" rel="noopener noreferrer" title="Voir">
                                    <i class="fas fa-eye"></i>
                                </a>
                                <a href="modifier-projet.php?id=<?php echo (int) $projet['id']; ?>" class="btn btn-sm btn-primary" title="Modifier">
                                    <i class="fas fa-edit"></i>
                                </a>
                                <form method="post" action="gestion-projets.php" class="d-inline" onsubmit="return confirm('Supprimer définitivement ce projet ?');">
                                    <?php echo cslmdb_csrf_input(); ?>
                                    <input type="hidden" name="action" value="supprimer">
                                    <input type="hidden" name="id" value="<?php echo (int) $projet['id']; ?>">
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
            Aucun projet n'a été ajouté. Commencez par <a href="ajouter-projet.php" class="alert-link">créer votre premier projet</a>.
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>
