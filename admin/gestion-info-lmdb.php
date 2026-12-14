<?php
/**
 * Administration Info-LMDB — Gestion des alertes, annonces, emplois du temps, classes et clubs
 * Porté par le Laboratoire Numérique du CSLMDB.
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_info_lmdb($mysqli);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

cslmdb_exiger_permission('info_lmdb');

$adminId = (int) ($_SESSION['admin_id'] ?? 0);
$roleCode = cslmdb_role_admin();
$roleLabel = cslmdb_roles_admin_labels()[$roleCode] ?? 'Administrateur';
$estDirection = in_array($roleCode, ['super_admin', 'administrateur', 'coordination', 'president', 'secretaire_general'], true);

$adminNom = trim((string) (($_SESSION['admin_prenom'] ?? '') . ' ' . ($_SESSION['admin_nom'] ?? '')));
$adminClubFixeId = 0;
try {
    $stAd = $mysqli->prepare("SELECT prenom, nom, club_info_lmdb_id FROM admins WHERE id = ? LIMIT 1");
    if ($stAd) {
        $stAd->bind_param('i', $adminId);
        $stAd->execute();
        $rowAd = $stAd->get_result()->fetch_assoc();
        $stAd->close();
        if ($rowAd) {
            $adminNom = trim(($rowAd['prenom'] ?? '') . ' ' . ($rowAd['nom'] ?? '')) ?: $adminNom;
            $adminClubFixeId = (int) ($rowAd['club_info_lmdb_id'] ?? 0);
        }
    }
} catch (Throwable $e) {
}
if ($adminNom === '') {
    $adminNom = 'Administration LMDB';
}

// Endpoint AJAX pour compter les abonnés ciblés avant publication (aucun e-mail exposé)
if (isset($_GET['ajax_count_subs'])) {
    header('Content-Type: application/json; charset=utf-8');
    $toutes = !empty($_GET['toutes']);
    $rawClasses = trim((string) ($_GET['classes'] ?? ''));
    $arrClasses = ($rawClasses !== '') ? explode(',', $rawClasses) : [];
    $nb = cslmdb_info_lmdb_compter_abonnes_cibles($mysqli, $arrClasses, $toutes);
    echo json_encode(['ok' => true, 'count' => $nb]);
    exit;
}

$classesListe = cslmdb_info_lmdb_classes_actives($mysqli);
$clubsListe   = cslmdb_info_lmdb_clubs_actifs($mysqli);
$categories   = cslmdb_info_lmdb_categories();
$niveaux      = cslmdb_info_lmdb_niveaux();

$tab = (string) ($_GET['tab'] ?? ($_POST['tab'] ?? 'annonces'));
if (!$estDirection && in_array($tab, ['emplois', 'config'], true)) {
    $tab = 'annonces';
}
if (!in_array($tab, ['annonces', 'emplois', 'config'], true)) {
    $tab = 'annonces';
}

$editAnnonce = null;
if (!empty($_GET['edit']) && ctype_digit((string) $_GET['edit'])) {
    $eid = (int) $_GET['edit'];
    $stEd = $mysqli->prepare("SELECT * FROM info_lmdb_annonces WHERE id = ? LIMIT 1");
    if ($stEd) {
        $stEd->bind_param('i', $eid);
        $stEd->execute();
        $cand = $stEd->get_result()->fetch_assoc();
        $stEd->close();
        if ($cand && ($estDirection || ($adminClubFixeId <= 0 || (int) $cand['club_id'] === $adminClubFixeId))) {
            $editAnnonce = $cand;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger('gestion-info-lmdb.php?tab=' . urlencode($tab));
    }

    if ($action === 'publier_annonce' || $action === 'modifier_annonce') {
        $tab = 'annonces';
        $editId = ($action === 'modifier_annonce') ? (int) ($_POST['annonce_id'] ?? 0) : 0;
        $titre = nettoyer($_POST['titre'] ?? '');
        $contenu = nettoyer($_POST['contenu'] ?? '');
        $cat = array_key_exists($_POST['categorie'] ?? '', $categories) ? (string) $_POST['categorie'] : 'note_service';
        $portee = in_array($_POST['portee'] ?? '', ['lycee', 'niveau', 'classes'], true) ? (string) $_POST['portee'] : 'lycee';
        $niveauCible = ($portee === 'niveau' && in_array($_POST['niveau_cible'] ?? '', $niveaux, true))
            ? (string) $_POST['niveau_cible']
            : null;

        $classesChoisies = $_POST['classes_cibles'] ?? [];
        $classesClean = [];
        $nomsClassesValides = array_column($classesListe, 'nom');
        if ($portee === 'classes' && is_array($classesChoisies)) {
            foreach ($classesChoisies as $cn) {
                $cn = trim((string) $cn);
                if (in_array($cn, $nomsClassesValides, true)) {
                    $classesClean[] = $cn;
                }
            }
        }
        $classesStr = (!empty($classesClean)) ? (',' . implode(',', array_unique($classesClean)) . ',') : null;
        if ($portee === 'classes' && $classesStr === null) {
            $portee = 'lycee';
        }

        // Droits selon le rôle : un responsable de club ne peut pas déclencher d'alerte urgente
        $estUrgent = ($estDirection && isset($_POST['est_urgent'])) ? 1 : 0;
        if (!$estDirection && $cat === 'alerte') {
            $cat = 'activite_club';
        }

        $clubId = (isset($_POST['club_id']) && ctype_digit((string) $_POST['club_id']) && (int) $_POST['club_id'] > 0)
            ? (int) $_POST['club_id']
            : null;
        if (!$estDirection && $adminClubFixeId > 0) {
            $clubId = $adminClubFixeId;
        }

        $expireInput = trim((string) ($_POST['expire_at'] ?? ''));
        $expireBdd = null;
        if ($expireInput !== '') {
            $ts = strtotime($expireInput);
            if ($ts !== false) {
                $expireBdd = date('Y-m-d H:i:s', $ts);
            }
        } elseif ($estUrgent === 1) {
            $expireBdd = cslmdb_info_lmdb_expiration_defaut(false);
        }

        if ($titre === '' || $contenu === '') {
            $_SESSION['message'] = "Le titre et le contenu de l'annonce sont obligatoires.";
            $_SESSION['type_message'] = "error";
            rediriger('gestion-info-lmdb.php?tab=annonces');
        }

        // Pièce jointe facultative (PDF/image <= 2 Mo)
        $pjFichier = null;
        $pjNom = null;
        $pjTaille = 0;
        if ($editId > 0) {
            $stOld = $mysqli->prepare("SELECT club_id, piece_jointe, piece_jointe_nom, piece_jointe_taille FROM info_lmdb_annonces WHERE id = ? LIMIT 1");
            if ($stOld) {
                $stOld->bind_param('i', $editId);
                $stOld->execute();
                $oldRow = $stOld->get_result()->fetch_assoc();
                $stOld->close();
                if (!$oldRow || (!$estDirection && $adminClubFixeId > 0 && (int) $oldRow['club_id'] !== $adminClubFixeId)) {
                    $_SESSION['message'] = "Accès refusé pour modifier cette annonce.";
                    $_SESSION['type_message'] = "error";
                    rediriger('gestion-info-lmdb.php?tab=annonces');
                }
                $pjFichier = $oldRow['piece_jointe'] ?? null;
                $pjNom = $oldRow['piece_jointe_nom'] ?? null;
                $pjTaille = (int) ($oldRow['piece_jointe_taille'] ?? 0);
            }
        }

        if (!empty($_FILES['piece_jointe']['name']) && $_FILES['piece_jointe']['error'] !== UPLOAD_ERR_NO_FILE) {
            $up = cslmdb_info_lmdb_upload_pj($_FILES['piece_jointe'], 'info_lmdb');
            if (!$up['ok']) {
                $_SESSION['message'] = e($up['erreur']);
                $_SESSION['type_message'] = "error";
                rediriger('gestion-info-lmdb.php?tab=annonces');
            }
            $pjFichier = $up['fichier'];
            $pjNom = $up['nom'];
            $pjTaille = (int) $up['taille'];
        }

        try {
            if ($editId > 0) {
                $st = $mysqli->prepare("
                    UPDATE info_lmdb_annonces
                    SET titre = ?, contenu = ?, categorie = ?, portee = ?, niveau_cible = ?, classes_cibles = ?,
                        club_id = ?, est_urgent = ?, expire_at = ?, piece_jointe = ?, piece_jointe_nom = ?, piece_jointe_taille = ?
                    WHERE id = ?
                ");
                $st->bind_param(
                    'ssssssiisssii',
                    $titre, $contenu, $cat, $portee, $niveauCible, $classesStr,
                    $clubId, $estUrgent, $expireBdd, $pjFichier, $pjNom, $pjTaille, $editId
                );
                $st->execute();
                $st->close();
                $annonceId = $editId;
                cslmdb_log_audit($mysqli, 'info_lmdb_annonce_maj', 'info_lmdb_annonces', $annonceId, "Titre=$titre");
                $msgBase = "Annonce mise à jour avec succès.";
            } else {
                $st = $mysqli->prepare("
                    INSERT INTO info_lmdb_annonces
                        (titre, contenu, categorie, portee, niveau_cible, classes_cibles, club_id, est_urgent, expire_at,
                         piece_jointe, piece_jointe_nom, piece_jointe_taille, auteur_admin_id, auteur_nom, auteur_role, statut)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')
                ");
                $st->bind_param(
                    'ssssssiisssiiss',
                    $titre, $contenu, $cat, $portee, $niveauCible, $classesStr, $clubId, $estUrgent, $expireBdd,
                    $pjFichier, $pjNom, $pjTaille, $adminId, $adminNom, $roleLabel
                );
                $st->execute();
                $annonceId = (int) $mysqli->insert_id;
                $st->close();
                cslmdb_log_audit($mysqli, 'info_lmdb_annonce_publiee', 'info_lmdb_annonces', $annonceId, "Titre=$titre");
                $msgBase = "Annonce publiée sur Info-LMDB et synchronisée avec l'écran du hall.";
            }

            // Envoi optionnel par e-mail (uniquement si case explicitement cochée et confirmée par la direction)
            if ($estDirection && isset($_POST['envoyer_email'])) {
                $emailToutes = isset($_POST['email_toutes_classes']);
                $emailClasses = [];
                if (!$emailToutes && is_array($_POST['email_classes'] ?? null)) {
                    foreach ($_POST['email_classes'] as $ec) {
                        $ec = trim((string) $ec);
                        if (in_array($ec, $nomsClassesValides, true)) {
                            $emailClasses[] = $ec;
                        }
                    }
                }
                if (!$emailToutes && empty($emailClasses) && !empty($classesClean)) {
                    $emailClasses = $classesClean;
                }
                $resMail = cslmdb_info_lmdb_diffuser_annonce_email($mysqli, [
                    'id'         => $annonceId,
                    'titre'      => $titre,
                    'contenu'    => $contenu,
                    'est_urgent' => $estUrgent,
                ], $emailClasses, $emailToutes);

                $sent = (int) ($resMail['sent'] ?? 0);
                $failed = (int) ($resMail['failed'] ?? 0);
                cslmdb_log_audit($mysqli, 'info_lmdb_email_diffuse', 'info_lmdb_annonces', $annonceId, "sent={$sent}; failed={$failed}");
                if ($sent > 0) {
                    $msgBase .= " E-mail envoyé à <strong>{$sent}</strong> abonné(s)" . ($failed > 0 ? " ({$failed} échec(s))" : "") . ".";
                } elseif (!empty($resMail['error'])) {
                    $msgBase .= " (Note e-mail : " . e($resMail['error']) . ")";
                }
            }

            $_SESSION['message'] = $msgBase;
            $_SESSION['type_message'] = "success";
        } catch (Throwable $e) {
            error_log('CSLMDB info_lmdb save error: ' . $e->getMessage());
            $_SESSION['message'] = "Erreur lors de l'enregistrement de l'annonce.";
            $_SESSION['type_message'] = "error";
        }
        rediriger('gestion-info-lmdb.php?tab=annonces');
    } elseif (in_array($action, ['archiver_annonce', 'reactiver_annonce', 'supprimer_annonce'], true)) {
        $tab = 'annonces';
        $aid = (int) ($_POST['annonce_id'] ?? 0);
        try {
            $stCk = $mysqli->prepare("SELECT id, club_id FROM info_lmdb_annonces WHERE id = ? LIMIT 1");
            $stCk->bind_param('i', $aid);
            $stCk->execute();
            $rowCk = $stCk->get_result()->fetch_assoc();
            $stCk->close();
            if ($rowCk && ($estDirection || $adminClubFixeId <= 0 || (int) $rowCk['club_id'] === $adminClubFixeId)) {
                if ($action === 'supprimer_annonce') {
                    $stD = $mysqli->prepare("DELETE FROM info_lmdb_annonces WHERE id = ?");
                    $stD->bind_param('i', $aid);
                    $stD->execute();
                    $stD->close();
                    cslmdb_log_audit($mysqli, 'info_lmdb_annonce_supprimee', 'info_lmdb_annonces', $aid, '');
                    $_SESSION['message'] = "Annonce supprimée.";
                } else {
                    $newSt = ($action === 'archiver_annonce') ? 'archivee' : 'active';
                    $stU = $mysqli->prepare("UPDATE info_lmdb_annonces SET statut = ? WHERE id = ?");
                    $stU->bind_param('si', $newSt, $aid);
                    $stU->execute();
                    $stU->close();
                    cslmdb_log_audit($mysqli, 'info_lmdb_annonce_' . $newSt, 'info_lmdb_annonces', $aid, '');
                    $_SESSION['message'] = ($newSt === 'archivee') ? "Annonce archivée (retirée du portail public)." : "Annonce réactivée.";
                }
                $_SESSION['type_message'] = "success";
            }
        } catch (Throwable $e) {
            $_SESSION['message'] = "Erreur lors de l'action sur l'annonce.";
            $_SESSION['type_message'] = "error";
        }
        rediriger('gestion-info-lmdb.php?tab=annonces');
    } elseif ($action === 'publier_emploi' && $estDirection) {
        $tab = 'emplois';
        $classeNom = trim((string) ($_POST['classe_nom'] ?? ''));
        $titreEmp = nettoyer($_POST['titre'] ?? '');
        if ($classeNom === '' || $titreEmp === '') {
            $_SESSION['message'] = "La classe et le titre de l'emploi du temps sont obligatoires.";
            $_SESSION['type_message'] = "error";
        } elseif (empty($_FILES['fichier_emploi']['name']) || $_FILES['fichier_emploi']['error'] === UPLOAD_ERR_NO_FILE) {
            $_SESSION['message'] = "Veuillez sélectionner un fichier PDF ou une image (max 2 Mo).";
            $_SESSION['type_message'] = "error";
        } else {
            $up = cslmdb_info_lmdb_upload_pj($_FILES['fichier_emploi'], 'info_lmdb_emplois');
            if (!$up['ok']) {
                $_SESSION['message'] = e($up['erreur']);
                $_SESSION['type_message'] = "error";
            } else {
                $stC = $mysqli->prepare("SELECT id FROM info_lmdb_classes WHERE nom = ? LIMIT 1");
                $stC->bind_param('s', $classeNom);
                $stC->execute();
                $cRow = $stC->get_result()->fetch_assoc();
                $stC->close();
                $cid = $cRow ? (int) $cRow['id'] : null;
                $fPath = $up['fichier'];
                $fSize = (int) $up['taille'];

                // Désactiver les anciens emplois du temps actifs de la même classe pour éviter toute confusion
                $stOldE = $mysqli->prepare("UPDATE info_lmdb_emplois SET actif = 0 WHERE classe_nom = ?");
                $stOldE->bind_param('s', $classeNom);
                $stOldE->execute();
                $stOldE->close();

                $stIn = $mysqli->prepare("INSERT INTO info_lmdb_emplois (classe_id, classe_nom, titre, fichier, fichier_taille, publie_par_admin_id, auteur_nom, actif) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
                $stIn->bind_param('isssiis', $cid, $classeNom, $titreEmp, $fPath, $fSize, $adminId, $adminNom);
                $stIn->execute();
                $newEid = (int) $mysqli->insert_id;
                $stIn->close();
                cslmdb_log_audit($mysqli, 'info_lmdb_emploi_publie', 'info_lmdb_emplois', $newEid, "Classe=$classeNom");
                $_SESSION['message'] = "Emploi du temps de <strong>" . e($classeNom) . "</strong> publié avec succès.";
                $_SESSION['type_message'] = "success";
            }
        }
        rediriger('gestion-info-lmdb.php?tab=emplois');
    } elseif ($action === 'supprimer_emploi' && $estDirection) {
        $tab = 'emplois';
        $eid = (int) ($_POST['emploi_id'] ?? 0);
        $stD = $mysqli->prepare("DELETE FROM info_lmdb_emplois WHERE id = ?");
        $stD->bind_param('i', $eid);
        $stD->execute();
        $stD->close();
        cslmdb_log_audit($mysqli, 'info_lmdb_emploi_supprime', 'info_lmdb_emplois', $eid, '');
        $_SESSION['message'] = "Emploi du temps supprimé.";
        $_SESSION['type_message'] = "success";
        rediriger('gestion-info-lmdb.php?tab=emplois');
    } elseif ($action === 'ajouter_classe' && $estDirection) {
        $tab = 'config';
        $nomCl = nettoyer($_POST['nom_classe'] ?? '');
        $nivCl = in_array($_POST['niveau_classe'] ?? '', $niveaux, true) ? (string) $_POST['niveau_classe'] : 'Général';
        if ($nomCl !== '') {
            try {
                $st = $mysqli->prepare("INSERT IGNORE INTO info_lmdb_classes (nom, niveau, ordre_affichage, actif) VALUES (?, ?, 50, 1)");
                $st->bind_param('ss', $nomCl, $nivCl);
                $st->execute();
                $st->close();
                $_SESSION['message'] = "Classe « " . e($nomCl) . " » ajoutée à la liste officielle.";
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                $_SESSION['message'] = "Impossible d'ajouter cette classe.";
                $_SESSION['type_message'] = "error";
            }
        }
        rediriger('gestion-info-lmdb.php?tab=config');
    } elseif ($action === 'ajouter_club' && $estDirection) {
        $tab = 'config';
        $nomClub = nettoyer($_POST['nom_club'] ?? '');
        $descClub = nettoyer($_POST['desc_club'] ?? '');
        $refClub = nettoyer($_POST['referent_club'] ?? '');
        if ($nomClub !== '') {
            $slug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', iconv('UTF-8', 'ASCII//TRANSLIT', $nomClub) ?: $nomClub), '-')) . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
            $st = $mysqli->prepare("INSERT INTO info_lmdb_clubs (nom, slug, description, referent_nom, actif) VALUES (?, ?, ?, ?, 1)");
            $st->bind_param('ssss', $nomClub, $slug, $descClub, $refClub);
            $st->execute();
            $st->close();
            $_SESSION['message'] = "Club « " . e($nomClub) . " » ajouté.";
            $_SESSION['type_message'] = "success";
        }
        rediriger('gestion-info-lmdb.php?tab=config');
    }
}

// Charger les listes pour l'administration (actives + expirées + archivées)
$annoncesAdmin = [];
try {
    $sqlAdm = "SELECT a.*, c.nom AS club_nom FROM info_lmdb_annonces a LEFT JOIN info_lmdb_clubs c ON c.id = a.club_id ";
    if (!$estDirection && $adminClubFixeId > 0) {
        $sqlAdm .= " WHERE a.club_id = " . (int) $adminClubFixeId . " ";
    }
    $sqlAdm .= " ORDER BY a.created_at DESC LIMIT 80";
    if ($resA = $mysqli->query($sqlAdm)) {
        $annoncesAdmin = $resA->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
}

$emploisAdmin = [];
try {
    if ($resE = $mysqli->query("SELECT * FROM info_lmdb_emplois ORDER BY actif DESC, classe_nom ASC, updated_at DESC LIMIT 60")) {
        $emploisAdmin = $resE->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
}

$subsParClasse = [];
$totalSubsConfirmes = 0;
try {
    if ($resS = $mysqli->query("SELECT classe_nom, COUNT(*) AS nb FROM info_lmdb_abonnes WHERE statut = 'confirme' GROUP BY classe_nom ORDER BY classe_nom ASC")) {
        while ($r = $resS->fetch_assoc()) {
            $subsParClasse[] = $r;
            $totalSubsConfirmes += (int) $r['nb'];
        }
    }
} catch (Throwable $e) {
}

$titre_page = "Administration Info-LMDB";
require_once '../includes/header.php';
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><i class="fas fa-bullhorn text-primary me-2"></i>Administration Info-LMDB</h1>
        <div class="small text-muted">
            Portail scolaire du Lycée Maba Diakhou Ba (Laboratoire Numérique CSLMDB) • Connecté : <strong><?php echo e($adminNom); ?></strong> (<?php echo e($roleLabel); ?>)
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="../info-lmdb.php" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary btn-sm">
            <i class="fas fa-external-link-alt me-1"></i>Portail public
        </a>
        <a href="../info-lmdb-ecran.php" target="_blank" rel="noopener noreferrer" class="btn btn-outline-info btn-sm">
            <i class="fas fa-tv me-1"></i>Écran du Hall
        </a>
        <a href="../info-lmdb-projet.php" target="_blank" rel="noopener noreferrer" class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-file-alt me-1"></i>Dossier Direction
        </a>
        <a href="index.php" class="btn btn-secondary btn-sm">
            <i class="fas fa-arrow-left me-1"></i>Tableau de bord
        </a>
    </div>
</div>

<ul class="nav nav-tabs mb-4">
    <li class="nav-item">
        <a class="nav-link <?php echo $tab === 'annonces' ? 'active fw-bold' : ''; ?>" href="gestion-info-lmdb.php?tab=annonces">
            <i class="fas fa-bullhorn me-1"></i>Annonces &amp; Alertes (<?php echo count($annoncesAdmin); ?>)
        </a>
    </li>
    <?php if ($estDirection): ?>
        <li class="nav-item">
            <a class="nav-link <?php echo $tab === 'emplois' ? 'active fw-bold' : ''; ?>" href="gestion-info-lmdb.php?tab=emplois">
                <i class="fas fa-calendar-week me-1"></i>Emplois du temps (<?php echo count($emploisAdmin); ?>)
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $tab === 'config' ? 'active fw-bold' : ''; ?>" href="gestion-info-lmdb.php?tab=config">
                <i class="fas fa-sliders-h me-1"></i>Classes, Clubs &amp; Abonnés (<?php echo (int) $totalSubsConfirmes; ?>)
            </a>
        </li>
    <?php endif; ?>
</ul>

<?php if ($tab === 'annonces'):
    $editClassesArr = [];
    if ($editAnnonce && !empty($editAnnonce['classes_cibles'])) {
        $editClassesArr = array_values(array_filter(array_map('trim', explode(',', (string) $editAnnonce['classes_cibles']))));
    }
    $defaultExpireVal = ($editAnnonce && !empty($editAnnonce['expire_at']))
        ? date('Y-m-d\TH:i', strtotime($editAnnonce['expire_at']))
        : cslmdb_info_lmdb_expiration_defaut(true);
?>
    <div class="row g-4">
        <!-- Formulaire publication / édition -->
        <div class="col-lg-5">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-primary text-white">
                    <h2 class="h6 mb-0">
                        <i class="fas <?php echo $editAnnonce ? 'fa-edit' : 'fa-plus-circle'; ?> me-2"></i>
                        <?php echo $editAnnonce ? 'Modifier l\'annonce #' . (int) $editAnnonce['id'] : 'Publier une nouvelle annonce / alerte'; ?>
                    </h2>
                </div>
                <div class="card-body">
                    <div class="alert alert-info py-2 small">
                        <i class="fas fa-user-shield me-1"></i>
                        <strong>Règle de confidentialité :</strong> aucun nom d'élève ne doit figurer dans une annonce publique (ex. : <em>« Les délégués de TS2 sont attendus au bureau du Censeur »</em>).
                    </div>

                    <form method="post" action="gestion-info-lmdb.php?tab=annonces" enctype="multipart/form-data" id="formInfoLmdbAnnonce">
                        <?php echo cslmdb_csrf_input(); ?>
                        <input type="hidden" name="action" value="<?php echo $editAnnonce ? 'modifier_annonce' : 'publier_annonce'; ?>">
                        <input type="hidden" name="tab" value="annonces">
                        <?php if ($editAnnonce): ?>
                            <input type="hidden" name="annonce_id" value="<?php echo (int) $editAnnonce['id']; ?>">
                        <?php endif; ?>

                        <div class="mb-3">
                            <label class="form-label fw-bold small">Titre *</label>
                            <input type="text" name="titre" class="form-control" required maxlength="200" value="<?php echo e($editAnnonce['titre'] ?? ''); ?>" placeholder="Ex: Convocation des délégués de TS2">
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-md-6">
                                <label class="form-label fw-bold small">Catégorie</label>
                                <select name="categorie" class="form-select">
                                    <?php foreach ($categories as $ck => $cm):
                                        if (!$estDirection && $ck === 'alerte') continue;
                                    ?>
                                        <option value="<?php echo e($ck); ?>" <?php echo (($editAnnonce['categorie'] ?? 'note_service') === $ck) ? 'selected' : ''; ?>><?php echo e($cm['label']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold small">Club associé (optionnel)</label>
                                <select name="club_id" class="form-select" <?php echo (!$estDirection && $adminClubFixeId > 0) ? 'disabled' : ''; ?>>
                                    <option value="">Administration / Général</option>
                                    <?php foreach ($clubsListe as $clb):
                                        $selClub = $editAnnonce ? (int) ($editAnnonce['club_id'] ?? 0) : $adminClubFixeId;
                                    ?>
                                        <option value="<?php echo (int) $clb['id']; ?>" <?php echo ($selClub === (int) $clb['id']) ? 'selected' : ''; ?>><?php echo e($clb['nom']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold small">Contenu *</label>
                            <textarea name="contenu" rows="4" class="form-control" required placeholder="Message clair et concis lisible sur téléphone..."><?php echo e($editAnnonce['contenu'] ?? ''); ?></textarea>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold small">Public visé</label>
                            <?php $curPortee = $editAnnonce['portee'] ?? 'lycee'; ?>
                            <select name="portee" id="selPortee" class="form-select">
                                <option value="lycee" <?php echo $curPortee === 'lycee' ? 'selected' : ''; ?>>Tout le lycée</option>
                                <option value="niveau" <?php echo $curPortee === 'niveau' ? 'selected' : ''; ?>>Un niveau (Seconde / Première / Terminale)</option>
                                <option value="classes" <?php echo $curPortee === 'classes' ? 'selected' : ''; ?>>Classes précises</option>
                            </select>
                        </div>

                        <div class="mb-3 <?php echo $curPortee === 'niveau' ? '' : 'd-none'; ?>" id="blocNiveauCible">
                            <label class="form-label fw-bold small">Niveau ciblé</label>
                            <select name="niveau_cible" class="form-select">
                                <?php foreach ($niveaux as $nv): ?>
                                    <option value="<?php echo e($nv); ?>" <?php echo (($editAnnonce['niveau_cible'] ?? '') === $nv) ? 'selected' : ''; ?>><?php echo e($nv); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3 <?php echo $curPortee === 'classes' ? '' : 'd-none'; ?>" id="blocClassesCibles">
                            <label class="form-label fw-bold small d-block">Classes ciblées</label>
                            <div class="d-flex flex-wrap gap-2">
                                <?php foreach ($classesListe as $cl): ?>
                                    <label class="badge bg-light text-dark border p-2 fw-normal" style="cursor:pointer;">
                                        <input type="checkbox" name="classes_cibles[]" value="<?php echo e($cl['nom']); ?>" class="form-check-input me-1" <?php echo in_array($cl['nom'], $editClassesArr, true) ? 'checked' : ''; ?>>
                                        <?php echo e($cl['nom']); ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <?php if ($estDirection): ?>
                            <div class="p-3 bg-light border rounded mb-3">
                                <div class="form-check form-switch mb-2">
                                    <input class="form-check-input" type="checkbox" name="est_urgent" id="chkUrgent" <?php echo !empty($editAnnonce['est_urgent']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label fw-bold text-danger" for="chkUrgent">
                                        Alerte urgente (bandeau rouge + écran du hall)
                                    </label>
                                </div>
                                <label class="form-label small fw-bold mb-1">Date / heure d'expiration (par défaut 18h00)</label>
                                <input type="datetime-local" name="expire_at" id="inputExpireAt" class="form-control form-control-sm" value="<?php echo !empty($editAnnonce['est_urgent']) || !empty($editAnnonce['expire_at']) ? e($defaultExpireVal) : ''; ?>" data-default-18h="<?php echo e(cslmdb_info_lmdb_expiration_defaut(true)); ?>">
                                <div class="form-text small">Une alerte urgente doit expirer (laissez vide pour ne pas faire expirer une note normale).</div>
                            </div>
                        <?php endif; ?>

                        <div class="mb-3">
                            <label class="form-label fw-bold small">Pièce jointe (PDF / JPG / PNG / WEBP — max 2 Mo)</label>
                            <input type="file" name="piece_jointe" class="form-control form-control-sm" accept="application/pdf,image/jpeg,image/png,image/webp">
                            <div class="form-text small">Objectif conseillé : &lt; 500 Ko pour chargement rapide en 3G.</div>
                        </div>

                        <?php if ($estDirection): ?>
                            <div class="p-3 border border-primary rounded mb-3" style="background: #f0f9ff;">
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="envoyer_email" id="chkEnvoyerEmail">
                                    <label class="form-check-label fw-bold text-primary" for="chkEnvoyerEmail">
                                        Envoyer aussi par e-mail aux élèves inscrits (décoché par défaut)
                                    </label>
                                </div>
                                <div id="blocOptionsEmail" class="d-none">
                                    <div class="form-check mb-2">
                                        <input class="form-check-input email-target-input" type="checkbox" name="email_toutes_classes" id="chkEmailToutes">
                                        <label class="form-check-label small fw-bold" for="chkEmailToutes">Toutes les classes (urgence générale)</label>
                                    </div>
                                    <div class="d-flex flex-wrap gap-1 mb-2" id="listeEmailClasses">
                                        <?php foreach ($classesListe as $cl): ?>
                                            <label class="badge bg-white text-dark border p-1 px-2 fw-normal" style="cursor:pointer;">
                                                <input type="checkbox" name="email_classes[]" value="<?php echo e($cl['nom']); ?>" class="form-check-input me-1 email-target-input email-classe-cb">
                                                <?php echo e($cl['nom']); ?>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="small fw-bold text-dark" id="resumeDestinatairesMail">
                                        <i class="fas fa-users text-primary me-1"></i>Sélectionnez les classes pour voir le nombre d'abonnés.
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary flex-grow-1">
                                <i class="fas fa-paper-plane me-1"></i><?php echo $editAnnonce ? 'Enregistrer les modifications' : 'Publier sur Info-LMDB'; ?>
                            </button>
                            <?php if ($editAnnonce): ?>
                                <a href="gestion-info-lmdb.php?tab=annonces" class="btn btn-outline-secondary">Annuler</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Historique complet (actives + expirées + archivées) -->
        <div class="col-lg-7">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0"><i class="fas fa-list me-2"></i>Annonces publiées &amp; Historique (y compris expirées)</h2>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($annoncesAdmin)): ?>
                        <div class="p-4 text-center text-muted">Aucune annonce Info-LMDB publiée pour le moment.</div>
                    <?php else: ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($annoncesAdmin as $ann):
                                $cm = $categories[$ann['categorie']] ?? $categories['autre'];
                                $expiree = (!empty($ann['expire_at']) && strtotime($ann['expire_at']) <= time());
                            ?>
                                <div class="list-group-item p-3">
                                    <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">
                                        <div>
                                            <div class="d-flex flex-wrap gap-1 mb-1">
                                                <span class="badge bg-<?php echo e($cm['badge']); ?>"><?php echo e($cm['label']); ?></span>
                                                <?php if (!empty($ann['est_urgent'])): ?><span class="badge bg-danger">Urgent</span><?php endif; ?>
                                                <?php if ($ann['statut'] === 'archivee'): ?>
                                                    <span class="badge bg-secondary">Archivée</span>
                                                <?php elseif ($expiree): ?>
                                                    <span class="badge bg-warning text-dark">Expirée</span>
                                                <?php else: ?>
                                                    <span class="badge bg-success">Visible sur le portail</span>
                                                <?php endif; ?>
                                                <?php if (!empty($ann['club_nom'])): ?>
                                                    <span class="badge bg-info text-dark"><?php echo e($ann['club_nom']); ?></span>
                                                <?php endif; ?>
                                                <?php if ((int) ($ann['email_nb_destinataires'] ?? 0) > 0): ?>
                                                    <span class="badge bg-primary"><i class="fas fa-envelope me-1"></i><?php echo (int) $ann['email_nb_destinataires']; ?> mail(s)</span>
                                                <?php endif; ?>
                                            </div>
                                            <h3 class="h6 fw-bold mb-1"><?php echo e($ann['titre']); ?></h3>
                                            <p class="small text-muted mb-1"><?php echo e(tronquerTexte($ann['contenu'], 150)); ?></p>
                                            <div class="small text-muted">
                                                Par <?php echo e($ann['auteur_nom']); ?> • <?php echo date('d/m/Y H:i', strtotime($ann['created_at'])); ?>
                                                <?php if (!empty($ann['expire_at'])): ?>
                                                    • Expire : <?php echo date('d/m/Y H:i', strtotime($ann['expire_at'])); ?>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <div class="btn-group btn-group-sm">
                                            <a href="gestion-info-lmdb.php?tab=annonces&edit=<?php echo (int) $ann['id']; ?>" class="btn btn-outline-primary" title="Modifier"><i class="fas fa-edit"></i></a>
                                            <form method="post" action="gestion-info-lmdb.php" class="d-inline">
                                                <?php echo cslmdb_csrf_input(); ?>
                                                <input type="hidden" name="tab" value="annonces">
                                                <input type="hidden" name="annonce_id" value="<?php echo (int) $ann['id']; ?>">
                                                <input type="hidden" name="action" value="<?php echo $ann['statut'] === 'archivee' ? 'reactiver_annonce' : 'archiver_annonce'; ?>">
                                                <button type="submit" class="btn btn-outline-warning" title="<?php echo $ann['statut'] === 'archivee' ? 'Réactiver' : 'Archiver'; ?>">
                                                    <i class="fas <?php echo $ann['statut'] === 'archivee' ? 'fa-undo' : 'fa-archive'; ?>"></i>
                                                </button>
                                            </form>
                                            <form method="post" action="gestion-info-lmdb.php" class="d-inline" onsubmit="return confirm('Supprimer définitivement cette annonce ?');">
                                                <?php echo cslmdb_csrf_input(); ?>
                                                <input type="hidden" name="tab" value="annonces">
                                                <input type="hidden" name="annonce_id" value="<?php echo (int) $ann['id']; ?>">
                                                <input type="hidden" name="action" value="supprimer_annonce">
                                                <button type="submit" class="btn btn-outline-danger" title="Supprimer"><i class="fas fa-trash"></i></button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php elseif ($tab === 'emplois' && $estDirection): ?>
    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-primary text-white"><h2 class="h6 mb-0"><i class="fas fa-calendar-plus me-2"></i>Publier / Mettre à jour un emploi du temps</h2></div>
                <div class="card-body">
                    <form method="post" action="gestion-info-lmdb.php?tab=emplois" enctype="multipart/form-data">
                        <?php echo cslmdb_csrf_input(); ?>
                        <input type="hidden" name="action" value="publier_emploi">
                        <input type="hidden" name="tab" value="emplois">
                        <div class="mb-3">
                            <label class="form-label fw-bold small">Classe *</label>
                            <select name="classe_nom" class="form-select" required>
                                <option value="">Sélectionner une classe...</option>
                                <?php foreach ($classesListe as $cl): ?>
                                    <option value="<?php echo e($cl['nom']); ?>"><?php echo e($cl['nom']); ?> (<?php echo e($cl['niveau']); ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold small">Titre *</label>
                            <input type="text" name="titre" class="form-control" required placeholder="Ex: Emploi du temps officiel 2026-2027">
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold small">Fichier PDF ou Image (max 2 Mo) *</label>
                            <input type="file" name="fichier_emploi" class="form-control" required accept="application/pdf,image/jpeg,image/png,image/webp">
                        </div>
                        <button type="submit" class="btn btn-primary w-100"><i class="fas fa-upload me-1"></i>Publier l'emploi du temps</button>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-lg-8">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-dark text-white"><h2 class="h6 mb-0">Emplois du temps publiés par classe</h2></div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light"><tr><th>Classe</th><th>Titre</th><th>Taille</th><th>Mise à jour</th><th>Actions</th></tr></thead>
                        <tbody>
                            <?php if (empty($emploisAdmin)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">Aucun emploi du temps enregistré.</td></tr>
                            <?php else: foreach ($emploisAdmin as $emp): ?>
                                <tr>
                                    <td><span class="badge bg-primary"><?php echo e($emp['classe_nom']); ?></span> <?php echo !$emp['actif'] ? '<span class="badge bg-secondary">Ancien</span>' : ''; ?></td>
                                    <td><?php echo e($emp['titre']); ?></td>
                                    <td><?php echo e(cslmdb_info_lmdb_formater_taille($emp['fichier_taille'] ?? 0) ?: '—'); ?></td>
                                    <td><?php echo date('d/m/Y H:i', strtotime($emp['updated_at'])); ?></td>
                                    <td>
                                        <a href="<?php echo e(media_url('info_lmdb_emplois', $emp['fichier'], '../')); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-info"><i class="fas fa-eye"></i></a>
                                        <form method="post" action="gestion-info-lmdb.php" class="d-inline" onsubmit="return confirm('Supprimer cet emploi du temps ?');">
                                            <?php echo cslmdb_csrf_input(); ?>
                                            <input type="hidden" name="tab" value="emplois">
                                            <input type="hidden" name="action" value="supprimer_emploi">
                                            <input type="hidden" name="emploi_id" value="<?php echo (int) $emp['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
<?php elseif ($tab === 'config' && $estDirection): ?>
    <div class="row g-4">
        <div class="col-md-4">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-primary text-white"><h2 class="h6 mb-0">Classes normalisées (<?php echo count($classesListe); ?>)</h2></div>
                <div class="card-body">
                    <form method="post" action="gestion-info-lmdb.php?tab=config" class="row g-2 mb-3">
                        <?php echo cslmdb_csrf_input(); ?>
                        <input type="hidden" name="action" value="ajouter_classe">
                        <input type="hidden" name="tab" value="config">
                        <div class="col-6"><input type="text" name="nom_classe" class="form-control form-control-sm" required placeholder="Ex: TS3"></div>
                        <div class="col-4">
                            <select name="niveau_classe" class="form-select form-select-sm">
                                <?php foreach ($niveaux as $nv): ?><option value="<?php echo e($nv); ?>"><?php echo e($nv); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-2"><button type="submit" class="btn btn-sm btn-primary w-100">+</button></div>
                    </form>
                    <div class="d-flex flex-wrap gap-1">
                        <?php foreach ($classesListe as $cl): ?>
                            <span class="badge bg-light text-dark border"><?php echo e($cl['nom']); ?> <span class="text-muted">(<?php echo e($cl['niveau']); ?>)</span></span>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-success text-white"><h2 class="h6 mb-0">Clubs du Lycée (<?php echo count($clubsListe); ?>)</h2></div>
                <div class="card-body">
                    <form method="post" action="gestion-info-lmdb.php?tab=config" class="mb-3">
                        <?php echo cslmdb_csrf_input(); ?>
                        <input type="hidden" name="action" value="ajouter_club">
                        <input type="hidden" name="tab" value="config">
                        <input type="text" name="nom_club" class="form-control form-control-sm mb-2" required placeholder="Nom du club">
                        <input type="text" name="referent_club" class="form-control form-control-sm mb-2" placeholder="Chargé de com / Référent">
                        <button type="submit" class="btn btn-sm btn-success w-100">Ajouter un club</button>
                    </form>
                    <ul class="list-group list-group-flush small">
                        <?php foreach ($clubsListe as $clb): ?>
                            <li class="list-group-item px-0"><strong><?php echo e($clb['nom']); ?></strong></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-dark text-white"><h2 class="h6 mb-0">Abonnés confirmés (compteurs anonymes)</h2></div>
                <div class="card-body">
                    <p class="small text-muted">Total confirmé : <strong><?php echo (int) $totalSubsConfirmes; ?></strong> élève(s). Les adresses e-mail ne sont jamais affichées en liste publique ni exportées inutilement.</p>
                    <?php if (empty($subsParClasse)): ?>
                        <div class="small text-muted">Aucun abonné confirmé pour le moment.</div>
                    <?php else: ?>
                        <ul class="list-group list-group-flush small">
                            <?php foreach ($subsParClasse as $sc): ?>
                                <li class="list-group-item d-flex justify-content-between px-0">
                                    <span><?php echo e($sc['classe_nom']); ?></span>
                                    <span class="badge bg-primary"><?php echo (int) $sc['nb']; ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const selPortee = document.getElementById('selPortee');
    const blocNiv = document.getElementById('blocNiveauCible');
    const blocCls = document.getElementById('blocClassesCibles');
    if (selPortee) {
        selPortee.addEventListener('change', function () {
            if (blocNiv) blocNiv.classList.toggle('d-none', this.value !== 'niveau');
            if (blocCls) blocCls.classList.toggle('d-none', this.value !== 'classes');
        });
    }

    const chkUrgent = document.getElementById('chkUrgent');
    const inputExp = document.getElementById('inputExpireAt');
    if (chkUrgent && inputExp) {
        chkUrgent.addEventListener('change', function () {
            if (this.checked && !inputExp.value) {
                inputExp.value = inputExp.getAttribute('data-default-18h') || '';
            }
        });
    }

    const chkMail = document.getElementById('chkEnvoyerEmail');
    const blocMail = document.getElementById('blocOptionsEmail');
    const chkToutes = document.getElementById('chkEmailToutes');
    const resumeEl = document.getElementById('resumeDestinatairesMail');
    const formAnn = document.getElementById('formInfoLmdbAnnonce');
    let dernierCompteur = 0;

    async function majCompteurMail() {
        if (!resumeEl) return;
        const toutes = chkToutes && chkToutes.checked ? 1 : 0;
        const selected = Array.from(document.querySelectorAll('.email-classe-cb:checked')).map(el => el.value);
        if (!toutes && selected.length === 0) {
            dernierCompteur = 0;
            resumeEl.innerHTML = '<i class="fas fa-users text-primary me-1"></i>Sélectionnez les classes pour voir le nombre d\'abonnés.';
            return;
        }
        try {
            const url = 'gestion-info-lmdb.php?ajax_count_subs=1&toutes=' + toutes + '&classes=' + encodeURIComponent(selected.join(','));
            const r = await fetch(url);
            const j = await r.json();
            dernierCompteur = parseInt(j.count || 0, 10);
            resumeEl.innerHTML = '<i class="fas fa-users text-primary me-1"></i>Destinataires confirmés concernés : <strong>' + dernierCompteur + '</strong> élève(s).';
        } catch (_) {}
    }

    if (chkMail && blocMail) {
        chkMail.addEventListener('change', function () {
            blocMail.classList.toggle('d-none', !this.checked);
            if (this.checked) majCompteurMail();
        });
    }
    document.querySelectorAll('.email-target-input').forEach(el => el.addEventListener('change', majCompteurMail));

    if (formAnn) {
        formAnn.addEventListener('submit', function (ev) {
            if (chkMail && chkMail.checked) {
                const ok = confirm('Confirmer la publication ET l\'envoi par e-mail à ' + dernierCompteur + ' abonné(s) confirmé(s) ?');
                if (!ok) ev.preventDefault();
            }
        });
    }
});
</script>

<?php require_once '../includes/footer.php'; ?>
