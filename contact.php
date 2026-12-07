<?php
/**
 * Page de contact — CSLMDB
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';
require_once 'includes/config_mail.php';

cslmdb_assurer_schema_phase1($mysqli);
session_start();

$nom = '';
$email = '';
$objet = nettoyer($_GET['sujet'] ?? '');
$message = '';
$erreurs = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Champ pot-de-miel anti-spam invisible
    if (!empty($_POST['website'])) {
        $_SESSION['message'] = "Votre message a été envoyé avec succès. Nous vous répondrons dans les plus brefs délais.";
        $_SESSION['type_message'] = "success";
        rediriger('contact.php');
    }

    $nom = nettoyer($_POST['nom'] ?? '');
    $email = nettoyer($_POST['email'] ?? '');
    $objet = nettoyer($_POST['objet'] ?? '');
    $message = trim((string) ($_POST['message'] ?? ''));

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $erreurs['general'] = "Jeton de sécurité expiré. Veuillez réessayer.";
    } elseif (!($rl = cslmdb_rate_limit_check($mysqli, 'contact', '', 5, 900))['ok']) {
        $erreurs['general'] = "Trop de messages envoyés. Veuillez patienter " . (int) ceil($rl['retry_after'] / 60) . " minute(s).";
    }
    if ($nom === '') {
        $erreurs['nom'] = "Le nom est obligatoire.";
    }
    if ($email === '') {
        $erreurs['email'] = "L'e-mail est obligatoire.";
    } elseif (!estEmailValide($email)) {
        $erreurs['email'] = "L'adresse e-mail n'est pas valide.";
    }
    if ($objet === '') {
        $erreurs['objet'] = "L'objet est obligatoire.";
    }
    if ($message === '') {
        $erreurs['message'] = "Le message est obligatoire.";
    }

    if (empty($erreurs)) {
        try {
            $stmt = $mysqli->prepare("
                INSERT INTO messages_contact (nom, email, objet, message, lu, date_envoi)
                VALUES (?, ?, ?, ?, 0, NOW())
            ");
            $stmt->bind_param("ssss", $nom, $email, $objet, $message);
            $stmt->execute();

            $_SESSION['message'] = "Votre message a été envoyé avec succès. Nous vous répondrons dans les plus brefs délais.";
            $_SESSION['type_message'] = "success";
            rediriger('contact.php');
        } catch (Throwable $e) {
            error_log('CSLMDB contact insert error: ' . $e->getMessage());
            $erreurs['general'] = "Une erreur est survenue lors de l'envoi du message. Veuillez réessayer.";
        }
    }
}

$titre_page = "Contact";
require_once 'includes/header.php';
?>

<div class="container py-5" style="margin-top: 80px;">
    <h1 class="page-title-glass mb-5">Nous <span class="text-accent">Contacter</span></h1>

    <div class="row justify-content-center g-4">
        <div class="col-lg-5">
            <div class="card-glass h-100">
                <div class="mb-4 text-center">
                    <i class="fas fa-envelope-open-text text-accent" style="font-size: 3rem;"></i>
                </div>
                <h3 class="h4 text-white mb-4 text-center">Coordonnées</h3>
                <p class="text-secondary mb-4 text-center">Vous avez des questions sur nos activités ? Vous souhaitez en savoir plus sur le Club Scientifique ? N'hésitez pas à nous contacter !</p>

                <ul class="list-unstyled mb-0 px-3">
                    <li class="mb-4 d-flex align-items-center">
                        <div class="me-3 text-accent" style="font-size: 1.5rem; width: 40px; text-align: center;"><i class="fas fa-map-marker-alt"></i></div>
                        <div>
                            <strong class="text-white d-block">Adresse</strong>
                            <span class="text-secondary">Nioro du Rip / Kaolack</span>
                        </div>
                    </li>
                    <li class="mb-4 d-flex align-items-center">
                        <div class="me-3 text-accent" style="font-size: 1.5rem; width: 40px; text-align: center;"><i class="fas fa-envelope"></i></div>
                        <div style="min-width:0;">
                            <strong class="text-white d-block">Email</strong>
                            <a href="mailto:<?php echo htmlspecialchars(CLUB_CONTACT_EMAIL, ENT_QUOTES, 'UTF-8'); ?>" class="text-secondary text-decoration-none" style="word-break: break-all;">
                                <?php echo htmlspecialchars(CLUB_CONTACT_EMAIL, ENT_QUOTES, 'UTF-8'); ?>
                            </a>
                        </div>
                    </li>
                    <li class="d-flex align-items-center">
                        <div class="me-3 text-accent" style="font-size: 1.5rem; width: 40px; text-align: center;"><i class="fas fa-phone"></i></div>
                        <div>
                            <strong class="text-white d-block">Téléphone</strong>
                            <a href="tel:+221775889711" class="text-secondary text-decoration-none">+221 77 588 97 11</a>
                        </div>
                    </li>
                </ul>
            </div>
        </div>

        <div class="col-lg-7">
            <div class="card-glass h-100">
                <h3 class="h4 text-white mb-4"><i class="fas fa-paper-plane me-2 text-accent"></i>Envoyer un message</h3>

                <?php if (isset($erreurs['general'])): ?>
                    <div class="alert alert-danger"><?php echo e($erreurs['general']); ?></div>
                <?php endif; ?>

                <form method="post" action="">
                    <?php echo cslmdb_csrf_input(); ?>
                    <div style="position:absolute;left:-9999px;" aria-hidden="true">
                        <label for="website">Site web</label>
                        <input type="text" id="website" name="website" tabindex="-1" autocomplete="off">
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="nom" class="form-label text-accent text-uppercase fw-bold">Nom complet *</label>
                            <input type="text" class="form-control form-control-glass <?php echo isset($erreurs['nom']) ? 'is-invalid' : ''; ?>" id="nom" name="nom" value="<?php echo e($nom); ?>" required placeholder="Votre nom">
                            <div class="invalid-feedback"><?php echo isset($erreurs['nom']) ? e($erreurs['nom']) : ''; ?></div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="email" class="form-label text-accent text-uppercase fw-bold">Email *</label>
                            <input type="email" class="form-control form-control-glass <?php echo isset($erreurs['email']) ? 'is-invalid' : ''; ?>" id="email" name="email" value="<?php echo e($email); ?>" required placeholder="votre@email.com">
                            <div class="invalid-feedback"><?php echo isset($erreurs['email']) ? e($erreurs['email']) : ''; ?></div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="objet" class="form-label text-accent text-uppercase fw-bold">Objet *</label>
                        <input type="text" class="form-control form-control-glass <?php echo isset($erreurs['objet']) ? 'is-invalid' : ''; ?>" id="objet" name="objet" value="<?php echo e($objet); ?>" required placeholder="Sujet de votre message">
                        <div class="invalid-feedback"><?php echo isset($erreurs['objet']) ? e($erreurs['objet']) : ''; ?></div>
                    </div>
                    <div class="mb-3">
                        <label for="message" class="form-label text-accent text-uppercase fw-bold">Message *</label>
                        <textarea class="form-control form-control-glass <?php echo isset($erreurs['message']) ? 'is-invalid' : ''; ?>" id="message" name="message" rows="5" required placeholder="Votre message ici..."><?php echo e($message); ?></textarea>
                        <div class="invalid-feedback"><?php echo isset($erreurs['message']) ? e($erreurs['message']) : ''; ?></div>
                    </div>
                    <p class="text-secondary small mb-4">* Champs obligatoires</p>
                    <div class="d-grid">
                        <button type="submit" class="btn btn-accent btn-lg">Envoyer le message</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
