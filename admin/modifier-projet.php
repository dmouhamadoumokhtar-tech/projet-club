<?php
/**
 * Modification d'un projet existant (Admin) — CSLMDB
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';

session_start();

if (!estAdmin()) {
    $_SESSION['message'] = "Vous devez être connecté en tant qu'administrateur pour accéder à cette page.";
    $_SESSION['type_message'] = "error";
    rediriger('connexion.php');
}

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($id <= 0) {
    $_SESSION['message'] = "ID de projet invalide.";
    $_SESSION['type_message'] = "error";
    rediriger('gestion-projets.php');
}

$titre = $description = '';
$erreurs = [];

try {
    $stmt = $mysqli->prepare("SELECT * FROM projets WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $projet = $stmt->get_result()->fetch_assoc();

    if (!$projet) {
        $_SESSION['message'] = "Le projet demandé n'existe pas.";
        $_SESSION['type_message'] = "error";
        rediriger('gestion-projets.php');
    }

    $titre = $projet['titre'];
    $description = $projet['description'];
} catch (Throwable $e) {
    error_log('CSLMDB modifier-projet load error: ' . $e->getMessage());
    $_SESSION['message'] = "Une erreur est survenue lors de la récupération des données du projet.";
    $_SESSION['type_message'] = "error";
    rediriger('gestion-projets.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $titre = nettoyer($_POST['titre'] ?? '');
    $description = trim((string) ($_POST['description'] ?? ''));

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $erreurs['general'] = "Jeton de sécurité expiré. Veuillez réessayer.";
    }
    if ($titre === '') {
        $erreurs['titre'] = "Le titre est obligatoire.";
    }
    if ($description === '') {
        $erreurs['description'] = "La description est obligatoire.";
    }

    if (empty($erreurs)) {
        try {
            $stmt = $mysqli->prepare("UPDATE projets SET titre = ?, description = ? WHERE id = ?");
            $stmt->bind_param("ssi", $titre, $description, $id);
            $stmt->execute();

            $_SESSION['message'] = "Le projet a été mis à jour avec succès.";
            $_SESSION['type_message'] = "success";
            rediriger('gestion-projets.php');
        } catch (Throwable $e) {
            error_log('CSLMDB modifier-projet save error: ' . $e->getMessage());
            $erreurs['general'] = "Une erreur est survenue lors de la mise à jour du projet.";
        }
    }
}

$titre_page = "Modifier un projet";
require_once '../includes/header.php';
?>

<div class="d-flex align-items-center justify-content-between mb-4">
    <h1 class="h2 mb-0">Modifier un projet</h1>
    <a href="gestion-projets.php" class="btn btn-outline-secondary">
        <i class="fas fa-arrow-left me-1"></i> Retour à la liste des projets
    </a>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body p-4">
        <?php if (isset($erreurs['general'])): ?>
            <div class="alert alert-danger"><?php echo e($erreurs['general']); ?></div>
        <?php endif; ?>

        <form method="post" action="">
            <?php echo cslmdb_csrf_input(); ?>
            <div class="mb-3">
                <label for="titre" class="form-label">Titre du projet *</label>
                <input type="text" id="titre" name="titre" value="<?php echo e($titre); ?>" class="form-control <?php echo isset($erreurs['titre']) ? 'is-invalid' : ''; ?>">
                <?php if (isset($erreurs['titre'])): ?>
                    <div class="invalid-feedback"><?php echo e($erreurs['titre']); ?></div>
                <?php endif; ?>
            </div>

            <div class="mb-3">
                <label for="description" class="form-label">Description du projet *</label>
                <textarea id="description" name="description" rows="10" class="form-control <?php echo isset($erreurs['description']) ? 'is-invalid' : ''; ?>"><?php echo e($description); ?></textarea>
                <div class="form-text">Utilisez des sauts de ligne pour structurer votre texte.</div>
                <?php if (isset($erreurs['description'])): ?>
                    <div class="invalid-feedback"><?php echo e($erreurs['description']); ?></div>
                <?php endif; ?>
            </div>

            <div class="mb-3">
                <div class="form-text">* Champs obligatoires</div>
            </div>

            <div>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save me-1"></i> Enregistrer les modifications
                </button>
            </div>
        </form>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>
