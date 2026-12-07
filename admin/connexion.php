<?php
/**
 * Page de connexion administrateur — CSLMDB
 */
require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/plateforme.php';
cslmdb_assurer_schema_phase1($mysqli);
session_start();

if (estAdmin()) {
    rediriger('index.php');
}

$email = '';
$erreur = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = nettoyer($_POST['email'] ?? '');
    $mot_de_passe = $_POST['mot_de_passe'] ?? '';

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $erreur = "Jeton de sécurité expiré. Veuillez réessayer.";
    } elseif ($email === '' || $mot_de_passe === '') {
        $erreur = "Tous les champs sont obligatoires.";
    } else {
        $rl = cslmdb_rate_limit_check($mysqli, 'login_admin', '', 8, 900);
        if (!$rl['ok']) {
            $erreur = "Trop de tentatives de connexion admin. Réessayez dans " . (int) ceil($rl['retry_after'] / 60) . " minute(s).";
        } else {
        try {
            $stmt = $mysqli->prepare("SELECT * FROM admins WHERE LOWER(email) = LOWER(?) LIMIT 1");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $admin = $stmt->get_result()->fetch_assoc();

            if ($admin && password_verify($mot_de_passe, $admin['mot_de_passe'])) {
                if ((int) ($admin['actif'] ?? 1) !== 1) {
                    $erreur = "Ce compte administrateur est désactivé.";
                } else {
                    cslmdb_rate_limit_reset($mysqli, 'login_admin', '');
                    session_regenerate_id(true);
                    $_SESSION['admin_id'] = (int) $admin['id'];
                    $_SESSION['role'] = 'admin';
                    $_SESSION['admin_role'] = !empty($admin['role_admin']) ? $admin['role_admin'] : 'super_admin';
                    $_SESSION['admin_commission_id'] = !empty($admin['commission_id']) ? (int) $admin['commission_id'] : null;
                    unset($_SESSION['utilisateur_id']);
                    cslmdb_log_audit($mysqli, 'admin_login', 'admins', (int) $admin['id'], 'Connexion au panneau admin (' . $_SESSION['admin_role'] . ')', 'admin', (int) $admin['id']);
                    rediriger('index.php');
                }
            } else {
                $erreur = "Email ou mot de passe incorrect.";
            }
        } catch (Throwable $e) {
            error_log('CSLMDB admin login error: ' . $e->getMessage());
            $erreur = "Erreur technique lors de la connexion. Veuillez réessayer.";
        }
        }
    }
}

$titre_page = "Connexion admin";
require_once '../includes/header.php';
?>
<div class="row justify-content-center">
    <div class="col-lg-5 col-md-7">
        <div class="card shadow-sm border-0 mt-5">
            <div class="card-header bg-primary text-white">
                <h1 class="h4 mb-0"><i class="fas fa-user-shield me-2"></i>Connexion administrateur</h1>
            </div>
            <div class="card-body p-4">
                <?php if ($erreur !== ''): ?>
                    <div class="alert alert-danger">
                        <?php echo e($erreur); ?>
                    </div>
                <?php endif; ?>
                <form method="post" action="">
                    <?php echo cslmdb_csrf_input(); ?>
                    <div class="mb-3">
                        <label for="email" class="form-label">Email administrateur</label>
                        <input type="email" class="form-control" id="email" name="email" value="<?php echo e($email); ?>" required>
                    </div>
                    <div class="mb-3">
                        <label for="mot_de_passe" class="form-label">Mot de passe</label>
                        <input type="password" class="form-control" id="mot_de_passe" name="mot_de_passe" required>
                    </div>
                    <div class="text-end mb-3">
                        <a href="../mot-de-passe-oublie.php" class="small text-decoration-none">Mot de passe oublié ?</a>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Connexion admin</button>
                </form>
            </div>
        </div>
    </div>
</div>
<?php require_once '../includes/footer.php'; ?>
