<?php
// Page Mon espace - Espace personnel du membre (profil, sécurité & carte officielle CSLMDB)
require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/cartes_membres.php';
require_once 'includes/plateforme.php';
require_once 'includes/modules/etape4_communaute_mentorat.php';

session_start();

if (!estConnecte()) {
    $_SESSION['message'] = "Vous devez être connecté pour accéder à votre espace membre.";
    $_SESSION['type_message'] = "error";
    rediriger('connexion.php');
}

cslmdb_assurer_schema_cartes($mysqli);
cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape4($mysqli);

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
        $competences        = trim((string) ($_POST['alumni_competences'] ?? ''));
        $dispo_mentorat     = isset($_POST['alumni_disponible_mentorat']) ? 1 : 0;
        $dispo_interv       = isset($_POST['alumni_disponible_interventions']) ? 1 : 0;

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
                            competences = ?, disponible_mentorat = ?, disponible_interventions = ?,
                            photo = ?, afficher_etablissement = ?, afficher_profession = ?, afficher_parcours = ?, afficher_photo = ?,
                            statut = ?, edit_token = ?
                        WHERE id = ? AND membre_id = ?
                    ");
                    $stmtUpAl->bind_param(
                        "sisssssssiisiiiissii",
                        $promotion,
                        $annee_adhesion_val,
                        $ancienne_fonction,
                        $parcours,
                        $etablissement,
                        $profession,
                        $realisations,
                        $temoignage,
                        $competences,
                        $dispo_mentorat,
                        $dispo_interv,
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
                         competences, disponible_mentorat, disponible_interventions,
                         afficher_etablissement, afficher_profession, afficher_parcours, afficher_photo, statut, edit_token)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'en_attente', ?)
                    ");
                    $stmtInAl->bind_param(
                        "issssssisssssssiiiiiis",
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
                        $competences,
                        $dispo_mentorat,
                        $dispo_interv,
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

// 5. Profil scientifique & préférences de notifications
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['maj_profil_scientifique'])) {
    $onglet_force = 'competences';
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $error = "Jeton de sécurité expiré. Veuillez réessayer.";
    } else {
        $bio            = trim((string) ($_POST['bio'] ?? ''));
        $domaines_val   = cslmdb_domaines_scientifiques();
        $domaines_chois = isset($_POST['domaines_interet']) && is_array($_POST['domaines_interet'])
            ? array_values(array_intersect($_POST['domaines_interet'], $domaines_val))
            : [];
        $domaines_str   = mb_substr(implode(', ', $domaines_chois), 0, 255, 'UTF-8');
        $dispo          = nettoyer($_POST['disponibilite'] ?? '');
        $portfolio      = trim((string) ($_POST['lien_portfolio'] ?? ''));
        $n_internes     = isset($_POST['notif_internes']) ? 1 : 0;
        $n_email        = isset($_POST['notif_email']) ? 1 : 0;

        if ($portfolio !== '' && !preg_match('#^https?://#i', $portfolio)) {
            $error = "Le lien portfolio doit commencer par http:// ou https://.";
        } else {
            $portBdd = ($portfolio !== '') ? substr($portfolio, 0, 255) : null;
            $dispoBdd = ($dispo !== '') ? mb_substr($dispo, 0, 120, 'UTF-8') : null;
            $bioBdd = ($bio !== '') ? mb_substr($bio, 0, 1200, 'UTF-8') : null;
            $domBdd = ($domaines_str !== '') ? $domaines_str : null;
            $stmtProf = $mysqli->prepare("
                UPDATE membres
                SET bio = ?, domaines_interet = ?, disponibilite = ?, lien_portfolio = ?, notif_internes = ?, notif_email = ?
                WHERE id = ?
            ");
            $stmtProf->bind_param("ssssiii", $bioBdd, $domBdd, $dispoBdd, $portBdd, $n_internes, $n_email, $utilisateur_id);
            if ($stmtProf->execute()) {
                $success = "Votre profil scientifique et vos préférences de notification ont été enregistrés.";
            } else {
                $error = "Impossible de mettre à jour votre profil scientifique.";
            }
            $stmtProf->close();
        }
    }
}

// 6. Déclarer ou supprimer une compétence scientifique
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajouter_competence'])) {
    $onglet_force = 'competences';
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $error = "Jeton de sécurité expiré. Veuillez réessayer.";
    } else {
        $domaines_val = cslmdb_domaines_scientifiques();
        $niveaux_val  = array_keys(cslmdb_niveaux_competence());
        $domaine      = trim((string) ($_POST['comp_domaine'] ?? ''));
        $competence   = nettoyer($_POST['comp_nom'] ?? '');
        $niveau       = in_array($_POST['comp_niveau'] ?? '', $niveaux_val, true) ? $_POST['comp_niveau'] : 'intermediaire';
        $peut_mentor  = isset($_POST['comp_peut_mentorer']) ? 1 : 0;

        if (!in_array($domaine, $domaines_val, true)) {
            $error = "Veuillez choisir un domaine scientifique valide.";
        } elseif ($competence === '' || mb_strlen($competence, 'UTF-8') < 2 || mb_strlen($competence, 'UTF-8') > 120) {
            $error = "Veuillez saisir une compétence (2 à 120 caractères).";
        } else {
            $stmtComp = $mysqli->prepare("
                INSERT INTO membre_competences (membre_id, domaine, competence, niveau, peut_mentorer, statut_validation)
                VALUES (?, ?, ?, ?, ?, 'en_attente')
            ");
            $stmtComp->bind_param("isssi", $utilisateur_id, $domaine, $competence, $niveau, $peut_mentor);
            if ($stmtComp->execute()) {
                $cid = (int) $stmtComp->insert_id;
                cslmdb_log_audit($mysqli, 'competence_soumise', 'membre_competences', $cid, "$domaine - $competence", 'membre', $utilisateur_id);
                cslmdb_notifier_admins_par_permission(
                    $mysqli,
                    'membres',
                    'competence',
                    'Nouvelle compétence à valider',
                    "Un membre a soumis la compétence \"$competence\" ($domaine).",
                    'gestion-roles.php?tab=competences'
                );
                $success = "Compétence ajoutée et transmise à l'administration pour validation.";
            } else {
                $error = "Impossible d'enregistrer cette compétence.";
            }
            $stmtComp->close();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['supprimer_competence'])) {
    $onglet_force = 'competences';
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $error = "Jeton de sécurité expiré.";
    } else {
        $cid = (int) ($_POST['comp_id'] ?? 0);
        if ($cid > 0) {
            $stmtDelC = $mysqli->prepare("DELETE FROM membre_competences WHERE id = ? AND membre_id = ?");
            $stmtDelC->bind_param("ii", $cid, $utilisateur_id);
            $stmtDelC->execute();
            $stmtDelC->close();
            $success = "Compétence retirée de votre profil.";
        }
    }
}

// 7. Notifications internes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['marquer_notif_lue'])) {
    $onglet_force = 'notifications';
    if (cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        cslmdb_marquer_notifications_lues($mysqli, 'membre', $utilisateur_id, (int) ($_POST['notif_id'] ?? 0));
        $success = "Notification marquée comme lue.";
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['marquer_toutes_notifs_lues'])) {
    $onglet_force = 'notifications';
    if (cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        cslmdb_marquer_notifications_lues($mysqli, 'membre', $utilisateur_id, null);
        $success = "Toutes vos notifications ont été marquées comme lues.";
    }
}

// Récupérer les infos à jour du membre + sa carte officielle
$membre = cslmdb_obtenir_carte_par_membre($mysqli, $utilisateur_id);

// Charger les infos Phase 1 & Étape 1 (annuaire, commission, alumni, compétences, notifications)
$membre_phase1 = [
    'est_alumni' => 0,
    'commission_id' => null,
    'commission_nom' => '',
    'fonction_club' => '',
    'promotion' => '',
    'annee_adhesion' => null,
    'bio' => '',
    'domaines_interet' => '',
    'disponibilite' => '',
    'lien_portfolio' => '',
    'notif_internes' => 1,
    'notif_email' => 0,
    'notif_push' => 0,
    'afficher_dans_annuaire' => 1,
    'afficher_photo_annuaire' => 1,
    'afficher_classe_annuaire' => 1,
    'afficher_commission_annuaire' => 1,
];
try {
    $stmtP1 = $mysqli->prepare("
        SELECT m.est_alumni, m.commission_id, m.fonction_club, m.promotion, m.annee_adhesion,
               m.bio, m.domaines_interet, m.disponibilite, m.lien_portfolio,
               m.notif_internes, m.notif_email, m.notif_push,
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

$mes_competences = [];
try {
    $stmtLC = $mysqli->prepare("SELECT * FROM membre_competences WHERE membre_id = ? ORDER BY FIELD(statut_validation, 'valide', 'en_attente', 'refuse'), created_at DESC");
    $stmtLC->bind_param("i", $utilisateur_id);
    $stmtLC->execute();
    $mes_competences = $stmtLC->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtLC->close();
} catch (Throwable $e) {
    error_log('CSLMDB mon-espace competences warning: ' . $e->getMessage());
}

$mes_notifications = cslmdb_lister_notifications($mysqli, 'membre', $utilisateur_id, 30);
$nb_notifs_non_lues = cslmdb_compter_notifications_non_lues($mysqli, 'membre', $utilisateur_id);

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
    : ((isset($_GET['tab']) && in_array($_GET['tab'], ['carte', 'infos', 'security', 'alumni', 'competences', 'notifications'], true))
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

                    <?php if ($membre['statut'] === 'en_attente'):
                        $fraisMembre = cslmdb_frais_inscription_par_profil($membre['profile_type'] ?? 'eleve');
                    ?>
                        <div class="alert glass-alert mb-3 text-start">
                            <div class="d-flex">
                                <div class="me-2"><i class="fas fa-exclamation-triangle text-warning"></i></div>
                                <div>
                                    <h6 class="alert-heading fs-6 fw-bold mb-1">Cotisation requise (<?php echo e($fraisMembre['profil']); ?>)</h6>
                                    <p class="mb-0 small">Réglez <strong><?php echo e($fraisMembre['libelle']); ?></strong> au trésorier (75 642 91 13 / 78 244 01 70) pour activer votre compte et recevoir votre carte officielle.</p>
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
                        <a href="passeport-scientifique.php" class="btn btn-outline-info btn-sm rounded-pill">
                            <i class="fas fa-passport me-2"></i>MON PASSEPORT SCIENTIFIQUE
                        </a>
                        <?php if (function_exists('cslmdb_attendance_compter_reunions_actives_agent') && ($nb_ag_r = cslmdb_attendance_compter_reunions_actives_agent($mysqli, $utilisateur_id)) > 0): ?>
                            <a href="pointage-agent.php" class="btn btn-info text-dark fw-bold btn-sm rounded-pill">
                                <i class="fas fa-qrcode me-2"></i>ESPACE AGENT DE POINTAGE (<?php echo (int) $nb_ag_r; ?>)
                            </a>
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
                        <li class="nav-item" role="presentation">
                            <button class="nav-link <?php echo ($onglet_initial === 'competences') ? 'active' : ''; ?>" id="pills-competences-tab" data-bs-toggle="pill" data-bs-target="#pills-competences" type="button" role="tab" aria-selected="<?php echo ($onglet_initial === 'competences') ? 'true' : 'false'; ?>">
                                <i class="fas fa-award me-2"></i>Compétences
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link <?php echo ($onglet_initial === 'notifications') ? 'active' : ''; ?>" id="pills-notifications-tab" data-bs-toggle="pill" data-bs-target="#pills-notifications" type="button" role="tab" aria-selected="<?php echo ($onglet_initial === 'notifications') ? 'true' : 'false'; ?>">
                                <i class="fas fa-bell me-2"></i>Notifications<?php if ($nb_notifs_non_lues > 0): ?><span class="badge bg-danger ms-1"><?php echo (int) $nb_notifs_non_lues; ?></span><?php endif; ?>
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
                                        <div class="d-flex align-items-center gap-2 flex-wrap">
                                            <a href="alumni-diplomes.php" class="btn btn-sm btn-warning text-dark fw-bold rounded-pill">
                                                <i class="fas fa-award me-1"></i>Mes Attestations &amp; Diplômes (PDF / ZIP)
                                            </a>
                                            <span class="badge <?php echo $stAlCls; ?>"><?php echo $stAlLbl; ?></span>
                                        </div>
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
                                        <div class="col-12">
                                            <label class="form-label text-accent small text-uppercase fw-bold">Compétences clés &amp; domaines d'expertise</label>
                                            <input type="text" class="form-control form-control-glass" name="alumni_competences" placeholder="Ex: Python, IA, Électronique, Prépa Maths, Gestion de projet..." value="<?php echo htmlspecialchars($alumni_profil['competences'] ?? ''); ?>">
                                        </div>
                                        <div class="col-md-6">
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" name="alumni_disponible_mentorat" id="al_sw_mentor" value="1" <?php echo (!empty($alumni_profil['disponible_mentorat'])) ? 'checked' : ''; ?>>
                                                <label class="form-check-label text-light small" for="al_sw_mentor">Disponible pour mentorer un élève</label>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" name="alumni_disponible_interventions" id="al_sw_interv" value="1" <?php echo (!empty($alumni_profil['disponible_interventions'])) ? 'checked' : ''; ?>>
                                                <label class="form-check-label text-light small" for="al_sw_interv">Disponible pour ateliers / conférences</label>
                                            </div>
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

                        <!-- Onglet Compétences, Profil scientifique & Préférences notifications -->
                        <div class="tab-pane fade <?php echo ($onglet_initial === 'competences') ? 'show active' : ''; ?>" id="pills-competences" role="tabpanel">
                            <?php
                            $domaines_eco = cslmdb_domaines_scientifiques();
                            $niveaux_eco  = cslmdb_niveaux_competence();
                            $mes_domaines_actifs = array_filter(array_map('trim', explode(',', (string) ($membre_phase1['domaines_interet'] ?? ''))));
                            ?>
                            <div class="mb-4 p-3 rounded border border-info border-opacity-25 bg-dark bg-opacity-50">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                    <div>
                                        <h5 class="text-white mb-1"><i class="fas fa-atom text-accent me-2"></i>Mon Profil Scientifique</h5>
                                        <small class="text-muted">Bio, domaines d'intérêt, portfolio et préférences de notifications.</small>
                                    </div>
                                    <a href="passeport-scientifique.php" class="btn btn-sm btn-accent rounded-pill px-3">
                                        <i class="fas fa-passport me-1"></i>Voir mon passeport
                                    </a>
                                </div>
                                <form method="post" action="mon-espace.php?tab=competences">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                    <div class="mb-3">
                                        <label class="form-label text-accent small text-uppercase fw-bold">Bio scientifique</label>
                                        <textarea name="bio" class="form-control form-control-glass" rows="2" placeholder="Présentez vos centres d'intérêt scientifiques et objectifs..."><?php echo htmlspecialchars($membre_phase1['bio'] ?? ''); ?></textarea>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label text-accent small text-uppercase fw-bold">Domaines d'intérêt</label>
                                        <div class="d-flex flex-wrap gap-2">
                                            <?php foreach ($domaines_eco as $dom):
                                                $chk = in_array($dom, $mes_domaines_actifs, true);
                                            ?>
                                                <label class="badge bg-dark border <?php echo $chk ? 'border-info text-accent' : 'border-secondary text-secondary'; ?> px-2 py-2" style="cursor:pointer;">
                                                    <input type="checkbox" class="form-check-input me-1" name="domaines_interet[]" value="<?php echo htmlspecialchars($dom); ?>" <?php echo $chk ? 'checked' : ''; ?>>
                                                    <?php echo htmlspecialchars($dom); ?>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                    <div class="row g-3 mb-3">
                                        <div class="col-md-6">
                                            <label class="form-label text-accent small text-uppercase fw-bold">Disponibilité (projets / mentorat)</label>
                                            <input type="text" name="disponibilite" class="form-control form-control-glass" placeholder="Ex: Mercredi et samedi après-midi" value="<?php echo htmlspecialchars($membre_phase1['disponibilite'] ?? ''); ?>">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label text-accent small text-uppercase fw-bold">Lien portfolio / GitHub (optionnel)</label>
                                            <input type="url" name="lien_portfolio" class="form-control form-control-glass" placeholder="https://..." value="<?php echo htmlspecialchars($membre_phase1['lien_portfolio'] ?? ''); ?>">
                                        </div>
                                    </div>
                                    <div class="p-3 rounded border border-secondary mb-3">
                                        <div class="small text-accent fw-bold mb-2">Préférences de notifications :</div>
                                        <div class="d-flex flex-wrap gap-4">
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" name="notif_internes" id="sw_ni" value="1" <?php echo ((int) ($membre_phase1['notif_internes'] ?? 1) === 1) ? 'checked' : ''; ?>>
                                                <label class="form-check-label small text-light" for="sw_ni">Notifications internes</label>
                                            </div>
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" name="notif_email" id="sw_ne" value="1" <?php echo ((int) ($membre_phase1['notif_email'] ?? 0) === 1) ? 'checked' : ''; ?>>
                                                <label class="form-check-label small text-light" for="sw_ne">Rappels par e-mail (si activés)</label>
                                            </div>
                                            <span class="small text-muted align-self-center">
                                                <i class="fas fa-bell-slash me-1"></i>Push navigateur : <?php echo cslmdb_web_push_est_configure() ? 'disponible' : 'à configurer (VAPID requis)'; ?>
                                            </span>
                                        </div>
                                    </div>
                                    <div class="text-end">
                                        <button type="submit" name="maj_profil_scientifique" class="btn btn-glass btn-sm rounded-pill px-4">
                                            <i class="fas fa-save me-2"></i>Enregistrer le profil
                                        </button>
                                    </div>
                                </form>
                            </div>

                            <div class="p-3 rounded border border-secondary bg-dark bg-opacity-50">
                                <h5 class="text-white mb-2"><i class="fas fa-award text-accent me-2"></i>Mes Compétences Déclarées</h5>
                                <p class="small text-muted mb-3">Chaque compétence validée par l'administration enrichit votre Passeport scientifique et prépare votre rôle de mentor.</p>

                                <form method="post" action="mon-espace.php?tab=competences" class="row g-2 align-items-end mb-4">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                    <div class="col-md-4">
                                        <label class="form-label text-accent small fw-bold">Domaine *</label>
                                        <select name="comp_domaine" class="form-select form-control-glass" required>
                                            <option value="">Choisir...</option>
                                            <?php foreach ($domaines_eco as $dom): ?>
                                                <option value="<?php echo htmlspecialchars($dom); ?>"><?php echo htmlspecialchars($dom); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label text-accent small fw-bold">Compétence *</label>
                                        <input type="text" name="comp_nom" class="form-control form-control-glass" placeholder="Ex: Python, Arduino, Algèbre..." required>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label text-accent small fw-bold">Niveau</label>
                                        <select name="comp_niveau" class="form-select form-control-glass">
                                            <?php foreach ($niveaux_eco as $kN => $vN): ?>
                                                <option value="<?php echo htmlspecialchars($kN); ?>"><?php echo htmlspecialchars($vN); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-2 d-grid">
                                        <button type="submit" name="ajouter_competence" class="btn btn-accent btn-sm rounded-pill">
                                            <i class="fas fa-plus me-1"></i>Ajouter
                                        </button>
                                    </div>
                                    <div class="col-12">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" name="comp_peut_mentorer" id="comp_mentorer" value="1">
                                            <label class="form-check-label small text-light" for="comp_mentorer">Je souhaite pouvoir mentorer d'autres membres dans cette compétence (après validation admin)</label>
                                        </div>
                                    </div>
                                </form>

                                <?php if (empty($mes_competences)): ?>
                                    <div class="small text-secondary text-center py-3">Aucune compétence déclarée pour le moment.</div>
                                <?php else: ?>
                                    <div class="d-flex flex-column gap-2">
                                        <?php foreach ($mes_competences as $mc):
                                            $st = $mc['statut_validation'];
                                            $stCls = ($st === 'valide') ? 'bg-success' : (($st === 'refuse') ? 'bg-danger' : 'bg-warning text-dark');
                                            $stLbl = ($st === 'valide') ? 'Validée' : (($st === 'refuse') ? 'Refusée' : 'En attente');
                                        ?>
                                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 p-2 px-3 rounded border border-secondary border-opacity-50">
                                                <div>
                                                    <span class="badge bg-dark border border-info text-accent me-1"><?php echo htmlspecialchars($mc['domaine']); ?></span>
                                                    <strong class="text-white"><?php echo htmlspecialchars($mc['competence']); ?></strong>
                                                    <small class="text-muted ms-1">(<?php echo htmlspecialchars($niveaux_eco[$mc['niveau']] ?? $mc['niveau']); ?>)</small>
                                                    <?php if (!empty($mc['peut_mentorer'])): ?>
                                                        <span class="badge bg-info text-dark ms-1">Mentorat</span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="d-flex align-items-center gap-2">
                                                    <span class="badge <?php echo $stCls; ?>"><?php echo $stLbl; ?></span>
                                                    <form method="post" action="mon-espace.php?tab=competences" class="d-inline" onsubmit="return confirm('Retirer cette compétence ?');">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                                        <input type="hidden" name="comp_id" value="<?php echo (int) $mc['id']; ?>">
                                                        <button type="submit" name="supprimer_competence" class="btn btn-sm btn-outline-danger border-0" title="Retirer"><i class="fas fa-trash"></i></button>
                                                    </form>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Onglet Notifications Internes -->
                        <div class="tab-pane fade <?php echo ($onglet_initial === 'notifications') ? 'show active' : ''; ?>" id="pills-notifications" role="tabpanel">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                <h5 class="text-white mb-0"><i class="fas fa-bell text-accent me-2"></i>Centre de Notifications</h5>
                                <?php if ($nb_notifs_non_lues > 0): ?>
                                    <form method="post" action="mon-espace.php?tab=notifications">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                        <button type="submit" name="marquer_toutes_notifs_lues" class="btn btn-sm btn-glass rounded-pill">
                                            <i class="fas fa-check-double me-1"></i>Tout marquer comme lu
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>

                            <?php if (empty($mes_notifications)): ?>
                                <div class="p-4 rounded border border-secondary text-center text-secondary">
                                    <i class="fas fa-inbox fa-2x text-accent mb-2"></i>
                                    <p class="mb-0 small">Vous n'avez aucune notification pour le moment.</p>
                                </div>
                            <?php else: ?>
                                <div class="d-flex flex-column gap-2">
                                    <?php foreach ($mes_notifications as $nf):
                                        $non_lu = empty($nf['lu']);
                                    ?>
                                        <div class="p-3 rounded border <?php echo $non_lu ? 'border-info bg-dark' : 'border-secondary border-opacity-50 bg-dark bg-opacity-50'; ?>">
                                            <div class="d-flex justify-content-between align-items-start gap-2">
                                                <div>
                                                    <div class="fw-bold <?php echo $non_lu ? 'text-accent' : 'text-white'; ?>">
                                                        <?php if ($non_lu): ?><span class="badge bg-info text-dark me-1">Nouveau</span><?php endif; ?>
                                                        <?php echo htmlspecialchars($nf['titre']); ?>
                                                    </div>
                                                    <p class="small text-secondary mb-1 mt-1"><?php echo htmlspecialchars($nf['message']); ?></p>
                                                    <small class="text-muted"><?php echo htmlspecialchars($nf['created_at']); ?></small>
                                                    <?php if (!empty($nf['lien'])): ?>
                                                        <a href="<?php echo htmlspecialchars($nf['lien']); ?>" class="small text-accent ms-2 text-decoration-none">Ouvrir <i class="fas fa-arrow-right ms-1"></i></a>
                                                    <?php endif; ?>
                                                </div>
                                                <?php if ($non_lu): ?>
                                                    <form method="post" action="mon-espace.php?tab=notifications">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                                        <input type="hidden" name="notif_id" value="<?php echo (int) $nf['id']; ?>">
                                                        <button type="submit" name="marquer_notif_lue" class="btn btn-sm btn-glass" title="Marquer comme lu"><i class="fas fa-check"></i></button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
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
