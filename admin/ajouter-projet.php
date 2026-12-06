<?php
/**
 * Ajout d'un nouveau projet (Admin, avec notification SMTP batch) — CSLMDB
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/config_mail.php';

session_start();

if (!estAdmin()) {
    $_SESSION['message'] = "Vous devez être connecté en tant qu'administrateur pour accéder à cette page.";
    $_SESSION['type_message'] = "error";
    rediriger('connexion.php');
}

$titre = $description = '';
$erreurs = [];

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
            $stmt = $mysqli->prepare("INSERT INTO projets (titre, description, date_creation) VALUES (?, ?, NOW())");
            $stmt->bind_param("ss", $titre, $description);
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
                        $sujet = "Nouveau Projet : " . $titre;
                        $lien_projet = cslmdb_base_url() . "/projets.php?id=" . $new_id;
                        $apercu = nl2br(e(tronquerTexte($description, 180)));

                        $message_mail = '<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nouveau Projet - Club Scientifique</title>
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
                <h2 style="color: #e6f1ff; font-size: 20px; margin-top: 0;">Nouveau projet dévoilé</h2>
                <p style="font-size: 16px; line-height: 1.6; margin-bottom: 20px;">Bonjour,</p>
                <p style="font-size: 16px; line-height: 1.6; margin-bottom: 26px;">Le club vient de lancer un nouveau projet scientifique. Découvrez-le dès maintenant :</p>
                <div style="background-color: #0a192f; padding: 20px; border-left: 4px solid #64ffda; border-radius: 4px; margin-bottom: 28px;">
                    <h3 style="color: #ccd6f6; margin-top: 0; font-size: 18px;">' . e($titre) . '</h3>
                    <p style="color: #8892b0; margin-bottom: 0;">' . $apercu . '</p>
                </div>
                <div style="text-align: center; margin: 30px 0 10px;">
                    <a href="' . htmlspecialchars($lien_projet, ENT_QUOTES, 'UTF-8') . '" style="background-color: #64ffda; color: #020c1b; padding: 12px 26px; text-decoration: none; border-radius: 50px; font-weight: bold; display: inline-block;">Découvrir le projet</a>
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
                    error_log('CSLMDB project notification mail error: ' . $mailErr->getMessage());
                    $mail_resume = " (Attention : erreur d'envoi des notifications par e-mail)";
                }
            }

            $_SESSION['message'] = "Le projet a été ajouté avec succès." . $mail_resume;
            $_SESSION['type_message'] = "success";
            rediriger('gestion-projets.php');
        } catch (Throwable $e) {
            error_log('CSLMDB ajouter-projet error: ' . $e->getMessage());
            $erreurs['general'] = "Une erreur est survenue lors de l'ajout du projet.";
        }
    }
}

$titre_page = "Ajouter un projet";
require_once '../includes/header.php';
?>

<div class="d-flex align-items-center justify-content-between mb-4">
    <h1 class="h2 mb-0">Ajouter un nouveau projet</h1>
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
                    <i class="fas fa-plus me-1"></i> Ajouter le projet
                </button>
            </div>
        </form>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>
