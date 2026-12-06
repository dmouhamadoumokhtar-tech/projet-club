<?php
/**
 * Modification d'un article d'information existant (compatible Vercel Blob & local) — CSLMDB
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

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($id <= 0) {
    $_SESSION['message'] = "ID d'article invalide.";
    $_SESSION['type_message'] = "error";
    rediriger('gestion-informations.php');
}

$titre = $contenu = $document_url = '';
$erreurs = [];

try {
    $stmt = $mysqli->prepare("SELECT * FROM informations WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $information = $stmt->get_result()->fetch_assoc();

    if (!$information) {
        $_SESSION['message'] = "L'article demandé n'existe pas.";
        $_SESSION['type_message'] = "error";
        rediriger('gestion-informations.php');
    }

    $titre = $information['titre'];
    $contenu = $information['contenu'];
    $document_url = $information['document_url'] ?? '';
} catch (Throwable $e) {
    error_log('CSLMDB modifier-information load error: ' . $e->getMessage());
    $_SESSION['message'] = "Une erreur est survenue lors de la récupération des données de l'article.";
    $_SESSION['type_message'] = "error";
    rediriger('gestion-informations.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $titre = nettoyer($_POST['titre'] ?? '');
    $contenu = trim((string) ($_POST['contenu'] ?? ''));
    $document_url = nettoyer($_POST['document_url'] ?? '');

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $erreurs['general'] = "Jeton de sécurité expiré. Veuillez réessayer.";
    }
    if ($titre === '') {
        $erreurs['titre'] = "Le titre est obligatoire.";
    }
    if ($contenu === '') {
        $erreurs['contenu'] = "Le contenu est obligatoire.";
    }
    if ($document_url !== '' && !estUrlHttpValide($document_url)) {
        $erreurs['document_url'] = "L'URL du document doit commencer par http:// ou https://.";
    }

    $ancienne_image = $information['image'] ?? null;
    $image_nom = $ancienne_image;
    $nouvelle_image_uploadee = null;

    // Uploader la nouvelle image UNIQUEMENT si les champs texte sont déjà valides
    if (empty($erreurs) && isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            $erreurs['image'] = "Erreur lors du téléversement de l'image.";
        } elseif ((int) $_FILES['image']['size'] > 4 * 1024 * 1024) {
            $erreurs['image'] = "L'image ne doit pas dépasser 4 Mo.";
        } else {
            $file_tmp = $_FILES['image']['tmp_name'];
            $file_ext = strtolower(pathinfo(basename($_FILES['image']['name']), PATHINFO_EXTENSION));
            $allowed_ext = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            $allowed_mime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

            if (!in_array($file_ext, $allowed_ext, true)) {
                $erreurs['image'] = "Type de fichier non autorisé (JPG, PNG, GIF, WEBP uniquement).";
            } else {
                $new_name = uniqid('info_', true) . '.' . $file_ext;
                $new_name = preg_replace('/[^a-zA-Z0-9._-]/', '', $new_name);
                $destination = '../uploads/informations/' . $new_name;

                if (stocker_upload($file_tmp, $destination, $new_name, $allowed_mime)) {
                    $nouvelle_image_uploadee = $new_name;
                    $image_nom = $new_name;
                } else {
                    $erreurs['image'] = "Fichier image invalide ou erreur lors de l'envoi vers le stockage.";
                }
            }
        }
    }

    if (empty($erreurs)) {
        try {
            $doc_bdd = ($document_url !== '') ? $document_url : null;
            $stmt = $mysqli->prepare("
                UPDATE informations
                SET titre = ?, contenu = ?, document_url = ?, image = ?
                WHERE id = ?
            ");
            $stmt->bind_param("ssssi", $titre, $contenu, $doc_bdd, $image_nom, $id);
            $stmt->execute();

            // Supprimer l'ancienne image uniquement APRÈS succès de la mise à jour SQL
            if ($nouvelle_image_uploadee !== null && !empty($ancienne_image) && $ancienne_image !== $nouvelle_image_uploadee) {
                supprimer_media('../uploads/informations/' . basename($ancienne_image), $ancienne_image);
            }

            $_SESSION['message'] = "L'article a été mis à jour avec succès.";
            $_SESSION['type_message'] = "success";
            rediriger('gestion-informations.php');
        } catch (Throwable $e) {
            if ($nouvelle_image_uploadee !== null) {
                supprimer_media('../uploads/informations/' . basename($nouvelle_image_uploadee), $nouvelle_image_uploadee);
            }
            error_log('CSLMDB modifier-information save error: ' . $e->getMessage());
            $erreurs['general'] = "Une erreur est survenue lors de la mise à jour de l'article.";
        }
    }
}

$titre_page = "Modifier une information";
require_once '../includes/header.php';
?>

<div class="d-flex align-items-center justify-content-between mb-4">
    <h1 class="h2 mb-0">Modifier un article d'information</h1>
    <a href="gestion-informations.php" class="btn btn-outline-secondary">
        <i class="fas fa-arrow-left me-1"></i> Retour à la liste des informations
    </a>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body p-4">
        <?php if (isset($erreurs['general'])): ?>
            <div class="alert alert-danger">
                <?php echo e($erreurs['general']); ?>
            </div>
        <?php endif; ?>

        <form method="post" action="" enctype="multipart/form-data">
            <?php echo cslmdb_csrf_input(); ?>
            <div class="mb-3">
                <label for="titre" class="form-label">Titre de l'article *</label>
                <input type="text" id="titre" name="titre" value="<?php echo e($titre); ?>" class="form-control <?php echo isset($erreurs['titre']) ? 'is-invalid' : ''; ?>">
                <?php if (isset($erreurs['titre'])): ?>
                    <div class="invalid-feedback"><?php echo e($erreurs['titre']); ?></div>
                <?php endif; ?>
            </div>

            <div class="mb-3">
                <label for="contenu" class="form-label">Contenu de l'article *</label>
                <textarea id="contenu" name="contenu" rows="10" class="form-control <?php echo isset($erreurs['contenu']) ? 'is-invalid' : ''; ?>"><?php echo e($contenu); ?></textarea>
                <div class="form-text">Utilisez des sauts de ligne pour structurer votre texte.</div>
                <?php if (isset($erreurs['contenu'])): ?>
                    <div class="invalid-feedback"><?php echo e($erreurs['contenu']); ?></div>
                <?php endif; ?>
            </div>

            <div class="mb-3">
                <label for="document_url" class="form-label">URL du document (optionnel)</label>
                <input type="url" id="document_url" name="document_url" value="<?php echo e($document_url); ?>" class="form-control <?php echo isset($erreurs['document_url']) ? 'is-invalid' : ''; ?>" placeholder="https://exemple.com/document.pdf">
                <div class="form-text">Lien HTTPS vers un document PDF ou une ressource externe.</div>
                <?php if (isset($erreurs['document_url'])): ?>
                    <div class="invalid-feedback"><?php echo e($erreurs['document_url']); ?></div>
                <?php endif; ?>
            </div>

            <div class="mb-3">
                <label for="image" class="form-label">Image d'illustration (optionnel)</label>
                <?php if (!empty($information['image'])): ?>
                    <div class="mb-2">
                        <img src="<?php echo htmlspecialchars(media_url('informations', $information['image'], '../'), ENT_QUOTES, 'UTF-8'); ?>" alt="Image actuelle" class="img-thumbnail" style="max-height: 150px;">
                        <div class="form-text text-muted">Laissez vide pour conserver l'image actuelle.</div>
                    </div>
                <?php endif; ?>
                <input type="file" id="image" name="image" class="form-control <?php echo isset($erreurs['image']) ? 'is-invalid' : ''; ?>" accept="image/jpeg,image/png,image/gif,image/webp">
                <div class="form-text">Formats acceptés : JPG, PNG, GIF, WEBP (max 4 Mo).</div>
                <?php if (isset($erreurs['image'])): ?>
                    <div class="invalid-feedback"><?php echo e($erreurs['image']); ?></div>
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
