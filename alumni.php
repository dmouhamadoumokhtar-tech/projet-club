<?php
/**
 * Espace Alumni & Frise Chronologique — « NOS ALUMNI – UNE COMMUNAUTÉ, UN HÉRITAGE »
 * - Rubrique « Ils sont passés par le CSLMDB »
 * - Annuaire des anciens membres validés avec filtres et confidentialité choisie par l'alumni
 * - Frise chronologique du club (fondation, générations, événements, réalisations)
 * - Formulaire public de demande d'inscription Alumni + mise à jour sécurisée par jeton personnel
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';
require_once 'includes/modules/etape4_communaute_mentorat.php';

session_start();

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape4($mysqli);

$csrf_token = cslmdb_csrf_token();
$message_page = '';
$type_message_page = '';
$edit_token_genere = '';
$erreurs_form = [];

// Édition par jeton personnel (?edit_token=...)
$edit_token = trim((string) ($_GET['edit_token'] ?? $_POST['edit_token'] ?? ''));
$alumni_a_editer = null;
if ($edit_token !== '' && preg_match('/^[a-f0-9]{32,64}$/i', $edit_token)) {
    try {
        $stmtEd = $mysqli->prepare("SELECT * FROM alumni_profiles WHERE edit_token = ? LIMIT 1");
        $stmtEd->bind_param("s", $edit_token);
        $stmtEd->execute();
        $alumni_a_editer = $stmtEd->get_result()->fetch_assoc();
        $stmtEd->close();
    } catch (Throwable $e) {
        error_log('CSLMDB alumni edit_token lookup error: ' . $e->getMessage());
    }
}

// 1. Mise à jour d'un profil alumni via jeton personnel
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['modifier_alumni_token'])) {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $message_page = "Jeton de sécurité expiré. Veuillez réessayer.";
        $type_message_page = "danger";
    } elseif (!$alumni_a_editer) {
        $message_page = "Lien de modification introuvable ou invalide.";
        $type_message_page = "danger";
    } else {
        $prenom       = nettoyer($_POST['prenom'] ?? '');
        $nom          = nettoyer($_POST['nom'] ?? '');
        $promotion    = nettoyer($_POST['promotion'] ?? '');
        $annee_adh    = (int) ($_POST['annee_adhesion'] ?? 0);
        $anc_fonction = nettoyer($_POST['ancienne_fonction'] ?? '');
        $parcours     = trim((string) ($_POST['parcours_academique'] ?? ''));
        $etablissement= nettoyer($_POST['etablissement_actuel'] ?? '');
        $profession   = nettoyer($_POST['profession'] ?? '');
        $realisations = trim((string) ($_POST['realisations'] ?? ''));
        $temoignage   = trim((string) ($_POST['temoignage'] ?? ''));
        $competences  = trim((string) ($_POST['competences'] ?? ''));
        $dispo_mentor = isset($_POST['disponible_mentorat']) ? 1 : 0;
        $dispo_interv = isset($_POST['disponible_interventions']) ? 1 : 0;

        $aff_etab     = isset($_POST['afficher_etablissement']) ? 1 : 0;
        $aff_prof     = isset($_POST['afficher_profession']) ? 1 : 0;
        $aff_parcours = isset($_POST['afficher_parcours']) ? 1 : 0;
        $aff_photo    = isset($_POST['afficher_photo']) ? 1 : 0;

        if ($prenom === '' || $nom === '' || $promotion === '') {
            $message_page = "Prénom, nom et promotion sont obligatoires.";
            $type_message_page = "danger";
        } else {
            $photo_finale = $alumni_a_editer['photo'] ?? null;
            if (isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
                $up = cslmdb_enregistrer_image_plateforme($_FILES['photo'], 'alumni', 'alumni', $photo_finale);
                if (!$up['ok']) {
                    $message_page = $up['erreur'];
                    $type_message_page = "danger";
                } else {
                    $photo_finale = $up['fichier'];
                }
            }

            if ($message_page === '') {
                try {
                    $annee_adh_val = ($annee_adh >= 1990 && $annee_adh <= ((int) date('Y') + 1)) ? $annee_adh : null;
                    $stmtUp = $mysqli->prepare("
                        UPDATE alumni_profiles
                        SET prenom = ?, nom = ?, photo = ?, promotion = ?, annee_adhesion = ?,
                            ancienne_fonction = ?, parcours_academique = ?, etablissement_actuel = ?,
                            profession = ?, realisations = ?, temoignage = ?,
                            competences = ?, disponible_mentorat = ?, disponible_interventions = ?,
                            afficher_etablissement = ?, afficher_profession = ?, afficher_parcours = ?, afficher_photo = ?,
                            updated_at = NOW()
                        WHERE id = ?
                    ");
                    $aid = (int) $alumni_a_editer['id'];
                    $stmtUp->bind_param(
                        "ssssisssssssiiiiiii",
                        $prenom, $nom, $photo_finale, $promotion, $annee_adh_val,
                        $anc_fonction, $parcours, $etablissement, $profession, $realisations, $temoignage,
                        $competences, $dispo_mentor, $dispo_interv,
                        $aff_etab, $aff_prof, $aff_parcours, $aff_photo, $aid
                    );
                    $stmtUp->execute();
                    $stmtUp->close();

                    cslmdb_log_audit($mysqli, 'alumni_self_update', 'alumni_profiles', $aid, 'Mise à jour profil alumni via jeton', 'alumni', $aid);

                    // Recharger les données à jour
                    $stmtReload = $mysqli->prepare("SELECT * FROM alumni_profiles WHERE id = ? LIMIT 1");
                    $stmtReload->bind_param("i", $aid);
                    $stmtReload->execute();
                    $alumni_a_editer = $stmtReload->get_result()->fetch_assoc();
                    $stmtReload->close();

                    $message_page = "Votre profil Alumni a été mis à jour avec succès.";
                    $type_message_page = "success";
                } catch (Throwable $e) {
                    error_log('CSLMDB alumni self update error: ' . $e->getMessage());
                    $message_page = "Erreur lors de la mise à jour de votre profil.";
                    $type_message_page = "danger";
                }
            }
        }
    }
}

// 2. Nouvelle demande d'inscription dans l'annuaire Alumni
$form = [
    'prenom' => '', 'nom' => '', 'email' => '', 'telephone' => '',
    'promotion' => '', 'annee_adhesion' => '', 'ancienne_fonction' => '',
    'parcours_academique' => '', 'etablissement_actuel' => '', 'profession' => '',
    'realisations' => '', 'temoignage' => '', 'competences' => '',
    'disponible_mentorat' => 0, 'disponible_interventions' => 0,
    'afficher_etablissement' => 1, 'afficher_profession' => 1, 'afficher_parcours' => 1, 'afficher_photo' => 1,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['demande_alumni'])) {
    if (!empty($_POST['website'])) {
        $message_page = "Votre demande d'inscription Alumni a bien été enregistrée.";
        $type_message_page = "success";
    } elseif (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $message_page = "Jeton de sécurité expiré. Veuillez recharger la page et réessayer.";
        $type_message_page = "danger";
    } elseif (!($rl = cslmdb_rate_limit_check($mysqli, 'demande_alumni', '', 5, 1800))['ok']) {
        $message_page = "Trop de demandes envoyées. Veuillez patienter " . (int) ceil($rl['retry_after'] / 60) . " minute(s).";
        $type_message_page = "danger";
    } else {
        $form['prenom']               = nettoyer($_POST['prenom'] ?? '');
        $form['nom']                  = nettoyer($_POST['nom'] ?? '');
        $form['email']                = nettoyer($_POST['email'] ?? '');
        $form['telephone']            = nettoyer($_POST['telephone'] ?? '');
        $form['promotion']            = nettoyer($_POST['promotion'] ?? '');
        $form['annee_adhesion']       = trim((string) ($_POST['annee_adhesion'] ?? ''));
        $form['ancienne_fonction']    = nettoyer($_POST['ancienne_fonction'] ?? '');
        $form['parcours_academique']  = trim((string) ($_POST['parcours_academique'] ?? ''));
        $form['etablissement_actuel'] = nettoyer($_POST['etablissement_actuel'] ?? '');
        $form['profession']           = nettoyer($_POST['profession'] ?? '');
        $form['realisations']         = trim((string) ($_POST['realisations'] ?? ''));
        $form['temoignage']           = trim((string) ($_POST['temoignage'] ?? ''));
        $form['competences']          = trim((string) ($_POST['competences'] ?? ''));
        $form['disponible_mentorat']  = isset($_POST['disponible_mentorat']) ? 1 : 0;
        $form['disponible_interventions'] = isset($_POST['disponible_interventions']) ? 1 : 0;

        $form['afficher_etablissement'] = isset($_POST['afficher_etablissement']) ? 1 : 0;
        $form['afficher_profession']    = isset($_POST['afficher_profession']) ? 1 : 0;
        $form['afficher_parcours']      = isset($_POST['afficher_parcours']) ? 1 : 0;
        $form['afficher_photo']         = isset($_POST['afficher_photo']) ? 1 : 0;

        if ($form['prenom'] === '') $erreurs_form['prenom'] = "Le prénom est obligatoire.";
        if ($form['nom'] === '') $erreurs_form['nom'] = "Le nom est obligatoire.";
        if ($form['promotion'] === '') $erreurs_form['promotion'] = "La promotion ou année de départ est obligatoire.";
        if ($form['email'] !== '' && !estEmailValide($form['email'])) {
            $erreurs_form['email'] = "Adresse e-mail invalide.";
        }
        if ($form['telephone'] !== '' && !estTelephoneValide($form['telephone'])) {
            $erreurs_form['telephone'] = "Numéro de téléphone invalide.";
        }

        $membre_id_lie = isset($_SESSION['utilisateur_id']) ? (int) $_SESSION['utilisateur_id'] : null;
        $photo_membre_connecte = null;
        if ($membre_id_lie) {
            try {
                $stmtMP = $mysqli->prepare("SELECT photo FROM membres WHERE id = ? LIMIT 1");
                $stmtMP->bind_param("i", $membre_id_lie);
                $stmtMP->execute();
                if ($rMP = $stmtMP->get_result()->fetch_assoc()) {
                    $photo_membre_connecte = !empty($rMP['photo']) ? $rMP['photo'] : null;
                }
                $stmtMP->close();
            } catch (Throwable $e) {
                error_log('CSLMDB alumni member photo check: ' . $e->getMessage());
            }
        }

        $photo_alumni = null;
        if (empty($erreurs_form) && isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
            $up = cslmdb_enregistrer_image_plateforme($_FILES['photo'], 'alumni', 'alumni');
            if (!$up['ok']) {
                $erreurs_form['photo'] = $up['erreur'];
            } else {
                $photo_alumni = $up['fichier'];
            }
        }

        if (empty($photo_alumni) && !empty($photo_membre_connecte)) {
            $photo_alumni = $photo_membre_connecte;
        }
        if (empty($erreurs_form['photo']) && empty($photo_alumni)) {
            $erreurs_form['photo'] = "Une photo de profil est obligatoire pour votre fiche Alumni.";
        }

        if (empty($erreurs_form)) {
            try {
                $annee_adh_val = ((int) $form['annee_adhesion'] >= 1990 && (int) $form['annee_adhesion'] <= ((int) date('Y') + 1))
                    ? (int) $form['annee_adhesion']
                    : null;
                $token_edit = bin2hex(random_bytes(24));

                $stmtIns = $mysqli->prepare("
                    INSERT INTO alumni_profiles
                        (membre_id, prenom, nom, email, telephone, photo, promotion, annee_adhesion,
                         ancienne_fonction, parcours_academique, etablissement_actuel, profession,
                         realisations, temoignage, competences, disponible_mentorat, disponible_interventions,
                         afficher_etablissement, afficher_profession,
                         afficher_parcours, afficher_photo, statut, edit_token, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'en_attente', ?, NOW())
                ");
                $email_val = $form['email'] !== '' ? $form['email'] : null;
                $tel_val   = $form['telephone'] !== '' ? normaliserTelephone($form['telephone']) : null;
                $stmtIns->bind_param(
                    "issssssisssssssiiiiiis",
                    $membre_id_lie,
                    $form['prenom'],
                    $form['nom'],
                    $email_val,
                    $tel_val,
                    $photo_alumni,
                    $form['promotion'],
                    $annee_adh_val,
                    $form['ancienne_fonction'],
                    $form['parcours_academique'],
                    $form['etablissement_actuel'],
                    $form['profession'],
                    $form['realisations'],
                    $form['temoignage'],
                    $form['competences'],
                    $form['disponible_mentorat'],
                    $form['disponible_interventions'],
                    $form['afficher_etablissement'],
                    $form['afficher_profession'],
                    $form['afficher_parcours'],
                    $form['afficher_photo'],
                    $token_edit
                );
                $stmtIns->execute();
                $newId = (int) $mysqli->insert_id;
                $stmtIns->close();

                cslmdb_log_audit($mysqli, 'alumni_request_created', 'alumni_profiles', $newId, 'Demande alumni : ' . $form['prenom'] . ' ' . $form['nom'], 'public', $membre_id_lie);

                $edit_token_genere = $token_edit;
                $message_page = "Votre demande d'inscription dans l'annuaire des Alumni a bien été envoyée. Elle sera publiée dès sa validation par l'administration.";
                $type_message_page = "success";

                // Réinitialiser le formulaire
                foreach (['prenom','nom','email','telephone','promotion','annee_adhesion','ancienne_fonction','parcours_academique','etablissement_actuel','profession','realisations','temoignage'] as $k) {
                    $form[$k] = '';
                }
            } catch (Throwable $e) {
                if (!empty($photo_alumni)) {
                    supprimer_media(realpath(__DIR__) . '/uploads/alumni/' . basename($photo_alumni), $photo_alumni);
                }
                error_log('CSLMDB alumni insert error: ' . $e->getMessage());
                $message_page = "Une erreur technique est survenue lors de l'enregistrement de votre demande.";
                $type_message_page = "danger";
            }
        } else {
            $message_page = "Veuillez corriger les champs signalés dans le formulaire.";
            $type_message_page = "danger";
        }
    }
}

// Filtres de consultation des Alumni validés
$q = trim((string) ($_GET['q'] ?? ''));
$filtre_promo = trim((string) ($_GET['promotion'] ?? ''));
$filtre_fonc  = trim((string) ($_GET['fonction'] ?? ''));

$promos_alumni = [];
$fonctions_alumni = [];
$alumni_vedettes = [];
$alumni_liste = [];
$historique_frise = [];

try {
    // Options de filtres
    $resP = $mysqli->query("SELECT DISTINCT promotion FROM alumni_profiles WHERE statut = 'valide' AND promotion <> '' ORDER BY promotion DESC");
    if ($resP) {
        while ($r = $resP->fetch_assoc()) $promos_alumni[] = $r['promotion'];
    }
    $resF = $mysqli->query("SELECT DISTINCT ancienne_fonction FROM alumni_profiles WHERE statut = 'valide' AND ancienne_fonction IS NOT NULL AND ancienne_fonction <> '' ORDER BY ancienne_fonction ASC");
    if ($resF) {
        while ($r = $resF->fetch_assoc()) $fonctions_alumni[] = $r['ancienne_fonction'];
    }

    // Rubrique « Ils sont passés par le CSLMDB » (projection publique sans email/tel)
    $resVed = $mysqli->query("
        SELECT a.id, a.prenom, a.nom, a.photo, m.photo AS membre_photo, a.promotion, a.annee_adhesion, a.ancienne_fonction,
               a.parcours_academique, a.etablissement_actuel, a.profession, a.realisations, a.temoignage,
               a.competences, a.disponible_mentorat, a.disponible_interventions,
               a.afficher_etablissement, a.afficher_profession, a.afficher_parcours, a.afficher_photo, a.mis_en_avant
        FROM alumni_profiles a
        LEFT JOIN membres m ON m.id = a.membre_id
        WHERE a.statut = 'valide' AND (a.mis_en_avant = 1 OR (a.temoignage IS NOT NULL AND a.temoignage <> ''))
        ORDER BY a.mis_en_avant DESC, a.promotion DESC, a.id DESC
        LIMIT 6
    ");
    if ($resVed) {
        $alumni_vedettes = $resVed->fetch_all(MYSQLI_ASSOC);
    }

    // Liste filtrée des Alumni validés (projection publique stricte)
    $sqlA = "
        SELECT a.id, a.prenom, a.nom, a.photo, m.photo AS membre_photo, a.promotion, a.annee_adhesion, a.ancienne_fonction,
               a.parcours_academique, a.etablissement_actuel, a.profession, a.realisations, a.temoignage,
               a.competences, a.disponible_mentorat, a.disponible_interventions,
               a.afficher_etablissement, a.afficher_profession, a.afficher_parcours, a.afficher_photo, a.mis_en_avant
        FROM alumni_profiles a
        LEFT JOIN membres m ON m.id = a.membre_id
        WHERE a.statut = 'valide'
    ";
    $typesA = '';
    $paramsA = [];

    if ($filtre_promo !== '') {
        $sqlA .= " AND a.promotion = ? ";
        $typesA .= 's';
        $paramsA[] = $filtre_promo;
    }
    if ($filtre_fonc !== '') {
        $sqlA .= " AND a.ancienne_fonction = ? ";
        $typesA .= 's';
        $paramsA[] = $filtre_fonc;
    }
    if ($q !== '') {
        $sqlA .= " AND (a.prenom LIKE ? OR a.nom LIKE ? OR CONCAT(a.prenom,' ',a.nom) LIKE ? OR COALESCE(a.profession,'') LIKE ? OR COALESCE(a.etablissement_actuel,'') LIKE ? OR COALESCE(a.realisations,'') LIKE ?) ";
        $like = '%' . $q . '%';
        $typesA .= 'ssssss';
        $paramsA = array_merge($paramsA, [$like, $like, $like, $like, $like, $like]);
    }
    $sqlA .= " ORDER BY a.promotion DESC, a.nom ASC, a.prenom ASC";

    $stmtA = $mysqli->prepare($sqlA);
    if ($typesA !== '') {
        $stmtA->bind_param($typesA, ...$paramsA);
    }
    $stmtA->execute();
    $alumni_liste = $stmtA->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtA->close();

    // Frise chronologique du club
    $resHist = $mysqli->query("SELECT * FROM club_historique WHERE publie = 1 ORDER BY annee ASC, ordre_affichage ASC, id ASC");
    if ($resHist) {
        $historique_frise = $resHist->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
    error_log('CSLMDB alumni fetch error: ' . $e->getMessage());
}

$cats_hist = cslmdb_categories_historique();
$titre_page = "Nos Alumni — Communauté & Héritage";
require_once 'includes/header.php';
?>

<div class="container py-5" style="margin-top: 40px;">
    <!-- Hero Alumni -->
    <div class="text-center mb-5">
        <div class="text-mono text-accent small mb-2">
            <i class="fas fa-university me-2"></i>GALERIE DES ANCIENS MEMBRES &amp; HISTOIRE DU CLUB
        </div>
        <h1 class="page-title-glass mb-3">NOS ALUMNI – UNE COMMUNAUTÉ, <span class="text-accent">UN HÉRITAGE</span></h1>
        <p class="lead text-secondary mx-auto" style="max-width: 780px;">
            Retrouvez les anciennes générations qui ont façonné le Club Scientifique du Lycée Maba Diakhou Ba, leurs parcours universitaires et professionnels, et l'histoire vivante du club.
        </p>
        <div class="d-flex justify-content-center flex-wrap gap-2 mt-4">
            <a href="#ils-sont-passes" class="btn btn-glass btn-sm rounded-pill px-3"><i class="fas fa-star me-1"></i>Ils sont passés par le CSLMDB</a>
            <a href="#annuaire-alumni" class="btn btn-glass btn-sm rounded-pill px-3"><i class="fas fa-users me-1"></i>Annuaire Alumni (<?php echo count($alumni_liste); ?>)</a>
            <a href="#frise-historique" class="btn btn-glass btn-sm rounded-pill px-3"><i class="fas fa-history me-1"></i>Frise chronologique</a>
            <a href="#inscription-alumni" class="btn btn-accent btn-sm rounded-pill px-3"><i class="fas fa-user-plus me-1"></i>Rejoindre l'annuaire Alumni</a>
        </div>
    </div>

    <?php if ($message_page !== ''): ?>
        <div class="alert alert-<?php echo e($type_message_page); ?> glass-alert mb-4">
            <div class="fw-semibold"><?php echo e($message_page); ?></div>
            <?php if ($edit_token_genere !== ''):
                $lien_edit = cslmdb_base_url() . '/alumni.php?edit_token=' . urlencode($edit_token_genere);
            ?>
                <div class="mt-2 small text-white">
                    <strong>Conservez précieusement votre lien personnel de mise à jour :</strong><br>
                    <a href="<?php echo e($lien_edit); ?>" class="text-accent text-break"><?php echo e($lien_edit); ?></a>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- Modale / Bloc d'édition via ?edit_token=... -->
    <?php if ($alumni_a_editer): ?>
    <section class="mb-5" id="edition-profil-alumni">
        <div class="card-glass p-4 p-md-5 border-info">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <h2 class="h4 text-white mb-0">
                    <i class="fas fa-user-edit text-accent me-2"></i>Mettre à jour mon profil Alumni
                </h2>
                <span class="badge bg-info text-dark">Statut : <?php echo e(ucfirst(str_replace('_', ' ', $alumni_a_editer['statut']))); ?></span>
            </div>
            <form method="post" action="alumni.php?edit_token=<?php echo urlencode($edit_token); ?>" enctype="multipart/form-data" class="row g-3">
                <?php echo cslmdb_csrf_input(); ?>
                <input type="hidden" name="edit_token" value="<?php echo e($edit_token); ?>">

                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Prénom *</label>
                    <input type="text" name="prenom" class="form-control form-control-glass" required value="<?php echo e($alumni_a_editer['prenom']); ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Nom *</label>
                    <input type="text" name="nom" class="form-control form-control-glass" required value="<?php echo e($alumni_a_editer['nom']); ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Promotion / Année de départ *</label>
                    <input type="text" name="promotion" class="form-control form-control-glass" required value="<?php echo e($alumni_a_editer['promotion']); ?>">
                </div>

                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Année d'adhésion au CSLMDB</label>
                    <input type="number" name="annee_adhesion" class="form-control form-control-glass" min="1990" max="2035" value="<?php echo e($alumni_a_editer['annee_adhesion'] ?? ''); ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Ancienne fonction au club</label>
                    <input type="text" name="ancienne_fonction" class="form-control form-control-glass" value="<?php echo e($alumni_a_editer['ancienne_fonction'] ?? ''); ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Profession / Domaine actuel</label>
                    <input type="text" name="profession" class="form-control form-control-glass" value="<?php echo e($alumni_a_editer['profession'] ?? ''); ?>">
                </div>

                <div class="col-md-6">
                    <label class="form-label text-accent small fw-bold">Établissement actuel (facultatif)</label>
                    <input type="text" name="etablissement_actuel" class="form-control form-control-glass" value="<?php echo e($alumni_a_editer['etablissement_actuel'] ?? ''); ?>">
                </div>
                <div class="col-md-6">
                    <label class="form-label text-accent small fw-bold">Photo (JPG, PNG, WEBP max 4 Mo)</label>
                    <div class="d-flex align-items-center gap-3">
                        <img id="preview-alumni-edit-photo" src="<?php echo e(cslmdb_resoudre_photo_profil('alumni', $alumni_a_editer['photo'] ?? null, null, '')); ?>" onerror="this.src='assets/default-avatar.svg'" alt="Photo Alumni" class="rounded-circle border border-info" style="width:52px;height:52px;object-fit:cover;object-position:center top;">
                        <input type="file" id="input-alumni-edit-photo" name="photo" class="form-control form-control-glass" accept="image/jpeg,image/png,image/webp">
                    </div>
                </div>

                <div class="col-md-6">
                    <label class="form-label text-accent small fw-bold">Parcours académique</label>
                    <textarea name="parcours_academique" rows="3" class="form-control form-control-glass"><?php echo e($alumni_a_editer['parcours_academique'] ?? ''); ?></textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label text-accent small fw-bold">Réalisations &amp; distinctions</label>
                    <textarea name="realisations" rows="3" class="form-control form-control-glass"><?php echo e($alumni_a_editer['realisations'] ?? ''); ?></textarea>
                </div>

                <div class="col-12">
                    <label class="form-label text-accent small fw-bold">Témoignage / Message aux nouveaux membres</label>
                    <textarea name="temoignage" rows="3" class="form-control form-control-glass"><?php echo e($alumni_a_editer['temoignage'] ?? ''); ?></textarea>
                </div>

                <div class="col-12">
                    <label class="form-label text-accent small fw-bold">Compétences &amp; Domaines d'accompagnement</label>
                    <input type="text" name="competences" class="form-control form-control-glass" value="<?php echo e($alumni_a_editer['competences'] ?? ''); ?>" placeholder="Ex: IA, Python, Génie Civil, Prépa Sciences...">
                    <div class="d-flex flex-wrap gap-4 mt-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="ed_dispo_mentor" name="disponible_mentorat" <?php echo !empty($alumni_a_editer['disponible_mentorat']) ? 'checked' : ''; ?>>
                            <label class="form-check-label small" for="ed_dispo_mentor">Disponible pour mentorer</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="ed_dispo_interv" name="disponible_interventions" <?php echo !empty($alumni_a_editer['disponible_interventions']) ? 'checked' : ''; ?>>
                            <label class="form-check-label small" for="ed_dispo_interv">Disponible pour ateliers / conférences</label>
                        </div>
                    </div>
                </div>

                <div class="col-12">
                    <div class="p-3 rounded-3" style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.1);">
                        <div class="small text-accent fw-bold mb-2"><i class="fas fa-user-shield me-1"></i>Informations que je souhaite rendre publiques :</div>
                        <div class="d-flex flex-wrap gap-4">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="ed_aff_photo" name="afficher_photo" <?php echo ((int) $alumni_a_editer['afficher_photo'] === 1) ? 'checked' : ''; ?>>
                                <label class="form-check-label small" for="ed_aff_photo">Ma photo</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="ed_aff_etab" name="afficher_etablissement" <?php echo ((int) $alumni_a_editer['afficher_etablissement'] === 1) ? 'checked' : ''; ?>>
                                <label class="form-check-label small" for="ed_aff_etab">Mon établissement actuel</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="ed_aff_prof" name="afficher_profession" <?php echo ((int) $alumni_a_editer['afficher_profession'] === 1) ? 'checked' : ''; ?>>
                                <label class="form-check-label small" for="ed_aff_prof">Ma profession / domaine</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="ed_aff_parc" name="afficher_parcours" <?php echo ((int) $alumni_a_editer['afficher_parcours'] === 1) ? 'checked' : ''; ?>>
                                <label class="form-check-label small" for="ed_aff_parc">Mon parcours académique</label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-12 text-end">
                    <button type="submit" name="modifier_alumni_token" class="btn btn-accent rounded-pill px-4">
                        <i class="fas fa-save me-2"></i>Enregistrer les modifications
                    </button>
                </div>
            </form>
        </div>
    </section>
    <?php endif; ?>

    <!-- 1. Rubrique « Ils sont passés par le CSLMDB » -->
    <section class="mb-5" id="ils-sont-passes">
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
            <h2 class="h3 text-white mb-0">
                <i class="fas fa-star text-warning me-2"></i>Ils sont passés par le CSLMDB
            </h2>
            <span class="text-mono small text-accent">Témoignages &amp; Parcours inspirants</span>
        </div>

        <?php if (empty($alumni_vedettes)): ?>
            <div class="card-glass p-4 text-center text-secondary">
                Les premiers témoignages d'anciens membres validés apparaîtront ici très bientôt.
            </div>
        <?php else: ?>
            <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
                <?php foreach ($alumni_vedettes as $av):
                    $photoAv = ((int) $av['afficher_photo'] === 1)
                        ? cslmdb_resoudre_photo_profil('alumni', $av['photo'] ?? null, $av['membre_photo'] ?? null, '')
                        : 'assets/default-avatar.svg';
                ?>
                <div class="col">
                    <div class="card-glass h-100 p-4 d-flex flex-column">
                        <div class="d-flex align-items-center gap-3 mb-3">
                            <div class="directory-avatar-wrap flex-shrink-0">
                                <img src="<?php echo e($photoAv); ?>" onerror="this.src='assets/default-avatar.svg'" alt="<?php echo e($av['prenom'] . ' ' . $av['nom']); ?>">
                            </div>
                            <div class="min-w-0">
                                <span class="badge bg-warning text-dark mb-1">Promo <?php echo e($av['promotion']); ?></span>
                                <h3 class="h5 text-white mb-0"><?php echo e($av['prenom'] . ' ' . $av['nom']); ?></h3>
                                <?php if (!empty($av['ancienne_fonction'])): ?>
                                    <div class="small text-accent"><?php echo e($av['ancienne_fonction']); ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if (!empty($av['temoignage'])): ?>
                            <blockquote class="text-secondary fst-italic small flex-grow-1 mb-3" style="border-left: 3px solid #64ffda; padding-left: 0.85rem;">
                                « <?php echo e($av['temoignage']); ?> »
                            </blockquote>
                        <?php endif; ?>
                        <div class="small text-muted mt-auto">
                            <?php if ((int) $av['afficher_profession'] === 1 && !empty($av['profession'])): ?>
                                <div><i class="fas fa-briefcase text-accent me-1"></i><?php echo e($av['profession']); ?></div>
                            <?php endif; ?>
                            <?php if ((int) $av['afficher_etablissement'] === 1 && !empty($av['etablissement_actuel'])): ?>
                                <div><i class="fas fa-university text-accent me-1"></i><?php echo e($av['etablissement_actuel']); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- 2. Annuaire des Alumni -->
    <section class="mb-5" id="annuaire-alumni">
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
            <h2 class="h3 text-white mb-0">
                <i class="fas fa-user-graduate text-accent me-2"></i>Annuaire des Anciens Membres
            </h2>
            <a href="annuaire.php" class="btn btn-sm btn-glass rounded-pill">Membres actuels <i class="fas fa-arrow-right ms-1"></i></a>
        </div>

        <div class="card-glass p-4 mb-4">
            <form method="get" action="alumni.php#annuaire-alumni" class="row g-3 align-items-end">
                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Rechercher un ancien membre</label>
                    <input type="text" name="q" class="form-control form-control-glass" value="<?php echo e($q); ?>" placeholder="Nom, domaine, établissement...">
                </div>
                <div class="col-md-3">
                    <label class="form-label text-accent small fw-bold">Promotion</label>
                    <select name="promotion" class="form-select form-control-glass">
                        <option value="">Toutes les promotions</option>
                        <?php foreach ($promos_alumni as $pr): ?>
                            <option value="<?php echo e($pr); ?>" <?php echo $filtre_promo === $pr ? 'selected' : ''; ?>><?php echo e($pr); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label text-accent small fw-bold">Ancienne fonction</label>
                    <select name="fonction" class="form-select form-control-glass">
                        <option value="">Toutes</option>
                        <?php foreach ($fonctions_alumni as $fn): ?>
                            <option value="<?php echo e($fn); ?>" <?php echo $filtre_fonc === $fn ? 'selected' : ''; ?>><?php echo e($fn); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 d-flex gap-2">
                    <button type="submit" class="btn btn-accent flex-grow-1 rounded-pill"><i class="fas fa-search"></i></button>
                    <?php if ($q !== '' || $filtre_promo !== '' || $filtre_fonc !== ''): ?>
                        <a href="alumni.php#annuaire-alumni" class="btn btn-glass rounded-pill"><i class="fas fa-times"></i></a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <?php if (empty($alumni_liste)): ?>
            <div class="card-glass p-5 text-center text-secondary">
                <i class="fas fa-user-graduate fa-3x text-accent mb-3"></i>
                <p class="mb-3">Aucun profil Alumni validé ne correspond encore à ce filtre.</p>
                <a href="#inscription-alumni" class="btn btn-accent rounded-pill px-4">Demander mon inscription Alumni</a>
            </div>
        <?php else: ?>
            <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
                <?php foreach ($alumni_liste as $al):
                    $photoAl = ((int) $al['afficher_photo'] === 1)
                        ? cslmdb_resoudre_photo_profil('alumni', $al['photo'] ?? null, $al['membre_photo'] ?? null, '')
                        : 'assets/default-avatar.svg';
                ?>
                <div class="col">
                    <div class="card-glass h-100 p-4 d-flex flex-column">
                        <div class="d-flex align-items-center gap-3 mb-3">
                            <div class="directory-avatar-wrap flex-shrink-0">
                                <img src="<?php echo e($photoAl); ?>" onerror="this.src='assets/default-avatar.svg'" alt="<?php echo e($al['prenom'] . ' ' . $al['nom']); ?>">
                            </div>
                            <div class="min-w-0">
                                <div class="d-flex flex-wrap gap-1 mb-1">
                                    <span class="badge bg-info text-dark">Promo <?php echo e($al['promotion']); ?></span>
                                    <span class="badge bg-secondary">Ancien membre</span>
                                </div>
                                <h3 class="h5 text-white mb-0"><?php echo e($al['prenom']); ?> <span class="text-uppercase"><?php echo e($al['nom']); ?></span></h3>
                                <?php if (!empty($al['annee_adhesion'])): ?>
                                    <div class="small text-muted">Membre depuis <?php echo (int) $al['annee_adhesion']; ?></div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="directory-meta-list">
                            <?php if (!empty($al['ancienne_fonction'])): ?>
                                <div class="directory-meta-row">
                                    <span class="directory-meta-label">Au CSLMDB</span>
                                    <span class="directory-meta-val text-accent"><?php echo e($al['ancienne_fonction']); ?></span>
                                </div>
                            <?php endif; ?>
                            <?php if ((int) $al['afficher_profession'] === 1 && !empty($al['profession'])): ?>
                                <div class="directory-meta-row">
                                    <span class="directory-meta-label">Activité</span>
                                    <span class="directory-meta-val"><?php echo e($al['profession']); ?></span>
                                </div>
                            <?php endif; ?>
                            <?php if ((int) $al['afficher_etablissement'] === 1 && !empty($al['etablissement_actuel'])): ?>
                                <div class="directory-meta-row">
                                    <span class="directory-meta-label">Établissement</span>
                                    <span class="directory-meta-val"><?php echo e($al['etablissement_actuel']); ?></span>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if ((int) $al['afficher_parcours'] === 1 && !empty($al['parcours_academique'])): ?>
                            <div class="small text-secondary mt-3">
                                <strong class="text-white">Parcours :</strong> <?php echo nl2br(e(trim((string) $al['parcours_academique']))); ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($al['realisations'])): ?>
                            <div class="small text-secondary mt-2">
                                <strong class="text-accent">Distinctions / Réalisations :</strong> <?php echo nl2br(e(trim((string) $al['realisations']))); ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($al['competences'])): ?>
                            <div class="small text-info mt-2">
                                <strong>Compétences :</strong> <?php echo e($al['competences']); ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($al['disponible_mentorat']) || !empty($al['disponible_interventions'])): ?>
                            <div class="d-flex flex-wrap gap-1 mt-auto pt-3">
                                <?php if (!empty($al['disponible_mentorat'])): ?>
                                    <span class="badge bg-success bg-opacity-25 text-success border border-success border-opacity-25"><i class="fas fa-hands-helping me-1"></i>Mentor disponible</span>
                                <?php endif; ?>
                                <?php if (!empty($al['disponible_interventions'])): ?>
                                    <span class="badge bg-info bg-opacity-25 text-info border border-info border-opacity-25"><i class="fas fa-microphone me-1"></i>Conférences / Ateliers</span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- 3. Frise Chronologique Officielle du Club -->
    <section class="mb-5" id="frise-historique">
        <div class="text-center mb-4">
            <div class="text-mono text-accent small mb-1">NOTRE HISTOIRE</div>
            <h2 class="h3 text-white">Frise Chronologique du <span class="text-accent">CSLMDB</span></h2>
            <p class="text-secondary small mx-auto" style="max-width: 680px;">
                L'évolution du Club Scientifique à travers ses générations, ses grands événements et ses réalisations marquantes.
            </p>
        </div>

        <?php if (empty($historique_frise)): ?>
            <div class="card-glass p-4 text-center text-secondary">
                Les dates clés et l'historique des générations du club seront publiés par l'administration depuis l'espace de gestion Alumni.
            </div>
        <?php else: ?>
            <div class="cslmdb-timeline">
                <?php foreach ($historique_frise as $ev):
                    $cMeta = $cats_hist[$ev['categorie']] ?? $cats_hist['evenement'];
                    $photoEv = cslmdb_url_image_plateforme('historique', $ev['photo'] ?? null, '');
                ?>
                <div class="cslmdb-timeline-item">
                    <span class="cslmdb-timeline-dot" aria-hidden="true"></span>
                    <div class="card-glass p-4">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                            <span class="text-mono text-accent fw-bold fs-5"><?php echo (int) $ev['annee']; ?></span>
                            <span class="badge bg-<?php echo e($cMeta['badge']); ?>">
                                <i class="fas <?php echo e($cMeta['icon']); ?> me-1"></i><?php echo e($cMeta['label']); ?>
                            </span>
                        </div>
                        <h3 class="h5 text-white mb-2"><?php echo e($ev['titre']); ?></h3>
                        <p class="text-secondary mb-0"><?php echo nl2br(e($ev['description'])); ?></p>
                        <?php if ($photoEv): ?>
                            <div class="mt-3">
                                <img src="<?php echo e($photoEv); ?>" alt="<?php echo e($ev['titre']); ?>" class="cslmdb-timeline-photo">
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- 4. Formulaire d'inscription à l'annuaire Alumni -->
    <section id="inscription-alumni">
        <div class="card-glass p-4 p-md-5">
            <div class="text-center mb-4">
                <h2 class="h3 text-white mb-2"><i class="fas fa-graduation-cap text-accent me-2"></i>Vous êtes un ancien membre du CSLMDB ?</h2>
                <p class="text-secondary mb-0">
                    Demandez votre inscription dans la galerie des Alumni. Après validation par l'administration, votre profil rejoindra la communauté.
                </p>
            </div>

            <form method="post" action="alumni.php#inscription-alumni" enctype="multipart/form-data" class="row g-3">
                <?php echo cslmdb_csrf_input(); ?>
                <div style="position:absolute;left:-9999px;" aria-hidden="true">
                    <input type="text" name="website" tabindex="-1" autocomplete="off">
                </div>

                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Prénom *</label>
                    <input type="text" name="prenom" class="form-control form-control-glass <?php echo isset($erreurs_form['prenom']) ? 'is-invalid' : ''; ?>" required value="<?php echo e($form['prenom']); ?>">
                    <div class="invalid-feedback d-block"><?php echo e($erreurs_form['prenom'] ?? ''); ?></div>
                </div>
                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Nom *</label>
                    <input type="text" name="nom" class="form-control form-control-glass <?php echo isset($erreurs_form['nom']) ? 'is-invalid' : ''; ?>" required value="<?php echo e($form['nom']); ?>">
                    <div class="invalid-feedback d-block"><?php echo e($erreurs_form['nom'] ?? ''); ?></div>
                </div>
                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Promotion / Année de départ *</label>
                    <input type="text" name="promotion" class="form-control form-control-glass <?php echo isset($erreurs_form['promotion']) ? 'is-invalid' : ''; ?>" required placeholder="Ex: Promo 2024" value="<?php echo e($form['promotion']); ?>">
                    <div class="invalid-feedback d-block"><?php echo e($erreurs_form['promotion'] ?? ''); ?></div>
                </div>

                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Email (privé, non publié)</label>
                    <input type="email" name="email" class="form-control form-control-glass <?php echo isset($erreurs_form['email']) ? 'is-invalid' : ''; ?>" placeholder="exemple@gmail.com" value="<?php echo e($form['email']); ?>">
                    <div class="invalid-feedback d-block"><?php echo e($erreurs_form['email'] ?? ''); ?></div>
                </div>
                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Téléphone (privé, non publié)</label>
                    <input type="tel" name="telephone" class="form-control form-control-glass <?php echo isset($erreurs_form['telephone']) ? 'is-invalid' : ''; ?>" placeholder="77 123 45 67" value="<?php echo e($form['telephone']); ?>">
                    <div class="invalid-feedback d-block"><?php echo e($erreurs_form['telephone'] ?? ''); ?></div>
                </div>
                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Année d'adhésion au club</label>
                    <input type="number" name="annee_adhesion" class="form-control form-control-glass" min="1990" max="2035" placeholder="Ex: 2021" value="<?php echo e($form['annee_adhesion']); ?>">
                </div>

                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Ancienne fonction au CSLMDB</label>
                    <input type="text" name="ancienne_fonction" class="form-control form-control-glass" placeholder="Ex: Président, Secrétaire, Membre..." value="<?php echo e($form['ancienne_fonction']); ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Profession / Domaine d'activité</label>
                    <input type="text" name="profession" class="form-control form-control-glass" placeholder="Ex: Étudiant en génie logiciel, Ingénieur..." value="<?php echo e($form['profession']); ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Établissement actuel (facultatif)</label>
                    <input type="text" name="etablissement_actuel" class="form-control form-control-glass" placeholder="Ex: ESP, UCAD, UGB..." value="<?php echo e($form['etablissement_actuel']); ?>">
                </div>

                <div class="col-md-6">
                    <label class="form-label text-accent small fw-bold">Parcours académique</label>
                    <textarea name="parcours_academique" rows="3" class="form-control form-control-glass" placeholder="Études suivies après le Lycée Maba Diakhou Ba..."><?php echo e($form['parcours_academique']); ?></textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label text-accent small fw-bold">Réalisations &amp; distinctions</label>
                    <textarea name="realisations" rows="3" class="form-control form-control-glass" placeholder="Prix, concours remportés, projets marquants..."><?php echo e($form['realisations']); ?></textarea>
                </div>

                <div class="col-md-8">
                    <label class="form-label text-accent small fw-bold">Témoignage / Message aux nouveaux membres</label>
                    <textarea name="temoignage" rows="2" class="form-control form-control-glass" placeholder="Votre message ou conseil pour les élèves actuels du club..."><?php echo e($form['temoignage']); ?></textarea>
                </div>
                <div class="col-12">
                    <label class="form-label text-accent small fw-bold">Compétences clés &amp; Disponibilités (mentorat / conférences)</label>
                    <input type="text" name="competences" class="form-control form-control-glass mb-2" value="<?php echo e($form['competences']); ?>" placeholder="Ex: Programmation, Mathématiques, Énergies renouvelables...">
                    <div class="d-flex flex-wrap gap-4">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="req_dispo_mentor" name="disponible_mentorat" <?php echo !empty($form['disponible_mentorat']) ? 'checked' : ''; ?>>
                            <label class="form-check-label small" for="req_dispo_mentor">Disponible pour mentorer un membre</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="req_dispo_interv" name="disponible_interventions" <?php echo !empty($form['disponible_interventions']) ? 'checked' : ''; ?>>
                            <label class="form-check-label small" for="req_dispo_interv">Disponible pour intervenir lors d'ateliers / conférences</label>
                        </div>
                    </div>
                </div>
                <?php
                $alumni_form_photo_membre = null;
                if (isset($_SESSION['utilisateur_id'])) {
                    try {
                        $stmtFMP = $mysqli->prepare("SELECT photo FROM membres WHERE id = ? LIMIT 1");
                        $fmpUid = (int) $_SESSION['utilisateur_id'];
                        $stmtFMP->bind_param("i", $fmpUid);
                        $stmtFMP->execute();
                        if ($rFMP = $stmtFMP->get_result()->fetch_assoc()) {
                            $alumni_form_photo_membre = !empty($rFMP['photo']) ? $rFMP['photo'] : null;
                        }
                        $stmtFMP->close();
                    } catch (Throwable $e) {
                        error_log('CSLMDB alumni form photo check: ' . $e->getMessage());
                    }
                }
                $alumni_form_preview = cslmdb_resoudre_photo_profil('alumni', null, $alumni_form_photo_membre, '');
                $alumni_photo_requise = empty($alumni_form_photo_membre);
                ?>
                <div class="col-md-4">
                    <label class="form-label text-accent small fw-bold">Photo de profil <?php echo $alumni_photo_requise ? '<span class="text-danger">*</span>' : ''; ?> (max 4 Mo)</label>
                    <div class="d-flex align-items-center gap-3">
                        <img id="preview-alumni-photo" src="<?php echo e($alumni_form_preview); ?>" onerror="this.src='assets/default-avatar.svg'" alt="Aperçu photo" class="rounded-circle border border-info flex-shrink-0" style="width:52px;height:52px;object-fit:cover;object-position:center top;">
                        <input type="file" id="input-alumni-photo" name="photo" class="form-control form-control-glass <?php echo isset($erreurs_form['photo']) ? 'is-invalid' : ''; ?>" accept="image/jpeg,image/png,image/webp" <?php echo $alumni_photo_requise ? 'required' : ''; ?>>
                    </div>
                    <?php if (!$alumni_photo_requise): ?>
                        <small class="text-muted">Votre photo de membre sera utilisée si vous laissez ce champ vide.</small>
                    <?php endif; ?>
                    <div class="invalid-feedback d-block"><?php echo e($erreurs_form['photo'] ?? ''); ?></div>
                </div>

                <div class="col-12">
                    <div class="p-3 rounded-3" style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.1);">
                        <div class="small text-accent fw-bold mb-2"><i class="fas fa-lock me-1"></i>Choix de confidentialité publique (e-mail et téléphone restent toujours privés) :</div>
                        <div class="d-flex flex-wrap gap-4">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="al_aff_photo" name="afficher_photo" <?php echo $form['afficher_photo'] ? 'checked' : ''; ?>>
                                <label class="form-check-label small" for="al_aff_photo">Afficher ma photo</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="al_aff_etab" name="afficher_etablissement" <?php echo $form['afficher_etablissement'] ? 'checked' : ''; ?>>
                                <label class="form-check-label small" for="al_aff_etab">Afficher mon établissement actuel</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="al_aff_prof" name="afficher_profession" <?php echo $form['afficher_profession'] ? 'checked' : ''; ?>>
                                <label class="form-check-label small" for="al_aff_prof">Afficher ma profession / domaine</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="al_aff_parc" name="afficher_parcours" <?php echo $form['afficher_parcours'] ? 'checked' : ''; ?>>
                                <label class="form-check-label small" for="al_aff_parc">Afficher mon parcours académique</label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-12 text-center mt-4">
                    <button type="submit" name="demande_alumni" class="btn btn-accent btn-lg rounded-pill px-5">
                        <i class="fas fa-paper-plane me-2"></i>Envoyer ma demande Alumni
                    </button>
                </div>
            </form>
        </div>
    </section>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    [
        ['input-alumni-photo', 'preview-alumni-photo'],
        ['input-alumni-edit-photo', 'preview-alumni-edit-photo']
    ].forEach(function(pair) {
        const inp = document.getElementById(pair[0]);
        const img = document.getElementById(pair[1]);
        if (!inp || !img) return;
        inp.addEventListener('change', function() {
            const f = this.files && this.files[0];
            if (!f) return;
            if (f.size > 4 * 1024 * 1024) {
                alert('La photo ne doit pas dépasser 4 Mo.');
                this.value = '';
                return;
            }
            const reader = new FileReader();
            reader.onload = (ev) => { img.src = ev.target.result; };
            reader.readAsDataURL(f);
        });
    });
});
</script>

<?php require_once 'includes/footer.php'; ?>
