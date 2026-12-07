<?php
/**
 * Page Mot de passe oublié — CSLMDB
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';
require_once 'includes/config_mail.php';
require_once 'includes/SMTPMailer.php';

cslmdb_assurer_schema_phase1($mysqli);
session_start();

// Rediriger si déjà connecté
if (estConnecte()) {
    rediriger(estAdmin() ? 'admin/index.php' : 'index.php');
}

// Garantir l'existence de la table password_resets de manière non destructive
try {
    $mysqli->query("
        CREATE TABLE IF NOT EXISTS password_resets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(100) NOT NULL,
            token VARCHAR(128) NOT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_password_resets_email (email),
            KEY idx_password_resets_token (token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (Throwable $e) {
    error_log('CSLMDB password_resets init error: ' . $e->getMessage());
}

$email = '';
$message = '';
$type_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = nettoyer($_POST['email'] ?? '');

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $message = "Jeton de sécurité expiré. Veuillez réessayer.";
        $type_message = "danger";
    } elseif (empty($email) || !estEmailValide($email)) {
        $message = "Veuillez entrer une adresse email valide.";
        $type_message = "danger";
    } elseif (!($rl = cslmdb_rate_limit_check($mysqli, 'pwd_reset', '', 5, 900))['ok']) {
        $message = "Trop de demandes de réinitialisation. Veuillez patienter " . (int) ceil($rl['retry_after'] / 60) . " minute(s).";
        $type_message = "danger";
    } else {
        try {
            // Vérifier si l'email existe (Admin ou Membre, insensible à la casse)
            $email_reel = null;

            $stmt = $mysqli->prepare("SELECT email FROM admins WHERE LOWER(email) = LOWER(?) LIMIT 1");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $resAdmin = $stmt->get_result();
            if ($rowA = $resAdmin->fetch_assoc()) {
                $email_reel = $rowA['email'];
            }

            if ($email_reel === null) {
                $stmt = $mysqli->prepare("SELECT email FROM membres WHERE LOWER(email) = LOWER(?) LIMIT 1");
                $stmt->bind_param("s", $email);
                $stmt->execute();
                $resMembre = $stmt->get_result();
                if ($rowM = $resMembre->fetch_assoc()) {
                    $email_reel = $rowM['email'];
                }
            }

            if ($email_reel !== null) {
                // Générer un token cryptographique (stocké haché en SHA-256 en base)
                $token_clair = bin2hex(random_bytes(32));
                $token_hash = hash('sha256', $token_clair);
                $date_creation = date('Y-m-d H:i:s');

                // Supprimer les anciens jetons pour cet e-mail
                $stmt = $mysqli->prepare("DELETE FROM password_resets WHERE LOWER(email) = LOWER(?)");
                $stmt->bind_param("s", $email_reel);
                $stmt->execute();

                $stmt = $mysqli->prepare("INSERT INTO password_resets (email, token, created_at) VALUES (?, ?, ?)");
                $stmt->bind_param("sss", $email_reel, $token_hash, $date_creation);
                $stmt->execute();

                // Lien HTTPS propre basé sur le domaine réel (Vercel ou domaine personnalisé)
                $resetLink = cslmdb_base_url() . "/reinitialisation-mot-de-passe.php?token=" . urlencode($token_clair);

                $sujet = "Réinitialisation de votre mot de passe — CSLMDB";
                $corps = "
                <!DOCTYPE html>
                <html lang='fr'>
                <head>
                    <meta charset='UTF-8'>
                    <meta name='viewport' content='width=device-width, initial-scale=1.0'>
                    <title>Réinitialisation de mot de passe</title>
                </head>
                <body style='margin: 0; padding: 0; background-color: #020c1b; font-family: Arial, sans-serif; color: #d1d5db;'>
                    <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%'>
                        <tr>
                            <td align='center' style='padding: 40px 12px;'>
                                <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='600' style='border-collapse: collapse; max-width: 600px; width: 100%;'>
                                    <tr>
                                        <td align='center' style='padding: 20px 0;'>
                                            <h1 style='color: #64ffda; margin: 0; font-size: 24px; text-transform: uppercase; letter-spacing: 2px;'>Club Scientifique LMDB</h1>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td style='background-color: #112240; padding: 36px; border-radius: 10px; border: 1px solid rgba(255, 255, 255, 0.12);'>
                                            <h2 style='color: #ffffff; margin-top: 0; margin-bottom: 20px; font-size: 22px; text-align: center;'>Réinitialisation de mot de passe</h2>
                                            <p style='margin-bottom: 18px; line-height: 1.6;'>Une demande de réinitialisation de mot de passe a été effectuée pour votre compte CSLMDB.</p>
                                            <p style='margin-bottom: 28px; line-height: 1.6;'>Si vous êtes à l'origine de cette demande, cliquez sur le bouton ci-dessous pour choisir un nouveau mot de passe :</p>
                                            <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%'>
                                                <tr>
                                                    <td align='center'>
                                                        <a href='" . htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8') . "' style='background-color: #64ffda; color: #020c1b; padding: 14px 30px; text-decoration: none; border-radius: 50px; font-weight: bold; display: inline-block; text-transform: uppercase; font-size: 14px;'>Réinitialiser mon mot de passe</a>
                                                    </td>
                                                </tr>
                                            </table>
                                            <p style='margin-top: 24px; font-size: 12px; color: #94a3b8; word-break: break-all;'>Si le bouton ne fonctionne pas, copiez-collez ce lien dans votre navigateur :<br>" . htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8') . "</p>
                                            <p style='margin-top: 20px; margin-bottom: 0; font-size: 13px; color: #8892b0; text-align: center;'>Ce lien est valide pendant 24 heures.</p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td align='center' style='padding: 20px; color: #8892b0; font-size: 12px;'>
                                            <p style='margin: 0;'>Si vous n'avez pas demandé cette action, vous pouvez ignorer cet e-mail en toute sécurité.</p>
                                            <p style='margin: 10px 0 0;'>&copy; " . date('Y') . " Club Scientifique LMDB. Tous droits réservés.</p>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    </table>
                </body>
                </html>";

                $mailer = new SMTPMailer(SMTP_USER, SMTP_PASS);
                if ($mailer->send($email_reel, $sujet, $corps, ['From' => SMTP_FROM . ' <' . SMTP_USER . '>'])) {
                    $message = "Un e-mail de réinitialisation a été envoyé à " . e($email_reel) . ". Vérifiez votre boîte de réception (et vos courriers indésirables).";
                    $type_message = "success";
                } else {
                    error_log('CSLMDB password reset mail failed for ' . $email_reel . ': ' . $mailer->getLastError());
                    $message = "L'envoi de l'e-mail de réinitialisation a échoué pour le moment. Veuillez réessayer plus tard ou contacter l'administration (" . e(CLUB_CONTACT_EMAIL) . ").";
                    $type_message = "danger";
                }
            } else {
                $message = "Aucun compte n'est associé à cette adresse e-mail.";
                $type_message = "warning";
            }
        } catch (Throwable $e) {
            error_log('CSLMDB mot-de-passe-oublie error: ' . $e->getMessage());
            $message = "Une erreur technique est survenue. Veuillez réessayer plus tard.";
            $type_message = "danger";
        }
    }
}

$titre_page = "Mot de passe oublié";
require_once 'includes/header.php';
?>

<div class="container">
    <div class="row justify-content-center mb-5 pb-5" style="margin-top: 50px;">
        <div class="col-lg-5 col-md-7">
            <div class="text-center mb-4">
                <h1 class="page-title-glass mb-3">Récupération</h1>
                <p class="text-muted">Retrouvez l'accès à votre compte</p>
            </div>

            <div class="card-glass shadow-lg border-0 overflow-hidden">
                <div class="card-body p-4 p-md-5">
                    <?php if (!empty($message)): ?>
                        <div class="alert alert-<?php echo htmlspecialchars($type_message, ENT_QUOTES, 'UTF-8'); ?> glass-alert text-center mb-4">
                            <?php echo $message; ?>
                        </div>
                    <?php endif; ?>

                    <form method="post" action="">
                        <?php echo cslmdb_csrf_input(); ?>
                        <div class="mb-4">
                            <label for="email" class="form-label text-accent text-uppercase fw-bold">Votre adresse e-mail</label>
                            <div class="input-group">
                                <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);">
                                    <i class="fas fa-envelope"></i>
                                </span>
                                <input type="email" class="form-control form-control-glass border-start-0 ps-0" id="email" name="email" value="<?php echo e($email); ?>" required placeholder="exemple@gmail.com">
                            </div>
                        </div>

                        <div class="d-grid mb-4">
                            <button type="submit" class="btn btn-accent btn-lg rounded-pill">
                                <i class="fas fa-paper-plane me-2"></i> Envoyer le lien
                            </button>
                        </div>
                    </form>
                </div>
                <div class="card-footer bg-transparent border-top border-secondary text-center py-3">
                    <a href="connexion.php" class="text-accent fw-bold text-decoration-none">
                        <i class="fas fa-arrow-left me-1"></i> Retour à la connexion
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<div style="height: 100px;"></div>

<?php
require_once 'includes/footer.php';
?>
