<?php
// Page Mon espace - Espace personnel du membre (profil, sécurité & carte officielle CSLMDB)
require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/cartes_membres.php';
require_once 'includes/plateforme.php';

session_start();

if (!estConnecte()) {
    $_SESSION['message'] = "Vous devez être connecté pour accéder à votre espace membre.";
    $_SESSION['type_message'] = "error";
    rediriger('connexion.php');
}

cslmdb_assurer_schema_cartes($mysqli);
cslmdb_assurer_schema_phase1($mysqli);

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

$onglet_force = '';

// 3. Préférences de confidentialité dans l'annuaire des membres
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['maj_visibilite_annuaire'])) {
    $onglet_force = 'alumni';
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $error = "Jeton de sécurité expiré. Veuillez réessayer.";
    } else {
        $aff_annuaire   = isset($_POST['afficher_dans_annuaire']) ? 1 : 0;
        $aff_photo      = isset($_POST['afficher_photo_annuaire']) ? 1 : 0;
        $aff_classe     = isset($_POST['afficher_classe_annuaire']) ? 1 : 0;
        $aff_commission = isset($_POST['afficher_commission_annuaire']) ? 1 : 0;

        $stmtVis = $mysqli->prepare("
            UPDATE membres
            SET afficher_dans_annuaire = ?, afficher_photo_annuaire = ?, afficher_classe_annuaire = ?, afficher_commission_annuaire = ?
            WHERE id = ?
        ");
        $stmtVis->bind_param("iiiii", $aff_annuaire, $aff_photo, $aff_classe, $aff_commission, $utilisateur_id);
        if ($stmtVis->execute()) {
            $success = "Vos préférences de visibilité dans l'annuaire ont été enregistrées.";
            cslmdb_log_audit($mysqli, 'annuaire_visibilite_membre', 'membre', $utilisateur_id, "annuaire=$aff_annuaire", 'membre', $utilisateur_id);
        } else {
            $error = "Impossible de mettre à jour vos préférences pour le moment.";
        }
        $stmtVis->close();
    }
}

// 4. Demande ou mise à jour du profil Alumni
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['enregistrer_profil_alumni'])) {
    $onglet_force = 'alumni';
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $error = "Jeton de sécurité expiré. Veuillez réessayer.";
    } else {
        $stmtEx = $mysqli->prepare("SELECT id, photo, statut, edit_token FROM alumni_profiles WHERE membre_id = ? ORDER BY id DESC LIMIT 1");
        $stmtEx->bind_param("i", $utilisateur_id);
        $stmtEx->execute();
        $exAlumni = $stmtEx->get_result()->fetch_assoc();
        $stmtEx->close();

        $stmtMInfo = $mysqli->prepare("SELECT prenom, nom, email, telephone, photo FROM membres WHERE id = ? LIMIT 1");
        $stmtMInfo->bind_param("i", $utilisateur_id);
        $stmtMInfo->execute();
        $mInfo = $stmtMInfo->get_result()->fetch_assoc() ?: [];
        $stmtMInfo->close();

        $promotion          = nettoyer($_POST['alumni_promotion'] ?? '');
        $annee_adhesion_raw = trim((string) ($_POST['alumni_annee_adhesion'] ?? ''));
        $annee_adhesion_val = ($annee_adhesion_raw !== '' && ctype_digit($annee_adhesion_raw)) ? (int) $annee_adhesion_raw : null;
        $ancienne_fonction  = nettoyer($_POST['alumni_ancienne_fonction'] ?? '');
        $parcours           = trim((string) ($_POST['alumni_parcours'] ?? ''));
        $etablissement      = nettoyer($_POST['alumni_etablissement'] ?? '');
        $profession         = nettoyer($_POST['alumni_profession'] ?? '');
        $realisations       = trim((string) ($_POST['alumni_realisations'] ?? ''));
        $temoignage         = trim((string) ($_POST['alumni_temoignage'] ?? ''));

        $aff_etab     = isset($_POST['alumni_afficher_etablissement']) ? 1 : 0;
        $aff_prof     = isset($_POST['alumni_afficher_profession']) ? 1 : 0;
        $aff_parcours = isset($_POST['alumni_afficher_parcours']) ? 1 : 0;
        $aff_photo    = isset($_POST['alumni_afficher_photo']) ? 1 : 0;

        if ($promotion === '' || mb_strlen($promotion, 'UTF-8') < 2 || mb_strlen($promotion, 'UTF-8') > 30) {
            $error = "Veuillez indiquer votre promotion ou année de départ (2 à 30 caractères).";
        } elseif ($annee_adhesion_val !== null && ($annee_adhesion_val < 1990 || $annee_adhesion_val > (int) date('Y') + 1)) {
            $error = "L'année d'adhésion saisie n'est pas valide.";
        } else {
            $photo_alumni = $exAlumni['photo'] ?? ($mInfo['photo'] ?? null);
            if (isset($_FILES['alumni_photo']) && $_FILES['alumni_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
                $upAl = cslmdb_enregistrer_image_plateforme($_FILES['alumni_photo'], 'alumni', 'alumni', $exAlumni['photo'] ?? null);
                if (!$upAl['ok']) {
                    $error = $upAl['erreur'];
                } else {
                    $photo_alumni = $upAl['fichier'];
                }
            }

            if ($error === '' && empty($photo_alumni)) {
                $error = "Une photo de profil est obligatoire pour votre fiche Alumni.";
            }

            if ($error === '') {
                if ($exAlumni) {
                    $nouveau_statut = ($exAlumni['statut'] === 'refuse') ? 'en_attente' : $exAlumni['statut'];
                    $token_alumni = !empty($exAlumni['edit_token']) ? $exAlumni['edit_token'] : bin2hex(random_bytes(24));
                    $stmtUpAl = $mysqli->prepare("
                        UPDATE alumni_profiles
                        SET promotion = ?, annee_adhesion = ?, ancienne_fonction = ?, parcours_academique = ?,
                            etablissement_actuel = ?, profession = ?, realisations = ?, temoignage = ?,
                            photo = ?, afficher_etablissement = ?, afficher_profession = ?, afficher_parcours = ?, afficher_photo = ?,
                            statut = ?, edit_token = ?
                        WHERE id = ? AND membre_id = ?
                    ");
                    $stmtUpAl->bind_param(
                        "sisssssssiiiissii",
                        $promotion,
                        $annee_adhesion_val,
                        $ancienne_fonction,
                        $parcours,
                        $etablissement,
                        $profession,
                        $realisations,
                        $temoignage,
                        $photo_alumni,
                        $aff_etab,
                        $aff_prof,
                        $aff_parcours,
                        $aff_photo,
                        $nouveau_statut,
                        $token_alumni,
                        $exAlumni['id'],
                        $utilisateur_id
                    );
                    if ($stmtUpAl->execute()) {
                        $success = ($nouveau_statut === 'valide')
                            ? "Votre profil Alumni a été mis à jour."
                            : "Votre demande de profil Alumni a été mise à jour et est en attente de validation.";
                        cslmdb_log_audit($mysqli, 'alumni_profil_maj', 'alumni', (int) $exAlumni['id'], "promo=$promotion", 'membre', $utilisateur_id);
                    } else {
                        $error = "Erreur lors de l'enregistrement du profil Alumni.";
                    }
                    $stmtUpAl->close();
                } else {
                    $token_alumni = bin2hex(random_bytes(24));
                    $p_prenom = (string) ($mInfo['prenom'] ?? '');
                    $p_nom    = (string) ($mInfo['nom'] ?? '');
                    $p_email  = $mInfo['email'] ?? null;
                    $p_tel    = $mInfo['telephone'] ?? null;
                    $stmtInAl = $mysqli->prepare("
                        INSERT INTO alumni_profiles
                        (membre_id, prenom, nom, email, telephone, photo, promotion, annee_adhesion, ancienne_fonction,
                         parcours_academique, etablissement_actuel, profession, realisations, temoignage,
                         afficher_etablissement, afficher_profession, afficher_parcours, afficher_photo, statut, edit_token)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'en_attente', ?)
                    ");
                    $stmtInAl->bind_param(
                        "issssssissssssiiiis",
                        $utilisateur_id,
                        $p_prenom,
                        $p_nom,
                        $p_email,
                        $p_tel,
                        $photo_alumni,
                        $promotion,
                        $annee_adhesion_val,
                        $ancienne_fonction,
                        $parcours,
                        $etablissement,
                        $profession,
                        $realisations,
                        $temoignage,
                        $aff_etab,
                        $aff_prof,
                        $aff_parcours,
                        $aff_photo,
                        $token_alumni
                    );
                    if ($stmtInAl->execute()) {
                        $new_alumni_id = (int) $stmtInAl->insert_id;
                        $success = "Votre demande d'inscription à l'annuaire Alumni a été envoyée pour validation par l'administration.";
                        cslmdb_log_audit($mysqli, 'alumni_profil_soumis', 'alumni', $new_alumni_id, "promo=$promotion", 'membre', $utilisateur_id);
                    } else {
                        $error = "Impossible d'envoyer votre demande Alumni pour le moment.";
                    }
                    $stmtInAl->close();
                }
            }
        }
    }
}

// Récupérer les infos à jour du membre + sa carte officielle
$membre = cslmdb_obtenir_carte_par_membre($mysqli, $utilisateur_id);

// Charger les infos Phase 1 (annuaire, commission, alumni)
$membre_phase1 = [
    'est_alumni' => 0,
    'commission_id' => null,
    'commission_nom' => '',
    'fonction_club' => '',
    'promotion' => '',
    'annee_adhesion' => null,
    'afficher_dans_annuaire' => 1,
    'afficher_photo_annuaire' => 1,
    'afficher_classe_annuaire' => 1,
    'afficher_commission_annuaire' => 1,
];
try {
    $stmtP1 = $mysqli->prepare("
        SELECT m.est_alumni, m.commission_id, m.fonction_club, m.promotion, m.annee_adhesion,
               m.afficher_dans_annuaire, m.afficher_photo_annuaire, m.afficher_classe_annuaire, m.afficher_commission_annuaire,
               c.nom AS commission_nom
        FROM membres m
        LEFT JOIN commissions c ON c.id = m.commission_id
        WHERE m.id = ?
        LIMIT 1
    ");
    $stmtP1->bind_param("i", $utilisateur_id);
    $stmtP1->execute();
    if ($rowP1 = $stmtP1->get_result()->fetch_assoc()) {
        $membre_phase1 = array_merge($membre_phase1, $rowP1);
    }
    $stmtP1->close();
} catch (Throwable $e) {
    error_log('CSLMDB mon-espace phase1 load warning: ' . $e->getMessage());
}

$alumni_profil = null;
try {
    $stmtAl = $mysqli->prepare("SELECT * FROM alumni_profiles WHERE membre_id = ? ORDER BY id DESC LIMIT 1");
    $stmtAl->bind_param("i", $utilisateur_id);
    $stmtAl->execute();
    $alumni_profil = $stmtAl->get_result()->fetch_assoc();
    $stmtAl->close();
} catch (Throwable $e) {
    error_log('CSLMDB mon-espace alumni load warning: ' . $e->getMessage());
}

// Si le membre était déjà validé avant la mise en place des cartes, émettre automatiquement sa carte (atomique & idempotent)
if ($membre && $membre['statut'] === 'valide' && empty($membre['carte_id'])) {
    cslmdb_valider_et_generer_carte($mysqli, $utilisateur_id, null, false);
    $membre = cslmdb_obtenir_carte_par_membre($mysqli, $utilisateur_id);
}

$a_une_carte = $membre && !empty($membre['carte_id']);
$statut_carte_info = $a_une_carte ? cslmdb_calculer_statut_effectif($membre) : null;
$payload_carte = $a_une_carte ? cslmdb_preparer_payload_carte($membre, '') : null;
$photo_profil_url = cslmdb_url_photo_membre($membre['photo'] ?? null, '') ?: 'assets/default-avatar.svg';
$onglet_initial = ($onglet_force !== '')
    ? $onglet_force
    : ((isset($_GET['tab']) && in_array($_GET['tab'], ['carte', 'infos', 'security', 'alumni'], true))
        ? $_GET['tab']
        : ($a_une_carte ? 'carte' : 'infos'));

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
                                    <p class="mb-0 small">Réglez <strong>500 FCFA</strong> au trésorier (75 642 91 13 / 78 244 01 70) pour activer votre compte et recevoir votre carte officielle.</p>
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
                        <li class="nav-item" role="presentation">
                            <button class="nav-link <?php echo ($onglet_initial === 'alumni') ? 'active' : ''; ?>" id="pills-alumni-tab" data-bs-toggle="pill" data-bs-target="#pills-alumni" type="button" role="tab" aria-selected="<?php echo ($onglet_initial === 'alumni') ? 'true' : 'false'; ?>">
                                <i class="fas fa-graduation-cap me-2"></i>Annuaire &amp; Alumni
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

                        <!-- Onglet Annuaire & Profil Alumni -->
                        <div class="tab-pane fade <?php echo ($onglet_initial === 'alumni') ? 'show active' : ''; ?>" id="pills-alumni" role="tabpanel">
                            <div class="mb-4 p-3 rounded border border-info border-opacity-25 bg-dark bg-opacity-50">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                    <div>
                                        <h5 class="text-white mb-1"><i class="fas fa-address-book text-accent me-2"></i>Visibilité dans l'Annuaire</h5>
                                        <small class="text-muted">Votre téléphone et votre email ne sont jamais publiés dans l'annuaire public.</small>
                                    </div>
                                    <a href="annuaire.php" class="btn btn-glass btn-sm rounded-pill px-3"><i class="fas fa-external-link-alt me-1"></i>Voir l'annuaire</a>
                                </div>

                                <?php if (!empty($membre_phase1['commission_nom']) || !empty($membre_phase1['fonction_club']) || !empty($membre_phase1['promotion'])): ?>
                                    <div class="small text-light mb-3">
                                        <?php if (!empty($membre_phase1['commission_nom'])): ?>
                                            <span class="badge bg-dark border border-info text-accent me-2"><i class="fas fa-sitemap me-1"></i><?php echo htmlspecialchars($membre_phase1['commission_nom']); ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($membre_phase1['fonction_club'])): ?>
                                            <span class="badge bg-info bg-opacity-25 text-info me-2"><?php echo htmlspecialchars($membre_phase1['fonction_club']); ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($membre_phase1['promotion'])): ?>
                                            <span class="badge bg-secondary">Promo <?php echo htmlspecialchars($membre_phase1['promotion']); ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>

                                <form method="post" action="mon-espace.php?tab=alumni">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                    <div class="row g-2 mb-3">
                                        <div class="col-md-6">
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" name="afficher_dans_annuaire" id="sw_annuaire" value="1" <?php echo ((int) ($membre_phase1['afficher_dans_annuaire'] ?? 1) === 1) ? 'checked' : ''; ?>>
                                                <label class="form-check-label text-light small" for="sw_annuaire">Apparaître dans l'annuaire public</label>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" name="afficher_photo_annuaire" id="sw_photo" value="1" <?php echo ((int) ($membre_phase1['afficher_photo_annuaire'] ?? 1) === 1) ? 'checked' : ''; ?>>
                                                <label class="form-check-label text-light small" for="sw_photo">Afficher ma photo</label>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" name="afficher_classe_annuaire" id="sw_classe" value="1" <?php echo ((int) ($membre_phase1['afficher_classe_annuaire'] ?? 1) === 1) ? 'checked' : ''; ?>>
                                                <label class="form-check-label text-light small" for="sw_classe">Afficher ma classe / profession</label>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" name="afficher_commission_annuaire" id="sw_comm" value="1" <?php echo ((int) ($membre_phase1['afficher_commission_annuaire'] ?? 1) === 1) ? 'checked' : ''; ?>>
                                                <label class="form-check-label text-light small" for="sw_comm">Afficher ma commission &amp; fonction</label>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="text-end">
                                        <button type="submit" name="maj_visibilite_annuaire" class="btn btn-glass btn-sm rounded-pill px-4">
                                            <i class="fas fa-eye me-2"></i>Enregistrer la visibilité
                                        </button>
                                    </div>
                                </form>
                            </div>

                            <div class="p-3 rounded border border-secondary bg-dark bg-opacity-50">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                    <div>
                                        <h5 class="text-white mb-1"><i class="fas fa-graduation-cap text-accent me-2"></i>Mon Profil Alumni</h5>
                                        <small class="text-muted">Rejoignez ou mettez à jour la galerie « Nos Alumni – Une communauté, un héritage ».</small>
                                    </div>
                                    <?php if ($alumni_profil): ?>
                                        <?php
                                        $stAl = $alumni_profil['statut'] ?? 'en_attente';
                                        $stAlCls = ($stAl === 'valide') ? 'bg-success' : (($stAl === 'refuse') ? 'bg-danger' : 'bg-warning text-dark');
                                        $stAlLbl = ($stAl === 'valide') ? 'Validé' : (($stAl === 'refuse') ? 'Refusé' : 'En attente de validation');
                                        ?>
                                        <span class="badge <?php echo $stAlCls; ?>"><?php echo $stAlLbl; ?></span>
                                    <?php endif; ?>
                                </div>

                                <form method="post" action="mon-espace.php?tab=alumni" enctype="multipart/form-data">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                    <div class="row g-3 mb-3">
                                        <div class="col-md-4">
                                            <label class="form-label text-accent small text-uppercase fw-bold">Promotion / Départ <span class="text-danger">*</span></label>
                                            <input type="text" class="form-control form-control-glass" name="alumni_promotion" placeholder="Ex: 2024" value="<?php echo htmlspecialchars($alumni_profil['promotion'] ?? ($membre_phase1['promotion'] ?? '')); ?>" required>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label text-accent small text-uppercase fw-bold">Année d'adhésion</label>
                                            <input type="number" class="form-control form-control-glass" name="alumni_annee_adhesion" min="1990" max="<?php echo (int) date('Y') + 1; ?>" placeholder="Ex: 2021" value="<?php echo htmlspecialchars((string) ($alumni_profil['annee_adhesion'] ?? ($membre_phase1['annee_adhesion'] ?? ''))); ?>">
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label text-accent small text-uppercase fw-bold">Ancienne fonction au club</label>
                                            <input type="text" class="form-control form-control-glass" name="alumni_ancienne_fonction" placeholder="Ex: Responsable Robotique" value="<?php echo htmlspecialchars($alumni_profil['ancienne_fonction'] ?? ($membre_phase1['fonction_club'] ?? '')); ?>">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label text-accent small text-uppercase fw-bold">Établissement actuel (optionnel)</label>
                                            <input type="text" class="form-control form-control-glass" name="alumni_etablissement" placeholder="Ex: ESP Dakar / UCAD..." value="<?php echo htmlspecialchars($alumni_profil['etablissement_actuel'] ?? ''); ?>">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label text-accent small text-uppercase fw-bold">Profession / Domaine</label>
                                            <input type="text" class="form-control form-control-glass" name="alumni_profession" placeholder="Ex: Élève-ingénieur, Développeur..." value="<?php echo htmlspecialchars($alumni_profil['profession'] ?? ''); ?>">
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label text-accent small text-uppercase fw-bold">Parcours académique</label>
                                            <textarea class="form-control form-control-glass" name="alumni_parcours" rows="2" placeholder="Études supérieures, spécialités..."><?php echo htmlspecialchars($alumni_profil['parcours_academique'] ?? ''); ?></textarea>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label text-accent small text-uppercase fw-bold">Réalisations &amp; distinctions</label>
                                            <textarea class="form-control form-control-glass" name="alumni_realisations" rows="2" placeholder="Prix, concours, projets..."><?php echo htmlspecialchars($alumni_profil['realisations'] ?? ''); ?></textarea>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label text-accent small text-uppercase fw-bold">Message aux nouveaux membres</label>
                                            <textarea class="form-control form-control-glass" name="alumni_temoignage" rows="2" placeholder="Votre conseil ou témoignage..."><?php echo htmlspecialchars($alumni_profil['temoignage'] ?? ''); ?></textarea>
                                        </div>
                                        <?php
                                        $alumni_espace_photo_url = cslmdb_resoudre_photo_profil('alumni', $alumni_profil['photo'] ?? null, $membre['photo'] ?? null, '');
                                        $alumni_espace_photo_requise = empty($alumni_profil['photo']) && empty($membre['photo']);
                                        ?>
                                        <div class="col-12">
                                            <label class="form-label text-accent small text-uppercase fw-bold">Photo Alumni <?php echo $alumni_espace_photo_requise ? '<span class="text-danger">*</span>' : ''; ?> (JPG/PNG/WEBP)</label>
                                            <div class="d-flex align-items-center gap-3">
                                                <img id="preview-alumni-espace-photo" src="<?php echo htmlspecialchars($alumni_espace_photo_url); ?>" onerror="this.src='assets/default-avatar.svg'" alt="Photo Alumni" class="rounded-circle border border-info flex-shrink-0" style="width:52px;height:52px;object-fit:cover;object-position:center top;">
                                                <input type="file" id="input-alumni-espace-photo" class="form-control form-control-glass" name="alumni_photo" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" <?php echo $alumni_espace_photo_requise ? 'required' : ''; ?>>
                                            </div>
                                            <?php if (!$alumni_espace_photo_requise): ?>
                                                <small class="text-muted">Votre photo actuelle sera conservée si vous laissez ce champ vide.</small>
                                            <?php endif; ?>
                                        </div>
                                        <div class="col-12">
                                            <div class="row g-2 pt-1">
                                                <div class="col-md-6">
                                                    <div class="form-check form-switch">
                                                        <input class="form-check-input" type="checkbox" name="alumni_afficher_photo" id="al_sw_photo" value="1" <?php echo (!$alumni_profil || (int) $alumni_profil['afficher_photo'] === 1) ? 'checked' : ''; ?>>
                                                        <label class="form-check-label text-light small" for="al_sw_photo">Afficher ma photo Alumni</label>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="form-check form-switch">
                                                        <input class="form-check-input" type="checkbox" name="alumni_afficher_etablissement" id="al_sw_etab" value="1" <?php echo (!$alumni_profil || (int) $alumni_profil['afficher_etablissement'] === 1) ? 'checked' : ''; ?>>
                                                        <label class="form-check-label text-light small" for="al_sw_etab">Afficher mon établissement actuel</label>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="form-check form-switch">
                                                        <input class="form-check-input" type="checkbox" name="alumni_afficher_profession" id="al_sw_prof" value="1" <?php echo (!$alumni_profil || (int) $alumni_profil['afficher_profession'] === 1) ? 'checked' : ''; ?>>
                                                        <label class="form-check-label text-light small" for="al_sw_prof">Afficher ma profession / domaine</label>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="form-check form-switch">
                                                        <input class="form-check-input" type="checkbox" name="alumni_afficher_parcours" id="al_sw_parcours" value="1" <?php echo (!$alumni_profil || (int) $alumni_profil['afficher_parcours'] === 1) ? 'checked' : ''; ?>>
                                                        <label class="form-check-label text-light small" for="al_sw_parcours">Afficher mon parcours académique</label>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                        <a href="alumni.php" class="text-accent small text-decoration-none"><i class="fas fa-arrow-right me-1"></i>Découvrir la page Nos Alumni</a>
                                        <button type="submit" name="enregistrer_profil_alumni" class="btn btn-accent rounded-pill px-4">
                                            <i class="fas fa-paper-plane me-2"></i><?php echo $alumni_profil ? 'Mettre à jour mon profil Alumni' : 'Demander mon inscription Alumni'; ?>
                                        </button>
                                    </div>
                                </form>
                            </div>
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

    const inputAlumniPhoto = document.getElementById('input-alumni-espace-photo');
    const previewAlumniPhoto = document.getElementById('preview-alumni-espace-photo');
    if (inputAlumniPhoto && previewAlumniPhoto) {
        inputAlumniPhoto.addEventListener('change', function() {
            const f = this.files && this.files[0];
            if (!f) return;
            if (f.size > 4 * 1024 * 1024) {
                alert('La photo ne doit pas dépasser 4 Mo.');
                this.value = '';
                return;
            }
            const reader = new FileReader();
            reader.onload = (ev) => { previewAlumniPhoto.src = ev.target.result; };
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
