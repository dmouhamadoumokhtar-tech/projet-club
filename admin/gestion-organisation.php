<?php
/**
 * Administration de l'Organisation du Club :
 * - Commissions scientifiques & techniques (`commissions`)
 * - Bureau exécutif, Responsables de commissions & Professeurs encadreurs par mandat (`bureaux_mandats`)
 * - Conservation intégrale de l'historique des mandats annuels
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);

session_start();

cslmdb_exiger_permission('organisation_commission');

$peut_tout_organisation = cslmdb_a_permission('organisation');
$admin_commission_scope = (int) ($_SESSION['admin_commission_id'] ?? 0);

function cslmdb_slugify_commission($texte) {
    $map = [
        'À'=>'a','Á'=>'a','Â'=>'a','Ä'=>'a','à'=>'a','á'=>'a','â'=>'a','ä'=>'a',
        'É'=>'e','È'=>'e','Ê'=>'e','Ë'=>'e','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
        'Î'=>'i','Ï'=>'i','î'=>'i','ï'=>'i',
        'Ô'=>'o','Ö'=>'o','ô'=>'o','ö'=>'o',
        'Ù'=>'u','Û'=>'u','Ü'=>'u','ù'=>'u','û'=>'u','ü'=>'u',
        'Ç'=>'c','ç'=>'c',
    ];
    $s = strtr(trim((string) $texte), $map);
    $s = strtolower($s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    $s = trim((string) $s, '-');
    return $s !== '' ? substr($s, 0, 110) : 'commission-' . bin2hex(random_bytes(3));
}

function cslmdb_org_url($tab = 'commissions', $annee = '') {
    $params = ['tab' => in_array($tab, ['commissions', 'bureau'], true) ? $tab : 'commissions'];
    if ($annee !== '') {
        $params['annee'] = $annee;
    }
    return 'gestion-organisation.php?' . http_build_query($params);
}

$active_tab = (isset($_GET['tab']) && in_array($_GET['tab'], ['commissions', 'bureau'], true)) ? $_GET['tab'] : 'commissions';
if (!$peut_tout_organisation && $active_tab === 'bureau') {
    $active_tab = 'commissions';
}

$annee_courante_defaut = ((int) date('n') >= 9)
    ? (date('Y') . '-' . ((int) date('Y') + 1))
    : (((int) date('Y') - 1) . '-' . date('Y'));
$filtre_annee = trim((string) ($_GET['annee'] ?? ''));

// Traitement POST sécurisé CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ret_tab   = (string) ($_POST['tab'] ?? 'commissions');
    $ret_annee = trim((string) ($_POST['return_annee'] ?? ''));

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger(cslmdb_org_url($ret_tab, $ret_annee));
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'sauver_commission') {
        $ret_tab = 'commissions';
        $cid = (int) ($_POST['commission_id'] ?? 0);

        if (!$peut_tout_organisation && ($cid === 0 || $cid !== $admin_commission_scope)) {
            $_SESSION['message'] = "Vous n'êtes autorisé à modifier que votre commission.";
            $_SESSION['type_message'] = "error";
            rediriger(cslmdb_org_url($ret_tab, $ret_annee));
        }

        $nom        = nettoyer($_POST['nom'] ?? '');
        $icone      = preg_replace('/[^a-z0-9\- ]/i', '', (string) ($_POST['icone'] ?? 'fa-atom')) ?: 'fa-atom';
        $couleur    = preg_match('/^#[0-9a-f]{3,6}$/i', (string) ($_POST['couleur'] ?? '')) ? $_POST['couleur'] : '#64ffda';
        $desc       = trim((string) ($_POST['description'] ?? ''));
        $missions   = trim((string) ($_POST['missions'] ?? ''));
        $activites  = trim((string) ($_POST['activites'] ?? ''));
        $resp_mid   = (isset($_POST['responsable_membre_id']) && ctype_digit((string) $_POST['responsable_membre_id']) && (int) $_POST['responsable_membre_id'] > 0)
            ? (int) $_POST['responsable_membre_id'] : null;
        $resp_nom   = nettoyer($_POST['responsable_nom'] ?? '');
        $ordre      = (int) ($_POST['ordre_affichage'] ?? 0);
        $actif      = isset($_POST['actif']) ? 1 : 0;

        if ($nom === '') {
            $_SESSION['message'] = "Le nom de la commission est obligatoire.";
            $_SESSION['type_message'] = "error";
        } else {
            try {
                if ($resp_mid && $resp_nom === '') {
                    $stmtRN = $mysqli->prepare("SELECT prenom, nom FROM membres WHERE id = ? LIMIT 1");
                    $stmtRN->bind_param("i", $resp_mid);
                    $stmtRN->execute();
                    if ($rRN = $stmtRN->get_result()->fetch_assoc()) {
                        $resp_nom = trim($rRN['prenom'] . ' ' . $rRN['nom']);
                    }
                    $stmtRN->close();
                }

                if ($cid > 0) {
                    $stmtUC = $mysqli->prepare("
                        UPDATE commissions
                        SET nom = ?, icone = ?, couleur = ?, description = ?, missions = ?, activites = ?,
                            responsable_membre_id = ?, responsable_nom = ?, ordre_affichage = ?, actif = ?
                        WHERE id = ?
                    ");
                    $stmtUC->bind_param("ssssssisiii", $nom, $icone, $couleur, $desc, $missions, $activites, $resp_mid, $resp_nom, $ordre, $actif, $cid);
                    $stmtUC->execute();
                    $stmtUC->close();
                    cslmdb_log_audit($mysqli, 'commission_modifier', 'commission', $cid, $nom);
                    $_SESSION['message'] = "Commission <strong>" . e($nom) . "</strong> mise à jour.";
                } else {
                    $baseSlug = cslmdb_slugify_commission($nom);
                    $slug = $baseSlug;
                    $idx = 2;
                    while (true) {
                        $stmtS = $mysqli->prepare("SELECT id FROM commissions WHERE slug = ? LIMIT 1");
                        $stmtS->bind_param("s", $slug);
                        $stmtS->execute();
                        $exists = $stmtS->get_result()->num_rows > 0;
                        $stmtS->close();
                        if (!$exists) break;
                        $slug = $baseSlug . '-' . $idx++;
                    }
                    $stmtIC = $mysqli->prepare("
                        INSERT INTO commissions (nom, slug, icone, couleur, description, missions, activites, responsable_membre_id, responsable_nom, ordre_affichage, actif)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmtIC->bind_param("sssssssisii", $nom, $slug, $icone, $couleur, $desc, $missions, $activites, $resp_mid, $resp_nom, $ordre, $actif);
                    $stmtIC->execute();
                    $cid = (int) $stmtIC->insert_id;
                    $stmtIC->close();
                    cslmdb_log_audit($mysqli, 'commission_creer', 'commission', $cid, $nom);
                    $_SESSION['message'] = "Commission <strong>" . e($nom) . "</strong> créée.";
                }
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB sauver_commission error: ' . $e->getMessage());
                $_SESSION['message'] = "Erreur lors de l'enregistrement de la commission.";
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'supprimer_commission' && isset($_POST['id']) && $peut_tout_organisation) {
        $ret_tab = 'commissions';
        $cid = (int) $_POST['id'];
        if ($cid > 0) {
            try {
                $stmtResetM = $mysqli->prepare("UPDATE membres SET commission_id = NULL WHERE commission_id = ?");
                $stmtResetM->bind_param("i", $cid);
                $stmtResetM->execute();
                $stmtResetM->close();

                $stmtDC = $mysqli->prepare("DELETE FROM commissions WHERE id = ?");
                $stmtDC->bind_param("i", $cid);
                $stmtDC->execute();
                $stmtDC->close();

                cslmdb_log_audit($mysqli, 'commission_supprimer', 'commission', $cid, '');
                $_SESSION['message'] = "Commission supprimée (les membres associés ont été préservés).";
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB supprimer_commission error: ' . $e->getMessage());
                $_SESSION['message'] = "Impossible de supprimer cette commission.";
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'seed_commissions' && $peut_tout_organisation) {
        $ret_tab = 'commissions';
        try {
            $standards = [
                ['Informatique & Intelligence Artificielle', 'informatique-ia', 'fa-laptop-code', '#64ffda', "Développement logiciel, algorithmes, web et initiation à l'IA.", "Former les élèves au code, concevoir les outils numériques du club et préparer les hackathons.", "Ateliers Python/Web\nInitiation Machine Learning\nPréparation concours informatiques", 1],
                ['Robotique & Électronique', 'robotique-electronique', 'fa-robot', '#38bdf8', "Conception de prototypes Arduino, capteurs et systèmes embarqués.", "Initier à l'électronique pratique et fabriquer des systèmes automatisés utiles.", "Montages Arduino\nRobotique autonome\nPrototypage capteurs", 2],
                ['Mathématiques & Logique', 'mathematiques-logique', 'fa-square-root-alt', '#fbbf24', "Olympiades, raisonnement formel et modélisation scientifique.", "Renforcer l'excellence mathématique et préparer les olympiades nationales.", "Séances d'entraînement olympiades\nDéfis logiques hebdomadaires", 3],
                ['Physique & Chimie Expérimentale', 'physique-chimie', 'fa-atom', '#f472b6', "Expériences de laboratoire, énergie et physique appliquée.", "Mettre en pratique les lois physiques et chimiques à travers des projets concrets.", "Expériences démonstratives\nProjets énergie propre", 4],
                ['SVT & Environnement', 'svt-environnement', 'fa-leaf', '#34d399', "Écologie scolaire, biodiversité, climat et sciences de la vie.", "Sensibiliser et développer des solutions durables pour le lycée et la communauté.", "Reboisement et éco-campus\nProjets agriculture intelligente", 5],
                ['Communication, Média & Culture Scientifique', 'communication-media', 'fa-bullhorn', '#a78bfa', "Valorisation des activités, rédaction, photo/vidéo et organisation.", "Couvrir les événements du club et animer la vie communautaire du CSLMDB.", "Couverture JDAS & AASTIC\nConférences et vulgarisation", 6],
            ];
            $stmtSeed = $mysqli->prepare("
                INSERT IGNORE INTO commissions (nom, slug, icone, couleur, description, missions, activites, ordre_affichage, actif)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
            ");
            foreach ($standards as $st) {
                $stmtSeed->bind_param("sssssssi", $st[0], $st[1], $st[2], $st[3], $st[4], $st[5], $st[6], $st[7]);
                $stmtSeed->execute();
            }
            $stmtSeed->close();
            cslmdb_log_audit($mysqli, 'commissions_seed', 'commission', null, 'Commissions scientifiques initialisées');
            $_SESSION['message'] = "Commissions scientifiques ajoutées avec succès (sans écraser les existantes).";
            $_SESSION['type_message'] = "success";
        } catch (Throwable $e) {
            error_log('CSLMDB seed commissions error: ' . $e->getMessage());
            $_SESSION['message'] = "Impossible d'initialiser les commissions.";
            $_SESSION['type_message'] = "error";
        }
    } elseif ($action === 'activer_mandat' && $peut_tout_organisation) {
        $ret_tab = 'bureau';
        $annee_cible = nettoyer($_POST['annee_academique'] ?? '');
        if ($annee_cible !== '') {
            try {
                $mysqli->query("UPDATE bureaux_mandats SET est_actuel = 0");
                $stmtAct = $mysqli->prepare("UPDATE bureaux_mandats SET est_actuel = 1 WHERE annee_academique = ?");
                $stmtAct->bind_param("s", $annee_cible);
                $stmtAct->execute();
                $stmtAct->close();
                cslmdb_log_audit($mysqli, 'mandat_activer', 'bureaux_mandats', null, $annee_cible);
                $ret_annee = $annee_cible;
                $_SESSION['message'] = "Le mandat <strong>" . e($annee_cible) . "</strong> est désormais défini comme bureau actuel (les mandats précédents restent archivés).";
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB activer_mandat error: ' . $e->getMessage());
                $_SESSION['message'] = "Erreur lors de l'activation du mandat.";
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'sauver_poste_bureau' && $peut_tout_organisation) {
        $ret_tab = 'bureau';
        $bid        = (int) ($_POST['bureau_id'] ?? 0);
        $annee_acad = nettoyer($_POST['annee_academique'] ?? '');
        $est_actuel = isset($_POST['est_actuel']) ? 1 : 0;
        $poste      = nettoyer($_POST['poste'] ?? '');
        $cat        = in_array($_POST['categorie_poste'] ?? '', ['bureau_executif', 'responsable_commission', 'professeur_encadreur'], true)
            ? $_POST['categorie_poste'] : 'bureau_executif';
        $membre_id  = (isset($_POST['membre_id']) && ctype_digit((string) $_POST['membre_id']) && (int) $_POST['membre_id'] > 0)
            ? (int) $_POST['membre_id'] : null;
        $nom_complet = nettoyer($_POST['nom_complet'] ?? '');
        $classe_prof = nettoyer($_POST['classe_ou_profession'] ?? '');
        $comm_id    = (isset($_POST['commission_id']) && ctype_digit((string) $_POST['commission_id']) && (int) $_POST['commission_id'] > 0)
            ? (int) $_POST['commission_id'] : null;
        $ordre      = (int) ($_POST['ordre_affichage'] ?? 0);

        $photo_membre_lie = null;
        if ($membre_id) {
            $stmtM = $mysqli->prepare("SELECT prenom, nom, profile_type, classe, serie, profession, photo FROM membres WHERE id = ? LIMIT 1");
            $stmtM->bind_param("i", $membre_id);
            $stmtM->execute();
            if ($rm = $stmtM->get_result()->fetch_assoc()) {
                if ($nom_complet === '') {
                    $nom_complet = trim($rm['prenom'] . ' ' . $rm['nom']);
                }
                if ($classe_prof === '') {
                    $classe_prof = cslmdb_resumer_profil_membre($rm);
                }
                if (!empty($rm['photo'])) {
                    $photo_membre_lie = $rm['photo'];
                }
            }
            $stmtM->close();
        }

        if ($annee_acad === '' || $poste === '' || $nom_complet === '') {
            $_SESSION['message'] = "Année académique, poste et nom complet sont obligatoires.";
            $_SESSION['type_message'] = "error";
        } else {
            try {
                $ancienne_photo = null;
                if ($bid > 0) {
                    $stmtCur = $mysqli->prepare("SELECT photo FROM bureaux_mandats WHERE id = ? LIMIT 1");
                    $stmtCur->bind_param("i", $bid);
                    $stmtCur->execute();
                    if ($curB = $stmtCur->get_result()->fetch_assoc()) {
                        $ancienne_photo = $curB['photo'] ?? null;
                    }
                    $stmtCur->close();
                }

                $photo_finale = $ancienne_photo;
                if (isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $upB = cslmdb_enregistrer_image_plateforme($_FILES['photo'], 'bureau', 'bur', $ancienne_photo);
                    if (!$upB['ok']) {
                        throw new RuntimeException($upB['erreur']);
                    }
                    $photo_finale = $upB['fichier'];
                }

                if (empty($photo_finale) && !empty($photo_membre_lie)) {
                    $photo_finale = $photo_membre_lie;
                }

                if (empty($photo_finale)) {
                    throw new RuntimeException("Une photo est obligatoire pour chaque membre du bureau (téléversez une photo ou sélectionnez un membre ayant déjà une photo).");
                }

                if ($est_actuel === 1) {
                    $stmtUnset = $mysqli->prepare("UPDATE bureaux_mandats SET est_actuel = 0 WHERE annee_academique <> ?");
                    $stmtUnset->bind_param("s", $annee_acad);
                    $stmtUnset->execute();
                    $stmtUnset->close();
                }

                if ($bid > 0) {
                    $stmtUB = $mysqli->prepare("
                        UPDATE bureaux_mandats
                        SET annee_academique = ?, est_actuel = ?, poste = ?, categorie_poste = ?,
                            membre_id = ?, nom_complet = ?, classe_ou_profession = ?, commission_id = ?,
                            photo = ?, ordre_affichage = ?
                        WHERE id = ?
                    ");
                    $stmtUB->bind_param(
                        "sississisii",
                        $annee_acad,
                        $est_actuel,
                        $poste,
                        $cat,
                        $membre_id,
                        $nom_complet,
                        $classe_prof,
                        $comm_id,
                        $photo_finale,
                        $ordre,
                        $bid
                    );
                    $stmtUB->execute();
                    $stmtUB->close();
                    cslmdb_log_audit($mysqli, 'bureau_poste_modifier', 'bureaux_mandats', $bid, "$annee_acad • $poste : $nom_complet");
                    $_SESSION['message'] = "Poste du bureau mis à jour.";
                } else {
                    $stmtIB = $mysqli->prepare("
                        INSERT INTO bureaux_mandats
                        (annee_academique, est_actuel, poste, categorie_poste, membre_id, nom_complet, classe_ou_profession, commission_id, photo, ordre_affichage)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmtIB->bind_param(
                        "sississisi",
                        $annee_acad,
                        $est_actuel,
                        $poste,
                        $cat,
                        $membre_id,
                        $nom_complet,
                        $classe_prof,
                        $comm_id,
                        $photo_finale,
                        $ordre
                    );
                    $stmtIB->execute();
                    $bid = (int) $stmtIB->insert_id;
                    $stmtIB->close();
                    cslmdb_log_audit($mysqli, 'bureau_poste_ajouter', 'bureaux_mandats', $bid, "$annee_acad • $poste : $nom_complet");
                    $_SESSION['message'] = "Poste ajouté au mandat <strong>" . e($annee_acad) . "</strong>.";
                }
                $ret_annee = $annee_acad;
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB sauver_poste_bureau error: ' . $e->getMessage());
                $_SESSION['message'] = "Erreur : " . e($e->getMessage());
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'supprimer_poste_bureau' && isset($_POST['id']) && $peut_tout_organisation) {
        $ret_tab = 'bureau';
        $bid = (int) $_POST['id'];
        if ($bid > 0) {
            try {
                $stmtPB = $mysqli->prepare("SELECT photo FROM bureaux_mandats WHERE id = ? LIMIT 1");
                $stmtPB->bind_param("i", $bid);
                $stmtPB->execute();
                $rPB = $stmtPB->get_result()->fetch_assoc();
                $stmtPB->close();

                $stmtDB = $mysqli->prepare("DELETE FROM bureaux_mandats WHERE id = ?");
                $stmtDB->bind_param("i", $bid);
                $stmtDB->execute();
                $stmtDB->close();

                if ($rPB && !empty($rPB['photo'])) {
                    supprimer_media('../uploads/bureau/' . basename($rPB['photo']), $rPB['photo']);
                }
                cslmdb_log_audit($mysqli, 'bureau_poste_supprimer', 'bureaux_mandats', $bid, '');
                $_SESSION['message'] = "Poste supprimé de ce mandat.";
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB supprimer_poste_bureau error: ' . $e->getMessage());
                $_SESSION['message'] = "Impossible de supprimer ce poste.";
                $_SESSION['type_message'] = "error";
            }
        }
    }

    rediriger(cslmdb_org_url($ret_tab, $ret_annee));
}

// Charger les données
$commissions = [];
$commissions_js_map = [];
$membres_liste = [];
$annees_mandats = [];
$mandat_actuel_annee = '';
$postes_mandat = [];
$postes_js_map = [];

try {
    $sqlComm = "
        SELECT c.*, COUNT(m.id) AS nb_membres
        FROM commissions c
        LEFT JOIN membres m ON m.commission_id = c.id AND m.statut = 'valide'
        GROUP BY c.id
        ORDER BY c.ordre_affichage ASC, c.nom ASC
    ";
    if ($resC = $mysqli->query($sqlComm)) {
        $commissions = $resC->fetch_all(MYSQLI_ASSOC);
        foreach ($commissions as $c) {
            $cid = (int) $c['id'];
            $commissions_js_map[$cid] = [
                'id'                 => $cid,
                'nom'                => (string) $c['nom'],
                'icone'              => (string) ($c['icone'] ?? 'fa-atom'),
                'couleur'            => (string) ($c['couleur'] ?? '#64ffda'),
                'description'        => (string) ($c['description'] ?? ''),
                'missions'           => (string) ($c['missions'] ?? ''),
                'activites'          => (string) ($c['activites'] ?? ''),
                'responsableMembreId'=> !empty($c['responsable_membre_id']) ? (string) ((int) $c['responsable_membre_id']) : '',
                'responsableNom'     => (string) ($c['responsable_nom'] ?? ''),
                'ordreAffichage'     => (int) ($c['ordre_affichage'] ?? 0),
                'actif'              => !empty($c['actif']),
            ];
        }
    }

    $membres_photos_map = [];
    if ($resM = $mysqli->query("SELECT id, prenom, nom, profile_type, classe, serie, profession, photo FROM membres WHERE statut = 'valide' ORDER BY nom ASC, prenom ASC LIMIT 600")) {
        $membres_liste = $resM->fetch_all(MYSQLI_ASSOC);
        foreach ($membres_liste as $ml) {
            $membres_photos_map[(int) $ml['id']] = cslmdb_resoudre_photo_profil('membres', null, $ml['photo'] ?? null, '../');
        }
    }

    if ($resAn = $mysqli->query("SELECT DISTINCT annee_academique, MAX(est_actuel) AS actuel FROM bureaux_mandats GROUP BY annee_academique ORDER BY actuel DESC, annee_academique DESC")) {
        while ($ra = $resAn->fetch_assoc()) {
            $annees_mandats[] = $ra;
            if ((int) $ra['actuel'] === 1 && $mandat_actuel_annee === '') {
                $mandat_actuel_annee = $ra['annee_academique'];
            }
        }
    }

    if ($filtre_annee === '') {
        $filtre_annee = $mandat_actuel_annee !== '' ? $mandat_actuel_annee : (!empty($annees_mandats) ? $annees_mandats[0]['annee_academique'] : $annee_courante_defaut);
    }

    $stmtB = $mysqli->prepare("
        SELECT b.*, m.photo AS membre_photo, c.nom AS commission_nom
        FROM bureaux_mandats b
        LEFT JOIN membres m ON m.id = b.membre_id
        LEFT JOIN commissions c ON c.id = b.commission_id
        WHERE b.annee_academique = ?
        ORDER BY FIELD(b.categorie_poste, 'bureau_executif', 'responsable_commission', 'professeur_encadreur'), b.ordre_affichage ASC, b.id ASC
    ");
    $stmtB->bind_param("s", $filtre_annee);
    $stmtB->execute();
    $postes_mandat = $stmtB->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtB->close();

    foreach ($postes_mandat as $p) {
        $bid = (int) $p['id'];
        $postes_js_map[$bid] = [
            'id'                => $bid,
            'anneeAcademique'   => (string) $p['annee_academique'],
            'estActuel'         => !empty($p['est_actuel']),
            'poste'             => (string) $p['poste'],
            'categoriePoste'    => (string) $p['categorie_poste'],
            'membreId'          => !empty($p['membre_id']) ? (string) ((int) $p['membre_id']) : '',
            'nomComplet'        => (string) $p['nom_complet'],
            'classeOuProfession'=> (string) ($p['classe_ou_profession'] ?? ''),
            'commissionId'      => !empty($p['commission_id']) ? (string) ((int) $p['commission_id']) : '',
            'ordreAffichage'    => (int) ($p['ordre_affichage'] ?? 0),
            'photoUrl'          => cslmdb_resoudre_photo_profil('bureau', $p['photo'] ?? null, $p['membre_photo'] ?? null, '../'),
        ];
    }
} catch (Throwable $e) {
    error_log('CSLMDB gestion-organisation load error: ' . $e->getMessage());
    $_SESSION['message'] = "Erreur lors du chargement de l'organisation.";
    $_SESSION['type_message'] = "error";
}

$categories_poste_labels = [
    'bureau_executif'        => ['label' => 'Bureau exécutif', 'badge' => 'primary'],
    'responsable_commission' => ['label' => 'Responsable de commission', 'badge' => 'info text-dark'],
    'professeur_encadreur'   => ['label' => 'Professeur encadreur', 'badge' => 'warning text-dark'],
];

$titre_page = "Commissions & Organisation";
require_once '../includes/header.php';
?>

<div class="container-fluid py-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div>
            <h1 class="h2 mb-1"><i class="fas fa-sitemap text-primary me-2"></i>Commissions &amp; Bureau Exécutif</h1>
            <p class="text-muted mb-0">Structure scientifique du club, responsables de commissions et historique complet des mandats annuels.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="../organisation.php" target="_blank" rel="noopener noreferrer" class="btn btn-outline-info">
                <i class="fas fa-external-link-alt me-1"></i> Page publique Organisation
            </a>
            <?php if ($peut_tout_organisation): ?>
                <button type="button" class="btn btn-primary" onclick="ouvrirModalCommission(0)">
                    <i class="fas fa-plus me-1"></i> Nouvelle commission
                </button>
                <button type="button" class="btn btn-success" onclick="ouvrirModalBureau(0)">
                    <i class="fas fa-user-tie me-1"></i> Ajouter un poste au bureau
                </button>
            <?php endif; ?>
            <a href="index.php" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left me-1"></i> Tableau de bord
            </a>
        </div>
    </div>

    <div class="card shadow-sm border-0">
        <div class="card-header bg-white">
            <ul class="nav nav-tabs card-header-tabs" role="tablist">
                <li class="nav-item">
                    <a class="nav-link <?php echo ($active_tab === 'commissions') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(cslmdb_org_url('commissions', $filtre_annee)); ?>">
                        <i class="fas fa-layer-group me-1"></i> Commissions <span class="badge bg-primary ms-1"><?php echo count($commissions); ?></span>
                    </a>
                </li>
                <?php if ($peut_tout_organisation): ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo ($active_tab === 'bureau') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(cslmdb_org_url('bureau', $filtre_annee)); ?>">
                        <i class="fas fa-landmark me-1"></i> Bureau &amp; Mandats <span class="badge bg-secondary ms-1"><?php echo count($annees_mandats); ?></span>
                    </a>
                </li>
                <?php endif; ?>
            </ul>
        </div>
        <div class="card-body">
            <?php if ($active_tab === 'commissions'): ?>
                <?php if ($peut_tout_organisation && empty($commissions)): ?>
                    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span>Aucune commission configurée pour l'instant. Vous pouvez créer les 6 commissions scientifiques de référence en un clic.</span>
                        <form method="post" action="gestion-organisation.php">
                            <?php echo cslmdb_csrf_input(); ?>
                            <input type="hidden" name="action" value="seed_commissions">
                            <input type="hidden" name="tab" value="commissions">
                            <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-magic me-1"></i> Créer les commissions scientifiques</button>
                        </form>
                    </div>
                <?php endif; ?>

                <?php if (!empty($commissions)): ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Commission</th>
                                    <th>Responsable</th>
                                    <th>Membres</th>
                                    <th>Statut</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($commissions as $c):
                                    $cid = (int) $c['id'];
                                    $peut_editer_c = $peut_tout_organisation || ($admin_commission_scope > 0 && $admin_commission_scope === $cid);
                                ?>
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <span class="badge rounded-circle p-2" style="background-color:<?php echo htmlspecialchars($c['couleur'] ?? '#64ffda'); ?>;color:#020c1b;">
                                                <i class="fas <?php echo htmlspecialchars($c['icone'] ?? 'fa-atom'); ?>"></i>
                                            </span>
                                            <div>
                                                <div class="fw-bold"><?php echo htmlspecialchars($c['nom']); ?></div>
                                                <small class="text-muted">/commission.php?slug=<?php echo htmlspecialchars($c['slug']); ?></small>
                                            </div>
                                        </div>
                                    </td>
                                    <td><?php echo !empty($c['responsable_nom']) ? htmlspecialchars($c['responsable_nom']) : '<span class="text-muted">À désigner</span>'; ?></td>
                                    <td><span class="badge bg-info text-dark"><?php echo (int) $c['nb_membres']; ?> membre(s)</span></td>
                                    <td>
                                        <?php if (!empty($c['actif'])): ?>
                                            <span class="badge bg-success">Active</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">Masquée</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="d-flex gap-1">
                                            <a href="../commission.php?slug=<?php echo urlencode($c['slug']); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-secondary" title="Voir la page publique">
                                                <i class="fas fa-eye"></i>
                                            </a>
                                            <?php if ($peut_editer_c): ?>
                                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="ouvrirModalCommission(<?php echo $cid; ?>)" title="Modifier">
                                                    <i class="fas fa-edit"></i>
                                                </button>
                                            <?php endif; ?>
                                            <?php if ($peut_tout_organisation): ?>
                                                <form method="post" action="gestion-organisation.php" class="d-inline" onsubmit="return confirm('Supprimer cette commission ?');">
                                                    <?php echo cslmdb_csrf_input(); ?>
                                                    <input type="hidden" name="action" value="supprimer_commission">
                                                    <input type="hidden" name="id" value="<?php echo $cid; ?>">
                                                    <input type="hidden" name="tab" value="commissions">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Supprimer"><i class="fas fa-trash"></i></button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <!-- Onglet Bureau & Historique des mandats -->
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 p-3 bg-light rounded">
                    <form method="get" action="gestion-organisation.php" class="d-flex flex-wrap align-items-center gap-2">
                        <input type="hidden" name="tab" value="bureau">
                        <label class="fw-bold small text-uppercase mb-0">Mandat :</label>
                        <select name="annee" class="form-select form-select-sm" style="width:auto;" onchange="this.form.submit()">
                            <?php
                            $annees_keys = array_column($annees_mandats, 'annee_academique');
                            if (!in_array($filtre_annee, $annees_keys, true)): ?>
                                <option value="<?php echo htmlspecialchars($filtre_annee); ?>" selected><?php echo htmlspecialchars($filtre_annee); ?> (nouveau)</option>
                            <?php endif; ?>
                            <?php foreach ($annees_mandats as $am): ?>
                                <option value="<?php echo htmlspecialchars($am['annee_academique']); ?>" <?php echo ($filtre_annee === $am['annee_academique']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($am['annee_academique']); ?><?php echo ((int) $am['actuel'] === 1) ? ' (Actuel)' : ''; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>

                    <div class="d-flex flex-wrap gap-2">
                        <?php if (!empty($postes_mandat) && $mandat_actuel_annee !== $filtre_annee): ?>
                            <form method="post" action="gestion-organisation.php">
                                <?php echo cslmdb_csrf_input(); ?>
                                <input type="hidden" name="action" value="activer_mandat">
                                <input type="hidden" name="annee_academique" value="<?php echo htmlspecialchars($filtre_annee); ?>">
                                <input type="hidden" name="tab" value="bureau">
                                <input type="hidden" name="return_annee" value="<?php echo htmlspecialchars($filtre_annee); ?>">
                                <button type="submit" class="btn btn-sm btn-outline-success">
                                    <i class="fas fa-check-circle me-1"></i> Définir « <?php echo htmlspecialchars($filtre_annee); ?> » comme mandat actuel
                                </button>
                            </form>
                        <?php elseif ($mandat_actuel_annee === $filtre_annee && $mandat_actuel_annee !== ''): ?>
                            <span class="badge bg-success d-inline-flex align-items-center px-3 py-2"><i class="fas fa-star me-1"></i> Mandat actuel</span>
                        <?php endif; ?>
                        <button type="button" class="btn btn-sm btn-success" onclick="ouvrirModalBureau(0)">
                            <i class="fas fa-plus me-1"></i> Ajouter un poste sur <?php echo htmlspecialchars($filtre_annee); ?>
                        </button>
                    </div>
                </div>

                <?php if (empty($postes_mandat)): ?>
                    <div class="alert alert-info mb-0">
                        Aucun poste enregistré pour le mandat <strong><?php echo htmlspecialchars($filtre_annee); ?></strong>. Cliquez sur « Ajouter un poste » pour composer ce bureau ou créez une autre année académique (les mandats passés sont toujours conservés).
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Catégorie</th>
                                    <th>Poste / Rôle</th>
                                    <th>Titulaire</th>
                                    <th>Classe / Profession</th>
                                    <th>Commission</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($postes_mandat as $p):
                                    $bid = (int) $p['id'];
                                    $catM = $categories_poste_labels[$p['categorie_poste']] ?? ['label' => $p['categorie_poste'], 'badge' => 'secondary'];
                                    $bPhoto = cslmdb_resoudre_photo_profil('bureau', $p['photo'] ?? null, $p['membre_photo'] ?? null, '../');
                                ?>
                                <tr>
                                    <td><span class="badge bg-<?php echo htmlspecialchars($catM['badge']); ?>"><?php echo htmlspecialchars($catM['label']); ?></span></td>
                                    <td class="fw-semibold"><?php echo htmlspecialchars($p['poste']); ?></td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <img src="<?php echo htmlspecialchars($bPhoto); ?>" onerror="this.src='../assets/default-avatar.svg'" alt="Photo" class="rounded-circle border" style="width:36px;height:36px;object-fit:cover;">
                                            <span><?php echo htmlspecialchars($p['nom_complet']); ?></span>
                                        </div>
                                    </td>
                                    <td><?php echo !empty($p['classe_ou_profession']) ? htmlspecialchars($p['classe_ou_profession']) : '<span class="text-muted">—</span>'; ?></td>
                                    <td><?php echo !empty($p['commission_nom']) ? htmlspecialchars($p['commission_nom']) : '<span class="text-muted">—</span>'; ?></td>
                                    <td>
                                        <div class="btn-group btn-group-sm">
                                            <button type="button" class="btn btn-outline-primary" onclick="ouvrirModalBureau(<?php echo $bid; ?>)" title="Modifier">
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <form method="post" action="gestion-organisation.php" class="d-inline" onsubmit="return confirm('Retirer ce poste de ce mandat ?');">
                                                <?php echo cslmdb_csrf_input(); ?>
                                                <input type="hidden" name="action" value="supprimer_poste_bureau">
                                                <input type="hidden" name="id" value="<?php echo $bid; ?>">
                                                <input type="hidden" name="tab" value="bureau">
                                                <input type="hidden" name="return_annee" value="<?php echo htmlspecialchars($filtre_annee); ?>">
                                                <button type="submit" class="btn btn-outline-danger" title="Supprimer"><i class="fas fa-trash"></i></button>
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

<!-- Modale Commission -->
<div class="modal fade" id="modalCommission" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content text-dark">
            <form method="post" action="gestion-organisation.php">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="modalCommTitle"><i class="fas fa-layer-group me-2"></i>Commission scientifique</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <?php echo cslmdb_csrf_input(); ?>
                    <input type="hidden" name="action" value="sauver_commission">
                    <input type="hidden" name="commission_id" id="c-id" value="0">
                    <input type="hidden" name="tab" value="commissions">
                    <input type="hidden" name="return_annee" value="<?php echo htmlspecialchars($filtre_annee); ?>">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Nom de la commission *</label>
                            <input type="text" class="form-control" name="nom" id="c-nom" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Icône FontAwesome</label>
                            <input type="text" class="form-control" name="icone" id="c-icone" value="fa-atom" placeholder="fa-robot, fa-laptop-code...">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Couleur</label>
                            <input type="color" class="form-control form-control-color w-100" name="couleur" id="c-couleur" value="#64ffda">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Responsable (membre du club)</label>
                            <select class="form-select" name="responsable_membre_id" id="c-resp-id">
                                <option value="">Saisie manuelle ou à désigner</option>
                                <?php foreach ($membres_liste as $m): ?>
                                    <option value="<?php echo (int) $m['id']; ?>"><?php echo htmlspecialchars($m['nom'] . ' ' . $m['prenom']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Nom affiché du responsable</label>
                            <input type="text" class="form-control" name="responsable_nom" id="c-resp-nom" placeholder="Laissez vide pour auto-remplir">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-bold">Ordre</label>
                            <input type="number" class="form-control" name="ordre_affichage" id="c-ordre" value="0">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold">Description courte</label>
                            <textarea class="form-control" name="description" id="c-desc" rows="2"></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Missions principales</label>
                            <textarea class="form-control" name="missions" id="c-missions" rows="3"></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Activités phares (une par ligne)</label>
                            <textarea class="form-control" name="activites" id="c-activites" rows="3"></textarea>
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="actif" id="c-actif" value="1" checked>
                                <label class="form-check-label fw-bold" for="c-actif">Commission active et visible publiquement</label>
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

<!-- Modale Poste Bureau -->
<?php if ($peut_tout_organisation): ?>
<div class="modal fade" id="modalBureau" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content text-dark">
            <form method="post" action="gestion-organisation.php" enctype="multipart/form-data">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title" id="modalBurTitle"><i class="fas fa-user-tie me-2"></i>Poste du Bureau / Mandat</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <?php echo cslmdb_csrf_input(); ?>
                    <input type="hidden" name="action" value="sauver_poste_bureau">
                    <input type="hidden" name="bureau_id" id="b-id" value="0">
                    <input type="hidden" name="tab" value="bureau">
                    <input type="hidden" name="return_annee" value="<?php echo htmlspecialchars($filtre_annee); ?>">

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Année académique *</label>
                            <input type="text" class="form-control" name="annee_academique" id="b-annee" value="<?php echo htmlspecialchars($filtre_annee); ?>" placeholder="Ex: 2025-2026" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label fw-bold">Catégorie *</label>
                            <select class="form-select" name="categorie_poste" id="b-cat">
                                <option value="bureau_executif">Bureau exécutif</option>
                                <option value="responsable_commission">Responsable de commission</option>
                                <option value="professeur_encadreur">Professeur encadreur</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Ordre</label>
                            <input type="number" class="form-control" name="ordre_affichage" id="b-ordre" value="0">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Intitulé du poste *</label>
                            <input type="text" class="form-control" name="poste" id="b-poste" placeholder="Ex: Président, Vice-Président, Trésorier..." required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Commission liée (si responsable)</label>
                            <select class="form-select" name="commission_id" id="b-comm-id">
                                <option value="">Aucune</option>
                                <?php foreach ($commissions as $c): ?>
                                    <option value="<?php echo (int) $c['id']; ?>"><?php echo htmlspecialchars($c['nom']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Membre existant (optionnel)</label>
                            <select class="form-select" name="membre_id" id="b-membre-id">
                                <option value="">Saisie manuelle</option>
                                <?php foreach ($membres_liste as $m): ?>
                                    <option value="<?php echo (int) $m['id']; ?>"><?php echo htmlspecialchars($m['nom'] . ' ' . $m['prenom']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Nom complet *</label>
                            <input type="text" class="form-control" name="nom_complet" id="b-nom" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Classe ou Profession</label>
                            <input type="text" class="form-control" name="classe_ou_profession" id="b-classe" placeholder="Ex: Terminale S2 ou Prof. de Physique">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Photo *</label>
                            <div class="d-flex align-items-center gap-3">
                                <img id="b-photo-preview" src="../assets/default-avatar.svg" onerror="this.src='../assets/default-avatar.svg'" alt="Aperçu photo" class="rounded-circle border flex-shrink-0" style="width:52px;height:52px;object-fit:cover;object-position:center top;">
                                <input type="file" class="form-control" name="photo" id="b-photo" accept="image/jpeg,image/png,image/webp">
                            </div>
                            <small class="text-muted">Obligatoire (sauf si le membre sélectionné possède déjà une photo).</small>
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="est_actuel" id="b-actuel" value="1" <?php echo ($mandat_actuel_annee === '' || $mandat_actuel_annee === $filtre_annee) ? 'checked' : ''; ?>>
                                <label class="form-check-label fw-bold" for="b-actuel">Marquer cette année comme mandat actuel</label>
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
<?php endif; ?>

<script>
const CSLMDB_COMM_DATA = <?php echo json_encode($commissions_js_map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const CSLMDB_BUR_DATA  = <?php echo json_encode($postes_js_map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const CSLMDB_MEMBRES_PHOTOS = <?php echo json_encode($membres_photos_map ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function ouvrirModalCommission(id) {
    const c = id ? CSLMDB_COMM_DATA[id] : null;
    document.getElementById('modalCommTitle').innerHTML = c
        ? '<i class="fas fa-edit me-2"></i>Modifier la commission'
        : '<i class="fas fa-plus me-2"></i>Nouvelle commission';
    document.getElementById('c-id').value = c ? c.id : 0;
    document.getElementById('c-nom').value = c ? c.nom : '';
    document.getElementById('c-icone').value = c ? c.icone : 'fa-atom';
    document.getElementById('c-couleur').value = c ? c.couleur : '#64ffda';
    document.getElementById('c-resp-id').value = c ? (c.responsableMembreId || '') : '';
    document.getElementById('c-resp-nom').value = c ? c.responsableNom : '';
    document.getElementById('c-ordre').value = c ? c.ordreAffichage : 0;
    document.getElementById('c-desc').value = c ? c.description : '';
    document.getElementById('c-missions').value = c ? c.missions : '';
    document.getElementById('c-activites').value = c ? c.activites : '';
    document.getElementById('c-actif').checked = c ? !!c.actif : true;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalCommission')).show();
}

function ouvrirModalBureau(id) {
    const b = id ? CSLMDB_BUR_DATA[id] : null;
    const modalEl = document.getElementById('modalBureau');
    if (!modalEl) return;
    document.getElementById('modalBurTitle').innerHTML = b
        ? '<i class="fas fa-edit me-2"></i>Modifier le poste'
        : '<i class="fas fa-user-plus me-2"></i>Ajouter un poste au bureau';
    document.getElementById('b-id').value = b ? b.id : 0;
    if (b) {
        document.getElementById('b-annee').value = b.anneeAcademique;
        document.getElementById('b-cat').value = b.categoriePoste;
        document.getElementById('b-ordre').value = b.ordreAffichage;
        document.getElementById('b-poste').value = b.poste;
        document.getElementById('b-comm-id').value = b.commissionId || '';
        document.getElementById('b-membre-id').value = b.membreId || '';
        document.getElementById('b-nom').value = b.nomComplet;
        document.getElementById('b-classe').value = b.classeOuProfession;
        document.getElementById('b-actuel').checked = !!b.estActuel;
        document.getElementById('b-photo-preview').src = b.photoUrl || '../assets/default-avatar.svg';
    } else {
        document.getElementById('b-poste').value = '';
        document.getElementById('b-comm-id').value = '';
        document.getElementById('b-membre-id').value = '';
        document.getElementById('b-nom').value = '';
        document.getElementById('b-classe').value = '';
        document.getElementById('b-photo-preview').src = '../assets/default-avatar.svg';
    }
    const bPhotoInput = document.getElementById('b-photo');
    if (bPhotoInput) bPhotoInput.value = '';
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
}

document.addEventListener('DOMContentLoaded', function() {
    const selBM = document.getElementById('b-membre-id');
    const inpBP = document.getElementById('b-photo');
    const imgBP = document.getElementById('b-photo-preview');
    if (selBM && imgBP) {
        selBM.addEventListener('change', function() {
            if (inpBP && inpBP.files && inpBP.files.length > 0) return;
            const mid = this.value;
            if (mid && CSLMDB_MEMBRES_PHOTOS[mid]) {
                imgBP.src = CSLMDB_MEMBRES_PHOTOS[mid];
            } else if ((document.getElementById('b-id').value || '0') === '0') {
                imgBP.src = '../assets/default-avatar.svg';
            }
        });
    }
    if (inpBP && imgBP) {
        inpBP.addEventListener('change', function() {
            const f = this.files && this.files[0];
            if (!f) return;
            const r = new FileReader();
            r.onload = (ev) => { imgBP.src = ev.target.result; };
            r.readAsDataURL(f);
        });
    }
});
</script>

<?php require_once '../includes/footer.php'; ?>
