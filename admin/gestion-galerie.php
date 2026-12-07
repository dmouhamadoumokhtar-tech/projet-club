<?php
/**
 * Gestion de la galerie d'images
 * 
 * Permet aux administrateurs de gérer les images et catégories de la galerie
 */

// Inclure les fichiers nécessaires
require_once '../includes/db.php';
require_once '../includes/stockage.php';
require_once '../includes/fonctions.php';
require_once '../includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
// Démarrer la session
session_start();

cslmdb_exiger_permission('galerie');

// Traitement POST sécurisé de la suppression d'une image/vidéo
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'supprimer') {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger('gestion-galerie.php');
    }

    $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
    if ($id > 0) {
        try {
            $stmt = $mysqli->prepare("SELECT fichier FROM galerie WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $image = $stmt->get_result()->fetch_assoc();

            if ($image) {
                $stmt = $mysqli->prepare("DELETE FROM galerie WHERE id = ?");
                $stmt->bind_param("i", $id);
                $stmt->execute();

                supprimer_media("../uploads/galerie/" . basename($image['fichier']), $image['fichier']);
                cslmdb_log_audit($mysqli, 'galerie_supprimer', 'galerie', $id, '');
                $_SESSION['message'] = "Le média a été supprimé avec succès.";
                $_SESSION['type_message'] = "success";
            }
        } catch (Throwable $e) {
            error_log('CSLMDB delete galerie error: ' . $e->getMessage());
            $_SESSION['message'] = "Une erreur est survenue lors de la suppression du média.";
            $_SESSION['type_message'] = "error";
        }
    }
    rediriger('gestion-galerie.php');
}

// Traitement de l'ajout de nouveaux médias
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ajouter') {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger('gestion-galerie.php');
    }

    try {
        $titre = nettoyer($_POST['titre'] ?? '');
        $description = trim((string) ($_POST['description'] ?? ''));
        $categorie_id = (int) ($_POST['categorie_id'] ?? 0);
        $upload_dir = "../uploads/galerie/";

        if ($titre === '' || $categorie_id <= 0) {
            throw new Exception("Le titre et la catégorie sont obligatoires.");
        }

        // Vérifier que la catégorie existe réellement
        $chkCat = $mysqli->prepare("SELECT id FROM categories_galerie WHERE id = ? LIMIT 1");
        $chkCat->bind_param("i", $categorie_id);
        $chkCat->execute();
        if ($chkCat->get_result()->num_rows === 0) {
            throw new Exception("Catégorie sélectionnée introuvable.");
        }

        $fichiers_uploades = 0;
        $erreurs_upload = [];

        if (isset($_FILES['images']) && !empty($_FILES['images']['name'][0])) {
            $nombre_fichiers = count($_FILES['images']['name']);
            $types_images = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            $types_videos = ['mp4', 'webm'];
            $types_autorises = array_merge($types_images, $types_videos);
            $mimes_images = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            $mimes_videos = ['video/mp4', 'video/webm'];

            for ($i = 0; $i < $nombre_fichiers; $i++) {
                $nom_safe = e(basename((string) ($_FILES['images']['name'][$i] ?? 'fichier')));
                if ($_FILES['images']['error'][$i] === UPLOAD_ERR_OK) {
                    $tmp_name = $_FILES['images']['tmp_name'][$i];
                    $size = (int) ($_FILES['images']['size'][$i] ?? 0);
                    $extension = strtolower(pathinfo((string) $_FILES['images']['name'][$i], PATHINFO_EXTENSION));

                    if ($size > 4 * 1024 * 1024) {
                        $erreurs_upload[] = "Le fichier '$nom_safe' dépasse la limite de 4 Mo par envoi.";
                        continue;
                    }
                    if (!in_array($extension, $types_autorises, true)) {
                        $erreurs_upload[] = "Le fichier '$nom_safe' : format non autorisé (JPG, PNG, GIF, WEBP, MP4, WEBM).";
                        continue;
                    }

                    $type = in_array($extension, $types_videos, true) ? 'video' : 'image';
                    $mimes_attendus = ($type === 'video') ? $mimes_videos : $mimes_images;
                    $nouveau_nom = preg_replace('/[^a-zA-Z0-9._-]/', '', uniqid('gal_', true) . '.' . $extension);
                    $chemin_fichier = $upload_dir . $nouveau_nom;

                    $fichier_bdd = $nouveau_nom;
                    if (stocker_upload($tmp_name, $chemin_fichier, $fichier_bdd, $mimes_attendus)) {
                        try {
                            $stmt = $mysqli->prepare("INSERT INTO galerie (titre, description, categorie_id, fichier, type, date_ajout) VALUES (?, ?, ?, ?, ?, NOW())");
                            $stmt->bind_param("ssiss", $titre, $description, $categorie_id, $fichier_bdd, $type);
                            $stmt->execute();
                            $fichiers_uploades++;
                        } catch (Throwable $dbErr) {
                            supprimer_media($chemin_fichier, $fichier_bdd);
                            $erreurs_upload[] = "Le fichier '$nom_safe' : erreur lors de l'enregistrement en base.";
                        }
                    } else {
                        $erreurs_upload[] = "Le fichier '$nom_safe' : type MIME invalide ou erreur d'upload.";
                    }
                } else {
                    $erreurs_upload[] = "Erreur avec le fichier '$nom_safe' (code " . (int) $_FILES['images']['error'][$i] . ").";
                }
            }

            if ($fichiers_uploades > 0 && empty($erreurs_upload)) {
                cslmdb_log_audit($mysqli, 'galerie_ajouter', 'galerie', null, "count=$fichiers_uploades");
                $_SESSION['message'] = "$fichiers_uploades média(s) ajouté(s) avec succès.";
                $_SESSION['type_message'] = "success";
            } elseif ($fichiers_uploades > 0) {
                $_SESSION['message'] = "$fichiers_uploades média(s) ajouté(s). Erreurs :<br>" . implode("<br>", $erreurs_upload);
                $_SESSION['type_message'] = "warning";
            } elseif (!empty($erreurs_upload)) {
                $_SESSION['message'] = "Aucun média ajouté. Erreurs :<br>" . implode("<br>", $erreurs_upload);
                $_SESSION['type_message'] = "error";
            } else {
                $_SESSION['message'] = "Aucun fichier n'a été traité.";
                $_SESSION['type_message'] = "info";
            }
        } else {
            throw new Exception("Aucun fichier n'a été sélectionné.");
        }
    } catch (Throwable $e) {
        error_log('CSLMDB galerie upload error: ' . $e->getMessage());
        $_SESSION['message'] = "Une erreur est survenue : " . e($e->getMessage());
        $_SESSION['type_message'] = "error";
    }

    rediriger('gestion-galerie.php');
}

// Traitement des actions sur les catégories (CSRF obligatoire)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_categorie'])) {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger('gestion-galerie.php');
    }

    try {
        switch ($_POST['action_categorie']) {
            case 'ajouter':
                $nom = nettoyer($_POST['nom_categorie'] ?? '');
                if ($nom === '') {
                    throw new Exception("Le nom de la catégorie ne peut pas être vide.");
                }
                $stmt = $mysqli->prepare("INSERT INTO categories_galerie (nom) VALUES (?)");
                $stmt->bind_param("s", $nom);
                $stmt->execute();
                cslmdb_log_audit($mysqli, 'galerie_cat_ajouter', 'categories_galerie', null, $nom);
                $_SESSION['message'] = "La catégorie a été ajoutée avec succès.";
                $_SESSION['type_message'] = "success";
                break;

            case 'modifier':
                $id = (int) ($_POST['categorie_id'] ?? 0);
                $nom = nettoyer($_POST['nom_categorie'] ?? '');
                if ($id <= 0 || $nom === '') {
                    throw new Exception("Le nom de la catégorie ne peut pas être vide.");
                }
                $stmt = $mysqli->prepare("UPDATE categories_galerie SET nom = ? WHERE id = ?");
                $stmt->bind_param("si", $nom, $id);
                $stmt->execute();
                cslmdb_log_audit($mysqli, 'galerie_cat_modifier', 'categories_galerie', $id, $nom);
                $_SESSION['message'] = "La catégorie a été modifiée avec succès.";
                $_SESSION['type_message'] = "success";
                break;

            case 'supprimer':
                $id = (int) ($_POST['categorie_id'] ?? 0);
                if ($id <= 0) {
                    throw new Exception("Catégorie invalide.");
                }
                $stmt = $mysqli->prepare("SELECT fichier FROM galerie WHERE categorie_id = ?");
                $stmt->bind_param("i", $id);
                $stmt->execute();
                $fichiers_a_supprimer = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

                $mysqli->begin_transaction();
                try {
                    $stmt = $mysqli->prepare("DELETE FROM galerie WHERE categorie_id = ?");
                    $stmt->bind_param("i", $id);
                    $stmt->execute();

                    $stmt = $mysqli->prepare("DELETE FROM categories_galerie WHERE id = ?");
                    $stmt->bind_param("i", $id);
                    $stmt->execute();
                    $mysqli->commit();
                } catch (Throwable $txErr) {
                    $mysqli->rollback();
                    throw $txErr;
                }

                foreach ($fichiers_a_supprimer as $image) {
                    supprimer_media("../uploads/galerie/" . basename($image['fichier']), $image['fichier']);
                }

                cslmdb_log_audit($mysqli, 'galerie_cat_supprimer', 'categories_galerie', $id, '');
                $_SESSION['message'] = "La catégorie et ses médias ont été supprimés avec succès.";
                $_SESSION['type_message'] = "success";
                break;
        }
    } catch (Throwable $e) {
        error_log('CSLMDB galerie category error: ' . $e->getMessage());
        $_SESSION['message'] = "Une erreur est survenue : " . e($e->getMessage());
        $_SESSION['type_message'] = "error";
    }

    rediriger('gestion-galerie.php');
}

// Récupérer les catégories
try {
    $stmt = $mysqli->prepare("SELECT * FROM categories_galerie ORDER BY nom");
    $stmt->execute();
    $categories = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
} catch (Exception $e) {
    $categories = [];
}

// Récupérer toutes les images
try {
    $stmt = $mysqli->prepare("
        SELECT g.*, c.nom as categorie_nom 
        FROM galerie g 
        JOIN categories_galerie c ON g.categorie_id = c.id 
        ORDER BY g.date_ajout DESC
    ");
    $stmt->execute();
    $images = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
} catch (Exception $e) {
    $images = [];
}

// Définir le titre de la page
$titre_page = "Gestion de la galerie";

// Inclure l'en-tête
require_once '../includes/header.php';
?>

<!-- Styles personnalisés -->
<style>
/* Layout principal */
.main-content {
    max-width: 1400px;
    margin: 0 auto;
    padding: 2rem;
}

/* Grille de la galerie */
.gallery-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
    gap: 1.5rem;
    margin: 0;
    padding: 0;
}

/* Cartes d'images */
.gallery-item {
    position: relative;
    background: white;
    border-radius: 8px;
    overflow: hidden;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    transition: transform 0.2s;
    height: 100%;
    display: flex;
    flex-direction: column;
}

.gallery-item img {
    width: 100%;
    height: 200px;
    object-fit: cover;
    display: block;
}

.gallery-item-info {
    padding: 1rem;
    flex: 1;
    display: flex;
    flex-direction: column;
    background: white;
}

.gallery-item-info h6 {
    font-size: 0.95rem;
    margin: 0 0 0.5rem 0;
    line-height: 1.4;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    height: 2.8em;
}

.gallery-item-info p {
    font-size: 0.85rem;
    margin: 0;
    color: #6c757d;
}

/* Grille des catégories */
.categories-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 1rem;
    margin: 0;
    padding: 0;
}

.category-card {
    background: white;
    border-radius: 8px;
    padding: 1rem;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
}

.category-card-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 0.75rem;
}

.category-card-header h6 {
    margin: 0;
    font-size: 1rem;
    font-weight: 600;
}

.category-count {
    background: #e9ecef;
    padding: 0.25rem 0.5rem;
    border-radius: 20px;
    font-size: 0.85rem;
}

.category-actions {
    display: flex;
    gap: 0.5rem;
}

/* Zone d'upload */
.upload-zone {
    border: 2px dashed #dee2e6;
    border-radius: 8px;
    padding: 1.5rem;
    text-align: center;
    background: #f8f9fa;
    margin-bottom: 1.5rem;
}

/* Badges et actions */
.category-badge {
    position: absolute;
    top: 10px;
    left: 10px;
    background: rgba(0,0,0,0.7);
    color: white;
    padding: 0.25rem 0.5rem;
    border-radius: 4px;
    font-size: 0.85rem;
    z-index: 2;
}

.gallery-item-actions {
    position: absolute;
    top: 10px;
    right: 10px;
    z-index: 2;
    opacity: 0;
    transition: opacity 0.2s;
}

.gallery-item:hover .gallery-item-actions {
    opacity: 1;
}

/* Responsive */
@media (max-width: 1200px) {
    .main-content {
        padding: 1.5rem;
    }
    
    .gallery-grid {
        grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    }
}

@media (max-width: 768px) {
    .main-content {
        padding: 1rem;
    }
    
    .gallery-grid {
        grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
    }
    
    .categories-grid {
        grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
    }
}

@media (max-width: 576px) {
    .gallery-grid,
    .categories-grid {
        grid-template-columns: 1fr;
    }
    
    .gallery-item img {
        height: 180px;
    }
}
</style>

<div class="main-content">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h2 mb-0">Gestion de la galerie</h1>
        <a href="index.php" class="btn btn-outline-secondary">
            <i class="fas fa-arrow-left me-1"></i> Retour au tableau de bord
        </a>
    </div>

    <!-- Formulaire d'ajout d'image -->
    <div class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white">
            <h5 class="card-title mb-0">Ajouter des images</h5>
        </div>
        <div class="card-body">
            <form method="post" action="gestion-galerie.php" enctype="multipart/form-data">
                <?php echo cslmdb_csrf_input(); ?>
                <input type="hidden" name="action" value="ajouter">
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label for="titre" class="form-label">Titre</label>
                            <input type="text" class="form-control" id="titre" name="titre" required>
                        </div>
                        <div class="mb-3">
                            <label for="description" class="form-label">Description</label>
                            <textarea class="form-control" id="description" name="description" rows="3"></textarea>
                        </div>
                        <div class="mb-3">
                            <label for="categorie_id" class="form-label">Catégorie</label>
                            <select class="form-select" id="categorie_id" name="categorie_id" required>
                                <option value="">Sélectionner une catégorie</option>
                                <?php foreach ($categories as $categorie): ?>
                                    <option value="<?php echo $categorie['id']; ?>"><?php echo htmlspecialchars($categorie['nom']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="upload-zone">
                            <i class="fas fa-cloud-upload-alt fa-2x text-muted mb-2"></i>
                            <h5>Glissez-déposez vos images ici</h5>
                            <p class="text-muted mb-3">ou</p>
                            <input type="file" class="form-control" id="image" name="images[]" accept="image/*,video/mp4,video/webm" required multiple>
                            <div class="form-text mt-2">Images (JPG, PNG) ou Vidéos (MP4, WEBM)</div>
                        </div>
                        <div class="d-grid">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-plus me-1"></i> Ajouter les images
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Gestion des catégories -->
    <div class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">Catégories</h5>
            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#ajoutCategorieModal">
                <i class="fas fa-plus me-1"></i> Nouvelle catégorie
            </button>
        </div>
        <div class="card-body">
            <?php if (empty($categories)): ?>
                <div class="alert alert-info">
                    <i class="fas fa-info-circle me-2"></i>
                    Aucune catégorie n'a été créée pour le moment.
                </div>
            <?php else: ?>
                <div class="categories-grid">
                    <?php foreach ($categories as $categorie): ?>
                        <div class="category-card">
                            <div class="category-card-header">
                                <h6><?php echo htmlspecialchars($categorie['nom']); ?></h6>
                                <span class="category-count">
                                    <?php
                                    $stmt = $mysqli->prepare("SELECT COUNT(*) as total FROM galerie WHERE categorie_id = ?");
                                    $stmt->bind_param("i", $categorie['id']);
                                    $stmt->execute();
                                    $result = $stmt->get_result();
                                    $count = $result->fetch_assoc()['total'];
                                    echo $count . ' image(s)';
                                    ?>
                                </span>
                            </div>
                            <div class="category-actions">
                                <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modifierCategorieModal<?php echo $categorie['id']; ?>">
                                    <i class="fas fa-edit me-1"></i> Modifier
                                </button>
                                <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#supprimerCategorieModal<?php echo $categorie['id']; ?>">
                                    <i class="fas fa-trash-alt me-1"></i> Supprimer
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Liste des images -->
    <div class="card shadow-sm border-0">
        <div class="card-header bg-white">
            <h5 class="card-title mb-0">Images de la galerie</h5>
        </div>
        <div class="card-body">
            <?php if (empty($images)): ?>
                <div class="alert alert-info">
                    <i class="fas fa-info-circle me-2"></i>
                    Aucune image n'a été ajoutée pour le moment.
                </div>
            <?php else: ?>
                <div class="gallery-grid">
                    <?php foreach ($images as $image): ?>
                        <div class="gallery-item">
                            <?php if ($image['type'] === 'video'): ?>
                                <video src="<?php echo htmlspecialchars(media_url('galerie', $image['fichier'], '../')); ?>#t=0.5" class="object-fit-cover w-100" style="height: 200px; background: #0a192f;" muted playsinline preload="metadata" controls></video>
                            <?php else: ?>
                                <img src="<?php echo htmlspecialchars(media_url('galerie', $image['fichier'], '../')); ?>" 
                                     alt="<?php echo htmlspecialchars($image['titre']); ?>">
                            <?php endif; ?>
                            
                            <span class="category-badge"><?php echo htmlspecialchars($image['categorie_nom']); ?></span>
                            <div class="gallery-item-actions">
                                <form method="post" action="gestion-galerie.php" class="d-inline" onsubmit="return confirm('Êtes-vous sûr de vouloir supprimer cette image/vidéo ?');">
                                    <?php echo cslmdb_csrf_input(); ?>
                                    <input type="hidden" name="action" value="supprimer">
                                    <input type="hidden" name="id" value="<?php echo (int) $image['id']; ?>">
                                    <button type="submit" class="btn btn-danger btn-sm">
                                        <i class="fas fa-trash-alt"></i>
                                    </button>
                                </form>
                            </div>
                            <div class="gallery-item-info">
                                <h6><?php echo htmlspecialchars($image['titre']); ?></h6>
                                <p><?php echo formaterDate($image['date_ajout']); ?></p>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Garder les modals existants -->
<?php
// Modal d'ajout de catégorie
?>
<div class="modal fade" id="ajoutCategorieModal" tabindex="-1" aria-labelledby="ajoutCategorieModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post" action="gestion-galerie.php">
                <?php echo cslmdb_csrf_input(); ?>
                <input type="hidden" name="action_categorie" value="ajouter">
                <div class="modal-header">
                    <h5 class="modal-title" id="ajoutCategorieModalLabel">Ajouter une catégorie</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="nom_categorie" class="form-label">Nom de la catégorie</label>
                        <input type="text" class="form-control" id="nom_categorie" name="nom_categorie" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-primary">Ajouter</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php
// Modals de modification et suppression pour chaque catégorie
foreach ($categories as $categorie): 
?>
    <!-- Modal de modification -->
    <div class="modal fade" id="modifierCategorieModal<?php echo $categorie['id']; ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="post" action="gestion-galerie.php">
                    <?php echo cslmdb_csrf_input(); ?>
                    <input type="hidden" name="action_categorie" value="modifier">
                    <input type="hidden" name="categorie_id" value="<?php echo $categorie['id']; ?>">
                    <div class="modal-header">
                        <h5 class="modal-title">Modifier la catégorie</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="nom_categorie_<?php echo $categorie['id']; ?>" class="form-label">Nom de la catégorie</label>
                            <input type="text" class="form-control" id="nom_categorie_<?php echo $categorie['id']; ?>" 
                                   name="nom_categorie" value="<?php echo htmlspecialchars($categorie['nom']); ?>" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                        <button type="submit" class="btn btn-primary">Enregistrer</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal de suppression -->
    <div class="modal fade" id="supprimerCategorieModal<?php echo $categorie['id']; ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="post" action="gestion-galerie.php">
                    <?php echo cslmdb_csrf_input(); ?>
                    <input type="hidden" name="action_categorie" value="supprimer">
                    <input type="hidden" name="categorie_id" value="<?php echo $categorie['id']; ?>">
                    <div class="modal-header">
                        <h5 class="modal-title">Supprimer la catégorie</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                    </div>
                    <div class="modal-body">
                        <p>Êtes-vous sûr de vouloir supprimer la catégorie "<?php echo htmlspecialchars($categorie['nom']); ?>" ?</p>
                        <p class="text-danger">
                            <i class="fas fa-exclamation-triangle me-2"></i>
                            Cette action est irréversible et supprimera également toutes les images associées à cette catégorie.
                        </p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                        <button type="submit" class="btn btn-danger">Supprimer</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<script>
// Script pour le drag & drop
document.addEventListener('DOMContentLoaded', function() {
    const uploadZone = document.querySelector('.upload-zone');
    const fileInput = document.querySelector('input[type="file"]');

    ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(eventName => {
        uploadZone.addEventListener(eventName, preventDefaults, false);
    });

    function preventDefaults(e) {
        e.preventDefault();
        e.stopPropagation();
    }

    ['dragenter', 'dragover'].forEach(eventName => {
        uploadZone.addEventListener(eventName, highlight, false);
    });

    ['dragleave', 'drop'].forEach(eventName => {
        uploadZone.addEventListener(eventName, unhighlight, false);
    });

    function highlight(e) {
        uploadZone.classList.add('border-primary');
    }

    function unhighlight(e) {
        uploadZone.classList.remove('border-primary');
    }

    uploadZone.addEventListener('drop', handleDrop, false);

    function handleDrop(e) {
        const dt = e.dataTransfer;
        const files = dt.files;
        fileInput.files = files;
    }
});

// Fonction pour afficher les messages de notification
function showNotification(message, type) {
    const notification = document.createElement('div');
    notification.className = `alert alert-${type} alert-dismissible fade show position-fixed top-0 end-0 m-3`;
    notification.style.zIndex = '9999';
    notification.innerHTML = `
        ${message}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fermer"></button>
    `;
    document.body.appendChild(notification);
    
    // Supprimer la notification après 5 secondes
    setTimeout(() => {
        notification.remove();
    }, 5000);
}

// Vérifier s'il y a un message en session
<?php if (isset($_SESSION['message'])): ?>
    showNotification(<?php echo json_encode($_SESSION['message']); ?>, <?php echo json_encode($_SESSION['type_message']); ?>);
    <?php 
    // Supprimer le message de la session
    unset($_SESSION['message']);
    unset($_SESSION['type_message']);
    ?>
<?php endif; ?>

// Gestion des formulaires de suppression
document.querySelectorAll('form[action*="supprimer"]').forEach(form => {
    form.addEventListener('submit', function(e) {
        e.preventDefault();
        if (confirm('Êtes-vous sûr de vouloir effectuer cette action ?')) {
            this.submit();
        }
    });
});
</script>

<?php require_once '../includes/footer.php'; ?> 