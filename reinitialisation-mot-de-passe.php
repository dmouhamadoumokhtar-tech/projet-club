<?php
/**
 * Page de réinitialisation de mot de passe — CSLMDB
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';

session_start();

$token = trim((string) ($_POST['token'] ?? $_GET['token'] ?? ''));
$erreur = '';
$succes = '';
$token_valide = false;
$email_associe = '';
$est_compte_admin = false;

// Vérification du token (supporte le nouveau stockage SHA-256 ainsi que les anciens jetons en clair)
if ($token === '' || !preg_match('/^[a-f0-9]{32,128}$/i', $token)) {
    $erreur = "Jeton de réinitialisation manquant ou invalide.";
} else {
    try {
        $token_hash = hash('sha256', $token);
        $stmt = $mysqli->prepare("SELECT email, token, created_at FROM password_resets WHERE token = ? OR token = ? ORDER BY created_at DESC LIMIT 1");
        $stmt->bind_param("ss", $token_hash, $token);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($row = $result->fetch_assoc()) {
            $date_creation = strtotime($row['created_at']);
            $age = time() - $date_creation;

            // Validité de 24 heures (86400 secondes)
            if ($date_creation !== false && $age >= -300 && $age < 86400) {
                $token_valide = true;
                $email_associe = $row['email'];
            } else {
                // Nettoyer le jeton expiré
                $del = $mysqli->prepare("DELETE FROM password_resets WHERE token = ?");
                $del->bind_param("s", $row['token']);
                $del->execute();
                $erreur = "Le lien de réinitialisation a expiré. Veuillez refaire une demande.";
            }
        } else {
            $erreur = "Jeton de réinitialisation invalide ou déjà utilisé.";
        }
    } catch (Throwable $e) {
        error_log('CSLMDB reset token lookup error: ' . $e->getMessage());
        $erreur = "Impossible de vérifier le lien pour le moment. Veuillez réessayer.";
    }
}

// Traitement du formulaire
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $token_valide) {
    $nouveau_mdp = $_POST['nouveau_mdp'] ?? '';
    $confirmer_mdp = $_POST['confirmer_mdp'] ?? '';

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $erreur = "Jeton de sécurité expiré. Veuillez recharger la page et réessayer.";
    } elseif (strlen($nouveau_mdp) < 8) {
        $erreur = "Le mot de passe doit contenir au moins 8 caractères.";
    } elseif ($nouveau_mdp !== $confirmer_mdp) {
        $erreur = "Les mots de passe ne correspondent pas.";
    } else {
        try {
            $mdp_hash = password_hash($nouveau_mdp, PASSWORD_DEFAULT);
            $update_ok = false;

            // Mise à jour Admins (si présent)
            $stmt = $mysqli->prepare("UPDATE admins SET mot_de_passe = ? WHERE LOWER(email) = LOWER(?)");
            $stmt->bind_param("ss", $mdp_hash, $email_associe);
            $stmt->execute();
            if ($stmt->affected_rows > 0) {
                $update_ok = true;
                $est_compte_admin = true;
            }

            // Mise à jour Membres (si présent)
            $stmt = $mysqli->prepare("UPDATE membres SET mot_de_passe = ? WHERE LOWER(email) = LOWER(?)");
            $stmt->bind_param("ss", $mdp_hash, $email_associe);
            $stmt->execute();
            if ($stmt->affected_rows > 0) {
                $update_ok = true;
            }

            if ($update_ok) {
                // Invalider immédiatement tous les jetons de réinitialisation pour cet e-mail
                $stmt = $mysqli->prepare("DELETE FROM password_resets WHERE LOWER(email) = LOWER(?)");
                $stmt->bind_param("s", $email_associe);
                $stmt->execute();

                $succes = "Votre mot de passe a été réinitialisé avec succès !";
                $token_valide = false;
            } else {
                $erreur = "Impossible de mettre à jour le compte : aucun compte associé à cette adresse e-mail.";
            }
        } catch (Throwable $e) {
            error_log('CSLMDB reset password update error: ' . $e->getMessage());
            $erreur = "Une erreur technique est survenue lors de la mise à jour du mot de passe.";
        }
    }
}

$titre_page = "Nouveau mot de passe";
require_once 'includes/header.php';
?>

<div class="container">
    <div class="row justify-content-center mb-5 pb-5" style="margin-top: 50px;">
        <div class="col-lg-5 col-md-7">
            <div class="text-center mb-4">
                <h1 class="page-title-glass mb-3">Sécurité</h1>
                <p class="text-muted">Définissez votre nouveau mot de passe</p>
            </div>

            <div class="card-glass shadow-lg border-0 overflow-hidden">
                <div class="card-body p-4 p-md-5">
                    <?php if (!empty($erreur)): ?>
                        <div class="alert alert-danger glass-alert text-center mb-4">
                            <i class="fas fa-exclamation-triangle me-2"></i><?php echo e($erreur); ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($succes)): ?>
                        <div class="alert alert-success glass-alert text-center mb-4">
                            <i class="fas fa-check-circle me-2"></i><?php echo e($succes); ?>
                        </div>
                        <div class="d-grid gap-2">
                            <?php if ($est_compte_admin): ?>
                                <a href="admin/connexion.php" class="btn btn-accent btn-lg rounded-pill">
                                    <i class="fas fa-user-shield me-2"></i> Connexion administrateur
                                </a>
                            <?php endif; ?>
                            <a href="connexion.php" class="btn <?php echo $est_compte_admin ? 'btn-glass' : 'btn-accent'; ?> btn-lg rounded-pill">
                                <i class="fas fa-sign-in-alt me-2"></i> Connexion membre
                            </a>
                        </div>
                    <?php endif; ?>

                    <?php if ($token_valide && empty($succes)): ?>
                    <form method="post" action="?token=<?php echo urlencode($token); ?>">
                        <?php echo cslmdb_csrf_input(); ?>
                        <input type="hidden" name="token" value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>">

                        <div class="mb-4">
                            <label for="nouveau_mdp" class="form-label text-accent text-uppercase fw-bold">Nouveau mot de passe</label>
                            <div class="input-group">
                                <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);">
                                    <i class="fas fa-key"></i>
                                </span>
                                <input type="password" class="form-control form-control-glass border-start-0 ps-0" id="nouveau_mdp" name="nouveau_mdp" minlength="8" required placeholder="Minimum 8 caractères">
                            </div>
                        </div>

                        <div class="mb-5">
                            <label for="confirmer_mdp" class="form-label text-accent text-uppercase fw-bold">Confirmer le mot de passe</label>
                            <div class="input-group">
                                <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);">
                                    <i class="fas fa-lock"></i>
                                </span>
                                <input type="password" class="form-control form-control-glass border-start-0 ps-0" id="confirmer_mdp" name="confirmer_mdp" minlength="8" required placeholder="Répéter le mot de passe">
                            </div>
                        </div>

                        <div class="d-grid mb-4">
                            <button type="submit" class="btn btn-accent btn-lg rounded-pill">
                                <i class="fas fa-save me-2"></i> Enregistrer
                            </button>
                        </div>
                    </form>
                    <?php endif; ?>

                    <?php if (!$token_valide && empty($succes)): ?>
                        <div class="text-center mt-3">
                            <a href="mot-de-passe-oublie.php" class="text-accent fw-bold text-decoration-none">Refaire une demande</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<div style="height: 100px;"></div>

<?php
require_once 'includes/footer.php';
?>
