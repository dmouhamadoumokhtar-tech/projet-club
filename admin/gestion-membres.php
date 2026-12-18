<?php
/**
 * Gestion des membres du Club Scientifique (CSLMDB)
 * - Affichage du type de profil (Élève / Professeur / Autre)
 * - Filtres par profil + recherche rapide
 * - Validation / rejet / dévalidation / suppression + génération automatique de carte
 * - Modification complète des informations d'un membre (modale sécurisée CSRF)
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/cartes_membres.php';
require_once '../includes/plateforme.php';
require_once '../includes/config_mail.php';
require_once '../includes/mail_inscription.php';
require_once '../includes/whatsapp.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_colonne_mail_inscription($mysqli);

session_start();

cslmdb_exiger_permission('membres');

// Paramètres d'onglet, filtre profil et recherche
$tab_demande = $_GET['tab'] ?? (($_GET['filtre'] ?? '') === 'en_attente' ? 'attente' : 'attente');
$active_tab = in_array($tab_demande, ['attente', 'valides', 'refuses'], true) ? $tab_demande : 'attente';

$filtre_profil = strtolower(trim((string) ($_GET['profil'] ?? 'tous')));
if (!in_array($filtre_profil, ['tous', 'eleve', 'professeur', 'autre'], true)) {
    $filtre_profil = 'tous';
}
$recherche_q = trim((string) ($_GET['q'] ?? ''));

function cslmdb_build_membres_redirect($tab, $profil = 'tous', $q = '') {
    $params = ['tab' => in_array($tab, ['attente', 'valides', 'refuses'], true) ? $tab : 'attente'];
    if (in_array($profil, ['eleve', 'professeur', 'autre'], true)) {
        $params['profil'] = $profil;
    }
    if ($q !== '') {
        $params['q'] = $q;
    }
    return 'gestion-membres.php?' . http_build_query($params);
}

// Réglages globaux de confidentialité de l'annuaire public
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['maj_confidentialite_annuaire'])) {
    $ret_tab = (string) ($_POST['tab'] ?? 'attente');
    $ret_prof = strtolower(trim((string) ($_POST['return_profil'] ?? 'tous')));
    $ret_q = trim((string) ($_POST['return_q'] ?? ''));

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
    } else {
        $cles = [
            'annuaire_afficher_photo',
            'annuaire_afficher_numero',
            'annuaire_afficher_classe',
            'annuaire_afficher_commission',
            'annuaire_afficher_fonction',
            'annuaire_afficher_annee',
        ];
        foreach ($cles as $cle) {
            cslmdb_set_setting($mysqli, $cle, isset($_POST[$cle]) ? '1' : '0');
        }
        cslmdb_log_audit($mysqli, 'annuaire_settings_maj', 'site_settings', null, 'Paramètres de visibilité annuaire mis à jour');
        $_SESSION['message'] = "Les règles de confidentialité de l'annuaire public ont été enregistrées.";
        $_SESSION['type_message'] = "success";
    }
    rediriger(cslmdb_build_membres_redirect($ret_tab, $ret_prof, $ret_q));
}

// Envoi groupé des e-mails d'accusé d'inscription aux membres en attente
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['envoyer_mails_attente_lot'])) {
    $ret_tab = (string) ($_POST['tab'] ?? 'attente');
    $ret_prof = strtolower(trim((string) ($_POST['return_profil'] ?? 'tous')));
    $ret_q = trim((string) ($_POST['return_q'] ?? ''));

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
    } else {
        $mode_lot = (($_POST['mode_lot'] ?? 'non_notifies') === 'tous') ? 'tous' : 'non_notifies';
        try {
            $sqlLot = "SELECT id, nom, prenom, email, telephone, profile_type
                       FROM membres
                       WHERE statut = 'en_attente'
                         AND email IS NOT NULL
                         AND TRIM(email) <> ''";
            if ($mode_lot === 'non_notifies') {
                $sqlLot .= " AND mail_inscription_envoye_at IS NULL";
            }
            $sqlLot .= " ORDER BY date_candidature DESC";

            $resLot = $mysqli->query($sqlLot);
            $candidats = $resLot ? $resLot->fetch_all(MYSQLI_ASSOC) : [];

            if (empty($candidats)) {
                $_SESSION['message'] = "Aucun membre en attente avec adresse e-mail valide à notifier.";
                $_SESSION['type_message'] = "info";
            } else {
                $resEnvoi = cslmdb_envoyer_lot_mail_inscription_recue($mysqli, $candidats);
                $nbSent = (int) ($resEnvoi['sent'] ?? 0);
                $nbFailed = (int) ($resEnvoi['failed'] ?? 0);
                $errSmtp = trim((string) ($resEnvoi['error'] ?? ''));

                cslmdb_log_audit(
                    $mysqli,
                    'membre_mail_inscription_lot',
                    'membres',
                    null,
                    "mode={$mode_lot}; sent={$nbSent}; failed={$nbFailed}"
                );

                if ($nbSent > 0 && $nbFailed === 0) {
                    $_SESSION['message'] = "<strong>{$nbSent}</strong> e-mail(s) d'accusé d'inscription et d'instructions de paiement envoyé(s) avec succès.";
                    $_SESSION['type_message'] = "success";
                } elseif ($nbSent > 0) {
                    $_SESSION['message'] = "<strong>{$nbSent}</strong> e-mail(s) envoyé(s), <strong>{$nbFailed}</strong> en échec" . ($errSmtp !== '' ? " (" . e($errSmtp) . ")" : "") . ".";
                    $_SESSION['type_message'] = "warning";
                } else {
                    $_SESSION['message'] = "Aucun e-mail n'a pu être envoyé ({$nbFailed} échec(s))" . ($errSmtp !== '' ? " : " . e($errSmtp) : "") . ".";
                    $_SESSION['type_message'] = "error";
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB lot mail inscription error: ' . $e->getMessage());
            $_SESSION['message'] = "Une erreur est survenue lors de l'envoi groupé des e-mails.";
            $_SESSION['type_message'] = "error";
        }
    }
    rediriger(cslmdb_build_membres_redirect($ret_tab, $ret_prof, $ret_q));
}

// Traitement des actions POST sécurisées par CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['id'])) {
    $current_tab_for_redirect = (string) ($_POST['tab'] ?? 'attente');
    $current_profil_for_redirect = strtolower(trim((string) ($_POST['return_profil'] ?? 'tous')));
    $current_q_for_redirect = trim((string) ($_POST['return_q'] ?? ''));

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger(cslmdb_build_membres_redirect($current_tab_for_redirect, $current_profil_for_redirect, $current_q_for_redirect));
    }

    $id = (int) $_POST['id'];
    $action = (string) $_POST['action'];

    if ($action === 'valider') {
        try {
            $admin_id = isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null;
            $resultat_carte = cslmdb_valider_et_generer_carte($mysqli, $id, $admin_id, true);

            if (!$resultat_carte['ok']) {
                $_SESSION['message'] = "Validation impossible : " . e($resultat_carte['erreur']);
                $_SESSION['type_message'] = "error";
            } else {
                $membre_info = $resultat_carte['membre'];
                $carte_info = $resultat_carte['carte'];
                $numero_attribue = $carte_info['numero_membre'];

                if ($membre_info && !empty($membre_info['email'])) {
                    try {
                        require_once '../includes/SMTPMailer.php';
                        $mailer = new SMTPMailer(SMTP_USER, SMTP_PASS);

                        $to = $membre_info['email'];
                        $subject = "Validation de votre compte & Carte Officielle " . $numero_attribue . " - CSLMDB";
                        $espace_url = cslmdb_base_url() . "/mon-espace.php?tab=carte";

                        $message = "<!DOCTYPE html><html lang='fr'><head><meta charset='UTF-8'><title>Bienvenue au CSLMDB</title></head><body>"
                            . "<h2 style='color: #0d6efd;'>Félicitations " . e($membre_info['prenom']) . " !</h2>"
                            . "<p>Votre demande d'adhésion au <strong>Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB)</strong> a été validée avec succès par l'administration.</p>"
                            . "<p>Votre <strong>carte officielle de membre</strong> a été générée automatiquement sous le numéro : <strong style='font-family:monospace;font-size:15px;'>" . e($numero_attribue) . "</strong>.</p>"
                            . "<p>Connectez-vous à votre espace membre pour consulter votre carte (recto/verso) et la télécharger en PDF ou en image.</p>"
                            . "<p><a href='" . htmlspecialchars($espace_url, ENT_QUOTES, 'UTF-8') . "' style='background-color: #0d6efd; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display:inline-block;'>Voir ma carte officielle</a></p>"
                            . "<hr><p style='font-size: 12px; color: #666;'>Ceci est un message automatique, merci de ne pas y répondre.</p></body></html>";

                        $mailer->send($to, $subject, $message, [
                            'From' => SMTP_FROM . ' <' . SMTP_USER . '>',
                        ]);
                    } catch (Throwable $mailErr) {
                        error_log('CSLMDB SMTP notification warning: ' . $mailErr->getMessage());
                    }
                }

                if ($membre_info && !empty($membre_info['telephone'])) {
                    try {
                        $connexion_url_wa = rtrim(cslmdb_base_url(), '/') . '/connexion.php';
                        $resWaVal = cslmdb_whatsapp_envoyer_inscription_validee(
                            $membre_info['telephone'],
                            trim(($membre_info['prenom'] ?? '') . ' ' . ($membre_info['nom'] ?? '')),
                            $connexion_url_wa
                        );
                        if (empty($resWaVal['ok']) && !empty($resWaVal['configured'])) {
                            error_log('CSLMDB WhatsApp inscription_validee failed for #' . $id . ': ' . ($resWaVal['error'] ?? ''));
                        }
                    } catch (Throwable $waErr) {
                        error_log('CSLMDB WhatsApp inscription_validee warning: ' . $waErr->getMessage());
                    }
                }

                if ($resultat_carte['created']) {
                    $_SESSION['message'] = "Inscription validée ! Carte officielle n° <strong>" . e($numero_attribue) . "</strong> générée automatiquement.";
                } else {
                    $_SESSION['message'] = "Inscription revalidée : la carte existante n° <strong>" . e($numero_attribue) . "</strong> a été réactivée (aucun doublon créé).";
                }
                cslmdb_log_audit($mysqli, 'membre_valider', 'membre', $id, "carte=" . $numero_attribue);
                cslmdb_notifier(
                    $mysqli,
                    'membre',
                    $id,
                    'compte',
                    'Compte validé & carte officielle émise',
                    "Félicitations ! Votre adhésion au CSLMDB est validée. Votre carte numérique n° $numero_attribue est disponible dans votre espace.",
                    'mon-espace.php?tab=carte'
                );
                $_SESSION['type_message'] = "success";
            }
        } catch (Throwable $e) {
            error_log('CSLMDB valider membre error: ' . $e->getMessage());
            $_SESSION['message'] = "Une erreur est survenue lors de la validation du membre.";
            $_SESSION['type_message'] = "error";
        }
    } elseif ($action === 'modifier') {
        try {
            $stmtCur = $mysqli->prepare("SELECT id, photo FROM membres WHERE id = ? LIMIT 1");
            $stmtCur->bind_param("i", $id);
            $stmtCur->execute();
            $curMembre = $stmtCur->get_result()->fetch_assoc();
            $stmtCur->close();

            if (!$curMembre) {
                $_SESSION['message'] = "Membre introuvable.";
                $_SESSION['type_message'] = "error";
            } else {
                $edit_nom = nettoyer($_POST['nom'] ?? '');
                $edit_prenom = nettoyer($_POST['prenom'] ?? '');
                $edit_profile_type = strtolower(nettoyer($_POST['profile_type'] ?? 'eleve'));
                $edit_email = nettoyer($_POST['email'] ?? '');
                $edit_telephone = nettoyer($_POST['telephone'] ?? '');
                $edit_classe = nettoyer($_POST['classe'] ?? '');
                $edit_serie = nettoyer($_POST['serie'] ?? '');
                $edit_profession = nettoyer($_POST['profession'] ?? '');
                $series_autorisees = ['S', 'S1', 'S2', 'Autre'];

                $err_modif = '';
                if (!in_array($edit_profile_type, ['eleve', 'professeur', 'autre'], true)) {
                    $err_modif = "Type de profil invalide.";
                } elseif ($edit_nom === '' || $edit_prenom === '') {
                    $err_modif = "Le nom et le prénom sont obligatoires.";
                } elseif (!preg_match("/^[\p{L}\-'\s]+$/u", $edit_nom) || !preg_match("/^[\p{L}\-'\s]+$/u", $edit_prenom)) {
                    $err_modif = "Le nom ou le prénom contient des caractères non autorisés.";
                } elseif ($edit_email !== '' && !estEmailValide($edit_email)) {
                    $err_modif = "L'adresse e-mail n'est pas valide.";
                } elseif (!estTelephoneValide($edit_telephone)) {
                    $err_modif = "Le numéro de téléphone n'est pas valide.";
                }

                $classe_bdd = null;
                $serie_bdd = null;
                $profession_bdd = null;

                if ($err_modif === '') {
                    if ($edit_profile_type === 'eleve') {
                        $classe_norm = cslmdb_normaliser_classe_pour_bdd($mysqli, $edit_classe);
                        if ($classe_norm === '' || !in_array($edit_serie, $series_autorisees, true)) {
                            $err_modif = "Pour un élève, la classe et la série valides sont obligatoires.";
                        } else {
                            $classe_bdd = $classe_norm;
                            $serie_bdd = $edit_serie;
                        }
                    } else {
                        if ($edit_profession === '' || mb_strlen($edit_profession, 'UTF-8') < 2 || mb_strlen($edit_profession, 'UTF-8') > 120) {
                            $err_modif = ($edit_profile_type === 'professeur')
                                ? "La profession du professeur est obligatoire (2 à 120 caractères)."
                                : "La fonction ou profession est obligatoire (2 à 120 caractères).";
                        } else {
                            $profession_bdd = $edit_profession;
                        }
                    }
                }

                $tel_norm = normaliserTelephone($edit_telephone);

                // Vérifier doublons email / téléphone sur d'autres membres
                if ($err_modif === '' && $edit_email !== '') {
                    $stmtDupE = $mysqli->prepare("SELECT id FROM membres WHERE LOWER(email) = LOWER(?) AND id <> ? LIMIT 1");
                    $stmtDupE->bind_param("si", $edit_email, $id);
                    $stmtDupE->execute();
                    if ($stmtDupE->get_result()->num_rows > 0) {
                        $err_modif = "Cette adresse e-mail est déjà utilisée par un autre membre.";
                    }
                    $stmtDupE->close();
                }

                if ($err_modif === '') {
                    $stmtDupT = $mysqli->prepare("
                        SELECT id FROM membres
                        WHERE REPLACE(REPLACE(REPLACE(REPLACE(telephone, ' ', ''), '-', ''), '+221', ''), '.', '') = ?
                          AND id <> ?
                        LIMIT 1
                    ");
                    $stmtDupT->bind_param("si", $tel_norm, $id);
                    $stmtDupT->execute();
                    if ($stmtDupT->get_result()->num_rows > 0) {
                        $err_modif = "Ce numéro de téléphone est déjà utilisé par un autre membre.";
                    }
                    $stmtDupT->close();
                }

                $photo_finale = $curMembre['photo'] ?? null;
                if ($err_modif === '' && isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $up = cslmdb_enregistrer_photo_membre($_FILES['photo'], $photo_finale);
                    if (!$up['ok']) {
                        $err_modif = $up['erreur'];
                    } else {
                        $photo_finale = $up['fichier'];
                    }
                }

                if ($err_modif !== '') {
                    $_SESSION['message'] = "Modification impossible : " . e($err_modif);
                    $_SESSION['type_message'] = "error";
                } else {
                    $edit_commission_id = (isset($_POST['commission_id']) && ctype_digit((string) $_POST['commission_id']) && (int) $_POST['commission_id'] > 0)
                        ? (int) $_POST['commission_id']
                        : null;
                    $edit_fonction_club = nettoyer($_POST['fonction_club'] ?? '');
                    $edit_fonction_bdd  = ($edit_fonction_club !== '') ? mb_substr($edit_fonction_club, 0, 100, 'UTF-8') : null;
                    $edit_promotion     = nettoyer($_POST['promotion'] ?? '');
                    $edit_promo_bdd     = ($edit_promotion !== '') ? mb_substr($edit_promotion, 0, 20, 'UTF-8') : null;
                    $edit_annee_raw     = trim((string) ($_POST['annee_adhesion'] ?? ''));
                    $edit_annee_bdd     = ($edit_annee_raw !== '' && ctype_digit($edit_annee_raw)) ? (int) $edit_annee_raw : null;
                    $edit_est_alumni    = isset($_POST['est_alumni']) ? 1 : 0;
                    $edit_aff_annuaire  = isset($_POST['afficher_dans_annuaire']) ? 1 : 0;

                    $email_bdd = ($edit_email !== '') ? $edit_email : null;
                    $stmtUpd = $mysqli->prepare("
                        UPDATE membres
                        SET nom = ?, prenom = ?, profile_type = ?, email = ?, telephone = ?,
                            classe = ?, serie = ?, profession = ?, photo = ?,
                            commission_id = ?, fonction_club = ?, promotion = ?, annee_adhesion = ?,
                            est_alumni = ?, afficher_dans_annuaire = ?
                        WHERE id = ?
                    ");
                    $stmtUpd->bind_param(
                        "sssssssssissiiii",
                        $edit_nom,
                        $edit_prenom,
                        $edit_profile_type,
                        $email_bdd,
                        $tel_norm,
                        $classe_bdd,
                        $serie_bdd,
                        $profession_bdd,
                        $photo_finale,
                        $edit_commission_id,
                        $edit_fonction_bdd,
                        $edit_promo_bdd,
                        $edit_annee_bdd,
                        $edit_est_alumni,
                        $edit_aff_annuaire,
                        $id
                    );
                    $stmtUpd->execute();
                    $stmtUpd->close();

                    cslmdb_log_audit($mysqli, 'membre_modifier', 'membre', $id, "nom=" . $edit_prenom . ' ' . $edit_nom);
                    $_SESSION['message'] = "Informations de <strong>" . e($edit_prenom . ' ' . $edit_nom) . "</strong> mises à jour avec succès (la carte reflète automatiquement les changements).";
                    $_SESSION['type_message'] = "success";
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB modifier membre error: ' . $e->getMessage());
            $_SESSION['message'] = "Une erreur est survenue lors de la modification du membre.";
            $_SESSION['type_message'] = "error";
        }
    } elseif ($action === 'refuser') {
        try {
            $stmt = $mysqli->prepare("UPDATE membres SET statut = 'refuse' WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            cslmdb_synchroniser_statut_carte_membre($mysqli, $id, 'refuse');
            cslmdb_log_audit($mysqli, 'membre_refuser', 'membre', $id, '');
            $_SESSION['message'] = "La candidature a été refusée (et la carte associée suspendue si existante).";
            $_SESSION['type_message'] = "success";
        } catch (Throwable $e) {
            error_log('CSLMDB refuser membre error: ' . $e->getMessage());
            $_SESSION['message'] = "Une erreur est survenue lors du refus de la candidature.";
            $_SESSION['type_message'] = "error";
        }
    } elseif ($action === 'supprimer') {
        try {
            $stmtPhoto = $mysqli->prepare("SELECT photo FROM membres WHERE id = ?");
            $stmtPhoto->bind_param("i", $id);
            $stmtPhoto->execute();
            $mRow = $stmtPhoto->get_result()->fetch_assoc();

            $stmt = $mysqli->prepare("DELETE FROM membres WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();

            if ($mRow && !empty($mRow['photo'])) {
                supprimer_media('../uploads/membres/' . basename($mRow['photo']), $mRow['photo']);
            }

            cslmdb_log_audit($mysqli, 'membre_supprimer', 'membre', $id, '');
            $_SESSION['message'] = "Le membre a été supprimé avec succès.";
            $_SESSION['type_message'] = "success";
        } catch (Throwable $e) {
            error_log('CSLMDB supprimer membre error: ' . $e->getMessage());
            $_SESSION['message'] = "Une erreur est survenue lors de la suppression du membre.";
            $_SESSION['type_message'] = "error";
        }
    } elseif ($action === 'devalider') {
        try {
            $stmt = $mysqli->prepare("UPDATE membres SET statut = 'en_attente' WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            cslmdb_synchroniser_statut_carte_membre($mysqli, $id, 'en_attente');

            cslmdb_log_audit($mysqli, 'membre_devalider', 'membre', $id, '');
            $_SESSION['message'] = "Le membre a été dévalidé et replacé en attente (sa carte est mise en attente sans perte de numéro).";
            $_SESSION['type_message'] = "success";
        } catch (Throwable $e) {
            error_log('CSLMDB devalider membre error: ' . $e->getMessage());
            $_SESSION['message'] = "Une erreur est survenue lors de la dévalidation du membre.";
            $_SESSION['type_message'] = "error";
        }
    } elseif ($action === 'envoyer_mail_attente') {
        try {
            $stmtM = $mysqli->prepare("SELECT id, nom, prenom, email, telephone, profile_type, statut FROM membres WHERE id = ? LIMIT 1");
            $stmtM->bind_param("i", $id);
            $stmtM->execute();
            $mRow = $stmtM->get_result()->fetch_assoc();
            $stmtM->close();

            if (!$mRow) {
                $_SESSION['message'] = "Membre introuvable.";
                $_SESSION['type_message'] = "error";
            } elseif (empty($mRow['email']) || filter_var($mRow['email'], FILTER_VALIDATE_EMAIL) === false) {
                $_SESSION['message'] = "Impossible d'envoyer l'e-mail : ce membre ne possède pas d'adresse e-mail valide.";
                $_SESSION['type_message'] = "warning";
            } else {
                $resUnit = cslmdb_envoyer_mail_inscription_recue($mRow, $mysqli);
                if (!empty($resUnit['ok'])) {
                    cslmdb_log_audit($mysqli, 'membre_mail_inscription_envoye', 'membre', $id, 'email=' . $mRow['email']);
                    $_SESSION['message'] = "E-mail d'accusé d'inscription envoyé à <strong>" . e($mRow['prenom'] . ' ' . $mRow['nom']) . "</strong> (" . e($mRow['email']) . ").";
                    $_SESSION['type_message'] = "success";
                } else {
                    $_SESSION['message'] = "Échec d'envoi de l'e-mail à " . e($mRow['email']) . (!empty($resUnit['error']) ? " : " . e($resUnit['error']) : "") . ".";
                    $_SESSION['type_message'] = "error";
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB envoyer_mail_attente error: ' . $e->getMessage());
            $_SESSION['message'] = "Une erreur est survenue lors de l'envoi de l'e-mail.";
            $_SESSION['type_message'] = "error";
        }
    }

    rediriger(cslmdb_build_membres_redirect($current_tab_for_redirect, $current_profil_for_redirect, $current_q_for_redirect));
}

// Récupérer les commissions actives, réglages annuaire et membres (avec filtres profil + recherche)
$stats_profils = cslmdb_statistiques_profils($mysqli);
$annuaire_settings = cslmdb_get_settings($mysqli);
$stats_mail_attente = ['total' => 0, 'avec_email' => 0, 'non_notifies' => 0, 'sans_email' => 0];
try {
    $resMailStats = $mysqli->query("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN email IS NOT NULL AND TRIM(email) <> '' THEN 1 ELSE 0 END) AS avec_email,
            SUM(CASE WHEN email IS NOT NULL AND TRIM(email) <> '' AND mail_inscription_envoye_at IS NULL THEN 1 ELSE 0 END) AS non_notifies,
            SUM(CASE WHEN email IS NULL OR TRIM(email) = '' THEN 1 ELSE 0 END) AS sans_email
        FROM membres
        WHERE statut = 'en_attente'
    ");
    if ($resMailStats && ($rStats = $resMailStats->fetch_assoc())) {
        $stats_mail_attente = [
            'total'        => (int) ($rStats['total'] ?? 0),
            'avec_email'   => (int) ($rStats['avec_email'] ?? 0),
            'non_notifies' => (int) ($rStats['non_notifies'] ?? 0),
            'sans_email'   => (int) ($rStats['sans_email'] ?? 0),
        ];
    }
} catch (Throwable $e) {
    error_log('CSLMDB stats mail attente warning: ' . $e->getMessage());
}
$commissions_liste = [];
try {
    if ($resComm = $mysqli->query("SELECT id, nom FROM commissions WHERE actif = 1 ORDER BY ordre_affichage ASC, nom ASC")) {
        $commissions_liste = $resComm->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
    error_log('CSLMDB commissions list warning: ' . $e->getMessage());
}
$membresAttente = [];
$membresValides = [];
$membresRefuses = [];
$membres_js_map = [];

try {
    $whereSql = " WHERE m.statut = ? ";
    $extraTypes = '';
    $extraParams = [];

    if ($filtre_profil !== 'tous') {
        $whereSql .= " AND COALESCE(m.profile_type, 'eleve') = ? ";
        $extraTypes .= 's';
        $extraParams[] = $filtre_profil;
    }

    if ($recherche_q !== '') {
        $whereSql .= " AND (m.nom LIKE ? OR m.prenom LIKE ? OR CONCAT(m.prenom, ' ', m.nom) LIKE ? OR CONCAT(m.nom, ' ', m.prenom) LIKE ? OR COALESCE(m.email, '') LIKE ? OR m.telephone LIKE ? OR COALESCE(m.profession, '') LIKE ? OR COALESCE(c.numero_membre, '') LIKE ?) ";
        $likeQ = '%' . $recherche_q . '%';
        $extraTypes .= 'ssssssss';
        $extraParams = array_merge($extraParams, [$likeQ, $likeQ, $likeQ, $likeQ, $likeQ, $likeQ, $likeQ, $likeQ]);
    }

    $chargerParStatut = function ($statut, $orderBy) use ($mysqli, $whereSql, $extraTypes, $extraParams) {
        $sql = "
            SELECT m.*, c.numero_membre, c.statut_carte
            FROM membres m
            LEFT JOIN cartes_membres c ON c.membre_id = m.id
            {$whereSql}
            ORDER BY {$orderBy}
        ";
        $stmt = $mysqli->prepare($sql);
        $types = 's' . $extraTypes;
        $params = array_merge([$statut], $extraParams);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    };

    $membresAttente = $chargerParStatut('en_attente', 'm.date_candidature DESC');
    $membresValides = $chargerParStatut('valide', 'm.nom ASC, m.prenom ASC');
    $membresRefuses = $chargerParStatut('refuse', 'm.date_candidature DESC');

    foreach (array_merge($membresAttente, $membresValides, $membresRefuses) as $m) {
        $mid = (int) $m['id'];
        $membres_js_map[$mid] = [
            'id'          => $mid,
            'nom'         => (string) ($m['nom'] ?? ''),
            'prenom'      => (string) ($m['prenom'] ?? ''),
            'profileType' => cslmdb_normaliser_profile_type($m['profile_type'] ?? 'eleve'),
            'email'       => (string) ($m['email'] ?? ''),
            'telephone'   => (string) ($m['telephone'] ?? ''),
            'classe'           => cslmdb_formater_classe($m['classe'] ?? ''),
            'serie'            => (string) ($m['serie'] ?? ''),
            'profession'       => (string) ($m['profession'] ?? ''),
            'commissionId'     => !empty($m['commission_id']) ? (string) ((int) $m['commission_id']) : '',
            'fonctionClub'     => (string) ($m['fonction_club'] ?? ''),
            'promotion'        => (string) ($m['promotion'] ?? ''),
            'anneeAdhesion'    => !empty($m['annee_adhesion']) ? (string) ((int) $m['annee_adhesion']) : '',
            'estAlumni'        => !empty($m['est_alumni']) ? 1 : 0,
            'afficherAnnuaire' => (!isset($m['afficher_dans_annuaire']) || (int) $m['afficher_dans_annuaire'] === 1) ? 1 : 0,
            'photoUrl'         => cslmdb_url_photo_membre($m['photo'] ?? null, '../') ?: '../assets/default-avatar.svg',
        ];
    }
} catch (Throwable $e) {
    error_log('CSLMDB list membres error: ' . $e->getMessage());
    $_SESSION['message'] = "Une erreur est survenue lors de la récupération des membres.";
    $_SESSION['type_message'] = "error";
}

$titre_page = "Gestion des membres";
require_once '../includes/header.php';
?>

<style>
.table {
    table-layout: fixed;
    width: 100%;
    margin-bottom: 0;
}
.table td, .table th {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    max-width: 100%;
    padding: 0.55rem 0.5rem;
    vertical-align: middle;
}
.actions-cell {
    text-align: center;
}
.btn-group-sm > .btn {
    padding: 0.25rem 0.45rem;
    font-size: 0.8rem;
}
.btn-group-sm {
    display: flex;
    flex-wrap: nowrap;
    justify-content: center;
    gap: 2px;
}
.table-responsive {
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    margin-bottom: 0;
}
.container-fluid {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    padding: 0;
}
.row {
    flex: 1;
    margin: 0;
}
main {
    padding: 1.5rem;
    min-height: calc(100vh - 60px);
    display: flex;
    flex-direction: column;
}
.card {
    display: flex;
    flex-direction: column;
    margin-bottom: 1.25rem;
}
.card-body {
    flex: 1;
    display: flex;
    flex-direction: column;
    padding: 0;
}
.tab-content, .tab-pane {
    flex: 1;
    display: flex;
    flex-direction: column;
}

@media (min-width: 768px) {
    .table th:nth-child(1), .table td:nth-child(1) { width: 21%; } /* Nom complet */
    .table th:nth-child(2), .table td:nth-child(2) { width: 11%; } /* Type */
    .table th:nth-child(3), .table td:nth-child(3) { width: 15%; } /* Profil / Détails */
    .table th:nth-child(4), .table td:nth-child(4) { width: 15%; } /* Email */
    .table th:nth-child(5), .table td:nth-child(5) { width: 11%; } /* Téléphone */
    .table th:nth-child(6), .table td:nth-child(6) { width: 9%; }  /* Date */
    .table th:nth-child(7), .table td:nth-child(7) { width: 18%; min-width: 175px; } /* Actions */
    .details-btn-mobile { display: none !important; }
    .btn-group-sm { display: flex !important; }
}

@media (max-width: 767.98px) {
    main { padding: 1rem; }
    .table th, .table td { font-size: 0.85rem; padding: 0.4rem; }
    .table th:nth-child(4), .table td:nth-child(4),
    .table th:nth-child(5), .table td:nth-child(5),
    .table th:nth-child(6), .table td:nth-child(6) { display: none; }
    .table th:nth-child(1), .table td:nth-child(1) { width: 42%; }
    .table th:nth-child(2), .table td:nth-child(2) { width: 20%; }
    .table th:nth-child(3), .table td:nth-child(3) { width: 24%; }
    .table th:nth-child(7), .table td:nth-child(7) { width: 14%; min-width: 48px; }
    .btn-group-sm { display: none !important; }
    .details-btn-mobile { display: inline-block !important; padding: 0.2rem 0.4rem; font-size: 0.75rem; }
}

@media (max-width: 480px) {
    .table th, .table td { font-size: 0.8rem; padding: 0.3rem; }
    .table th:nth-child(3), .table td:nth-child(3) { display: none; }
    .table th:nth-child(1), .table td:nth-child(1) { width: 55%; }
    .table th:nth-child(2), .table td:nth-child(2) { width: 27%; }
    .table th:nth-child(7), .table td:nth-child(7) { width: 18%; }
}

.mobile-drawer {
    position: fixed;
    top: 50%;
    right: -100%;
    width: 90%;
    max-width: 400px;
    max-height: 82vh;
    background: white;
    color: #1e293b;
    z-index: 1055;
    transition: right 0.3s ease;
    overflow-y: auto;
    border-radius: 8px;
    box-shadow: 0 2px 14px rgba(0,0,0,0.22);
    transform: translateY(-50%);
}
.mobile-drawer.show { right: 5%; }
.drawer-backdrop {
    position: fixed;
    top: 0; left: 0;
    width: 100%; height: 100%;
    background: rgba(0,0,0,0.5);
    z-index: 1050;
    display: none;
}
.drawer-backdrop.show { display: block; }
.drawer-header {
    padding: 1rem;
    border-bottom: 1px solid #dee2e6;
    display: flex;
    justify-content: space-between;
    align-items: center;
    background: #f8f9fa;
    border-radius: 8px 8px 0 0;
}
.drawer-body { padding: 1rem; }
.drawer-footer {
    padding: 0.85rem 1rem;
    border-top: 1px solid #dee2e6;
    display: flex;
    flex-wrap: wrap;
    gap: 0.4rem;
    background: #f8f9fa;
    border-radius: 0 0 8px 8px;
}
</style>

<div class="container-fluid">
    <div class="row">
        <main class="col-md-9 ms-sm-auto col-lg-10 px-md-4">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                <h1 class="h2 mb-0">Gestion des membres</h1>
                <div class="d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-outline-info" data-bs-toggle="modal" data-bs-target="#modalConfidentialiteAnnuaire">
                        <i class="fas fa-user-shield me-1"></i> Confidentialité Annuaire
                    </button>
                    <a href="gestion-cartes.php" class="btn btn-primary">
                        <i class="fas fa-id-card me-1"></i> Cartes de membres
                    </a>
                    <a href="index.php" class="btn btn-outline-secondary">
                        <i class="fas fa-arrow-left me-1"></i> Retour au tableau de bord
                    </a>
                </div>
            </div>

            <!-- Barre de filtres par type de profil + recherche -->
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-body p-3">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <div class="btn-group flex-wrap" role="group" aria-label="Filtrer par type de membre">
                            <?php
                            $boutons_profil = [
                                'tous'       => ['label' => 'Tous',        'count' => $stats_profils['total'],      'icon' => 'fa-users'],
                                'eleve'      => ['label' => 'Élèves',      'count' => $stats_profils['eleve'],      'icon' => 'fa-user-graduate'],
                                'professeur' => ['label' => 'Professeurs', 'count' => $stats_profils['professeur'], 'icon' => 'fa-chalkboard-teacher'],
                                'autre'      => ['label' => 'Autres',      'count' => $stats_profils['autre'],      'icon' => 'fa-user-tie'],
                            ];
                            foreach ($boutons_profil as $code => $meta):
                                $actif = ($filtre_profil === $code);
                                $url = cslmdb_build_membres_redirect($active_tab, $code, $recherche_q);
                            ?>
                                <a href="<?php echo htmlspecialchars($url); ?>"
                                   class="btn btn-sm <?php echo $actif ? 'btn-primary' : 'btn-outline-primary'; ?>">
                                    <i class="fas <?php echo htmlspecialchars($meta['icon']); ?> me-1"></i>
                                    <?php echo htmlspecialchars($meta['label']); ?>
                                    <span class="badge <?php echo $actif ? 'bg-light text-dark' : 'bg-secondary'; ?> ms-1"><?php echo (int) $meta['count']; ?></span>
                                </a>
                            <?php endforeach; ?>
                        </div>

                        <form method="get" action="gestion-membres.php" class="d-flex gap-2" style="min-width:240px;max-width:360px;flex:1;">
                            <input type="hidden" name="tab" value="<?php echo htmlspecialchars($active_tab); ?>">
                            <?php if ($filtre_profil !== 'tous'): ?>
                                <input type="hidden" name="profil" value="<?php echo htmlspecialchars($filtre_profil); ?>">
                            <?php endif; ?>
                            <div class="input-group input-group-sm">
                                <input type="text" class="form-control" name="q" value="<?php echo htmlspecialchars($recherche_q); ?>" placeholder="Nom, profession, téléphone, n°...">
                                <button type="submit" class="btn btn-primary" title="Rechercher"><i class="fas fa-search"></i></button>
                                <?php if ($recherche_q !== '' || $filtre_profil !== 'tous'): ?>
                                    <a href="gestion-membres.php?tab=<?php echo urlencode($active_tab); ?>" class="btn btn-outline-secondary" title="Réinitialiser les filtres">
                                        <i class="fas fa-times"></i>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <ul class="nav nav-tabs" id="membresTab" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link <?php echo ($active_tab === 'attente') ? 'active' : ''; ?>" id="attente-tab" data-bs-toggle="tab" data-bs-target="#attente" type="button" role="tab" aria-controls="attente" aria-selected="<?php echo ($active_tab === 'attente') ? 'true' : 'false'; ?>">
                                En attente <span class="badge bg-warning text-dark ms-1"><?php echo count($membresAttente); ?></span>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link <?php echo ($active_tab === 'valides') ? 'active' : ''; ?>" id="valides-tab" data-bs-toggle="tab" data-bs-target="#valides" type="button" role="tab" aria-controls="valides" aria-selected="<?php echo ($active_tab === 'valides') ? 'true' : 'false'; ?>">
                                Membres validés <span class="badge bg-success ms-1"><?php echo count($membresValides); ?></span>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link <?php echo ($active_tab === 'refuses') ? 'active' : ''; ?>" id="refuses-tab" data-bs-toggle="tab" data-bs-target="#refuses" type="button" role="tab" aria-controls="refuses" aria-selected="<?php echo ($active_tab === 'refuses') ? 'true' : 'false'; ?>">
                                Candidatures refusées <span class="badge bg-danger ms-1"><?php echo count($membresRefuses); ?></span>
                            </button>
                        </li>
                    </ul>

                    <div class="tab-content" id="membresTabContent">
                        <!-- Tableau des candidatures en attente -->
                        <div class="tab-pane fade <?php echo ($active_tab === 'attente') ? 'show active' : ''; ?>" id="attente" role="tabpanel" aria-labelledby="attente-tab">
                            <?php if ($stats_mail_attente['total'] > 0): ?>
                                <div class="alert alert-light border d-flex flex-wrap align-items-center justify-content-between gap-2 m-3 mb-2">
                                    <div class="small">
                                        <i class="fas fa-envelope-open-text text-primary me-1"></i>
                                        <strong>Notifications d'inscription (500 F CFA élèves / 5 000 F CFA profs &amp; autres) :</strong>
                                        <span class="badge bg-primary ms-1"><?php echo (int) $stats_mail_attente['avec_email']; ?> avec e-mail</span>
                                        <span class="badge bg-warning text-dark ms-1"><?php echo (int) $stats_mail_attente['non_notifies']; ?> non notifié(s)</span>
                                        <?php if ($stats_mail_attente['sans_email'] > 0): ?>
                                            <span class="badge bg-secondary ms-1"><?php echo (int) $stats_mail_attente['sans_email']; ?> sans e-mail</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($stats_mail_attente['avec_email'] > 0): ?>
                                        <div class="d-flex flex-wrap gap-2">
                                            <?php if ($stats_mail_attente['non_notifies'] > 0): ?>
                                                <form method="post" action="gestion-membres.php" class="d-inline" onsubmit="return confirm('Envoyer l\'e-mail d\'accusé d\'inscription (tarif adapté selon le profil + connexion carte) aux <?php echo (int) $stats_mail_attente['non_notifies']; ?> membre(s) en attente non encore notifié(s) ?');">
                                                    <?php echo cslmdb_csrf_input(); ?>
                                                    <input type="hidden" name="envoyer_mails_attente_lot" value="1">
                                                    <input type="hidden" name="mode_lot" value="non_notifies">
                                                    <input type="hidden" name="tab" value="attente">
                                                    <input type="hidden" name="return_profil" value="<?php echo htmlspecialchars($filtre_profil); ?>">
                                                    <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($recherche_q); ?>">
                                                    <button type="submit" class="btn btn-sm btn-warning text-dark fw-semibold">
                                                        <i class="fas fa-paper-plane me-1"></i> Envoyer aux non notifiés (<?php echo (int) $stats_mail_attente['non_notifies']; ?>)
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            <form method="post" action="gestion-membres.php" class="d-inline" onsubmit="return confirm('Envoyer / renvoyer l\'e-mail d\'accusé d\'inscription et de paiement des frais (selon le profil) à tous les <?php echo (int) $stats_mail_attente['avec_email']; ?> membre(s) en attente disposant d\'un e-mail ?');">
                                                <?php echo cslmdb_csrf_input(); ?>
                                                <input type="hidden" name="envoyer_mails_attente_lot" value="1">
                                                <input type="hidden" name="mode_lot" value="tous">
                                                <input type="hidden" name="tab" value="attente">
                                                <input type="hidden" name="return_profil" value="<?php echo htmlspecialchars($filtre_profil); ?>">
                                                <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($recherche_q); ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-primary">
                                                    <i class="fas fa-envelope me-1"></i> Envoyer / renvoyer à tous (<?php echo (int) $stats_mail_attente['avec_email']; ?>)
                                                </button>
                                            </form>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <?php if (empty($membresAttente)): ?>
                                <div class="alert alert-info mt-3 mx-3">
                                    <i class="fas fa-info-circle me-2"></i> Aucune candidature en attente<?php echo ($filtre_profil !== 'tous' || $recherche_q !== '') ? ' pour ce filtre' : ''; ?>.
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead>
                                            <tr>
                                                <th>Nom complet</th>
                                                <th>Type</th>
                                                <th>Profil / Détails</th>
                                                <th>Email</th>
                                                <th>Téléphone</th>
                                                <th>Date</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($membresAttente as $membre):
                                                $badge_p = cslmdb_badge_profile_type($membre['profile_type'] ?? 'eleve');
                                                $resume_p = cslmdb_resumer_profil_membre($membre);
                                                $frais_m = cslmdb_frais_inscription_par_profil($membre['profile_type'] ?? 'eleve');
                                            ?>
                                                <tr>
                                                    <td title="<?php echo e($membre['nom'] . ' ' . $membre['prenom']); ?>">
                                                        <?php echo e($membre['nom']) . ' ' . e($membre['prenom']); ?>
                                                        <?php if (!empty($membre['numero_membre'])): ?>
                                                            <br><span class="badge bg-info text-dark font-monospace" style="font-size:0.7rem;"><?php echo e($membre['numero_membre']); ?></span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-<?php echo htmlspecialchars($badge_p['bs_class']); ?>">
                                                            <i class="fas <?php echo htmlspecialchars($badge_p['icon']); ?> me-1"></i><?php echo htmlspecialchars($badge_p['label']); ?>
                                                        </span>
                                                    </td>
                                                    <td title="<?php echo e($resume_p); ?>"><?php echo e($resume_p); ?></td>
                                                    <td title="<?php echo e($membre['email'] ?: '—'); ?>">
                                                        <?php echo e($membre['email'] ?: '—'); ?>
                                                        <?php if (!empty($membre['email'])): ?>
                                                            <br>
                                                            <?php if (!empty($membre['mail_inscription_envoye_at'])): ?>
                                                                <span class="badge bg-success bg-opacity-75" style="font-size:0.65rem;" title="E-mail envoyé le <?php echo e($membre['mail_inscription_envoye_at']); ?>"><i class="fas fa-check me-1"></i>Mail envoyé</span>
                                                            <?php else: ?>
                                                                <span class="badge bg-warning text-dark" style="font-size:0.65rem;"><i class="fas fa-clock me-1"></i>Non notifié</span>
                                                            <?php endif; ?>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?php echo e($membre['telephone']); ?></td>
                                                    <td><?php echo formaterDate($membre['date_candidature']); ?></td>
                                                    <td class="actions-cell">
                                                        <button type="button" class="btn btn-sm btn-primary details-btn-mobile" data-id="<?php echo (int) $membre['id']; ?>">
                                                            <i class="fas fa-ellipsis-h"></i>
                                                        </button>

                                                        <div class="btn-group btn-group-sm" role="group">
                                                            <button type="button" class="btn btn-success"
                                                                    title="Valider l'inscription et générer automatiquement la carte"
                                                                    onclick="executerActionMembre('valider', <?php echo (int) $membre['id']; ?>, 'attente', 'Valider l\'inscription de ce membre et générer automatiquement sa carte officielle CSLMDB ?')">
                                                                <i class="fas fa-check"></i>
                                                            </button>
                                                            <?php if (!empty($membre['email'])): ?>
                                                                <button type="button" class="btn btn-warning text-dark"
                                                                        title="Envoyer / renvoyer l'e-mail d'accusé d'inscription (frais <?php echo htmlspecialchars($frais_m['libelle']); ?>)"
                                                                        onclick="executerActionMembre('envoyer_mail_attente', <?php echo (int) $membre['id']; ?>, 'attente', 'Envoyer l\'e-mail d\'accusé d\'inscription et de règlement des frais (<?php echo htmlspecialchars($frais_m['libelle']); ?>) à ce membre ?')">
                                                                    <i class="fas fa-envelope"></i>
                                                                </button>
                                                            <?php endif; ?>
                                                            <button type="button" class="btn btn-primary"
                                                                    title="Modifier les informations"
                                                                    onclick="ouvrirModalEditionMembre(<?php echo (int) $membre['id']; ?>, 'attente')">
                                                                <i class="fas fa-edit"></i>
                                                            </button>
                                                            <button type="button" class="btn btn-danger"
                                                                    title="Refuser la candidature"
                                                                    onclick="executerActionMembre('refuser', <?php echo (int) $membre['id']; ?>, 'attente', 'Voulez-vous vraiment refuser cette candidature ?')">
                                                                <i class="fas fa-times"></i>
                                                            </button>
                                                            <button type="button" class="btn btn-dark"
                                                                    title="Supprimer définitivement"
                                                                    onclick="executerActionMembre('supprimer', <?php echo (int) $membre['id']; ?>, 'attente', 'Voulez-vous vraiment supprimer définitivement cette candidature ?')">
                                                                <i class="fas fa-trash-alt"></i>
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Tableau des membres validés -->
                        <div class="tab-pane fade <?php echo ($active_tab === 'valides') ? 'show active' : ''; ?>" id="valides" role="tabpanel" aria-labelledby="valides-tab">
                            <?php if (empty($membresValides)): ?>
                                <div class="alert alert-info mt-3 mx-3">
                                    <i class="fas fa-info-circle me-2"></i> Aucun membre validé<?php echo ($filtre_profil !== 'tous' || $recherche_q !== '') ? ' pour ce filtre' : ''; ?>.
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead>
                                            <tr>
                                                <th>Nom complet</th>
                                                <th>Type</th>
                                                <th>Profil / Détails</th>
                                                <th>Email</th>
                                                <th>Téléphone</th>
                                                <th>Date</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($membresValides as $membre):
                                                $badge_p = cslmdb_badge_profile_type($membre['profile_type'] ?? 'eleve');
                                                $resume_p = cslmdb_resumer_profil_membre($membre);
                                            ?>
                                                <tr>
                                                    <td title="<?php echo e($membre['nom'] . ' ' . $membre['prenom']); ?>">
                                                        <?php echo e($membre['nom']) . ' ' . e($membre['prenom']); ?>
                                                        <?php if (!empty($membre['numero_membre'])): ?>
                                                            <br><span class="badge bg-info text-dark font-monospace" style="font-size:0.7rem;"><?php echo e($membre['numero_membre']); ?></span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-<?php echo htmlspecialchars($badge_p['bs_class']); ?>">
                                                            <i class="fas <?php echo htmlspecialchars($badge_p['icon']); ?> me-1"></i><?php echo htmlspecialchars($badge_p['label']); ?>
                                                        </span>
                                                    </td>
                                                    <td title="<?php echo e($resume_p); ?>"><?php echo e($resume_p); ?></td>
                                                    <td title="<?php echo e($membre['email'] ?: '—'); ?>"><?php echo e($membre['email'] ?: '—'); ?></td>
                                                    <td><?php echo e($membre['telephone']); ?></td>
                                                    <td><?php echo formaterDate($membre['date_candidature']); ?></td>
                                                    <td class="actions-cell">
                                                        <button type="button" class="btn btn-sm btn-primary details-btn-mobile" data-id="<?php echo (int) $membre['id']; ?>">
                                                            <i class="fas fa-ellipsis-h"></i>
                                                        </button>

                                                        <div class="btn-group btn-group-sm" role="group">
                                                            <?php if (!empty($membre['numero_membre'])): ?>
                                                                <a href="gestion-cartes.php?voir=<?php echo (int) $membre['id']; ?>"
                                                                   class="btn btn-info text-white"
                                                                   title="Consulter / télécharger / imprimer la carte">
                                                                    <i class="fas fa-id-card"></i>
                                                                </a>
                                                            <?php else: ?>
                                                                <button type="button" class="btn btn-success"
                                                                        title="Générer la carte officielle"
                                                                        onclick="executerActionMembre('valider', <?php echo (int) $membre['id']; ?>, 'valides', 'Générer la carte officielle de ce membre ?')">
                                                                    <i class="fas fa-id-card"></i>
                                                                </button>
                                                            <?php endif; ?>
                                                            <button type="button" class="btn btn-primary"
                                                                    title="Modifier les informations"
                                                                    onclick="ouvrirModalEditionMembre(<?php echo (int) $membre['id']; ?>, 'valides')">
                                                                <i class="fas fa-edit"></i>
                                                            </button>
                                                            <button type="button" class="btn btn-warning" title="Dévalider"
                                                                    onclick="executerActionMembre('devalider', <?php echo (int) $membre['id']; ?>, 'valides', 'Voulez-vous vraiment dévalider ce membre ?')">
                                                                <i class="fas fa-undo"></i>
                                                            </button>
                                                            <button type="button" class="btn btn-danger" title="Refuser"
                                                                    onclick="executerActionMembre('refuser', <?php echo (int) $membre['id']; ?>, 'valides', 'Voulez-vous vraiment refuser ce membre ?')">
                                                                <i class="fas fa-times"></i>
                                                            </button>
                                                            <button type="button" class="btn btn-dark" title="Supprimer"
                                                                    onclick="executerActionMembre('supprimer', <?php echo (int) $membre['id']; ?>, 'valides', 'Voulez-vous vraiment supprimer définitivement ce membre ?')">
                                                                <i class="fas fa-trash-alt"></i>
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Tableau des candidatures refusées -->
                        <div class="tab-pane fade <?php echo ($active_tab === 'refuses') ? 'show active' : ''; ?>" id="refuses" role="tabpanel" aria-labelledby="refuses-tab">
                            <?php if (empty($membresRefuses)): ?>
                                <div class="alert alert-info mt-3 mx-3">
                                    <i class="fas fa-info-circle me-2"></i> Aucune candidature refusée<?php echo ($filtre_profil !== 'tous' || $recherche_q !== '') ? ' pour ce filtre' : ''; ?>.
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead>
                                            <tr>
                                                <th>Nom complet</th>
                                                <th>Type</th>
                                                <th>Profil / Détails</th>
                                                <th>Email</th>
                                                <th>Téléphone</th>
                                                <th>Date</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($membresRefuses as $membre):
                                                $badge_p = cslmdb_badge_profile_type($membre['profile_type'] ?? 'eleve');
                                                $resume_p = cslmdb_resumer_profil_membre($membre);
                                            ?>
                                                <tr>
                                                    <td title="<?php echo e($membre['nom'] . ' ' . $membre['prenom']); ?>">
                                                        <?php echo e($membre['nom']) . ' ' . e($membre['prenom']); ?>
                                                        <?php if (!empty($membre['numero_membre'])): ?>
                                                            <br><span class="badge bg-info text-dark font-monospace" style="font-size:0.7rem;"><?php echo e($membre['numero_membre']); ?></span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-<?php echo htmlspecialchars($badge_p['bs_class']); ?>">
                                                            <i class="fas <?php echo htmlspecialchars($badge_p['icon']); ?> me-1"></i><?php echo htmlspecialchars($badge_p['label']); ?>
                                                        </span>
                                                    </td>
                                                    <td title="<?php echo e($resume_p); ?>"><?php echo e($resume_p); ?></td>
                                                    <td title="<?php echo e($membre['email'] ?: '—'); ?>"><?php echo e($membre['email'] ?: '—'); ?></td>
                                                    <td><?php echo e($membre['telephone']); ?></td>
                                                    <td><?php echo formaterDate($membre['date_candidature']); ?></td>
                                                    <td class="actions-cell">
                                                        <button type="button" class="btn btn-sm btn-primary details-btn-mobile" data-id="<?php echo (int) $membre['id']; ?>">
                                                            <i class="fas fa-ellipsis-h"></i>
                                                        </button>

                                                        <div class="btn-group btn-group-sm" role="group">
                                                            <button type="button" class="btn btn-success"
                                                                    title="Valider la candidature"
                                                                    onclick="executerActionMembre('valider', <?php echo (int) $membre['id']; ?>, 'refuses', 'Voulez-vous vraiment valider cette candidature et générer la carte ?')">
                                                                <i class="fas fa-check"></i>
                                                            </button>
                                                            <button type="button" class="btn btn-primary"
                                                                    title="Modifier les informations"
                                                                    onclick="ouvrirModalEditionMembre(<?php echo (int) $membre['id']; ?>, 'refuses')">
                                                                <i class="fas fa-edit"></i>
                                                            </button>
                                                            <button type="button" class="btn btn-dark"
                                                                    title="Supprimer définitivement"
                                                                    onclick="executerActionMembre('supprimer', <?php echo (int) $membre['id']; ?>, 'refuses', 'Voulez-vous vraiment supprimer définitivement cette candidature ?')">
                                                                <i class="fas fa-trash-alt"></i>
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>

<!-- Drawers mobiles -->
<?php
$groupes_drawers = [
    'attente' => $membresAttente,
    'valides' => $membresValides,
    'refuses' => $membresRefuses,
];
foreach ($groupes_drawers as $tab_code => $liste_m):
    foreach ($liste_m as $membre):
        $badge_p = cslmdb_badge_profile_type($membre['profile_type'] ?? 'eleve');
        $resume_p = cslmdb_resumer_profil_membre($membre);
        $mid = (int) $membre['id'];
?>
    <div class="mobile-drawer" id="drawer<?php echo $mid; ?>">
        <div class="drawer-header">
            <h5 class="mb-0">Détails du membre</h5>
            <button type="button" class="btn-close" onclick="closeDrawer(<?php echo $mid; ?>)"></button>
        </div>
        <div class="drawer-body">
            <p><strong>Nom complet :</strong> <?php echo e($membre['nom']) . ' ' . e($membre['prenom']); ?></p>
            <p>
                <strong>Type :</strong>
                <span class="badge bg-<?php echo htmlspecialchars($badge_p['bs_class']); ?>">
                    <i class="fas <?php echo htmlspecialchars($badge_p['icon']); ?> me-1"></i><?php echo htmlspecialchars($badge_p['label']); ?>
                </span>
            </p>
            <p><strong>Profil :</strong> <?php echo e($resume_p); ?></p>
            <p><strong>Email :</strong> <?php echo e($membre['email'] ?: '—'); ?></p>
            <p><strong>Téléphone :</strong> <?php echo e($membre['telephone']); ?></p>
            <p><strong>Date de candidature :</strong> <?php echo formaterDate($membre['date_candidature']); ?></p>
        </div>
        <div class="drawer-footer">
            <button type="button" class="btn btn-sm btn-primary" onclick="closeDrawer(<?php echo $mid; ?>); ouvrirModalEditionMembre(<?php echo $mid; ?>, '<?php echo $tab_code; ?>')">
                <i class="fas fa-edit me-1"></i> Modifier
            </button>
            <?php if ($tab_code === 'attente'):
                $frais_drawer = cslmdb_frais_inscription_par_profil($membre['profile_type'] ?? 'eleve');
            ?>
                <button type="button" class="btn btn-sm btn-success" onclick="executerActionMembre('valider', <?php echo $mid; ?>, 'attente', 'Valider cette candidature et générer la carte officielle ?')">
                    <i class="fas fa-check me-1"></i> Valider
                </button>
                <?php if (!empty($membre['email'])): ?>
                    <button type="button" class="btn btn-sm btn-warning text-dark" onclick="executerActionMembre('envoyer_mail_attente', <?php echo $mid; ?>, 'attente', 'Envoyer l\'e-mail d\'accusé d\'inscription et de règlement des frais (<?php echo htmlspecialchars($frais_drawer['libelle']); ?>) à ce membre ?')">
                        <i class="fas fa-envelope me-1"></i> Mail frais
                    </button>
                <?php endif; ?>
                <button type="button" class="btn btn-sm btn-danger" onclick="executerActionMembre('refuser', <?php echo $mid; ?>, 'attente', 'Voulez-vous vraiment refuser cette candidature ?')">
                    <i class="fas fa-times me-1"></i> Refuser
                </button>
            <?php elseif ($tab_code === 'valides'): ?>
                <?php if (!empty($membre['numero_membre'])): ?>
                    <a href="gestion-cartes.php?voir=<?php echo $mid; ?>" class="btn btn-sm btn-info text-white">
                        <i class="fas fa-id-card me-1"></i> Carte
                    </a>
                <?php else: ?>
                    <button type="button" class="btn btn-sm btn-success" onclick="executerActionMembre('valider', <?php echo $mid; ?>, 'valides', 'Générer la carte officielle de ce membre ?')">
                        <i class="fas fa-id-card me-1"></i> Générer carte
                    </button>
                <?php endif; ?>
                <button type="button" class="btn btn-sm btn-warning" onclick="executerActionMembre('devalider', <?php echo $mid; ?>, 'valides', 'Voulez-vous vraiment dévalider ce membre ?')">
                    <i class="fas fa-undo me-1"></i> Dévalider
                </button>
                <button type="button" class="btn btn-sm btn-danger" onclick="executerActionMembre('refuser', <?php echo $mid; ?>, 'valides', 'Voulez-vous vraiment refuser ce membre ?')">
                    <i class="fas fa-times me-1"></i> Refuser
                </button>
            <?php else: ?>
                <button type="button" class="btn btn-sm btn-success" onclick="executerActionMembre('valider', <?php echo $mid; ?>, 'refuses', 'Voulez-vous vraiment valider cette candidature ?')">
                    <i class="fas fa-check me-1"></i> Valider
                </button>
            <?php endif; ?>
            <button type="button" class="btn btn-sm btn-dark" onclick="executerActionMembre('supprimer', <?php echo $mid; ?>, '<?php echo $tab_code; ?>', 'Voulez-vous vraiment supprimer définitivement ce membre ?')">
                <i class="fas fa-trash-alt me-1"></i> Supprimer
            </button>
        </div>
    </div>
    <div class="drawer-backdrop" id="backdrop<?php echo $mid; ?>" onclick="closeDrawer(<?php echo $mid; ?>)"></div>
<?php
    endforeach;
endforeach;
?>

<!-- Modale d'édition complète d'un membre -->
<div class="modal fade" id="modalModifierMembre" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content text-dark">
            <form method="post" action="gestion-membres.php" enctype="multipart/form-data">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title"><i class="fas fa-user-edit me-2"></i>Modifier les informations du membre</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <?php echo cslmdb_csrf_input(); ?>
                    <input type="hidden" name="action" value="modifier">
                    <input type="hidden" name="id" id="edit-membre-id" value="">
                    <input type="hidden" name="tab" id="edit-membre-tab" value="<?php echo htmlspecialchars($active_tab); ?>">
                    <input type="hidden" name="return_profil" value="<?php echo htmlspecialchars($filtre_profil); ?>">
                    <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($recherche_q); ?>">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="edit-prenom" class="form-label fw-bold">Prénom *</label>
                            <input type="text" class="form-control" id="edit-prenom" name="prenom" required>
                        </div>
                        <div class="col-md-6">
                            <label for="edit-nom" class="form-label fw-bold">Nom *</label>
                            <input type="text" class="form-control" id="edit-nom" name="nom" required>
                        </div>

                        <div class="col-12">
                            <label for="edit-profile-type" class="form-label fw-bold">Type de profil *</label>
                            <select class="form-select" id="edit-profile-type" name="profile_type" required>
                                <option value="eleve">Élève</option>
                                <option value="professeur">Professeur</option>
                                <option value="autre">Autre</option>
                            </select>
                        </div>

                        <div class="col-md-6 edit-bloc-eleve">
                            <label for="edit-classe" class="form-label fw-bold">Classe *</label>
                            <select class="form-select" id="edit-classe" name="classe">
                                <option value="">Sélectionner...</option>
                                <option value="Seconde">Seconde</option>
                                <option value="Première">Première</option>
                                <option value="Terminale">Terminale</option>
                                <option value="Supérieur">Supérieur</option>
                            </select>
                        </div>
                        <div class="col-md-6 edit-bloc-eleve">
                            <label for="edit-serie" class="form-label fw-bold">Série *</label>
                            <select class="form-select" id="edit-serie" name="serie">
                                <option value="">Sélectionner...</option>
                                <option value="S">S</option>
                                <option value="S1">S1</option>
                                <option value="S2">S2</option>
                                <option value="Autre">Autre</option>
                            </select>
                        </div>

                        <div class="col-12 d-none" id="edit-bloc-profession">
                            <label for="edit-profession" id="edit-label-profession" class="form-label fw-bold">Profession *</label>
                            <input type="text" class="form-control" id="edit-profession" name="profession" maxlength="120" placeholder="Ex: Professeur de Mathématiques">
                        </div>

                        <div class="col-md-6">
                            <label for="edit-telephone" class="form-label fw-bold">Téléphone *</label>
                            <input type="tel" class="form-control" id="edit-telephone" name="telephone" required>
                        </div>
                        <div class="col-md-6">
                            <label for="edit-email" class="form-label fw-bold">Email</label>
                            <input type="email" class="form-control" id="edit-email" name="email" placeholder="exemple@gmail.com">
                        </div>

                        <div class="col-md-6">
                            <label for="edit-commission-id" class="form-label fw-bold">Commission</label>
                            <select class="form-select" id="edit-commission-id" name="commission_id">
                                <option value="">Aucune commission assignée</option>
                                <?php foreach ($commissions_liste as $commOpt): ?>
                                    <option value="<?php echo (int) $commOpt['id']; ?>"><?php echo htmlspecialchars($commOpt['nom']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="edit-fonction-club" class="form-label fw-bold">Fonction au sein du club</label>
                            <input type="text" class="form-control" id="edit-fonction-club" name="fonction_club" maxlength="100" placeholder="Ex: Président, Secrétaire, Membre actif...">
                        </div>
                        <div class="col-md-4">
                            <label for="edit-promotion" class="form-label fw-bold">Promotion</label>
                            <input type="text" class="form-control" id="edit-promotion" name="promotion" maxlength="20" placeholder="Ex: 2025">
                        </div>
                        <div class="col-md-4">
                            <label for="edit-annee-adhesion" class="form-label fw-bold">Année d'adhésion</label>
                            <input type="number" class="form-control" id="edit-annee-adhesion" name="annee_adhesion" min="1990" max="<?php echo (int) date('Y') + 1; ?>" placeholder="Ex: 2024">
                        </div>
                        <div class="col-md-4 d-flex flex-column justify-content-end gap-1 pb-1">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="edit-afficher-annuaire" name="afficher_dans_annuaire" value="1">
                                <label class="form-check-label small fw-bold" for="edit-afficher-annuaire">Visible dans l'annuaire</label>
                            </div>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="edit-est-alumni" name="est_alumni" value="1">
                                <label class="form-check-label small fw-bold" for="edit-est-alumni">Statut Ancien (Alumni)</label>
                            </div>
                        </div>

                        <div class="col-12">
                            <label for="edit-photo" class="form-label fw-bold">Photo (facultatif — laisser vide pour conserver l'actuelle)</label>
                            <div class="d-flex align-items-center gap-3">
                                <img id="edit-photo-preview" src="../assets/default-avatar.svg" alt="Photo actuelle" class="rounded border" style="width:56px;height:68px;object-fit:cover;background:#0b2545;">
                                <input type="file" class="form-control" id="edit-photo" name="photo" accept="image/jpeg,image/png,image/webp">
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save me-1"></i> Enregistrer les modifications</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modale Confidentialité de l'Annuaire Public -->
<div class="modal fade" id="modalConfidentialiteAnnuaire" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content text-dark">
            <form method="post" action="gestion-membres.php">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title"><i class="fas fa-user-shield me-2 text-info"></i>Confidentialité de l'Annuaire Public</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <?php echo cslmdb_csrf_input(); ?>
                    <input type="hidden" name="maj_confidentialite_annuaire" value="1">
                    <input type="hidden" name="tab" value="<?php echo htmlspecialchars($active_tab); ?>">
                    <input type="hidden" name="return_profil" value="<?php echo htmlspecialchars($filtre_profil); ?>">
                    <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($recherche_q); ?>">

                    <p class="small text-muted mb-3">
                        Choisissez les champs visibles publiquement sur <strong>annuaire.php</strong>.
                        Les numéros de téléphone et adresses e-mail restent strictement confidentiels dans tous les cas.
                    </p>

                    <div class="list-group">
                        <label class="list-group-item d-flex justify-content-between align-items-center">
                            <span><i class="fas fa-image me-2 text-primary"></i>Afficher les photos de profil</span>
                            <input class="form-check-input" type="checkbox" name="annuaire_afficher_photo" value="1" <?php echo (($annuaire_settings['annuaire_afficher_photo'] ?? '1') === '1') ? 'checked' : ''; ?>>
                        </label>
                        <label class="list-group-item d-flex justify-content-between align-items-center">
                            <span><i class="fas fa-id-badge me-2 text-primary"></i>Afficher le numéro de membre</span>
                            <input class="form-check-input" type="checkbox" name="annuaire_afficher_numero" value="1" <?php echo (($annuaire_settings['annuaire_afficher_numero'] ?? '1') === '1') ? 'checked' : ''; ?>>
                        </label>
                        <label class="list-group-item d-flex justify-content-between align-items-center">
                            <span><i class="fas fa-graduation-cap me-2 text-primary"></i>Afficher la classe/série ou la profession</span>
                            <input class="form-check-input" type="checkbox" name="annuaire_afficher_classe" value="1" <?php echo (($annuaire_settings['annuaire_afficher_classe'] ?? '1') === '1') ? 'checked' : ''; ?>>
                        </label>
                        <label class="list-group-item d-flex justify-content-between align-items-center">
                            <span><i class="fas fa-sitemap me-2 text-primary"></i>Afficher la commission</span>
                            <input class="form-check-input" type="checkbox" name="annuaire_afficher_commission" value="1" <?php echo (($annuaire_settings['annuaire_afficher_commission'] ?? '1') === '1') ? 'checked' : ''; ?>>
                        </label>
                        <label class="list-group-item d-flex justify-content-between align-items-center">
                            <span><i class="fas fa-user-tag me-2 text-primary"></i>Afficher la fonction au sein du club</span>
                            <input class="form-check-input" type="checkbox" name="annuaire_afficher_fonction" value="1" <?php echo (($annuaire_settings['annuaire_afficher_fonction'] ?? '1') === '1') ? 'checked' : ''; ?>>
                        </label>
                        <label class="list-group-item d-flex justify-content-between align-items-center">
                            <span><i class="fas fa-calendar-alt me-2 text-primary"></i>Afficher l'année d'adhésion / promotion</span>
                            <input class="form-check-input" type="checkbox" name="annuaire_afficher_annee" value="1" <?php echo (($annuaire_settings['annuaire_afficher_annee'] ?? '1') === '1') ? 'checked' : ''; ?>>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fermer</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save me-1"></i> Enregistrer</button>
                </div>
            </form>
        </div>
    </div>
</div>

<form method="post" action="gestion-membres.php" id="form-action-membre" style="display:none;">
    <?php echo cslmdb_csrf_input(); ?>
    <input type="hidden" name="action" id="action-membre-type">
    <input type="hidden" name="id" id="action-membre-id">
    <input type="hidden" name="tab" id="action-membre-tab">
    <input type="hidden" name="return_profil" value="<?php echo htmlspecialchars($filtre_profil); ?>">
    <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($recherche_q); ?>">
</form>

<script>
const CSLMDB_MEMBRES_DATA = <?php echo json_encode($membres_js_map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function executerActionMembre(action, id, tab, confirmMsg) {
    if (confirmMsg && !confirm(confirmMsg)) {
        return;
    }
    document.getElementById('action-membre-type').value = action;
    document.getElementById('action-membre-id').value = id;
    document.getElementById('action-membre-tab').value = tab;
    document.getElementById('form-action-membre').submit();
}

function majChampsEditionProfil(type) {
    const estEleve = (type === 'eleve');
    const estProf = (type === 'professeur');
    document.querySelectorAll('.edit-bloc-eleve').forEach(function (el) {
        el.classList.toggle('d-none', !estEleve);
    });
    const selClasse = document.getElementById('edit-classe');
    const selSerie = document.getElementById('edit-serie');
    const blocProf = document.getElementById('edit-bloc-profession');
    const inputProf = document.getElementById('edit-profession');
    const labelProf = document.getElementById('edit-label-profession');

    if (selClasse) {
        selClasse.disabled = !estEleve;
        selClasse.required = estEleve;
    }
    if (selSerie) {
        selSerie.disabled = !estEleve;
        selSerie.required = estEleve;
    }
    if (blocProf) {
        blocProf.classList.toggle('d-none', estEleve);
    }
    if (inputProf) {
        inputProf.disabled = estEleve;
        inputProf.required = !estEleve;
        inputProf.placeholder = estProf
            ? 'Ex: Professeur de Mathématiques, Physique-Chimie...'
            : "Ex: Technicien, Parent d'élève, Partenaire...";
    }
    if (labelProf) {
        labelProf.textContent = estProf ? 'Profession *' : 'Fonction ou profession *';
    }
}

function ouvrirModalEditionMembre(id, tab) {
    const m = CSLMDB_MEMBRES_DATA[id];
    if (!m) return;

    document.getElementById('edit-membre-id').value = m.id;
    document.getElementById('edit-membre-tab').value = tab || 'attente';
    document.getElementById('edit-prenom').value = m.prenom || '';
    document.getElementById('edit-nom').value = m.nom || '';
    document.getElementById('edit-profile-type').value = m.profileType || 'eleve';
    document.getElementById('edit-classe').value = m.classe || '';
    document.getElementById('edit-serie').value = m.serie || '';
    document.getElementById('edit-profession').value = m.profession || '';
    document.getElementById('edit-telephone').value = m.telephone || '';
    document.getElementById('edit-email').value = m.email || '';
    document.getElementById('edit-commission-id').value = m.commissionId || '';
    document.getElementById('edit-fonction-club').value = m.fonctionClub || '';
    document.getElementById('edit-promotion').value = m.promotion || '';
    document.getElementById('edit-annee-adhesion').value = m.anneeAdhesion || '';
    document.getElementById('edit-est-alumni').checked = !!m.estAlumni;
    document.getElementById('edit-afficher-annuaire').checked = (m.afficherAnnuaire === undefined) ? true : !!m.afficherAnnuaire;
    document.getElementById('edit-photo').value = '';
    document.getElementById('edit-photo-preview').src = m.photoUrl || '../assets/default-avatar.svg';

    majChampsEditionProfil(m.profileType || 'eleve');

    const modalEl = document.getElementById('modalModifierMembre');
    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    modal.show();
}

function openDrawer(id) {
    const drawer = document.getElementById('drawer' + id);
    const backdrop = document.getElementById('backdrop' + id);
    if (drawer && backdrop) {
        drawer.classList.add('show');
        backdrop.classList.add('show');
        document.body.style.overflow = 'hidden';
    }
}

function closeDrawer(id) {
    const drawer = document.getElementById('drawer' + id);
    const backdrop = document.getElementById('backdrop' + id);
    if (drawer && backdrop) {
        drawer.classList.remove('show');
        backdrop.classList.remove('show');
        document.body.style.overflow = '';
    }
}

document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.details-btn-mobile').forEach(function (button) {
        button.addEventListener('click', function() {
            const id = this.getAttribute('data-id');
            if (id) openDrawer(id);
        });
    });

    const selProfil = document.getElementById('edit-profile-type');
    if (selProfil) {
        selProfil.addEventListener('change', function () {
            majChampsEditionProfil(this.value);
        });
    }

    const editPhoto = document.getElementById('edit-photo');
    const editPreview = document.getElementById('edit-photo-preview');
    if (editPhoto && editPreview) {
        editPhoto.addEventListener('change', function () {
            const file = this.files && this.files[0];
            if (!file) return;
            if (file.size > 4 * 1024 * 1024) {
                alert('La photo ne doit pas dépasser 4 Mo.');
                this.value = '';
                return;
            }
            const reader = new FileReader();
            reader.onload = function (ev) { editPreview.src = ev.target.result; };
            reader.readAsDataURL(file);
        });
    }
});
</script>

<?php require_once '../includes/footer.php'; ?>
