<?php
/**
 * Ajout d'un nouvel article d'information (Admin, compatible Vercel Blob & SMTP batch) — CSLMDB
 */

require_once '../includes/db.php';
require_once '../includes/stockage.php';
require_once '../includes/fonctions.php';
require_once '../includes/config_mail.php';

session_start();

if (!estAdmin()) {
    $_SESSION['message'] = "Vous devez être connecté en tant qu'administrateur pour accéder à cette page.";
    $_SESSION['type_message'] = "error";
    rediriger('connexion.php');
}

$titre = $contenu = $document_url = '';
$erreurs = [];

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

    $image_nom = null;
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
                $new_name = preg_replace('/[^a-zA-Z0-9._-]/', '', uniqid('info_', true) . '.' . $file_ext);
                $destination = '../uploads/informations/' . $new_name;
                $img_stockee = $new_name;
                if (stocker_upload($file_tmp, $destination, $img_stockee, $allowed_mime)) {
                    $image_nom = $img_stockee;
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
                INSERT INTO informations (titre, contenu, document_url, image, date_publication)
                VALUES (?, ?, ?, ?, NOW())
            ");
            $stmt->bind_param("ssss", $titre, $contenu, $doc_bdd, $image_nom);
            $stmt->execute();
            $new_id = (int) $mysqli->insert_id;

            $mail_resume = '';
            if (isset($_POST['notifier_membres'])) {
                try {
                    require_once '../includes/SMTPMailer.php';
                    $res = $mysqli->query("SELECT email FROM membres WHERE statut = 'valide' AND email IS NOT NULL AND email != ''");
                    $emails = [];
                    if ($res) {
                        while ($row = $res->fetch_assoc()) {
                            $emails[] = $row['email'];
                        }
                    }

                    if (!empty($emails)) {
                        $mailer = new SMTPMailer(SMTP_USER, SMTP_PASS);
                        $sujet = "Nouvelle publication : " . $titre;
                        $lien_article = cslmdb_base_url() . "/informations.php?id=" . $new_id;
                        $apercu = nl2br(e(tronquerTexte($contenu, 180)));

                        $message_mail = '<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nouvelle Information - Club Scientifique</title>
</head>
<body style="margin: 0; padding: 0; font-family: Arial, sans-serif; background-color: #0a192f; color: #8892b0;">
    <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 600px; margin: 20px auto; background-color: #112240; border-radius: 8px; overflow: hidden;">
        <tr>
            <td style="padding: 30px 40px; background-color: #0a192f; border-bottom: 2px solid #64ffda; text-align: center;">
                <h1 style="color: #ccd6f6; margin: 0; font-size: 24px;">Club Scientifique <span style="color: #64ffda;">LMDB</span></h1>
            </td>
        </tr>
        <tr>
            <td style="padding: 36px;">
                <h2 style="color: #e6f1ff; font-size: 20px; margin-top: 0;">Nouvelle publication</h2>
                <p style="font-size: 16px; line-height: 1.6; margin-bottom: 20px;">Bonjour,</p>
                <p style="font-size: 16px; line-height: 1.6; margin-bottom: 26px;">Un nouvel article d\'information vient d\'être publié sur la plateforme du CSLMDB :</p>
                <div style="background-color: #0a192f; padding: 20px; border-left: 4px solid #64ffda; border-radius: 4px; margin-bottom: 28px;">
                    <h3 style="color: #ccd6f6; margin-top: 0; font-size: 18px;">' . e($titre) . '</h3>
                    <p style="color: #8892b0; margin-bottom: 0;">' . $apercu . '</p>
                </div>
                <div style="text-align: center; margin: 30px 0 10px;">
                    <a href="' . htmlspecialchars($lien_article, ENT_QUOTES, 'UTF-8') . '" style="background-color: #64ffda; color: #020c1b; padding: 12px 26px; text-decoration: none; border-radius: 50px; font-weight: bold; display: inline-block;">Lire l\'article complet</a>
                </div>
            </td>
        </tr>
        <tr>
            <td style="padding: 24px; background-color: #0a192f; text-align: center; font-size: 12px; color: #64748b; border-top: 1px solid #233554;">
                <p style="margin: 0 0 8px 0;">Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB)</p>
                <p style="margin: 0;">Ceci est un message automatique, merci de ne pas y répondre.</p>
            </td>
        </tr>
    </table>
</body>
</html>';

                        $batch = $mailer->sendBatch($emails, $sujet, $message_mail, [
                            'From' => SMTP_FROM . ' <' . SMTP_USER . '>',
                        ]);
                        if ($batch['sent'] > 0 && $batch['failed'] === 0) {
                            $mail_resume = " (" . $batch['sent'] . " membre(s) notifié(s) par e-mail)";
                        } elseif ($batch['sent'] > 0) {
                            $mail_resume = " (" . $batch['sent'] . " e-mail(s) envoyé(s), " . $batch['failed'] . " en échec)";
                        } else {
                            $mail_resume = " (Attention : envoi d'e-mails non effectué — vérifiez la configuration SMTP sur Vercel)";
                        }
                    }
                } catch (Throwable $mailErr) {
                    error_log('CSLMDB info notification mail error: ' . $mailErr->getMessage());
                    $mail_resume = " (Attention : erreur d'envoi des notifications par e-mail)";
                }
            }

            $_SESSION['message'] = "L'article d'information a été ajouté avec succès." . $mail_resume;
            $_SESSION['type_message'] = "success";
            rediriger('gestion-informations.php');
        } catch (Throwable $e) {
            if (!empty($image_nom)) {
                supprimer_media('../uploads/informations/' . basename($image_nom), $image_nom);
            }
            error_log('CSLMDB ajouter-information error: ' . $e->getMessage());
            $erreurs['general'] = "Une erreur est survenue lors de l'enregistrement de l'article.";
        }
    }
}

$titre_page = "Ajouter une information";
require_once '../includes/header.php';
?>

<div class="d-flex align-items-center justify-content-between mb-4">
    <h1 class="h2 mb-0">Ajouter un article d'information</h1>
    <a href="gestion-informations.php" class="btn btn-outline-secondary">
        <i class="fas fa-arrow-left me-1"></i> Retour à la liste des informations
    </a>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body p-4">
        <?php if (isset($erreurs['general'])): ?>
            <div class="alert alert-danger"><?php echo e($erreurs['general']); ?></div>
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
                <input type="file" id="image" name="image" class="form-control <?php echo isset($erreurs['image']) ? 'is-invalid' : ''; ?>" accept="image/jpeg,image/png,image/gif,image/webp">
                <div class="form-text">Formats acceptés : JPG, PNG, GIF, WEBP (max 4 Mo).</div>
                <?php if (isset($erreurs['image'])): ?>
                    <div class="invalid-feedback"><?php echo e($erreurs['image']); ?></div>
                <?php endif; ?>
            </div>

            <div class="mb-3 form-check">
                <input type="checkbox" class="form-check-input" id="notifier_membres" name="notifier_membres" checked>
                <label class="form-check-label" for="notifier_membres">
                    <i class="fas fa-bell me-1 text-warning"></i> Notifier tous les membres par email
                </label>
                <div class="form-text">Si coché, un email sera envoyé à tous les membres validés disposant d'une adresse e-mail.</div>
            </div>

            <div class="mb-3">
                <div class="form-text">* Champs obligatoires</div>
            </div>

            <div>
                <button type="submit" class="btn btn-success">
                    <i class="fas fa-plus me-1"></i> Ajouter l'article
                </button>
            </div>
        </form>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>
