<?php
/**
 * Administration des Alumni & de la Frise Chronologique CSLMDB
 * - Validation / refus des demandes Alumni
 * - Gestion de la rubrique « Ils sont passés par le CSLMDB » (mis_en_avant)
 * - Création / édition complète et liens d'auto-édition par jeton
 * - Gestion de la frise chronologique (`club_historique`)
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/plateforme.php';
require_once '../includes/modules/diplomes.php';
require_once '../includes/mail_diplome.php';

cslmdb_assurer_schema_phase1($mysqli);

session_start();

cslmdb_exiger_permission('alumni');

$tab_demande = (string) ($_GET['tab'] ?? $_POST['tab'] ?? 'attente');
$active_tab = in_array($tab_demande, ['attente', 'valides', 'refuses', 'historique'], true) ? $tab_demande : 'attente';
$filtre_promo = trim((string) ($_GET['promo'] ?? ''));
$recherche_q = trim((string) ($_GET['q'] ?? ''));

function cslmdb_alumni_admin_url($tab = 'attente', $promo = '', $q = '') {
    $params = ['tab' => in_array($tab, ['attente', 'valides', 'refuses', 'historique'], true) ? $tab : 'attente'];
    if ($promo !== '') {
        $params['promo'] = $promo;
    }
    if ($q !== '') {
        $params['q'] = $q;
    }
    return 'gestion-alumni.php?' . http_build_query($params);
}

$categories_hist = cslmdb_categories_historique();

// Traitement POST sécurisé CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ret_tab   = (string) ($_POST['tab'] ?? 'attente');
    $ret_promo = trim((string) ($_POST['return_promo'] ?? ''));
    $ret_q     = trim((string) ($_POST['return_q'] ?? ''));

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger(cslmdb_alumni_admin_url($ret_tab, $ret_promo, $ret_q));
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'changer_statut' && isset($_POST['id'], $_POST['statut'])) {
        $aid = (int) $_POST['id'];
        $statut = (string) $_POST['statut'];
        if (in_array($statut, ['valide', 'refuse', 'en_attente'], true) && $aid > 0) {
            try {
                $stmtSel = $mysqli->prepare("SELECT membre_id, edit_token, prenom, nom FROM alumni_profiles WHERE id = ? LIMIT 1");
                $stmtSel->bind_param("i", $aid);
                $stmtSel->execute();
                $rowAl = $stmtSel->get_result()->fetch_assoc();
                $stmtSel->close();

                if ($rowAl) {
                    $token = !empty($rowAl['edit_token']) ? $rowAl['edit_token'] : bin2hex(random_bytes(24));
                    $stmtUp = $mysqli->prepare("UPDATE alumni_profiles SET statut = ?, edit_token = ? WHERE id = ?");
                    $stmtUp->bind_param("ssi", $statut, $token, $aid);
                    $stmtUp->execute();
                    $stmtUp->close();

                    if ($statut === 'valide') {
                        cslmdb_assurer_attestation_participation($mysqli, $aid, !empty($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null, $_SESSION['admin_nom'] ?? 'Admin CSLMDB', true);
                        try {
                            $resAutoMail = cslmdb_envoyer_mail_diplomes_alumni($mysqli, $aid, !empty($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null, $_SESSION['admin_nom'] ?? 'Admin CSLMDB');
                        } catch (Throwable $mailEx) {
                            error_log('CSLMDB auto mail participation alumni error: ' . $mailEx->getMessage());
                        }
                    }
                    if ($statut === 'valide' && !empty($rowAl['membre_id'])) {
                        $mid = (int) $rowAl['membre_id'];
                        $stmtM = $mysqli->prepare("UPDATE membres SET est_alumni = 1 WHERE id = ?");
                        $stmtM->bind_param("i", $mid);
                        $stmtM->execute();
                        $stmtM->close();
                    }

                    cslmdb_log_audit($mysqli, 'alumni_statut_' . $statut, 'alumni', $aid, ($rowAl['prenom'] ?? '') . ' ' . ($rowAl['nom'] ?? ''));
                    $_SESSION['message'] = "Statut du profil Alumni mis à jour : <strong>" . e($statut) . "</strong>.";
                    $_SESSION['type_message'] = "success";
                }
            } catch (Throwable $e) {
                error_log('CSLMDB admin alumni statut error: ' . $e->getMessage());
                $_SESSION['message'] = "Erreur lors de la mise à jour du statut Alumni.";
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'toggle_vedette' && isset($_POST['id'])) {
        $aid = (int) $_POST['id'];
        if ($aid > 0) {
            try {
                $stmtTog = $mysqli->prepare("UPDATE alumni_profiles SET mis_en_avant = 1 - mis_en_avant WHERE id = ?");
                $stmtTog->bind_param("i", $aid);
                $stmtTog->execute();
                $stmtTog->close();
                cslmdb_log_audit($mysqli, 'alumni_toggle_vedette', 'alumni', $aid, '');
                $_SESSION['message'] = "Mise en avant « Ils sont passés par le CSLMDB » mise à jour.";
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB admin alumni toggle vedette error: ' . $e->getMessage());
                $_SESSION['message'] = "Impossible de modifier la mise en avant.";
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'sauver_alumni') {
        $aid          = (int) ($_POST['alumni_id'] ?? 0);
        $membre_id    = (isset($_POST['membre_id']) && ctype_digit((string) $_POST['membre_id']) && (int) $_POST['membre_id'] > 0) ? (int) $_POST['membre_id'] : null;
        $prenom       = nettoyer($_POST['prenom'] ?? '');
        $nom          = nettoyer($_POST['nom'] ?? '');
        $email        = nettoyer($_POST['email'] ?? '');
        $telephone    = nettoyer($_POST['telephone'] ?? '');
        $promotion    = nettoyer($_POST['promotion'] ?? '');
        $annee_raw    = trim((string) ($_POST['annee_adhesion'] ?? ''));
        $annee_adh    = ($annee_raw !== '' && ctype_digit($annee_raw)) ? (int) $annee_raw : null;
        $anc_fonction = nettoyer($_POST['ancienne_fonction'] ?? '');
        $etablissement= nettoyer($_POST['etablissement_actuel'] ?? '');
        $profession   = nettoyer($_POST['profession'] ?? '');
        $parcours     = trim((string) ($_POST['parcours_academique'] ?? ''));
        $realisations = trim((string) ($_POST['realisations'] ?? ''));
        $temoignage   = trim((string) ($_POST['temoignage'] ?? ''));
        $statut       = in_array($_POST['statut'] ?? '', ['en_attente', 'valide', 'refuse'], true) ? $_POST['statut'] : 'valide';
        $mis_en_avant = isset($_POST['mis_en_avant']) ? 1 : 0;
        $aff_photo    = isset($_POST['afficher_photo']) ? 1 : 0;
        $aff_etab     = isset($_POST['afficher_etablissement']) ? 1 : 0;
        $aff_prof     = isset($_POST['afficher_profession']) ? 1 : 0;
        $aff_parcours = isset($_POST['afficher_parcours']) ? 1 : 0;

        if ($prenom === '' || $nom === '' || $promotion === '') {
            $_SESSION['message'] = "Prénom, nom et promotion sont obligatoires.";
            $_SESSION['type_message'] = "error";
        } else {
            try {
                $ancienne_photo = null;
                $edit_token = bin2hex(random_bytes(24));
                if ($aid > 0) {
                    $stmtCur = $mysqli->prepare("SELECT photo, edit_token FROM alumni_profiles WHERE id = ? LIMIT 1");
                    $stmtCur->bind_param("i", $aid);
                    $stmtCur->execute();
                    if ($cur = $stmtCur->get_result()->fetch_assoc()) {
                        $ancienne_photo = $cur['photo'] ?? null;
                        if (!empty($cur['edit_token'])) {
                            $edit_token = $cur['edit_token'];
                        }
                    }
                    $stmtCur->close();
                }

                $photo_finale = $ancienne_photo;
                if (isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $up = cslmdb_enregistrer_image_plateforme($_FILES['photo'], 'alumni', 'alumni', $ancienne_photo);
                    if (!$up['ok']) {
                        throw new RuntimeException($up['erreur']);
                    }
                    $photo_finale = $up['fichier'];
                }

                if (empty($photo_finale) && $membre_id) {
                    $stmtMP = $mysqli->prepare("SELECT photo FROM membres WHERE id = ? LIMIT 1");
                    $stmtMP->bind_param("i", $membre_id);
                    $stmtMP->execute();
                    if ($rMP = $stmtMP->get_result()->fetch_assoc()) {
                        $photo_finale = !empty($rMP['photo']) ? $rMP['photo'] : null;
                    }
                    $stmtMP->close();
                }

                if (empty($photo_finale)) {
                    throw new RuntimeException("Une photo est obligatoire pour chaque profil Alumni (téléversez une photo ou liez un membre qui en possède déjà une).");
                }

                $email_bdd = ($email !== '') ? $email : null;
                $tel_bdd   = ($telephone !== '') ? $telephone : null;

                if ($aid > 0) {
                    $stmtUp = $mysqli->prepare("
                        UPDATE alumni_profiles
                        SET membre_id = ?, prenom = ?, nom = ?, email = ?, telephone = ?, photo = ?,
                            promotion = ?, annee_adhesion = ?, ancienne_fonction = ?, parcours_academique = ?,
                            etablissement_actuel = ?, profession = ?, realisations = ?, temoignage = ?,
                            afficher_etablissement = ?, afficher_profession = ?, afficher_parcours = ?, afficher_photo = ?,
                            statut = ?, mis_en_avant = ?, edit_token = ?
                        WHERE id = ?
                    ");
                    $stmtUp->bind_param(
                        "issssssissssssiiiisisi",
                        $membre_id,
                        $prenom,
                        $nom,
                        $email_bdd,
                        $tel_bdd,
                        $photo_finale,
                        $promotion,
                        $annee_adh,
                        $anc_fonction,
                        $parcours,
                        $etablissement,
                        $profession,
                        $realisations,
                        $temoignage,
                        $aff_etab,
                        $aff_prof,
                        $aff_parcours,
                        $aff_photo,
                        $statut,
                        $mis_en_avant,
                        $edit_token,
                        $aid
                    );
                    $stmtUp->execute();
                    $stmtUp->close();
                    cslmdb_log_audit($mysqli, 'alumni_modifier', 'alumni', $aid, $prenom . ' ' . $nom);
                    $_SESSION['message'] = "Profil Alumni de <strong>" . e($prenom . ' ' . $nom) . "</strong> mis à jour.";
                } else {
                    $stmtIn = $mysqli->prepare("
                        INSERT INTO alumni_profiles
                        (membre_id, prenom, nom, email, telephone, photo, promotion, annee_adhesion, ancienne_fonction,
                         parcours_academique, etablissement_actuel, profession, realisations, temoignage,
                         afficher_etablissement, afficher_profession, afficher_parcours, afficher_photo,
                         statut, mis_en_avant, edit_token)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmtIn->bind_param(
                        "issssssissssssiiiisis",
                        $membre_id,
                        $prenom,
                        $nom,
                        $email_bdd,
                        $tel_bdd,
                        $photo_finale,
                        $promotion,
                        $annee_adh,
                        $anc_fonction,
                        $parcours,
                        $etablissement,
                        $profession,
                        $realisations,
                        $temoignage,
                        $aff_etab,
                        $aff_prof,
                        $aff_parcours,
                        $aff_photo,
                        $statut,
                        $mis_en_avant,
                        $edit_token
                    );
                    $stmtIn->execute();
                    $aid = (int) $stmtIn->insert_id;
                    $stmtIn->close();
                    cslmdb_log_audit($mysqli, 'alumni_creer', 'alumni', $aid, $prenom . ' ' . $nom);
                    $_SESSION['message'] = "Profil Alumni de <strong>" . e($prenom . ' ' . $nom) . "</strong> ajouté.";
                }

                if ($statut === 'valide' && $membre_id) {
                    $stmtM = $mysqli->prepare("UPDATE membres SET est_alumni = 1 WHERE id = ?");
                    $stmtM->bind_param("i", $membre_id);
                    $stmtM->execute();
                    $stmtM->close();
                }

                $ret_tab = ($statut === 'valide') ? 'valides' : (($statut === 'refuse') ? 'refuses' : 'attente');
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB admin sauver_alumni error: ' . $e->getMessage());
                $_SESSION['message'] = "Erreur : " . e($e->getMessage());
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'supprimer_alumni' && isset($_POST['id'])) {
        $aid = (int) $_POST['id'];
        if ($aid > 0) {
            try {
                $stmtP = $mysqli->prepare("SELECT photo FROM alumni_profiles WHERE id = ? LIMIT 1");
                $stmtP->bind_param("i", $aid);
                $stmtP->execute();
                $rP = $stmtP->get_result()->fetch_assoc();
                $stmtP->close();

                $stmtDel = $mysqli->prepare("DELETE FROM alumni_profiles WHERE id = ?");
                $stmtDel->bind_param("i", $aid);
                $stmtDel->execute();
                $stmtDel->close();

                if ($rP && !empty($rP['photo'])) {
                    supprimer_media('../uploads/alumni/' . basename($rP['photo']), $rP['photo']);
                }

                cslmdb_log_audit($mysqli, 'alumni_supprimer', 'alumni', $aid, '');
                $_SESSION['message'] = "Profil Alumni supprimé.";
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB supprimer_alumni error: ' . $e->getMessage());
                $_SESSION['message'] = "Impossible de supprimer ce profil Alumni.";
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'sauver_historique') {
        $ret_tab = 'historique';
        $hid     = (int) ($_POST['hist_id'] ?? 0);
        $annee   = (int) ($_POST['annee'] ?? date('Y'));
        $titre   = nettoyer($_POST['titre'] ?? '');
        $cat     = array_key_exists($_POST['categorie'] ?? '', $categories_hist) ? $_POST['categorie'] : 'evenement';
        $desc    = trim((string) ($_POST['description'] ?? ''));
        $ordre   = (int) ($_POST['ordre_affichage'] ?? 0);
        $publie  = isset($_POST['publie']) ? 1 : 0;

        if ($annee < 1990 || $annee > (int) date('Y') + 2 || $titre === '' || $desc === '') {
            $_SESSION['message'] = "Année valide, titre et description sont obligatoires pour la frise chronologique.";
            $_SESSION['type_message'] = "error";
        } else {
            try {
                $ancienne_photo = null;
                if ($hid > 0) {
                    $stmtCur = $mysqli->prepare("SELECT photo FROM club_historique WHERE id = ? LIMIT 1");
                    $stmtCur->bind_param("i", $hid);
                    $stmtCur->execute();
                    if ($curH = $stmtCur->get_result()->fetch_assoc()) {
                        $ancienne_photo = $curH['photo'] ?? null;
                    }
                    $stmtCur->close();
                }

                $photo_finale = $ancienne_photo;
                if (isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $upH = cslmdb_enregistrer_image_plateforme($_FILES['photo'], 'historique', 'hist', $ancienne_photo);
                    if (!$upH['ok']) {
                        throw new RuntimeException($upH['erreur']);
                    }
                    $photo_finale = $upH['fichier'];
                }

                if ($hid > 0) {
                    $stmtUH = $mysqli->prepare("
                        UPDATE club_historique
                        SET annee = ?, titre = ?, categorie = ?, description = ?, photo = ?, ordre_affichage = ?, publie = ?
                        WHERE id = ?
                    ");
                    $stmtUH->bind_param("issssiii", $annee, $titre, $cat, $desc, $photo_finale, $ordre, $publie, $hid);
                    $stmtUH->execute();
                    $stmtUH->close();
                    cslmdb_log_audit($mysqli, 'historique_modifier', 'club_historique', $hid, "$annee - $titre");
                    $_SESSION['message'] = "Jalon historique mis à jour.";
                } else {
                    $stmtIH = $mysqli->prepare("
                        INSERT INTO club_historique (annee, titre, categorie, description, photo, ordre_affichage, publie)
                        VALUES (?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmtIH->bind_param("issssii", $annee, $titre, $cat, $desc, $photo_finale, $ordre, $publie);
                    $stmtIH->execute();
                    $hid = (int) $stmtIH->insert_id;
                    $stmtIH->close();
                    cslmdb_log_audit($mysqli, 'historique_creer', 'club_historique', $hid, "$annee - $titre");
                    $_SESSION['message'] = "Jalon ajouté à la frise chronologique.";
                }
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB sauver_historique error: ' . $e->getMessage());
                $_SESSION['message'] = "Erreur : " . e($e->getMessage());
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'supprimer_historique' && isset($_POST['id'])) {
        $ret_tab = 'historique';
        $hid = (int) $_POST['id'];
        if ($hid > 0) {
            try {
                $stmtPH = $mysqli->prepare("SELECT photo FROM club_historique WHERE id = ? LIMIT 1");
                $stmtPH->bind_param("i", $hid);
                $stmtPH->execute();
                $rPH = $stmtPH->get_result()->fetch_assoc();
                $stmtPH->close();

                $stmtDH = $mysqli->prepare("DELETE FROM club_historique WHERE id = ?");
                $stmtDH->bind_param("i", $hid);
                $stmtDH->execute();
                $stmtDH->close();

                if ($rPH && !empty($rPH['photo'])) {
                    supprimer_media('../uploads/historique/' . basename($rPH['photo']), $rPH['photo']);
                }
                cslmdb_log_audit($mysqli, 'historique_supprimer', 'club_historique', $hid, '');
                $_SESSION['message'] = "Jalon historique supprimé.";
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB supprimer_historique error: ' . $e->getMessage());
                $_SESSION['message'] = "Impossible de supprimer ce jalon.";
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'generer_jalons_exemple') {
        $ret_tab = 'historique';
        try {
            $cnt = (int) $mysqli->query("SELECT COUNT(*) FROM club_historique")->fetch_row()[0];
            if ($cnt === 0) {
                $exemples = [
                    [2021, 'Structuration des activités scientifiques du club', 'fondation', "Lancement des premières équipes scientifiques du Lycée Maba Diakhou Ba autour des mathématiques, des sciences physiques et de l'informatique.", 1],
                    [2023, 'Rayonnement aux journées scientifiques (JDAS & AASTIC)', 'realisation', "Participation active des élèves chercheurs et développeurs aux compétitions académiques et régionales.", 2],
                    [2025, 'Digitalisation & Cartes officielles CSLMDB', 'evenement', "Déploiement de l'espace numérique des membres, des cartes à QR code vérifiables et du réseau des Alumni.", 3],
                ];
                $stmtEx = $mysqli->prepare("INSERT INTO club_historique (annee, titre, categorie, description, ordre_affichage, publie) VALUES (?, ?, ?, ?, ?, 1)");
                foreach ($exemples as $ex) {
                    $stmtEx->bind_param("isssi", $ex[0], $ex[1], $ex[2], $ex[3], $ex[4]);
                    $stmtEx->execute();
                }
                $stmtEx->close();
                cslmdb_log_audit($mysqli, 'historique_seed_exemples', 'club_historique', null, '3 jalons initiaux ajoutés');
                $_SESSION['message'] = "3 jalons initiaux ajoutés à la frise chronologique (modifiables librement).";
                $_SESSION['type_message'] = "success";
            } else {
                $_SESSION['message'] = "La frise contient déjà des jalons.";
                $_SESSION['type_message'] = "info";
            }
        } catch (Throwable $e) {
            error_log('CSLMDB seed historique error: ' . $e->getMessage());
        }
    }

    rediriger(cslmdb_alumni_admin_url($ret_tab, $ret_promo, $ret_q));
}

// Charger les données pour l'affichage
$promotions_dispo = [];
$alumni_attente = [];
$alumni_valides = [];
$alumni_refuses = [];
$alumni_js_map  = [];
$historique_liste = [];
$hist_js_map = [];
$membres_valid_liste = [];

try {
    if ($resPr = $mysqli->query("SELECT DISTINCT promotion FROM alumni_profiles WHERE promotion <> '' ORDER BY promotion DESC")) {
        while ($r = $resPr->fetch_assoc()) {
            $promotions_dispo[] = $r['promotion'];
        }
    }

    $whereAl = " WHERE a.statut = ? ";
    $typesAl = '';
    $paramsAl = [];
    if ($filtre_promo !== '') {
        $whereAl .= " AND a.promotion = ? ";
        $typesAl .= 's';
        $paramsAl[] = $filtre_promo;
    }
    if ($recherche_q !== '') {
        $whereAl .= " AND (a.prenom LIKE ? OR a.nom LIKE ? OR CONCAT(a.prenom, ' ', a.nom) LIKE ? OR COALESCE(a.profession, '') LIKE ? OR COALESCE(a.etablissement_actuel, '') LIKE ?) ";
        $like = '%' . $recherche_q . '%';
        $typesAl .= 'sssss';
        $paramsAl = array_merge($paramsAl, [$like, $like, $like, $like, $like]);
    }

    $chargerAl = function ($st) use ($mysqli, $whereAl, $typesAl, $paramsAl) {
        $stmt = $mysqli->prepare("
            SELECT a.*, m.statut AS membre_statut, m.photo AS membre_photo
            FROM alumni_profiles a
            LEFT JOIN membres m ON m.id = a.membre_id
            {$whereAl}
            ORDER BY a.mis_en_avant DESC, a.promotion DESC, a.created_at DESC
        ");
        $t = 's' . $typesAl;
        $p = array_merge([$st], $paramsAl);
        $stmt->bind_param($t, ...$p);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    };

    $alumni_attente = $chargerAl('en_attente');
    $alumni_valides = $chargerAl('valide');
    $alumni_refuses = $chargerAl('refuse');

    foreach (array_merge($alumni_attente, $alumni_valides, $alumni_refuses) as $al) {
        $aid = (int) $al['id'];
        $alumni_js_map[$aid] = [
            'id'                   => $aid,
            'membreId'             => !empty($al['membre_id']) ? (string) ((int) $al['membre_id']) : '',
            'prenom'               => (string) ($al['prenom'] ?? ''),
            'nom'                  => (string) ($al['nom'] ?? ''),
            'email'                => (string) ($al['email'] ?? ''),
            'telephone'            => (string) ($al['telephone'] ?? ''),
            'promotion'            => (string) ($al['promotion'] ?? ''),
            'anneeAdhesion'        => !empty($al['annee_adhesion']) ? (string) ((int) $al['annee_adhesion']) : '',
            'ancienneFonction'     => (string) ($al['ancienne_fonction'] ?? ''),
            'etablissementActuel'  => (string) ($al['etablissement_actuel'] ?? ''),
            'profession'           => (string) ($al['profession'] ?? ''),
            'parcoursAcademique'   => (string) ($al['parcours_academique'] ?? ''),
            'realisations'         => (string) ($al['realisations'] ?? ''),
            'temoignage'           => (string) ($al['temoignage'] ?? ''),
            'statut'               => (string) ($al['statut'] ?? 'valide'),
            'misEnAvant'           => !empty($al['mis_en_avant']),
            'afficherPhoto'        => !empty($al['afficher_photo']),
            'afficherEtablissement'=> !empty($al['afficher_etablissement']),
            'afficherProfession'   => !empty($al['afficher_profession']),
            'afficherParcours'     => !empty($al['afficher_parcours']),
            'photoUrl'             => cslmdb_resoudre_photo_profil('alumni', $al['photo'] ?? null, $al['membre_photo'] ?? null, '../'),
        ];
    }

    if ($resH = $mysqli->query("SELECT * FROM club_historique ORDER BY annee ASC, ordre_affichage ASC, id ASC")) {
        $historique_liste = $resH->fetch_all(MYSQLI_ASSOC);
        foreach ($historique_liste as $h) {
            $hid = (int) $h['id'];
            $hist_js_map[$hid] = [
                'id'             => $hid,
                'annee'          => (int) $h['annee'],
                'titre'          => (string) $h['titre'],
                'categorie'      => (string) $h['categorie'],
                'description'    => (string) $h['description'],
                'ordreAffichage' => (int) $h['ordre_affichage'],
                'publie'         => !empty($h['publie']),
            ];
        }
    }

    if ($resMV = $mysqli->query("SELECT id, prenom, nom, promotion, photo FROM membres WHERE statut = 'valide' ORDER BY nom ASC, prenom ASC LIMIT 500")) {
        $membres_valid_liste = $resMV->fetch_all(MYSQLI_ASSOC);
    }
    $membres_photos_map = [];
    foreach ($membres_valid_liste as $mv) {
        $membres_photos_map[(int) $mv['id']] = cslmdb_resoudre_photo_profil('membres', null, $mv['photo'] ?? null, '../');
    }
} catch (Throwable $e) {
    error_log('CSLMDB admin alumni load error: ' . $e->getMessage());
    $_SESSION['message'] = "Erreur lors du chargement des données Alumni.";
    $_SESSION['type_message'] = "error";
}

$csrf_token = cslmdb_csrf_token();
$titre_page = "Gestion des Alumni & Frise";
require_once '../includes/header.php';
?>

<div class="container-fluid py-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div>
            <h1 class="h2 mb-1"><i class="fas fa-graduation-cap text-primary me-2"></i>Alumni &amp; Frise Chronologique</h1>
            <p class="text-muted mb-0">Validation des anciens membres, rubrique « Ils sont passés par le CSLMDB » et histoire du club.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="../alumni.php" target="_blank" rel="noopener noreferrer" class="btn btn-outline-info">
                <i class="fas fa-external-link-alt me-1"></i> Page publique Alumni
            </a>
            <button type="button" class="btn btn-primary" onclick="ouvrirModalAlumni(0)">
                <i class="fas fa-user-plus me-1"></i> Ajouter un Alumni
            </button>
            <button type="button" class="btn btn-success" onclick="ouvrirModalHistorique(0)">
                <i class="fas fa-history me-1"></i> Ajouter un jalon
            </button>
            <a href="index.php" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left me-1"></i> Tableau de bord
            </a>
        </div>
    </div>

    <!-- Barre de filtres Alumni -->
    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body p-3">
            <form method="get" action="gestion-alumni.php" class="row g-2 align-items-center">
                <input type="hidden" name="tab" value="<?php echo htmlspecialchars($active_tab); ?>">
                <div class="col-md-3">
                    <select name="promo" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="">Toutes les promotions</option>
                        <?php foreach ($promotions_dispo as $pr): ?>
                            <option value="<?php echo htmlspecialchars($pr); ?>" <?php echo ($filtre_promo === $pr) ? 'selected' : ''; ?>>
                                Promotion <?php echo htmlspecialchars($pr); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-5">
                    <input type="text" name="q" class="form-control form-control-sm" value="<?php echo htmlspecialchars($recherche_q); ?>" placeholder="Rechercher par nom, profession, établissement...">
                </div>
                <div class="col-md-4 d-flex gap-2">
                    <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-search me-1"></i> Filtrer</button>
                    <?php if ($filtre_promo !== '' || $recherche_q !== ''): ?>
                        <a href="gestion-alumni.php?tab=<?php echo urlencode($active_tab); ?>" class="btn btn-sm btn-outline-secondary">Réinitialiser</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- Onglets -->
    <div class="card shadow-sm border-0">
        <div class="card-header bg-white">
            <ul class="nav nav-tabs card-header-tabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <a class="nav-link <?php echo ($active_tab === 'attente') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(cslmdb_alumni_admin_url('attente', $filtre_promo, $recherche_q)); ?>">
                        En attente <span class="badge bg-warning text-dark ms-1"><?php echo count($alumni_attente); ?></span>
                    </a>
                </li>
                <li class="nav-item" role="presentation">
                    <a class="nav-link <?php echo ($active_tab === 'valides') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(cslmdb_alumni_admin_url('valides', $filtre_promo, $recherche_q)); ?>">
                        Alumni validés <span class="badge bg-success ms-1"><?php echo count($alumni_valides); ?></span>
                    </a>
                </li>
                <li class="nav-item" role="presentation">
                    <a class="nav-link <?php echo ($active_tab === 'refuses') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(cslmdb_alumni_admin_url('refuses', $filtre_promo, $recherche_q)); ?>">
                        Refusés <span class="badge bg-danger ms-1"><?php echo count($alumni_refuses); ?></span>
                    </a>
                </li>
                <li class="nav-item" role="presentation">
                    <a class="nav-link <?php echo ($active_tab === 'historique') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(cslmdb_alumni_admin_url('historique', $filtre_promo, $recherche_q)); ?>">
                        <i class="fas fa-stream me-1"></i> Frise chronologique <span class="badge bg-primary ms-1"><?php echo count($historique_liste); ?></span>
                    </a>
                </li>
            </ul>
        </div>
        <div class="card-body">
            <?php if ($active_tab === 'historique'): ?>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <p class="text-muted mb-0 small">Les jalons publiés apparaissent automatiquement dans la frise chronologique de <strong>alumni.php</strong>.</p>
                    <div class="d-flex gap-2">
                        <?php if (empty($historique_liste)): ?>
                            <form method="post" action="gestion-alumni.php">
                                <?php echo cslmdb_csrf_input(); ?>
                                <input type="hidden" name="action" value="generer_jalons_exemple">
                                <input type="hidden" name="tab" value="historique">
                                <button type="submit" class="btn btn-sm btn-outline-primary">
                                    <i class="fas fa-magic me-1"></i> Initialiser 3 jalons de départ
                                </button>
                            </form>
                        <?php endif; ?>
                        <button type="button" class="btn btn-sm btn-success" onclick="ouvrirModalHistorique(0)">
                            <i class="fas fa-plus me-1"></i> Nouveau jalon
                        </button>
                    </div>
                </div>

                <?php if (empty($historique_liste)): ?>
                    <div class="alert alert-info mb-0">Aucun jalon enregistré dans la frise chronologique pour le moment.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th style="width:90px;">Année</th>
                                    <th style="width:140px;">Catégorie</th>
                                    <th>Titre &amp; description</th>
                                    <th style="width:100px;">Statut</th>
                                    <th style="width:150px;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($historique_liste as $h):
                                    $catMeta = $categories_hist[$h['categorie']] ?? ['label' => $h['categorie'], 'badge' => 'secondary', 'icon' => 'fa-circle'];
                                ?>
                                <tr>
                                    <td class="fw-bold text-primary"><?php echo (int) $h['annee']; ?></td>
                                    <td><span class="badge bg-<?php echo htmlspecialchars($catMeta['badge']); ?>"><?php echo htmlspecialchars($catMeta['label']); ?></span></td>
                                    <td>
                                        <div class="fw-semibold"><?php echo htmlspecialchars($h['titre']); ?></div>
                                        <small class="text-muted"><?php echo htmlspecialchars(mb_strimwidth($h['description'], 0, 120, '...')); ?></small>
                                    </td>
                                    <td>
                                        <?php if (!empty($h['publie'])): ?>
                                            <span class="badge bg-success">Publié</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">Masqué</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="btn-group btn-group-sm">
                                            <button type="button" class="btn btn-outline-primary" onclick="ouvrirModalHistorique(<?php echo (int) $h['id']; ?>)" title="Modifier">
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <form method="post" action="gestion-alumni.php" class="d-inline" onsubmit="return confirm('Supprimer ce jalon historique ?');">
                                                <?php echo cslmdb_csrf_input(); ?>
                                                <input type="hidden" name="action" value="supprimer_historique">
                                                <input type="hidden" name="id" value="<?php echo (int) $h['id']; ?>">
                                                <input type="hidden" name="tab" value="historique">
                                                <button type="submit" class="btn btn-outline-danger" title="Supprimer">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php else:
                $liste_courante = ($active_tab === 'valides') ? $alumni_valides : (($active_tab === 'refuses') ? $alumni_refuses : $alumni_attente);
            ?>
                <?php if (empty($liste_courante)): ?>
                    <div class="alert alert-info mb-0">Aucun profil Alumni dans cet onglet.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Alumni</th>
                                    <th>Promotion</th>
                                    <th>Ancienne fonction</th>
                                    <th>Parcours / Situation</th>
                                    <th>Lien perso</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($liste_courante as $al):
                                    $aid = (int) $al['id'];
                                    $alPhoto = cslmdb_resoudre_photo_profil('alumni', $al['photo'] ?? null, $al['membre_photo'] ?? null, '../');
                                    $editLink = !empty($al['edit_token']) ? (rtrim(cslmdb_base_url(), '/') . '/alumni.php?edit_token=' . urlencode($al['edit_token'])) : '';
                                ?>
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <img src="<?php echo htmlspecialchars($alPhoto); ?>" onerror="this.src='../assets/default-avatar.svg'" alt="Photo" class="rounded-circle border" style="width:40px;height:40px;object-fit:cover;">
                                            <div>
                                                <div class="fw-bold">
                                                    <?php echo htmlspecialchars($al['prenom'] . ' ' . $al['nom']); ?>
                                                    <?php if (!empty($al['mis_en_avant'])): ?>
                                                        <span class="badge bg-warning text-dark ms-1" title="Mis en avant dans Ils sont passés par le CSLMDB"><i class="fas fa-star"></i> Vedette</span>
                                                    <?php endif; ?>
                                                </div>
                                                <?php if (!empty($al['email']) || !empty($al['telephone'])): ?>
                                                    <small class="text-muted">
                                                        <?php echo htmlspecialchars(trim(($al['telephone'] ?? '') . ' ' . (!empty($al['email']) ? '• ' . $al['email'] : ''))); ?>
                                                    </small>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="badge bg-dark">Promo <?php echo htmlspecialchars($al['promotion']); ?></span>
                                        <?php if (!empty($al['annee_adhesion'])): ?>
                                            <div><small class="text-muted">Entrée : <?php echo (int) $al['annee_adhesion']; ?></small></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo !empty($al['ancienne_fonction']) ? htmlspecialchars($al['ancienne_fonction']) : '<span class="text-muted">—</span>'; ?></td>
                                    <td>
                                        <?php if (!empty($al['profession'])): ?>
                                            <div class="small fw-semibold"><?php echo htmlspecialchars($al['profession']); ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($al['etablissement_actuel'])): ?>
                                            <small class="text-muted"><?php echo htmlspecialchars($al['etablissement_actuel']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($editLink !== ''): ?>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="copierLienAlumni('<?php echo htmlspecialchars($editLink, ENT_QUOTES); ?>')" title="Copier le lien de mise à jour personnelle">
                                                <i class="fas fa-link me-1"></i> Lien
                                            </button>
                                        <?php else: ?>
                                            <span class="text-muted small">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="d-flex flex-wrap gap-1">
                                            <?php if ($active_tab !== 'valides'): ?>
                                                <form method="post" action="gestion-alumni.php" class="d-inline">
                                                    <?php echo cslmdb_csrf_input(); ?>
                                                    <input type="hidden" name="action" value="changer_statut">
                                                    <input type="hidden" name="statut" value="valide">
                                                    <input type="hidden" name="id" value="<?php echo $aid; ?>">
                                                    <input type="hidden" name="tab" value="<?php echo htmlspecialchars($active_tab); ?>">
                                                    <input type="hidden" name="return_promo" value="<?php echo htmlspecialchars($filtre_promo); ?>">
                                                    <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($recherche_q); ?>">
                                                    <button type="submit" class="btn btn-sm btn-success" title="Valider"><i class="fas fa-check"></i></button>
                                                </form>
                                            <?php endif; ?>

                                            <?php if ($active_tab === 'valides'): ?>
                                                <form method="post" action="gestion-alumni.php" class="d-inline">
                                                    <?php echo cslmdb_csrf_input(); ?>
                                                    <input type="hidden" name="action" value="toggle_vedette">
                                                    <input type="hidden" name="id" value="<?php echo $aid; ?>">
                                                    <input type="hidden" name="tab" value="<?php echo htmlspecialchars($active_tab); ?>">
                                                    <input type="hidden" name="return_promo" value="<?php echo htmlspecialchars($filtre_promo); ?>">
                                                    <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($recherche_q); ?>">
                                                    <button type="submit" class="btn btn-sm <?php echo !empty($al['mis_en_avant']) ? 'btn-warning' : 'btn-outline-warning'; ?>" title="Mettre en avant dans Ils sont passés par le CSLMDB">
                                                        <i class="fas fa-star"></i>
                                                    </button>
                                                </form>
                                            <?php endif; ?>

                                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="ouvrirModalAlumni(<?php echo $aid; ?>)" title="Modifier">
                                                <i class="fas fa-edit"></i>
                                            </button>

                                            <?php if ($active_tab !== 'refuses'): ?>
                                                <form method="post" action="gestion-alumni.php" class="d-inline" onsubmit="return confirm('Refuser ce profil Alumni ?');">
                                                    <?php echo cslmdb_csrf_input(); ?>
                                                    <input type="hidden" name="action" value="changer_statut">
                                                    <input type="hidden" name="statut" value="refuse">
                                                    <input type="hidden" name="id" value="<?php echo $aid; ?>">
                                                    <input type="hidden" name="tab" value="<?php echo htmlspecialchars($active_tab); ?>">
                                                    <input type="hidden" name="return_promo" value="<?php echo htmlspecialchars($filtre_promo); ?>">
                                                    <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($recherche_q); ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-warning" title="Refuser"><i class="fas fa-ban"></i></button>
                                                </form>
                                            <?php endif; ?>

                                            <form method="post" action="gestion-alumni.php" class="d-inline" onsubmit="return confirm('Supprimer définitivement ce profil Alumni ?');">
                                                <?php echo cslmdb_csrf_input(); ?>
                                                <input type="hidden" name="action" value="supprimer_alumni">
                                                <input type="hidden" name="id" value="<?php echo $aid; ?>">
                                                <input type="hidden" name="tab" value="<?php echo htmlspecialchars($active_tab); ?>">
                                                <input type="hidden" name="return_promo" value="<?php echo htmlspecialchars($filtre_promo); ?>">
                                                <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($recherche_q); ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Supprimer"><i class="fas fa-trash"></i></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Modale Ajout / Édition Alumni -->
<div class="modal fade" id="modalAlumni" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content text-dark">
            <form method="post" action="gestion-alumni.php" enctype="multipart/form-data">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="modalAlumniTitle"><i class="fas fa-graduation-cap me-2"></i>Profil Alumni</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <?php echo cslmdb_csrf_input(); ?>
                    <input type="hidden" name="action" value="sauver_alumni">
                    <input type="hidden" name="alumni_id" id="al-id" value="0">
                    <input type="hidden" name="tab" value="<?php echo htmlspecialchars($active_tab); ?>">
                    <input type="hidden" name="return_promo" value="<?php echo htmlspecialchars($filtre_promo); ?>">
                    <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($recherche_q); ?>">

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Prénom *</label>
                            <input type="text" class="form-control" name="prenom" id="al-prenom" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Nom *</label>
                            <input type="text" class="form-control" name="nom" id="al-nom" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Membre lié (optionnel)</label>
                            <select class="form-select" name="membre_id" id="al-membre-id">
                                <option value="">Aucun compte lié</option>
                                <?php foreach ($membres_valid_liste as $mv): ?>
                                    <option value="<?php echo (int) $mv['id']; ?>">
                                        <?php echo htmlspecialchars($mv['nom'] . ' ' . $mv['prenom'] . (!empty($mv['promotion']) ? ' (' . $mv['promotion'] . ')' : '')); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Promotion / Départ *</label>
                            <input type="text" class="form-control" name="promotion" id="al-promotion" placeholder="Ex: 2023" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Année d'adhésion</label>
                            <input type="number" class="form-control" name="annee_adhesion" id="al-annee" min="1990" max="<?php echo (int) date('Y') + 1; ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Ancienne fonction au club</label>
                            <input type="text" class="form-control" name="ancienne_fonction" id="al-fonction" placeholder="Ex: Président, Trésorier...">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Email (privé admin)</label>
                            <input type="email" class="form-control" name="email" id="al-email">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Téléphone (privé admin)</label>
                            <input type="text" class="form-control" name="telephone" id="al-telephone">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Établissement actuel</label>
                            <input type="text" class="form-control" name="etablissement_actuel" id="al-etab">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Profession / Domaine</label>
                            <input type="text" class="form-control" name="profession" id="al-prof">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold">Parcours académique</label>
                            <textarea class="form-control" name="parcours_academique" id="al-parcours" rows="2"></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Réalisations &amp; distinctions</label>
                            <textarea class="form-control" name="realisations" id="al-realisations" rows="2"></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Témoignage aux nouveaux membres</label>
                            <textarea class="form-control" name="temoignage" id="al-temoignage" rows="2"></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Photo *</label>
                            <div class="d-flex align-items-center gap-3">
                                <img id="al-photo-preview" src="../assets/default-avatar.svg" onerror="this.src='../assets/default-avatar.svg'" alt="Aperçu photo" class="rounded-circle border flex-shrink-0" style="width:52px;height:52px;object-fit:cover;object-position:center top;">
                                <input type="file" class="form-control" name="photo" id="al-photo" accept="image/jpeg,image/png,image/webp">
                            </div>
                            <small class="text-muted">Obligatoire (sauf si le membre lié possède déjà une photo).</small>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Statut</label>
                            <select class="form-select" name="statut" id="al-statut">
                                <option value="valide">Validé</option>
                                <option value="en_attente">En attente</option>
                                <option value="refuse">Refusé</option>
                            </select>
                        </div>
                        <div class="col-md-3 d-flex align-items-end pb-1">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="mis_en_avant" id="al-vedette" value="1">
                                <label class="form-check-label fw-bold small" for="al-vedette">Profil vedette</label>
                            </div>
                        </div>
                        <div class="col-12 border-top pt-2">
                            <div class="row g-2">
                                <div class="col-md-3"><div class="form-check"><input class="form-check-input" type="checkbox" name="afficher_photo" id="al-aff-photo" value="1" checked><label class="form-check-label small" for="al-aff-photo">Photo publique</label></div></div>
                                <div class="col-md-3"><div class="form-check"><input class="form-check-input" type="checkbox" name="afficher_etablissement" id="al-aff-etab" value="1" checked><label class="form-check-label small" for="al-aff-etab">Établissement public</label></div></div>
                                <div class="col-md-3"><div class="form-check"><input class="form-check-input" type="checkbox" name="afficher_profession" id="al-aff-prof" value="1" checked><label class="form-check-label small" for="al-aff-prof">Profession publique</label></div></div>
                                <div class="col-md-3"><div class="form-check"><input class="form-check-input" type="checkbox" name="afficher_parcours" id="al-aff-parc" value="1" checked><label class="form-check-label small" for="al-aff-parc">Parcours public</label></div></div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save me-1"></i> Enregistrer</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modale Jalon Frise Chronologique -->
<div class="modal fade" id="modalHistorique" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content text-dark">
            <form method="post" action="gestion-alumni.php" enctype="multipart/form-data">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title" id="modalHistTitle"><i class="fas fa-history me-2"></i>Jalon de la Frise Chronologique</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <?php echo cslmdb_csrf_input(); ?>
                    <input type="hidden" name="action" value="sauver_historique">
                    <input type="hidden" name="hist_id" id="h-id" value="0">
                    <input type="hidden" name="tab" value="historique">

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Année *</label>
                            <input type="number" class="form-control" name="annee" id="h-annee" min="1990" max="<?php echo (int) date('Y') + 2; ?>" value="<?php echo (int) date('Y'); ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Catégorie</label>
                            <select class="form-select" name="categorie" id="h-categorie">
                                <?php foreach ($categories_hist as $k => $meta): ?>
                                    <option value="<?php echo htmlspecialchars($k); ?>"><?php echo htmlspecialchars($meta['label']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Ordre</label>
                            <input type="number" class="form-control" name="ordre_affichage" id="h-ordre" value="0">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold">Titre *</label>
                            <input type="text" class="form-control" name="titre" id="h-titre" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold">Description *</label>
                            <textarea class="form-control" name="description" id="h-desc" rows="3" required></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold">Photo illustrative (optionnelle)</label>
                            <input type="file" class="form-control" name="photo" accept="image/jpeg,image/png,image/webp">
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="publie" id="h-publie" value="1" checked>
                                <label class="form-check-label fw-bold" for="h-publie">Publier sur la frise publique</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-success"><i class="fas fa-save me-1"></i> Enregistrer</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
const CSLMDB_ALUMNI_DATA = <?php echo json_encode($alumni_js_map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const CSLMDB_HIST_DATA   = <?php echo json_encode($hist_js_map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const CSLMDB_MEMBRES_PHOTOS = <?php echo json_encode($membres_photos_map ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function ouvrirModalAlumni(id) {
    const a = id ? CSLMDB_ALUMNI_DATA[id] : null;
    document.getElementById('modalAlumniTitle').innerHTML = a
        ? '<i class="fas fa-user-edit me-2"></i>Modifier un Alumni'
        : '<i class="fas fa-user-plus me-2"></i>Ajouter un Alumni';
    document.getElementById('al-id').value = a ? a.id : 0;
    document.getElementById('al-membre-id').value = a ? (a.membreId || '') : '';
    document.getElementById('al-prenom').value = a ? a.prenom : '';
    document.getElementById('al-nom').value = a ? a.nom : '';
    document.getElementById('al-email').value = a ? a.email : '';
    document.getElementById('al-telephone').value = a ? a.telephone : '';
    document.getElementById('al-promotion').value = a ? a.promotion : '';
    document.getElementById('al-annee').value = a ? a.anneeAdhesion : '';
    document.getElementById('al-fonction').value = a ? a.ancienneFonction : '';
    document.getElementById('al-etab').value = a ? a.etablissementActuel : '';
    document.getElementById('al-prof').value = a ? a.profession : '';
    document.getElementById('al-parcours').value = a ? a.parcoursAcademique : '';
    document.getElementById('al-realisations').value = a ? a.realisations : '';
    document.getElementById('al-temoignage').value = a ? a.temoignage : '';
    document.getElementById('al-statut').value = a ? a.statut : 'valide';
    document.getElementById('al-vedette').checked = a ? !!a.misEnAvant : false;
    document.getElementById('al-aff-photo').checked = a ? !!a.afficherPhoto : true;
    document.getElementById('al-aff-etab').checked = a ? !!a.afficherEtablissement : true;
    document.getElementById('al-aff-prof').checked = a ? !!a.afficherProfession : true;
    document.getElementById('al-aff-parc').checked = a ? !!a.afficherParcours : true;
    document.getElementById('al-photo').value = '';
    document.getElementById('al-photo-preview').src = a ? (a.photoUrl || '../assets/default-avatar.svg') : '../assets/default-avatar.svg';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalAlumni')).show();
}

document.addEventListener('DOMContentLoaded', function() {
    const selM = document.getElementById('al-membre-id');
    const inpP = document.getElementById('al-photo');
    const imgP = document.getElementById('al-photo-preview');
    if (selM && imgP) {
        selM.addEventListener('change', function() {
            if (inpP && inpP.files && inpP.files.length > 0) return;
            const mid = this.value;
            if (mid && CSLMDB_MEMBRES_PHOTOS[mid]) {
                imgP.src = CSLMDB_MEMBRES_PHOTOS[mid];
            } else if ((document.getElementById('al-id').value || '0') === '0') {
                imgP.src = '../assets/default-avatar.svg';
            }
        });
    }
    if (inpP && imgP) {
        inpP.addEventListener('change', function() {
            const f = this.files && this.files[0];
            if (!f) return;
            const r = new FileReader();
            r.onload = (ev) => { imgP.src = ev.target.result; };
            r.readAsDataURL(f);
        });
    }
});

function ouvrirModalHistorique(id) {
    const h = id ? CSLMDB_HIST_DATA[id] : null;
    document.getElementById('modalHistTitle').innerHTML = h
        ? '<i class="fas fa-edit me-2"></i>Modifier un jalon historique'
        : '<i class="fas fa-plus me-2"></i>Ajouter un jalon historique';
    document.getElementById('h-id').value = h ? h.id : 0;
    document.getElementById('h-annee').value = h ? h.annee : new Date().getFullYear();
    document.getElementById('h-categorie').value = h ? h.categorie : 'evenement';
    document.getElementById('h-ordre').value = h ? h.ordreAffichage : 0;
    document.getElementById('h-titre').value = h ? h.titre : '';
    document.getElementById('h-desc').value = h ? h.description : '';
    document.getElementById('h-publie').checked = h ? !!h.publie : true;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalHistorique')).show();
}

function copierLienAlumni(url) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(url).then(() => alert('Lien personnel copié dans le presse-papiers.'));
    } else {
        window.prompt('Copiez ce lien personnel :', url);
    }
}
</script>

<?php require_once '../includes/footer.php'; ?>
