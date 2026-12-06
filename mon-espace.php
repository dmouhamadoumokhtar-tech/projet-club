<?php
// Page Mon espace - Espace personnel du membre (profil, sécurité & carte officielle CSLMDB)
require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/cartes_membres.php';

session_start();

if (!estConnecte()) {
    $_SESSION['message'] = "Vous devez être connecté pour accéder à votre espace membre.";
    $_SESSION['type_message'] = "error";
    rediriger('connexion.php');
}

cslmdb_assurer_schema_cartes($mysqli);

$utilisateur_id = (int) $_SESSION['utilisateur_id'];
$csrf_token = cslmdb_csrf_token();
$success = $error = '';

// Charger l'état actuel avant modification (notamment pour le profil et l'ancienne photo)
$stmtPrev = $mysqli->prepare("SELECT profile_type, photo, statut FROM membres WHERE id = ? LIMIT 1");
$stmtPrev->bind_param("i", $utilisateur_id);
$stmtPrev->execute();
$prevRow = $stmtPrev->get_result()->fetch_assoc();
$stmtPrev->close();
$prev_profile_type = cslmdb_normaliser_profile_type($prevRow['profile_type'] ?? 'eleve');

// 1. Gestion de la modification des infos (et de la photo personnelle)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['modifier_infos'])) {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $error = "Jeton de sécurité expiré. Veuillez réessayer.";
    } else {
        $email = nettoyer($_POST['email'] ?? '');
        $telephone = nettoyer($_POST['telephone'] ?? '');
        $classe = nettoyer($_POST['classe'] ?? '');
        $serie = nettoyer($_POST['serie'] ?? '');
        $profession = nettoyer($_POST['profession'] ?? '');

        if (!empty($email) && !estEmailValide($email)) {
            $error = "L'email n'est pas valide.";
        } elseif (!estTelephoneValide($telephone)) {
            $error = "Le téléphone n'est pas valide.";
        } elseif ($prev_profile_type === 'eleve' && (empty($classe) || empty($serie))) {
            $error = "Classe et série obligatoires.";
        } elseif ($prev_profile_type !== 'eleve' && ($profession === '' || mb_strlen($profession, 'UTF-8') < 2 || mb_strlen($profession, 'UTF-8') > 120)) {
            $error = ($prev_profile_type === 'professeur')
                ? "Veuillez indiquer votre profession (2 à 120 caractères)."
                : "Veuillez indiquer votre fonction ou profession (2 à 120 caractères).";
        } else {
            $photo_finale = $prevRow['photo'] ?? null;
            if (isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
                $up = cslmdb_enregistrer_photo_membre($_FILES['photo'], $photo_finale);
                if (!$up['ok']) {
                    $error = $up['erreur'];
                } else {
                    $photo_finale = $up['fichier'];
                }
            }

            if ($error === '') {
                $email_bdd = ($email !== '') ? $email : null;
                $tel_norm = normaliserTelephone($telephone);

                if ($prev_profile_type === 'eleve') {
                    $classe_bdd = cslmdb_normaliser_classe_pour_bdd($mysqli, $classe);
                    if ($classe_bdd === '') {
                        $error = "Classe sélectionnée invalide.";
                    } else {
                        try {
                            $stmt = $mysqli->prepare("UPDATE membres SET email=?, telephone=?, classe=?, serie=?, profession=NULL, photo=? WHERE id=?");
                            $stmt->bind_param("sssssi", $email_bdd, $tel_norm, $classe_bdd, $serie, $photo_finale, $utilisateur_id);
                            $stmt->execute();
                            $stmt->close();
                            $success = "Informations et photo mises à jour avec succès.";
                        } catch (Throwable $updErr) {
                            error_log('CSLMDB mon-espace update error: ' . $updErr->getMessage());
                            $error = "Erreur lors de la mise à jour (cet e-mail est peut-être déjà utilisé).";
                        }
                    }
                } else {
                    try {
                        $stmt = $mysqli->prepare("UPDATE membres SET email=?, telephone=?, classe=NULL, serie=NULL, profession=?, photo=? WHERE id=?");
                        $stmt->bind_param("ssssi", $email_bdd, $tel_norm, $profession, $photo_finale, $utilisateur_id);
                        $stmt->execute();
                        $stmt->close();
                        $success = "Informations et photo mises à jour avec succès.";
                    } catch (Throwable $updErr) {
                        error_log('CSLMDB mon-espace update error: ' . $updErr->getMessage());
                        $error = "Erreur lors de la mise à jour (cet e-mail est peut-être déjà utilisé).";
                    }
                }
            }
        }
    }
}

// 2. Gestion de la confidentialité photo sur la page de vérification QR
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['maj_confidentialite_carte'])) {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $error = "Jeton de sécurité expiré. Veuillez réessayer.";
    } else {
        $afficher_photo = isset($_POST['afficher_photo_publique']) ? 1 : 0;
        $stmtPriv = $mysqli->prepare("UPDATE cartes_membres SET afficher_photo_publique = ?, updated_at = NOW() WHERE membre_id = ?");
        $stmtPriv->bind_param("ii", $afficher_photo, $utilisateur_id);
        if ($stmtPriv->execute()) {
            $success = "Préférence d'affichage public de votre photo enregistrée.";
        } else {
            $error = "Impossible de mettre à jour cette préférence.";
        }
        $stmtPriv->close();
    }
}

// 3. Gestion du changement de mot de passe
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['changer_mdp'])) {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $error = "Jeton de sécurité expiré. Veuillez réessayer.";
    } else {
        $mdp_actuel = $_POST['mdp_actuel'] ?? '';
        $nouveau_mdp = $_POST['nouveau_mdp'] ?? '';
        $confirmer_mdp = $_POST['confirmer_mdp'] ?? '';
        $stmt = $mysqli->prepare("SELECT mot_de_passe FROM membres WHERE id = ?");
        $stmt->bind_param("i", $utilisateur_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!password_verify($mdp_actuel, $row['mot_de_passe'])) {
            $error = "Mot de passe actuel incorrect.";
        } elseif (strlen($nouveau_mdp) < 8) {
            $error = "Le nouveau mot de passe doit contenir au moins 8 caractères.";
        } elseif ($nouveau_mdp !== $confirmer_mdp) {
            $error = "Les mots de passe ne correspondent pas.";
        } else {
            $mdp_hash = password_hash($nouveau_mdp, PASSWORD_DEFAULT);
            $stmt = $mysqli->prepare("UPDATE membres SET mot_de_passe=? WHERE id=?");
            $stmt->bind_param("si", $mdp_hash, $utilisateur_id);
            if ($stmt->execute()) {
                $success = "Mot de passe modifié avec succès.";
            } else {
                $error = "Erreur lors du changement de mot de passe.";
            }
            $stmt->close();
        }
    }
}

// Récupérer les infos à jour du membre + sa carte officielle
$membre = cslmdb_obtenir_carte_par_membre($mysqli, $utilisateur_id);

// Si le membre était déjà validé avant la mise en place des cartes, émettre automatiquement sa carte (atomique & idempotent)
if ($membre && $membre['statut'] === 'valide' && empty($membre['carte_id'])) {
    cslmdb_valider_et_generer_carte($mysqli, $utilisateur_id, null, false);
    $membre = cslmdb_obtenir_carte_par_membre($mysqli, $utilisateur_id);
}

$a_une_carte = $membre && !empty($membre['carte_id']);
$statut_carte_info = $a_une_carte ? cslmdb_calculer_statut_effectif($membre) : null;
$payload_carte = $a_une_carte ? cslmdb_preparer_payload_carte($membre, '') : null;
$photo_profil_url = cslmdb_url_photo_membre($membre['photo'] ?? null, '') ?: 'assets/default-avatar.svg';
$onglet_initial = (isset($_GET['tab']) && in_array($_GET['tab'], ['carte', 'infos', 'security'], true))
    ? $_GET['tab']
    : ($a_une_carte ? 'carte' : 'infos');

$titre_page = "Mon espace";
require_once 'includes/header.php';
?>

<div class="container container-glass pt-5 pb-5">
    <div class="text-center mb-5">
        <h1 class="page-title-glass mb-3">Espace Membre</h1>
        <p class="text-muted">Consultez votre carte officielle CSLMDB, gérez votre profil et vos accès</p>
    </div>

    <div class="row g-4">
        <!-- Carte de Profil -->
        <div class="col-lg-4">
            <div class="card-glass h-100 position-relative animate__animated animate__fadeInLeft">
                <div class="card-body text-center">
                    <div class="position-relative d-inline-block mb-3">
                        <div class="rounded-circle border border-2 border-info p-1" style="width:128px;height:128px;">
                            <img src="<?php echo htmlspecialchars($photo_profil_url); ?>" onerror="this.src='assets/default-avatar.svg'" alt="Photo membre" class="rounded-circle w-100 h-100" style="object-fit:cover;object-position:center top;background:#0b2545;">
                        </div>
                        <?php if ($membre['statut'] === 'valide'): ?>
                            <span class="position-absolute bottom-0 end-0 bg-success border border-dark rounded-circle p-2" title="Membre Vérifié">
                                <span class="visually-hidden">Vérifié</span>
                            </span>
                        <?php else: ?>
                            <span class="position-absolute bottom-0 end-0 bg-warning border border-dark rounded-circle p-2" title="En attente">
                                <span class="visually-hidden">En attente</span>
                            </span>
                        <?php endif; ?>
                    </div>

                    <?php
                    $membre_profile_type = cslmdb_normaliser_profile_type($membre['profile_type'] ?? 'eleve');
                    $membre_badge_profil = cslmdb_badge_profile_type($membre_profile_type);
                    ?>
                    <h3 class="text-white mb-1"><?php echo htmlspecialchars($membre['prenom'] . ' ' . $membre['nom']); ?></h3>
                    <div class="mb-1">
                        <span class="badge bg-<?php echo htmlspecialchars($membre_badge_profil['bs_class']); ?>">
                            <i class="fas <?php echo htmlspecialchars($membre_badge_profil['icon']); ?> me-1"></i><?php echo htmlspecialchars($membre_badge_profil['label']); ?>
                        </span>
                    </div>
                    <p class="text-accent mb-2"><?php echo htmlspecialchars(cslmdb_resumer_profil_membre($membre)); ?></p>

                    <?php if ($a_une_carte): ?>
                        <div class="mb-3">
                            <span class="badge bg-dark border border-info text-accent font-monospace px-3 py-2 mb-2">
                                <?php echo htmlspecialchars($membre['numero_membre']); ?>
                            </span>
                            <div>
                                <span class="badge bg-<?php echo htmlspecialchars($statut_carte_info['bs_class']); ?>">
                                    <?php echo htmlspecialchars($statut_carte_info['label']); ?>
                                </span>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($membre['statut'] === 'en_attente'): ?>
                        <div class="alert glass-alert mb-3 text-start">
                            <div class="d-flex">
                                <div class="me-2"><i class="fas fa-exclamation-triangle text-warning"></i></div>
                                <div>
                                    <h6 class="alert-heading fs-6 fw-bold mb-1">Cotisation requise</h6>
                                    <p class="mb-0 small">Réglez <strong>500 FCFA</strong> au trésorier (76 865 96 18) pour activer votre compte et recevoir votre carte officielle.</p>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="d-grid gap-2 mt-3">
                        <?php if ($a_une_carte): ?>
                            <button type="button" id="btn-voir-ma-carte" class="btn btn-accent btn-sm rounded-pill">
                                <i class="fas fa-id-card me-2"></i>VOIR MA CARTE
                            </button>
                            <button type="button" id="btn-quick-pdf" class="btn btn-glass btn-sm rounded-pill">
                                <i class="fas fa-file-pdf me-2"></i>TÉLÉCHARGER EN PDF
                            </button>
                            <button type="button" id="btn-quick-png" class="btn btn-outline-info btn-sm rounded-pill">
                                <i class="fas fa-image me-2"></i>TÉLÉCHARGER EN IMAGE
                            </button>
                            <button type="button" id="btn-quick-print" class="btn btn-outline-light btn-sm rounded-pill">
                                <i class="fas fa-print me-2"></i>IMPRIMER MA CARTE
                            </button>
                        <?php endif; ?>
                        <a href="deconnexion.php" class="btn btn-outline-danger btn-sm rounded-pill mt-1">
                            <i class="fas fa-sign-out-alt me-2"></i>Se déconnecter
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <!-- Carte Officielle, Informations & Sécurité -->
        <div class="col-lg-8">
            <div class="card-glass mb-4 animate__animated animate__fadeInRight">
                <div class="card-body">
                    <?php if ($success): ?>
                        <div class="alert alert-success glass-alert d-flex align-items-center mb-4">
                            <i class="fas fa-check-circle me-3 fs-4"></i>
                            <div><?php echo htmlspecialchars($success); ?></div>
                        </div>
                    <?php elseif ($error): ?>
                        <div class="alert alert-danger glass-alert d-flex align-items-center mb-4 text-danger border-danger">
                            <i class="fas fa-exclamation-circle me-3 fs-4"></i>
                            <div><?php echo htmlspecialchars($error); ?></div>
                        </div>
                    <?php endif; ?>

                    <ul class="nav nav-pills nav-pills-glass mb-4" id="pills-tab" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link <?php echo ($onglet_initial === 'carte') ? 'active' : ''; ?>" id="pills-carte-tab" data-bs-toggle="pill" data-bs-target="#pills-carte" type="button" role="tab" aria-selected="<?php echo ($onglet_initial === 'carte') ? 'true' : 'false'; ?>">
                                <i class="fas fa-id-card me-2"></i>Ma Carte
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link <?php echo ($onglet_initial === 'infos') ? 'active' : ''; ?>" id="pills-infos-tab" data-bs-toggle="pill" data-bs-target="#pills-infos" type="button" role="tab" aria-selected="<?php echo ($onglet_initial === 'infos') ? 'true' : 'false'; ?>">
                                <i class="fas fa-user-edit me-2"></i>Mes Infos
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link <?php echo ($onglet_initial === 'security') ? 'active' : ''; ?>" id="pills-security-tab" data-bs-toggle="pill" data-bs-target="#pills-security" type="button" role="tab" aria-selected="<?php echo ($onglet_initial === 'security') ? 'true' : 'false'; ?>">
                                <i class="fas fa-shield-alt me-2"></i>Sécurité
                            </button>
                        </li>
                    </ul>

                    <div class="tab-content" id="pills-tabContent">

                        <!-- Onglet Ma Carte Officielle -->
                        <div class="tab-pane fade <?php echo ($onglet_initial === 'carte') ? 'show active' : ''; ?>" id="pills-carte" role="tabpanel">
                            <?php if ($a_une_carte): ?>
                                <?php if (!$statut_carte_info['valide']): ?>
                                    <div class="alert alert-warning glass-alert border-warning text-warning mb-4">
                                        <i class="fas fa-exclamation-triangle me-2"></i>
                                        <strong>Statut actuel : <?php echo htmlspecialchars($statut_carte_info['label']); ?>.</strong>
                                        <?php echo htmlspecialchars($statut_carte_info['description']); ?>
                                    </div>
                                <?php endif; ?>

                                <?php if (empty($membre['photo'])): ?>
                                    <div class="alert glass-alert mb-4 d-flex align-items-center justify-content-between flex-wrap gap-2">
                                        <div class="small">
                                            <i class="fas fa-camera me-2 text-accent"></i>
                                            Ajoutez votre photo personnelle dans l'onglet <strong>Mes Infos</strong> pour la faire apparaître sur votre carte officielle.
                                        </div>
                                        <button type="button" class="btn btn-sm btn-glass rounded-pill" onclick="document.getElementById('pills-infos-tab').click();">
                                            Ajouter ma photo
                                        </button>
                                    </div>
                                <?php endif; ?>

                                <!-- Rendu interactif Recto / Verso + Exports PDF / Image -->
                                <div id="cslmdb-member-card-container" class="py-2"></div>

                                <hr class="border-secondary opacity-25 my-4">

                                <form method="post" class="d-flex align-items-center justify-content-between flex-wrap gap-3">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" role="switch" id="afficher_photo_publique" name="afficher_photo_publique" value="1" <?php echo ((int) ($membre['afficher_photo_publique'] ?? 1) === 1) ? 'checked' : ''; ?>>
                                        <label class="form-check-label small text-muted" for="afficher_photo_publique">
                                            Autoriser l'affichage de ma photo lors d'une vérification publique via le QR code
                                        </label>
                                    </div>
                                    <button type="submit" name="maj_confidentialite_carte" class="btn btn-sm btn-glass rounded-pill px-3">
                                        <i class="fas fa-save me-1"></i>Enregistrer
                                    </button>
                                </form>
                            <?php else: ?>
                                <div class="text-center py-5">
                                    <img src="assets/logo-cslmdb.png" alt="Logo officiel CSLMDB" style="width:92px;height:92px;" class="mb-3">
                                    <h4 class="text-white mb-2">Votre carte officielle est en préparation</h4>
                                    <p class="text-muted mx-auto" style="max-width:460px;">
                                        Dès que l'administration aura validé votre inscription au Club Scientifique du Lycée Maba Diakhou Ba, votre carte numérique officielle avec numéro unique et QR code apparaîtra automatiquement ici.
                                    </p>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Onglet Infos -->
                        <div class="tab-pane fade <?php echo ($onglet_initial === 'infos') ? 'show active' : ''; ?>" id="pills-infos" role="tabpanel">
                            <form method="post" enctype="multipart/form-data">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                <div class="row g-3 mb-4">
                                    <div class="col-12">
                                        <label class="form-label text-accent small text-uppercase fw-bold">Photo personnelle (carte de membre)</label>
                                        <div class="d-flex align-items-center gap-3 flex-wrap">
                                            <img id="preview-photo-espace" src="<?php echo htmlspecialchars($photo_profil_url); ?>" onerror="this.src='assets/default-avatar.svg'" alt="Aperçu photo" class="rounded-3 border border-info" style="width:68px;height:82px;object-fit:cover;object-position:center top;background:#0b2545;">
                                            <div class="flex-grow-1">
                                                <input type="file" class="form-control form-control-glass" name="photo" id="input-photo-espace" accept="image/jpeg,image/png,image/webp">
                                                <div class="form-text text-muted small">JPG, PNG ou WEBP (4 Mo max). Utilisée directement sur votre carte officielle et dans le PDF.</div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label text-accent small text-uppercase fw-bold">Email</label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);"><i class="fas fa-envelope"></i></span>
                                            <input type="email" class="form-control form-control-glass border-start-0 ps-0" name="email" value="<?php echo htmlspecialchars($membre['email'] ?? ''); ?>">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label text-accent small text-uppercase fw-bold">Téléphone</label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);"><i class="fas fa-phone"></i></span>
                                            <input type="text" class="form-control form-control-glass border-start-0 ps-0" name="telephone" value="<?php echo htmlspecialchars($membre['telephone'] ?? ''); ?>" required>
                                        </div>
                                    </div>
                                    <?php if ($membre_profile_type === 'eleve'): ?>
                                    <div class="col-md-6">
                                        <label class="form-label text-accent small text-uppercase fw-bold">Classe</label>
                                        <?php $classe_actuelle = $membre['classe'] ?? ''; ?>
                                        <select class="form-select form-control-glass" name="classe" required>
                                            <option value="Seconde" <?php echo ($classe_actuelle === 'Seconde') ? 'selected' : ''; ?>>Seconde</option>
                                            <option value="Premiere" <?php echo ($classe_actuelle === 'Premiere' || $classe_actuelle === 'Première') ? 'selected' : ''; ?>>Première</option>
                                            <option value="Terminal" <?php echo ($classe_actuelle === 'Terminal' || $classe_actuelle === 'Terminale') ? 'selected' : ''; ?>>Terminale</option>
                                            <option value="Superieur" <?php echo ($classe_actuelle === 'Superieur' || $classe_actuelle === 'Supérieur') ? 'selected' : ''; ?>>Supérieur</option>
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label text-accent small text-uppercase fw-bold">Série</label>
                                        <select class="form-select form-control-glass" name="serie" required>
                                            <option value="S" <?php echo ($membre['serie'] == 'S') ? 'selected' : ''; ?>>S</option>
                                            <option value="S1" <?php echo ($membre['serie'] == 'S1') ? 'selected' : ''; ?>>S1</option>
                                            <option value="S2" <?php echo ($membre['serie'] == 'S2') ? 'selected' : ''; ?>>S2</option>
                                            <option value="Autre" <?php echo ($membre['serie'] == 'Autre') ? 'selected' : ''; ?>>Autre</option>
                                        </select>
                                    </div>
                                    <?php else: ?>
                                    <div class="col-12">
                                        <label class="form-label text-accent small text-uppercase fw-bold">
                                            <?php echo ($membre_profile_type === 'professeur') ? 'Profession' : 'Fonction ou profession'; ?>
                                        </label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);"><i class="fas fa-briefcase"></i></span>
                                            <input type="text" class="form-control form-control-glass border-start-0 ps-0" name="profession" maxlength="120" value="<?php echo htmlspecialchars($membre['profession'] ?? ''); ?>" required>
                                        </div>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <div class="text-end">
                                    <button type="submit" name="modifier_infos" class="btn btn-accent rounded-pill px-4"><i class="fas fa-save me-2"></i>Enregistrer</button>
                                </div>
                            </form>
                        </div>

                        <!-- Onglet Sécurité -->
                        <div class="tab-pane fade <?php echo ($onglet_initial === 'security') ? 'show active' : ''; ?>" id="pills-security" role="tabpanel">
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                <div class="mb-3">
                                    <label class="form-label text-accent small text-uppercase fw-bold">Mot de passe actuel</label>
                                    <input type="password" class="form-control form-control-glass" name="mdp_actuel" required>
                                </div>
                                <div class="row g-3 mb-4">
                                    <div class="col-md-6">
                                        <label class="form-label text-accent small text-uppercase fw-bold">Nouveau mot de passe</label>
                                        <input type="password" class="form-control form-control-glass" name="nouveau_mdp" required placeholder="Min. 8 caractères">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label text-accent small text-uppercase fw-bold">Confirmer</label>
                                        <input type="password" class="form-control form-control-glass" name="confirmer_mdp" required>
                                    </div>
                                </div>
                                <div class="text-end">
                                    <button type="submit" name="changer_mdp" class="btn btn-glass btn-sm rounded-pill px-4"><i class="fas fa-key me-2"></i>Mettre à jour</button>
                                </div>
                            </form>
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div style="height: 100px;"></div>

<script src="js/qrcode-gen.js"></script>
<script src="js/carte-membre.js?v=20261206"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const inputPhoto = document.getElementById('input-photo-espace');
    const previewPhoto = document.getElementById('preview-photo-espace');
    if (inputPhoto && previewPhoto) {
        inputPhoto.addEventListener('change', function() {
            const f = this.files && this.files[0];
            if (!f) return;
            if (f.size > 4 * 1024 * 1024) {
                alert('La photo ne doit pas dépasser 4 Mo.');
                this.value = '';
                return;
            }
            const reader = new FileReader();
            reader.onload = (ev) => { previewPhoto.src = ev.target.result; };
            reader.readAsDataURL(f);
        });
    }

    <?php if ($a_une_carte && $payload_carte): ?>
    const cardData = <?php echo json_encode($payload_carte, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const container = document.getElementById('cslmdb-member-card-container');
    if (container && window.CSLMDBCard) {
        window.CSLMDBCard.mount(container, cardData, { showDownloadButtons: true, showVerifyLink: true });
    }

    const btnVoir = document.getElementById('btn-voir-ma-carte');
    if (btnVoir) {
        btnVoir.addEventListener('click', function() {
            const tabBtn = document.getElementById('pills-carte-tab');
            if (tabBtn) tabBtn.click();
            if (container) container.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    }

    const btnQuickPdf = document.getElementById('btn-quick-pdf');
    if (btnQuickPdf) {
        btnQuickPdf.addEventListener('click', () => window.CSLMDBCard.downloadPDF(cardData));
    }

    const btnQuickPng = document.getElementById('btn-quick-png');
    if (btnQuickPng) {
        btnQuickPng.addEventListener('click', () => window.CSLMDBCard.downloadPNG(cardData));
    }

    const btnQuickPrint = document.getElementById('btn-quick-print');
    if (btnQuickPrint) {
        btnQuickPrint.addEventListener('click', () => window.CSLMDBCard.printCard(cardData));
    }
    <?php endif; ?>
});
</script>

<?php require_once 'includes/footer.php'; ?>
