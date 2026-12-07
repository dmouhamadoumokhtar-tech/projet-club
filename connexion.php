<?php
/**
 * Page de connexion membre — CSLMDB
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
session_start();

$redirect_demande = trim((string) ($_POST['redirect'] ?? $_GET['redirect'] ?? ''));
$redirect_valide = '';
if (in_array($redirect_demande, ['annuaire.php', 'mon-espace.php', 'organisation.php', 'passeport-scientifique.php', 'equipes.php', 'defis-senegal.php', 'projets.php', 'academy.php', 'challenges.php', 'agenda.php', 'forum.php', 'mentorat.php', 'media.php', 'bibliotheque.php', 'impact.php', 'palmares.php', 'partenaires.php', 'pointage-agent.php'], true)
    || preg_match('/^(commission|projets|defis-senegal|academy|challenges|forum|media|pointage-agent|verification-membre)\.(php)\?(slug|id|cat|seance|token)=[a-z0-9-]+$/i', $redirect_demande)) {
    $redirect_valide = $redirect_demande;
}

if (estConnecte()) {
    if ($redirect_valide !== '') {
        rediriger($redirect_valide);
    }
    rediriger(estAdmin() ? 'admin/index.php' : 'mon-espace.php');
}

$identifiant = '';
$erreur = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifiant = nettoyer($_POST['identifiant'] ?? '');
    $mot_de_passe = $_POST['mot_de_passe'] ?? '';

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $erreur = "Jeton de sécurité expiré. Veuillez réessayer.";
    } elseif ($identifiant === '' || $mot_de_passe === '') {
        $erreur = "Tous les champs sont obligatoires.";
    } else {
        $rl = cslmdb_rate_limit_check($mysqli, 'login_membre', '', 10, 900);
        if (!$rl['ok']) {
            $erreur = "Trop de tentatives de connexion. Veuillez patienter " . (int) ceil($rl['retry_after'] / 60) . " minute(s).";
        } else {
        try {
            $tel_norm = normaliserTelephone($identifiant);
            $stmt = $mysqli->prepare("
                SELECT * FROM membres
                WHERE LOWER(email) = LOWER(?)
                   OR REPLACE(REPLACE(REPLACE(REPLACE(telephone, ' ', ''), '-', ''), '+221', ''), '.', '') = ?
                LIMIT 1
            ");
            $stmt->bind_param("ss", $identifiant, $tel_norm);
            $stmt->execute();
            $membre = $stmt->get_result()->fetch_assoc();

            if ($membre && password_verify($mot_de_passe, $membre['mot_de_passe'])) {
                cslmdb_rate_limit_reset($mysqli, 'login_membre', '');
                session_regenerate_id(true);
                $_SESSION['utilisateur_id'] = (int) $membre['id'];
                $_SESSION['role'] = 'membre';
                unset($_SESSION['admin_id']);
                rediriger($redirect_valide !== '' ? $redirect_valide : 'mon-espace.php');
            } else {
                $erreur = "Identifiant ou mot de passe incorrect.";
            }
        } catch (Throwable $e) {
            error_log('CSLMDB login error: ' . $e->getMessage());
            $erreur = "Une erreur technique est survenue. Veuillez réessayer.";
        }
        }
    }
}

$titre_page = "Connexion";
require_once 'includes/header.php';
?>

<div class="container">
    <div class="row justify-content-center mb-5 pb-5" style="margin-top: 50px;">
        <div class="col-lg-5 col-md-7">
            <div class="text-center mb-4">
                <h1 class="page-title-glass mb-3">Connexion</h1>
                <p class="text-muted">Accédez à votre espace scientifique</p>
            </div>

            <div class="card-glass shadow-lg border-0 overflow-hidden">
                <div class="card-body p-4 p-md-5">
                    <?php if ($erreur !== ''): ?>
                        <div class="alert alert-danger glass-alert text-center mb-4">
                            <i class="fas fa-exclamation-circle me-2"></i><?php echo e($erreur); ?>
                        </div>
                    <?php endif; ?>

                    <form method="post" action="">
                        <?php echo cslmdb_csrf_input(); ?>
                        <?php if ($redirect_valide !== ''): ?>
                            <input type="hidden" name="redirect" value="<?php echo e($redirect_valide); ?>">
                        <?php endif; ?>
                        <div class="mb-4">
                            <label for="identifiant" class="form-label text-accent text-uppercase fw-bold">Email ou Téléphone</label>
                            <div class="input-group">
                                <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);">
                                    <i class="fas fa-user-astronaut"></i>
                                </span>
                                <input type="text" class="form-control form-control-glass border-start-0 ps-0" id="identifiant" name="identifiant" value="<?php echo e($identifiant); ?>" required placeholder="Votre e-mail ou téléphone">
                            </div>
                        </div>

                        <div class="mb-5">
                            <label for="mot_de_passe" class="form-label text-accent text-uppercase fw-bold">Mot de passe</label>
                            <div class="input-group">
                                <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);">
                                    <i class="fas fa-key"></i>
                                </span>
                                <input type="password" class="form-control form-control-glass border-start-0 ps-0" id="mot_de_passe" name="mot_de_passe" required placeholder="••••••••">
                            </div>
                            <div class="text-end mt-2">
                                <a href="mot-de-passe-oublie.php" class="small text-muted text-decoration-none">Mot de passe oublié ?</a>
                            </div>
                        </div>

                        <div class="d-grid mb-4">
                            <button type="submit" class="btn btn-accent btn-lg rounded-pill">
                                <i class="fas fa-sign-in-alt me-2"></i> Se connecter
                            </button>
                        </div>
                    </form>
                </div>
                <div class="card-footer bg-transparent border-top border-secondary text-center py-3">
                    <p class="mb-0 text-white">Pas encore membre ? <a href="devenir-membre.php" class="text-accent fw-bold text-decoration-none">Rejoignez la mission</a></p>
                </div>
            </div>
        </div>
    </div>
</div>

<div style="height: 100px;"></div>

<?php
require_once 'includes/footer.php';
?>
