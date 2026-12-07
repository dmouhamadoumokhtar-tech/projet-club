<?php
/**
 * Innovation Lab — « Nos innovations, notre héritage » — CSLMDB
 * Conserve /projets.php et /projets.php?id=<id>.
 * Workflow à 9 étapes, 13 domaines, soumission d'idées, candidatures d'équipe, jalons & preuves.
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
session_start();

$membre_connecte_id = (!estAdmin() && estConnecte() && !empty($_SESSION['utilisateur_id'])) ? (int) $_SESSION['utilisateur_id'] : 0;
$est_admin_projets  = estAdmin() && cslmdb_a_permission('projets');
$csrf_token         = cslmdb_csrf_token();

$domaines_liste  = cslmdb_domaines_scientifiques();
$workflows_liste = cslmdb_workflow_projet_labels();
$types_etapes    = cslmdb_types_etape_projet();

$message_page = '';
$type_message_page = '';

// Charger les défis ouverts pour relier une idée de projet
$defis_ouverts = [];
try {
    if ($resDO = $mysqli->query("SELECT id, annee, numero_defi, titre FROM defis_senegal WHERE publie = 1 ORDER BY annee DESC, numero_defi ASC")) {
        $defis_ouverts = $resDO->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
    error_log('CSLMDB projets load defis warning: ' . $e->getMessage());
}

// =========================================================================
// TRAITEMENTS POST (CSRF + Contrôles d'accès serveur)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $message_page = "Jeton de sécurité expiré. Veuillez réessayer.";
        $type_message_page = "danger";
    } elseif (isset($_POST['soumettre_idee'])) {
        if ($membre_connecte_id <= 0) {
            $_SESSION['message'] = "Connectez-vous avec votre compte membre pour proposer une idée de projet.";
            $_SESSION['type_message'] = "info";
            rediriger('connexion.php?redirect=projets.php');
        }
        $rl = cslmdb_rate_limit_check($mysqli, 'soumettre_idee', (string) $membre_connecte_id, 5, 1800);
        if (!$rl['ok']) {
            $message_page = "Limite d'envoi atteinte. Veuillez patienter avant de soumettre une autre idée.";
            $type_message_page = "danger";
        } else {
            $titre       = nettoyer($_POST['titre'] ?? '');
            $domaine     = trim((string) ($_POST['domaine'] ?? ''));
            $problematiq = trim((string) ($_POST['problematique'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            $objectifs   = trim((string) ($_POST['objectifs'] ?? ''));
            $techs       = nettoyer($_POST['technologies'] ?? '');
            $comp_rech   = nettoyer($_POST['competences_recherchees'] ?? '');
            $calendrier  = nettoyer($_POST['calendrier_prevu'] ?? '');
            $doc_url     = trim((string) ($_POST['document_url'] ?? ''));
            $defi_id     = (isset($_POST['defi_senegal_id']) && ctype_digit((string) $_POST['defi_senegal_id']) && (int) $_POST['defi_senegal_id'] > 0)
                ? (int) $_POST['defi_senegal_id'] : null;
            $recrute     = isset($_POST['recrute_collaborateurs']) ? 1 : 0;

            if ($titre === '' || mb_strlen($titre, 'UTF-8') < 3 || mb_strlen($titre, 'UTF-8') > 100) {
                $message_page = "Le titre du projet doit contenir entre 3 et 100 caractères.";
                $type_message_page = "danger";
            } elseif (!in_array($domaine, $domaines_liste, true)) {
                $message_page = "Veuillez choisir un domaine scientifique valide.";
                $type_message_page = "danger";
            } elseif ($problematiq === '' || $description === '') {
                $message_page = "La problématique et la description sont obligatoires.";
                $type_message_page = "danger";
            } elseif ($doc_url !== '' && !preg_match('#^https?://#i', $doc_url)) {
                $message_page = "Le lien document doit commencer par http:// ou https://.";
                $type_message_page = "danger";
            } else {
                $image_couv = null;
                if (isset($_FILES['image_couverture']) && $_FILES['image_couverture']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $up = cslmdb_enregistrer_image_plateforme($_FILES['image_couverture'], 'projets', 'proj');
                    if (!$up['ok']) {
                        $message_page = $up['erreur'];
                        $type_message_page = "danger";
                    } else {
                        $image_couv = $up['fichier'];
                    }
                }

                if ($message_page === '') {
                    try {
                        $doc_bdd = ($doc_url !== '') ? substr($doc_url, 0, 500) : null;
                        $stmtIns = $mysqli->prepare("
                            INSERT INTO projets
                                (titre, domaine, problematique, description, objectifs, date_creation,
                                 statut_workflow, statut_validation, porteur_membre_id, technologies,
                                 competences_recherchees, recrute_collaborateurs, image_couverture, document_url,
                                 calendrier_prevu, defi_senegal_id)
                            VALUES (?, ?, ?, ?, ?, CURDATE(), 'idee_soumise', 'en_attente', ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stmtIns->bind_param(
                            "sssssissssssi",
                            $titre,
                            $domaine,
                            $problematiq,
                            $description,
                            $objectifs,
                            $membre_connecte_id,
                            $techs,
                            $comp_rech,
                            $recrute,
                            $image_couv,
                            $doc_bdd,
                            $calendrier,
                            $defi_id
                        );
                        $stmtIns->execute();
                        $new_pid = (int) $stmtIns->insert_id;
                        $stmtIns->close();

                        $stmtPM = $mysqli->prepare("
                            INSERT IGNORE INTO projet_membres (projet_id, membre_id, role_equipe, statut)
                            VALUES (?, ?, 'Porteur de projet', 'accepte')
                        ");
                        $stmtPM->bind_param("ii", $new_pid, $membre_connecte_id);
                        $stmtPM->execute();
                        $stmtPM->close();

                        cslmdb_log_audit($mysqli, 'projet_idee_soumise', 'projets', $new_pid, $titre, 'membre', $membre_connecte_id);
                        cslmdb_notifier_admins_par_permission(
                            $mysqli,
                            'projets',
                            'projet',
                            'Nouvelle idée de projet à valider',
                            "Un membre a proposé l'idée \"$titre\" ($domaine).",
                            'gestion-projets.php?tab=attente'
                        );

                        $_SESSION['message'] = "Votre idée de projet a été soumise ! Elle est en attente de validation par l'administration (vous pouvez déjà consulter sa fiche).";
                        $_SESSION['type_message'] = "success";
                        rediriger('projets.php?id=' . $new_pid);
                    } catch (Throwable $e) {
                        error_log('CSLMDB soumettre_idee error: ' . $e->getMessage());
                        $message_page = "Erreur lors de l'enregistrement de votre idée de projet.";
                        $type_message_page = "danger";
                    }
                }
            }
        }
    } elseif (isset($_POST['candidater_projet'])) {
        $pid = (int) ($_POST['projet_id'] ?? 0);
        if ($membre_connecte_id <= 0) {
            rediriger('connexion.php?redirect=' . urlencode('projets.php?id=' . $pid));
        }
        $role_souhaite = nettoyer($_POST['role_equipe'] ?? 'Contributeur');
        $comp_app      = nettoyer($_POST['competences_apportees'] ?? '');
        $motivation    = trim((string) ($_POST['motivation'] ?? ''));

        try {
            $stmtVerif = $mysqli->prepare("SELECT id, titre, porteur_membre_id, statut_validation, recrute_collaborateurs FROM projets WHERE id = ? LIMIT 1");
            $stmtVerif->bind_param("i", $pid);
            $stmtVerif->execute();
            $prV = $stmtVerif->get_result()->fetch_assoc();
            $stmtVerif->close();

            if (!$prV || $prV['statut_validation'] !== 'valide') {
                $message_page = "Ce projet n'accepte pas de candidature actuellement.";
                $type_message_page = "danger";
            } elseif ((int) $prV['recrute_collaborateurs'] !== 1) {
                $message_page = "L'équipe de ce projet n'est plus ouverte aux recrutements.";
                $type_message_page = "warning";
            } else {
                $stmtEx = $mysqli->prepare("SELECT id, statut FROM projet_membres WHERE projet_id = ? AND membre_id = ? LIMIT 1");
                $stmtEx->bind_param("ii", $pid, $membre_connecte_id);
                $stmtEx->execute();
                $ex = $stmtEx->get_result()->fetch_assoc();
                $stmtEx->close();

                if ($ex) {
                    $message_page = "Vous êtes déjà inscrit ou candidat sur ce projet (statut : " . e($ex['statut']) . ").";
                    $type_message_page = "info";
                } else {
                    $roleBdd = $role_souhaite !== '' ? mb_substr($role_souhaite, 0, 80, 'UTF-8') : 'Contributeur';
                    $stmtIn = $mysqli->prepare("
                        INSERT INTO projet_membres (projet_id, membre_id, role_equipe, motivation, competences_apportees, statut)
                        VALUES (?, ?, ?, ?, ?, 'candidat')
                    ");
                    $stmtIn->bind_param("iisss", $pid, $membre_connecte_id, $roleBdd, $motivation, $comp_app);
                    $stmtIn->execute();
                    $stmtIn->close();

                    if (!empty($prV['porteur_membre_id'])) {
                        cslmdb_notifier(
                            $mysqli,
                            'membre',
                            (int) $prV['porteur_membre_id'],
                            'projet',
                            'Nouvelle candidature sur votre projet',
                            "Un membre souhaite rejoindre le projet \"" . $prV['titre'] . "\" en tant que $roleBdd.",
                            'projets.php?id=' . $pid
                        );
                    }
                    cslmdb_log_audit($mysqli, 'projet_candidature', 'projets', $pid, $roleBdd, 'membre', $membre_connecte_id);
                    $_SESSION['message'] = "Votre candidature pour rejoindre ce projet a été envoyée au responsable de l'équipe.";
                    $_SESSION['type_message'] = "success";
                    rediriger('projets.php?id=' . $pid);
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB candidater_projet error: ' . $e->getMessage());
            $message_page = "Impossible d'envoyer votre candidature.";
            $type_message_page = "danger";
        }
    } elseif (isset($_POST['decider_candidature'])) {
        $pid    = (int) ($_POST['projet_id'] ?? 0);
        $pm_id  = (int) ($_POST['pm_id'] ?? 0);
        $decis  = in_array($_POST['decision'] ?? '', ['accepte', 'refuse'], true) ? $_POST['decision'] : '';
        try {
            $stmtVerif = $mysqli->prepare("SELECT titre, porteur_membre_id FROM projets WHERE id = ? LIMIT 1");
            $stmtVerif->bind_param("i", $pid);
            $stmtVerif->execute();
            $prV = $stmtVerif->get_result()->fetch_assoc();
            $stmtVerif->close();

            $peut_gerer = $est_admin_projets || ($prV && $membre_connecte_id > 0 && (int) $prV['porteur_membre_id'] === $membre_connecte_id);
            if ($peut_gerer && $pm_id > 0 && $decis !== '') {
                $stmtCand = $mysqli->prepare("SELECT membre_id FROM projet_membres WHERE id = ? AND projet_id = ? LIMIT 1");
                $stmtCand->bind_param("ii", $pm_id, $pid);
                $stmtCand->execute();
                $rowC = $stmtCand->get_result()->fetch_assoc();
                $stmtCand->close();

                if ($rowC) {
                    $stmtUp = $mysqli->prepare("UPDATE projet_membres SET statut = ? WHERE id = ? AND projet_id = ?");
                    $stmtUp->bind_param("sii", $decis, $pm_id, $pid);
                    $stmtUp->execute();
                    $stmtUp->close();

                    $lbl = ($decis === 'accepte') ? 'acceptée' : 'non retenue';
                    cslmdb_notifier(
                        $mysqli,
                        'membre',
                        (int) $rowC['membre_id'],
                        'projet',
                        "Candidature projet $lbl",
                        "Votre candidature sur le projet \"" . ($prV['titre'] ?? '') . "\" a été $lbl.",
                        'projets.php?id=' . $pid
                    );
                    $_SESSION['message'] = "Candidature $lbl.";
                    $_SESSION['type_message'] = "success";
                    rediriger('projets.php?id=' . $pid);
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB decider_candidature error: ' . $e->getMessage());
        }
    } elseif (isset($_POST['ajouter_etape'])) {
        $pid        = (int) ($_POST['projet_id'] ?? 0);
        $titre_et   = nettoyer($_POST['titre_etape'] ?? '');
        $type_et    = array_key_exists($_POST['type_etape'] ?? '', $types_etapes) ? $_POST['type_etape'] : 'etude';
        $contenu_et = trim((string) ($_POST['contenu_etape'] ?? ''));
        $date_et    = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['date_etape'] ?? '')) ? $_POST['date_etape'] : date('Y-m-d');
        $media_et   = trim((string) ($_POST['media_url_etape'] ?? ''));

        try {
            $stmtVerif = $mysqli->prepare("SELECT porteur_membre_id FROM projets WHERE id = ? LIMIT 1");
            $stmtVerif->bind_param("i", $pid);
            $stmtVerif->execute();
            $prV = $stmtVerif->get_result()->fetch_assoc();
            $stmtVerif->close();

            $peut_gerer = $est_admin_projets || ($prV && $membre_connecte_id > 0 && (int) $prV['porteur_membre_id'] === $membre_connecte_id);
            if ($peut_gerer && $titre_et !== '' && $contenu_et !== '') {
                $media_bdd = ($media_et !== '' && preg_match('#^https?://#i', $media_et)) ? substr($media_et, 0, 500) : null;
                if (isset($_FILES['media_fichier_etape']) && $_FILES['media_fichier_etape']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $upE = cslmdb_enregistrer_image_plateforme($_FILES['media_fichier_etape'], 'projets', 'etape');
                    if ($upE['ok']) {
                        $media_bdd = $upE['fichier'];
                    }
                }
                $auteurId = $membre_connecte_id > 0 ? $membre_connecte_id : null;
                $stmtIE = $mysqli->prepare("
                    INSERT INTO projet_etapes (projet_id, auteur_membre_id, titre, type_etape, contenu, date_etape, media_url)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmtIE->bind_param("iisssss", $pid, $auteurId, $titre_et, $type_et, $contenu_et, $date_et, $media_bdd);
                $stmtIE->execute();
                $stmtIE->close();

                $_SESSION['message'] = "Étape ajoutée au journal de réalisation du projet.";
                $_SESSION['type_message'] = "success";
                rediriger('projets.php?id=' . $pid);
            } else {
                $message_page = "Titre et description de l'étape sont obligatoires.";
                $type_message_page = "danger";
            }
        } catch (Throwable $e) {
            error_log('CSLMDB ajouter_etape error: ' . $e->getMessage());
            $message_page = "Erreur lors de l'ajout de l'étape.";
            $type_message_page = "danger";
        }
    } elseif (isset($_POST['maj_suivi_projet'])) {
        $pid = (int) ($_POST['projet_id'] ?? 0);
        try {
            $stmtVerif = $mysqli->prepare("SELECT porteur_membre_id FROM projets WHERE id = ? LIMIT 1");
            $stmtVerif->bind_param("i", $pid);
            $stmtVerif->execute();
            $prV = $stmtVerif->get_result()->fetch_assoc();
            $stmtVerif->close();

            $peut_gerer = $est_admin_projets || ($prV && $membre_connecte_id > 0 && (int) $prV['porteur_membre_id'] === $membre_connecte_id);
            if ($peut_gerer) {
                $wf     = array_key_exists($_POST['statut_workflow'] ?? '', $workflows_liste) ? $_POST['statut_workflow'] : 'developpement';
                $res_t  = trim((string) ($_POST['resultats'] ?? ''));
                $diff_t = trim((string) ($_POST['difficultes'] ?? ''));
                $pers_t = trim((string) ($_POST['perspectives'] ?? ''));
                $doc_u  = trim((string) ($_POST['document_url'] ?? ''));
                $demo_u = trim((string) ($_POST['demo_url'] ?? ''));
                $recr   = isset($_POST['recrute_collaborateurs']) ? 1 : 0;

                $docBdd  = ($doc_u !== '' && preg_match('#^https?://#i', $doc_u)) ? substr($doc_u, 0, 500) : null;
                $demoBdd = ($demo_u !== '' && preg_match('#^https?://#i', $demo_u)) ? substr($demo_u, 0, 500) : null;

                $stmtUS = $mysqli->prepare("
                    UPDATE projets
                    SET statut_workflow = ?, resultats = ?, difficultes = ?, perspectives = ?,
                        document_url = ?, demo_url = ?, recrute_collaborateurs = ?
                    WHERE id = ?
                ");
                $stmtUS->bind_param("ssssssii", $wf, $res_t, $diff_t, $pers_t, $docBdd, $demoBdd, $recr, $pid);
                $stmtUS->execute();
                $stmtUS->close();

                $_SESSION['message'] = "Suivi du projet mis à jour.";
                $_SESSION['type_message'] = "success";
                rediriger('projets.php?id=' . $pid);
            }
        } catch (Throwable $e) {
            error_log('CSLMDB maj_suivi_projet error: ' . $e->getMessage());
        }
    }
}

// =========================================================================
// AFFICHAGE DÉTAIL OU LISTE
// =========================================================================
$projets = [];
$projet = null;
$equipe_acceptee = [];
$candidatures_attente = [];
$etapes_projet = [];
$deja_lie = null;
$mode = 'liste';
$titre_page = "Innovation Lab — Nos innovations, notre héritage";

if (isset($_GET['id']) && is_numeric($_GET['id'])) {
    $id = (int) $_GET['id'];
    try {
        $stmt = $mysqli->prepare("
            SELECT p.*, mp.prenom AS porteur_prenom, mp.nom AS porteur_nom, mp.profile_type AS porteur_type,
                   ds.numero_defi, ds.annee AS defi_annee, ds.titre AS defi_titre
            FROM projets p
            LEFT JOIN membres mp ON mp.id = p.porteur_membre_id
            LEFT JOIN defis_senegal ds ON ds.id = p.defi_senegal_id
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $projet = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $peut_voir_brouillon = $projet && (
            ($projet['statut_validation'] ?? 'valide') === 'valide'
            || $est_admin_projets
            || ($membre_connecte_id > 0 && (int) ($projet['porteur_membre_id'] ?? 0) === $membre_connecte_id)
        );

        if (!$peut_voir_brouillon) {
            $_SESSION['message'] = "Le projet demandé n'existe pas ou n'est pas encore publié.";
            $_SESSION['type_message'] = "error";
            rediriger('projets.php');
        }

        $mode = 'detail';
        $titre_page = html_entity_decode((string) $projet['titre'], ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Équipe (projection strictement publique sans email ni téléphone)
        $stmtEq = $mysqli->prepare("
            SELECT pm.id, pm.membre_id, pm.role_equipe, pm.motivation, pm.competences_apportees, pm.statut,
                   m.prenom, m.nom, m.profile_type, m.classe, m.serie, m.profession, m.photo
            FROM projet_membres pm
            INNER JOIN membres m ON m.id = pm.membre_id
            WHERE pm.projet_id = ?
            ORDER BY FIELD(pm.statut, 'accepte', 'candidat', 'refuse'), pm.created_at ASC
        ");
        $stmtEq->bind_param("i", $id);
        $stmtEq->execute();
        foreach ($stmtEq->get_result()->fetch_all(MYSQLI_ASSOC) as $pm) {
            if ($pm['statut'] === 'accepte') {
                $equipe_acceptee[] = $pm;
            } elseif ($pm['statut'] === 'candidat') {
                $candidatures_attente[] = $pm;
            }
            if ($membre_connecte_id > 0 && (int) $pm['membre_id'] === $membre_connecte_id) {
                $deja_lie = $pm['statut'];
            }
        }
        $stmtEq->close();

        // Étapes de réalisation
        $stmtEt = $mysqli->prepare("
            SELECT pe.*, m.prenom AS aut_prenom, m.nom AS aut_nom
            FROM projet_etapes pe
            LEFT JOIN membres m ON m.id = pe.auteur_membre_id
            WHERE pe.projet_id = ?
            ORDER BY pe.date_etape DESC, pe.id DESC
        ");
        $stmtEt->bind_param("i", $id);
        $stmtEt->execute();
        $etapes_projet = $stmtEt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmtEt->close();
    } catch (Throwable $e) {
        error_log('CSLMDB projet detail error: ' . $e->getMessage());
        rediriger('projets.php');
    }
} else {
    $q              = trim((string) ($_GET['q'] ?? ''));
    $filtre_dom     = trim((string) ($_GET['domaine'] ?? ''));
    $filtre_wf      = trim((string) ($_GET['statut'] ?? ''));
    $filtre_recrute = isset($_GET['recrute']) && $_GET['recrute'] === '1';

    try {
        $where = " WHERE (COALESCE(p.statut_validation, 'valide') = 'valide' ";
        $types = '';
        $params = [];
        if ($membre_connecte_id > 0) {
            $where .= " OR p.porteur_membre_id = ? ";
            $types .= 'i';
            $params[] = $membre_connecte_id;
        }
        $where .= ") ";

        if ($filtre_dom !== '' && in_array($filtre_dom, $domaines_liste, true)) {
            $where .= " AND p.domaine = ? ";
            $types .= 's';
            $params[] = $filtre_dom;
        }
        if ($filtre_wf !== '' && array_key_exists($filtre_wf, $workflows_liste)) {
            $where .= " AND p.statut_workflow = ? ";
            $types .= 's';
            $params[] = $filtre_wf;
        }
        if ($filtre_recrute) {
            $where .= " AND p.recrute_collaborateurs = 1 ";
        }
        if ($q !== '') {
            $where .= " AND (p.titre LIKE ? OR p.description LIKE ? OR COALESCE(p.problematique,'') LIKE ? OR COALESCE(p.technologies,'') LIKE ?) ";
            $like = '%' . $q . '%';
            $types .= 'ssss';
            $params = array_merge($params, [$like, $like, $like, $like]);
        }

        $sql = "
            SELECT p.*, mp.prenom AS porteur_prenom, mp.nom AS porteur_nom,
                   (SELECT COUNT(*) FROM projet_membres pm WHERE pm.projet_id = p.id AND pm.statut = 'accepte') AS nb_equipe
            FROM projets p
            LEFT JOIN membres mp ON mp.id = p.porteur_membre_id
            {$where}
            ORDER BY p.mis_en_avant DESC, p.date_creation DESC, p.id DESC
        ";
        $stmt = $mysqli->prepare($sql);
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $projets = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (Throwable $e) {
        error_log('CSLMDB projets list error: ' . $e->getMessage());
    }
}

require_once 'includes/header.php';
?>

<div class="container py-5" style="margin-top: 40px;">
<?php if ($message_page !== ''): ?>
    <div class="alert alert-<?php echo e($type_message_page); ?> glass-alert mb-4"><?php echo e($message_page); ?></div>
<?php endif; ?>

<?php if ($mode === 'liste'): ?>
    <div class="text-center mb-5">
        <div class="ecosystem-pill mb-3"><i class="fas fa-flask"></i> CSLMDB INNOVATION LAB</div>
        <h1 class="page-title-glass mb-3">Nos innovations, <span class="text-accent">notre héritage</span></h1>
        <p class="lead text-secondary mx-auto" style="max-width: 780px;">
            Le laboratoire numérique du CSLMDB : proposez une idée scientifique ou technologique, constituez une équipe, développez un prototype et partagez vos résultats.
        </p>
        <div class="d-flex justify-content-center flex-wrap gap-2 mt-4">
            <?php if ($membre_connecte_id > 0): ?>
                <button type="button" class="btn btn-accent rounded-pill px-4" data-bs-toggle="modal" data-bs-target="#modalProposerIdee">
                    <i class="fas fa-lightbulb me-2"></i>Proposer une idée de projet
                </button>
                <a href="equipes.php" class="btn btn-glass rounded-pill px-4">
                    <i class="fas fa-users me-2"></i>Trouver un binôme / une équipe
                </a>
            <?php else: ?>
                <a href="connexion.php?redirect=projets.php" class="btn btn-accent rounded-pill px-4">
                    <i class="fas fa-sign-in-alt me-2"></i>Se connecter pour proposer un projet
                </a>
            <?php endif; ?>
            <a href="defis-senegal.php" class="btn btn-glass rounded-pill px-4">
                <i class="fas fa-flag me-2"></i>Défi des 12 problèmes du Sénégal
            </a>
        </div>
    </div>

    <!-- Barre de filtres -->
    <div class="card-glass p-4 mb-5">
        <form method="get" action="projets.php" class="row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label text-accent small fw-bold">Recherche</label>
                <input type="text" name="q" class="form-control form-control-glass" value="<?php echo e($q); ?>" placeholder="Titre, problématique, technologies...">
            </div>
            <div class="col-md-3">
                <label class="form-label text-accent small fw-bold">Domaine scientifique</label>
                <select name="domaine" class="form-select form-control-glass">
                    <option value="">Tous les domaines</option>
                    <?php foreach ($domaines_liste as $dom): ?>
                        <option value="<?php echo e($dom); ?>" <?php echo ($filtre_dom === $dom) ? 'selected' : ''; ?>><?php echo e($dom); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label text-accent small fw-bold">Étape du projet</label>
                <select name="statut" class="form-select form-control-glass">
                    <option value="">Toutes les étapes</option>
                    <?php foreach ($workflows_liste as $kW => $vW): ?>
                        <option value="<?php echo e($kW); ?>" <?php echo ($filtre_wf === $kW) ? 'selected' : ''; ?>><?php echo e($vW['label']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-accent flex-grow-1 rounded-pill"><i class="fas fa-search"></i></button>
                <?php if ($q !== '' || $filtre_dom !== '' || $filtre_wf !== '' || $filtre_recrute): ?>
                    <a href="projets.php" class="btn btn-glass rounded-pill"><i class="fas fa-times"></i></a>
                <?php endif; ?>
            </div>
            <div class="col-12">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="recrute" id="f_recrute" value="1" <?php echo $filtre_recrute ? 'checked' : ''; ?> onchange="this.form.submit()">
                    <label class="form-check-label small text-light" for="f_recrute">Afficher uniquement les projets qui recherchent des collaborateurs</label>
                </div>
            </div>
        </form>
    </div>

    <?php if (count($projets) > 0): ?>
        <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
            <?php foreach ($projets as $p):
                $wfCode = (string) ($p['statut_workflow'] ?? 'developpement');
                $wfMeta = $workflows_liste[$wfCode] ?? $workflows_liste['developpement'];
                $imgCouv = !empty($p['image_couverture']) ? cslmdb_url_image_plateforme('projets', $p['image_couverture'], '') : null;
                $enAttente = (($p['statut_validation'] ?? 'valide') !== 'valide');
            ?>
                <div class="col">
                    <div class="card-glass h-100 p-0 overflow-hidden d-flex flex-column group-hover-effect">
                        <?php if ($imgCouv): ?>
                            <img src="<?php echo e($imgCouv); ?>" alt="<?php echo e($p['titre']); ?>" style="width:100%;height:175px;object-fit:cover;border-bottom:1px solid rgba(255,255,255,0.08);">
                        <?php endif; ?>
                        <div class="card-body p-4 d-flex flex-column h-100">
                            <div class="d-flex flex-wrap gap-1 mb-2">
                                <span class="badge bg-dark border border-info text-accent"><?php echo e($p['domaine'] ?? 'Programmation'); ?></span>
                                <span class="badge bg-<?php echo e($wfMeta['badge']); ?>"><?php echo e($wfMeta['label']); ?></span>
                                <?php if (!empty($p['mis_en_avant'])): ?>
                                    <span class="badge bg-warning text-dark"><i class="fas fa-star"></i> Mis en avant</span>
                                <?php endif; ?>
                                <?php if ($enAttente): ?>
                                    <span class="badge bg-warning text-dark">En attente admin</span>
                                <?php endif; ?>
                            </div>
                            <h2 class="h4 card-title text-white mb-2"><?php echo e($p['titre']); ?></h2>
                            <p class="text-secondary small flex-grow-1 mb-3">
                                <?php echo e(tronquerTexte($p['problematique'] ?: $p['description'], 135)); ?>
                            </p>
                            <div class="d-flex justify-content-between align-items-center small text-muted mb-3">
                                <span><i class="fas fa-users text-accent me-1"></i><?php echo max(1, (int) $p['nb_equipe']); ?> membre(s)</span>
                                <?php if (!empty($p['recrute_collaborateurs'])): ?>
                                    <span class="text-accent"><i class="fas fa-user-plus me-1"></i>Recrute</span>
                                <?php endif; ?>
                            </div>
                            <a href="projets.php?id=<?php echo (int) $p['id']; ?>" class="btn btn-glass w-100 mt-auto rounded-pill">
                                Ouvrir la fiche projet <i class="fas fa-arrow-right ms-2"></i>
                            </a>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="card-glass text-center p-5">
            <i class="fas fa-rocket fa-3x text-accent mb-3"></i>
            <h2 class="h4 text-white">Aucun projet trouvé pour ce filtre</h2>
            <p class="text-secondary mb-3">Soyez le premier membre à soumettre une idée scientifique dans ce domaine.</p>
        </div>
    <?php endif; ?>

<?php else:
    $wfCode = (string) ($projet['statut_workflow'] ?? 'developpement');
    $wfMeta = $workflows_liste[$wfCode] ?? $workflows_liste['developpement'];
    $imgCouv = !empty($projet['image_couverture']) ? cslmdb_url_image_plateforme('projets', $projet['image_couverture'], '') : null;
    $est_porteur_ou_admin = $est_admin_projets || ($membre_connecte_id > 0 && (int) ($projet['porteur_membre_id'] ?? 0) === $membre_connecte_id);
?>
    <nav aria-label="breadcrumb" class="mb-4">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="projets.php" class="text-accent text-decoration-none">Innovation Lab</a></li>
            <li class="breadcrumb-item active text-secondary" aria-current="page"><?php echo e($projet['titre']); ?></li>
        </ol>
    </nav>

    <div class="card-glass p-4 p-md-5 mb-4">
        <?php if (($projet['statut_validation'] ?? 'valide') !== 'valide'): ?>
            <div class="alert alert-warning glass-alert mb-4">
                <i class="fas fa-clock me-2"></i>Ce projet est actuellement <strong><?php echo e($projet['statut_validation']); ?></strong> (visible uniquement par vous et l'administration jusqu'à sa validation).
            </div>
        <?php endif; ?>

        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 border-bottom border-secondary pb-4 mb-4">
            <div>
                <div class="d-flex flex-wrap gap-2 mb-2">
                    <span class="badge bg-dark border border-info text-accent"><?php echo e($projet['domaine'] ?? 'Programmation'); ?></span>
                    <span class="badge bg-<?php echo e($wfMeta['badge']); ?>"><?php echo e($wfMeta['label']); ?></span>
                    <?php if (!empty($projet['preuve_test_verifiee'])): ?>
                        <span class="badge bg-success"><i class="fas fa-check-circle me-1"></i>Preuve de test vérifiée</span>
                    <?php endif; ?>
                    <?php if (!empty($projet['defi_titre'])): ?>
                        <a href="defis-senegal.php?id=<?php echo (int) $projet['defi_senegal_id']; ?>" class="badge bg-primary text-decoration-none">
                            Défi #<?php echo (int) $projet['numero_defi']; ?> (<?php echo (int) $projet['defi_annee']; ?>)
                        </a>
                    <?php endif; ?>
                </div>
                <h1 class="h2 text-white mb-1"><?php echo e($projet['titre']); ?></h1>
                <div class="small text-muted">
                    Créé le <?php echo formaterDate($projet['date_creation']); ?>
                    <?php if (!empty($projet['porteur_prenom'])): ?>
                        • Porté par <strong class="text-white"><?php echo e($projet['porteur_prenom'] . ' ' . $projet['porteur_nom']); ?></strong>
                    <?php endif; ?>
                </div>
            </div>
            <?php if (!empty($projet['recrute_collaborateurs'])): ?>
                <a href="#rejoindre-equipe" class="btn btn-accent btn-sm rounded-pill px-3">
                    <i class="fas fa-user-plus me-1"></i>Rejoindre l'équipe
                </a>
            <?php endif; ?>
        </div>

        <?php if ($imgCouv): ?>
            <div class="mb-4">
                <img src="<?php echo e($imgCouv); ?>" alt="<?php echo e($projet['titre']); ?>" class="w-100 rounded-3 border border-secondary" style="max-height:360px;object-fit:cover;">
            </div>
        <?php endif; ?>

        <!-- Barre d'avancement du workflow -->
        <div class="mb-4">
            <div class="d-flex justify-content-between small text-secondary mb-1">
                <span>Progression Innovation Lab</span>
                <span class="text-accent text-mono"><?php echo (int) $wfMeta['pct']; ?>% — <?php echo e($wfMeta['label']); ?></span>
            </div>
            <div class="progress bg-dark" style="height:8px;">
                <div class="progress-bar bg-info" role="progressbar" style="width: <?php echo (int) $wfMeta['pct']; ?>%;"></div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-lg-8">
                <?php if (!empty($projet['problematique'])): ?>
                    <div class="mb-4">
                        <h2 class="h5 text-accent"><i class="fas fa-exclamation-circle me-2"></i>Problématique</h2>
                        <p class="text-secondary"><?php echo nl2br(e($projet['problematique'])); ?></p>
                    </div>
                <?php endif; ?>

                <div class="mb-4">
                    <h2 class="h5 text-accent"><i class="fas fa-align-left me-2"></i>Description &amp; Solution</h2>
                    <div class="text-secondary" style="line-height: 1.75;"><?php echo nl2br(e($projet['description'])); ?></div>
                </div>

                <?php if (!empty($projet['objectifs'])): ?>
                    <div class="mb-4">
                        <h2 class="h5 text-accent"><i class="fas fa-bullseye me-2"></i>Objectifs</h2>
                        <p class="text-secondary"><?php echo nl2br(e($projet['objectifs'])); ?></p>
                    </div>
                <?php endif; ?>

                <?php if (!empty($projet['resultats']) || !empty($projet['difficultes']) || !empty($projet['perspectives'])): ?>
                    <div class="row g-3 mb-4">
                        <?php if (!empty($projet['resultats'])): ?>
                        <div class="col-md-4">
                            <div class="p-3 rounded border border-success border-opacity-50 h-100">
                                <h3 class="h6 text-success">Résultats obtenus</h3>
                                <p class="small text-secondary mb-0"><?php echo nl2br(e($projet['resultats'])); ?></p>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($projet['difficultes'])): ?>
                        <div class="col-md-4">
                            <div class="p-3 rounded border border-warning border-opacity-50 h-100">
                                <h3 class="h6 text-warning">Difficultés</h3>
                                <p class="small text-secondary mb-0"><?php echo nl2br(e($projet['difficultes'])); ?></p>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($projet['perspectives'])): ?>
                        <div class="col-md-4">
                            <div class="p-3 rounded border border-info border-opacity-50 h-100">
                                <h3 class="h6 text-info">Perspectives</h3>
                                <p class="small text-secondary mb-0"><?php echo nl2br(e($projet['perspectives'])); ?></p>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <!-- Journal d'étapes & réalisations -->
                <div class="mt-4 pt-3 border-top border-secondary">
                    <h2 class="h5 text-white mb-3"><i class="fas fa-stream text-accent me-2"></i>Étapes de réalisation &amp; Démonstrations</h2>
                    <?php if (empty($etapes_projet)): ?>
                        <p class="small text-secondary">Aucune étape documentée pour le moment.</p>
                    <?php else: ?>
                        <div class="d-flex flex-column gap-3">
                            <?php foreach ($etapes_projet as $et):
                                $tMeta = $types_etapes[$et['type_etape']] ?? $types_etapes['etude'];
                                $etImg = (!empty($et['media_url']) && !preg_match('#^https?://#i', $et['media_url']))
                                    ? cslmdb_url_image_plateforme('projets', $et['media_url'], '') : null;
                            ?>
                            <div class="p-3 rounded border border-secondary border-opacity-50 bg-dark bg-opacity-50">
                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                                    <span class="badge bg-<?php echo e($tMeta['badge']); ?>"><i class="fas <?php echo e($tMeta['icon']); ?> me-1"></i><?php echo e($tMeta['label']); ?></span>
                                    <span class="small text-mono text-accent"><?php echo formaterDate($et['date_etape']); ?></span>
                                </div>
                                <h3 class="h6 text-white mb-1"><?php echo e($et['titre']); ?></h3>
                                <p class="small text-secondary mb-2"><?php echo nl2br(e($et['contenu'])); ?></p>
                                <?php if ($etImg): ?>
                                    <img src="<?php echo e($etImg); ?>" alt="<?php echo e($et['titre']); ?>" class="rounded border mt-1" style="max-height:200px;object-fit:cover;">
                                <?php elseif (!empty($et['media_url'])): ?>
                                    <a href="<?php echo e($et['media_url']); ?>" target="_blank" rel="noopener noreferrer" class="small text-accent text-decoration-none">
                                        <i class="fas fa-external-link-alt me-1"></i>Consulter la ressource / démo
                                    </a>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Colonne latérale : Encadrement, Technologies, Ressources & Équipe -->
            <div class="col-lg-4">
                <div class="p-3 rounded border border-secondary bg-dark bg-opacity-50 mb-4">
                    <h2 class="h6 text-accent text-uppercase mb-3">Fiche Technique</h2>
                    <div class="small text-secondary d-flex flex-column gap-2">
                        <?php if (!empty($projet['encadreur_nom'])): ?>
                            <div><strong class="text-white">Encadreur :</strong> <?php echo e($projet['encadreur_nom']); ?></div>
                        <?php endif; ?>
                        <?php if (!empty($projet['mentors_texte'])): ?>
                            <div><strong class="text-white">Mentors :</strong> <?php echo e($projet['mentors_texte']); ?></div>
                        <?php endif; ?>
                        <?php if (!empty($projet['technologies'])): ?>
                            <div><strong class="text-white">Technologies :</strong> <?php echo e($projet['technologies']); ?></div>
                        <?php endif; ?>
                        <?php if (!empty($projet['calendrier_prevu'])): ?>
                            <div><strong class="text-white">Calendrier :</strong> <?php echo e($projet['calendrier_prevu']); ?></div>
                        <?php endif; ?>
                        <?php if (!empty($projet['competences_recherchees'])): ?>
                            <div><strong class="text-white">Compétences recherchées :</strong> <?php echo e($projet['competences_recherchees']); ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="d-flex flex-column gap-2 mt-3">
                        <?php if (!empty($projet['document_url'])): ?>
                            <a href="<?php echo e($projet['document_url']); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-glass rounded-pill">
                                <i class="fas fa-file-alt me-1"></i>Documentation
                            </a>
                        <?php endif; ?>
                        <?php if (!empty($projet['demo_url'])): ?>
                            <a href="<?php echo e($projet['demo_url']); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-accent rounded-pill">
                                <i class="fas fa-play-circle me-1"></i>Voir la démonstration
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Équipe du projet -->
                <div class="p-3 rounded border border-secondary bg-dark bg-opacity-50 mb-4" id="rejoindre-equipe">
                    <h2 class="h6 text-accent text-uppercase mb-3">Équipe (<?php echo count($equipe_acceptee); ?>)</h2>
                    <?php if (empty($equipe_acceptee)): ?>
                        <p class="small text-muted">Équipe en cours de constitution.</p>
                    <?php else: ?>
                        <div class="d-flex flex-column gap-2 mb-3">
                            <?php foreach ($equipe_acceptee as $eq):
                                $phEq = cslmdb_resoudre_photo_profil('membres', null, $eq['photo'] ?? null, '');
                            ?>
                                <div class="d-flex align-items-center gap-2">
                                    <img src="<?php echo e($phEq); ?>" onerror="this.src='assets/default-avatar.svg'" alt="Membre" class="rounded-circle border" style="width:36px;height:36px;object-fit:cover;object-position:center top;">
                                    <div class="min-w-0">
                                        <div class="small fw-bold text-white text-truncate"><?php echo e($eq['prenom'] . ' ' . $eq['nom']); ?></div>
                                        <div class="small text-accent" style="font-size:0.75rem;"><?php echo e($eq['role_equipe']); ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php if (($projet['statut_validation'] ?? 'valide') === 'valide' && !empty($projet['recrute_collaborateurs'])): ?>
                        <?php if ($membre_connecte_id <= 0): ?>
                            <a href="connexion.php?redirect=<?php echo urlencode('projets.php?id=' . (int) $projet['id']); ?>" class="btn btn-sm btn-accent w-100 rounded-pill">
                                Se connecter pour candidater
                            </a>
                        <?php elseif ($deja_lie !== null): ?>
                            <div class="small text-info text-center">Votre statut sur ce projet : <strong><?php echo e($deja_lie); ?></strong></div>
                        <?php else: ?>
                            <form method="post" action="projets.php?id=<?php echo (int) $projet['id']; ?>" class="border-top border-secondary pt-3 mt-2">
                                <input type="hidden" name="csrf_token" value="<?php echo e($csrf_token); ?>">
                                <input type="hidden" name="projet_id" value="<?php echo (int) $projet['id']; ?>">
                                <div class="mb-2">
                                    <input type="text" name="role_equipe" class="form-control form-control-sm form-control-glass" placeholder="Rôle souhaité (ex: Développeur, Électronique)" required>
                                </div>
                                <div class="mb-2">
                                    <input type="text" name="competences_apportees" class="form-control form-control-sm form-control-glass" placeholder="Vos compétences clés">
                                </div>
                                <div class="mb-2">
                                    <textarea name="motivation" rows="2" class="form-control form-control-sm form-control-glass" placeholder="Pourquoi rejoindre ce projet ?"></textarea>
                                </div>
                                <button type="submit" name="candidater_projet" class="btn btn-sm btn-accent w-100 rounded-pill">
                                    <i class="fas fa-paper-plane me-1"></i>Candidater à l'équipe
                                </button>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Espace de gestion Porteur / Admin -->
        <?php if ($est_porteur_ou_admin): ?>
        <div class="mt-5 pt-4 border-top border-info border-opacity-25">
            <h2 class="h5 text-accent mb-3"><i class="fas fa-tools me-2"></i>Pilotage du projet (Porteur / Administration)</h2>

            <?php if (!empty($candidatures_attente)): ?>
                <div class="p-3 rounded border border-warning border-opacity-50 mb-4">
                    <h3 class="h6 text-warning mb-2">Candidatures en attente (<?php echo count($candidatures_attente); ?>)</h3>
                    <div class="d-flex flex-column gap-2">
                        <?php foreach ($candidatures_attente as $ca): ?>
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 p-2 rounded bg-dark bg-opacity-50">
                                <div class="small">
                                    <strong class="text-white"><?php echo e($ca['prenom'] . ' ' . $ca['nom']); ?></strong> — <span class="text-accent"><?php echo e($ca['role_equipe']); ?></span>
                                    <?php if (!empty($ca['competences_apportees'])): ?> • <?php echo e($ca['competences_apportees']); ?><?php endif; ?>
                                    <?php if (!empty($ca['motivation'])): ?><div class="text-muted"><?php echo e($ca['motivation']); ?></div><?php endif; ?>
                                </div>
                                <div class="d-flex gap-1">
                                    <form method="post" action="projets.php?id=<?php echo (int) $projet['id']; ?>" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?php echo e($csrf_token); ?>">
                                        <input type="hidden" name="projet_id" value="<?php echo (int) $projet['id']; ?>">
                                        <input type="hidden" name="pm_id" value="<?php echo (int) $ca['id']; ?>">
                                        <input type="hidden" name="decision" value="accepte">
                                        <button type="submit" name="decider_candidature" class="btn btn-sm btn-success">Accepter</button>
                                    </form>
                                    <form method="post" action="projets.php?id=<?php echo (int) $projet['id']; ?>" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?php echo e($csrf_token); ?>">
                                        <input type="hidden" name="projet_id" value="<?php echo (int) $projet['id']; ?>">
                                        <input type="hidden" name="pm_id" value="<?php echo (int) $ca['id']; ?>">
                                        <input type="hidden" name="decision" value="refuse">
                                        <button type="submit" name="decider_candidature" class="btn btn-sm btn-outline-danger">Refuser</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="row g-4">
                <div class="col-lg-6">
                    <form method="post" action="projets.php?id=<?php echo (int) $projet['id']; ?>" enctype="multipart/form-data" class="p-3 rounded border border-secondary">
                        <input type="hidden" name="csrf_token" value="<?php echo e($csrf_token); ?>">
                        <input type="hidden" name="projet_id" value="<?php echo (int) $projet['id']; ?>">
                        <h3 class="h6 text-white mb-3">Ajouter une étape / démonstration</h3>
                        <div class="row g-2 mb-2">
                            <div class="col-md-7">
                                <input type="text" name="titre_etape" class="form-control form-control-sm form-control-glass" placeholder="Titre de l'étape *" required>
                            </div>
                            <div class="col-md-5">
                                <select name="type_etape" class="form-select form-select-sm form-control-glass">
                                    <?php foreach ($types_etapes as $kE => $vE): ?>
                                        <option value="<?php echo e($kE); ?>"><?php echo e($vE['label']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="mb-2">
                            <textarea name="contenu_etape" rows="2" class="form-control form-control-sm form-control-glass" placeholder="Détails, avancées ou mesures observées *" required></textarea>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-md-4"><input type="date" name="date_etape" class="form-control form-control-sm form-control-glass" value="<?php echo date('Y-m-d'); ?>"></div>
                            <div class="col-md-4"><input type="url" name="media_url_etape" class="form-control form-control-sm form-control-glass" placeholder="Lien vidéo/doc https://..."></div>
                            <div class="col-md-4"><input type="file" name="media_fichier_etape" class="form-control form-control-sm form-control-glass" accept="image/jpeg,image/png,image/webp"></div>
                        </div>
                        <button type="submit" name="ajouter_etape" class="btn btn-sm btn-accent rounded-pill">Publier l'étape</button>
                    </form>
                </div>

                <div class="col-lg-6">
                    <form method="post" action="projets.php?id=<?php echo (int) $projet['id']; ?>" class="p-3 rounded border border-secondary">
                        <input type="hidden" name="csrf_token" value="<?php echo e($csrf_token); ?>">
                        <input type="hidden" name="projet_id" value="<?php echo (int) $projet['id']; ?>">
                        <h3 class="h6 text-white mb-3">Mettre à jour l'avancement</h3>
                        <div class="mb-2">
                            <label class="form-label small text-accent">Étape du workflow</label>
                            <select name="statut_workflow" class="form-select form-select-sm form-control-glass">
                                <?php foreach ($workflows_liste as $kW => $vW): ?>
                                    <option value="<?php echo e($kW); ?>" <?php echo ($wfCode === $kW) ? 'selected' : ''; ?>><?php echo e($vW['label']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-md-6"><input type="url" name="document_url" class="form-control form-control-sm form-control-glass" placeholder="Lien document" value="<?php echo e($projet['document_url'] ?? ''); ?>"></div>
                            <div class="col-md-6"><input type="url" name="demo_url" class="form-control form-control-sm form-control-glass" placeholder="Lien démo" value="<?php echo e($projet['demo_url'] ?? ''); ?>"></div>
                        </div>
                        <div class="mb-2"><textarea name="resultats" rows="1" class="form-control form-control-sm form-control-glass" placeholder="Résultats obtenus"><?php echo e($projet['resultats'] ?? ''); ?></textarea></div>
                        <div class="mb-2"><textarea name="difficultes" rows="1" class="form-control form-control-sm form-control-glass" placeholder="Difficultés rencontrées"><?php echo e($projet['difficultes'] ?? ''); ?></textarea></div>
                        <div class="mb-2"><textarea name="perspectives" rows="1" class="form-control form-control-sm form-control-glass" placeholder="Perspectives d'amélioration"><?php echo e($projet['perspectives'] ?? ''); ?></textarea></div>
                        <div class="d-flex justify-content-between align-items-center">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="recrute_collaborateurs" id="pj_recrute" value="1" <?php echo !empty($projet['recrute_collaborateurs']) ? 'checked' : ''; ?>>
                                <label class="form-check-label small" for="pj_recrute">Ouvert aux candidatures</label>
                            </div>
                            <button type="submit" name="maj_suivi_projet" class="btn btn-sm btn-glass rounded-pill">Enregistrer</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <div class="text-center mt-4">
        <a href="projets.php" class="btn btn-glass rounded-pill px-4"><i class="fas fa-arrow-left me-2"></i>Retour à l'Innovation Lab</a>
    </div>
<?php endif; ?>
</div>

<?php if ($mode === 'liste' && $membre_connecte_id > 0): ?>
<!-- Modale Proposer une idée de projet -->
<div class="modal fade" id="modalProposerIdee" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content bg-dark text-white border border-info border-opacity-50">
            <form method="post" action="projets.php" enctype="multipart/form-data">
                <div class="modal-header border-secondary">
                    <h5 class="modal-title"><i class="fas fa-lightbulb text-accent me-2"></i>Proposer une idée dans l'Innovation Lab</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo e($csrf_token); ?>">
                    <div class="row g-3">
                        <div class="col-md-7">
                            <label class="form-label text-accent small fw-bold">Nom du projet / idée *</label>
                            <input type="text" name="titre" class="form-control form-control-glass" maxlength="100" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label text-accent small fw-bold">Domaine scientifique *</label>
                            <select name="domaine" class="form-select form-control-glass" required>
                                <option value="">Choisir...</option>
                                <?php foreach ($domaines_liste as $dom): ?>
                                    <option value="<?php echo e($dom); ?>"><?php echo e($dom); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label text-accent small fw-bold">Problème à résoudre *</label>
                            <textarea name="problematique" rows="2" class="form-control form-control-glass" placeholder="Quel problème concret à Nioro du Rip ou au Sénégal voulez-vous résoudre ?" required></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label text-accent small fw-bold">Description de la solution proposée *</label>
                            <textarea name="description" rows="3" class="form-control form-control-glass" required></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-accent small fw-bold">Objectifs</label>
                            <textarea name="objectifs" rows="2" class="form-control form-control-glass"></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-accent small fw-bold">Technologies / Outils prévus</label>
                            <input type="text" name="technologies" class="form-control form-control-glass" placeholder="Ex: Arduino, Python, capteurs sol...">
                            <label class="form-label text-accent small fw-bold mt-2">Calendrier prévisionnel</label>
                            <input type="text" name="calendrier_prevu" class="form-control form-control-glass" placeholder="Ex: 3 mois (prototype en avril)">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-accent small fw-bold">Compétences / Collaborateurs recherchés</label>
                            <input type="text" name="competences_recherchees" class="form-control form-control-glass" placeholder="Ex: Électronique, Design, Biologie">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-accent small fw-bold">Rattacher à un Défi des 12 problèmes (optionnel)</label>
                            <select name="defi_senegal_id" class="form-select form-control-glass">
                                <option value="">Projet libre Innovation Lab</option>
                                <?php foreach ($defis_ouverts as $do): ?>
                                    <option value="<?php echo (int) $do['id']; ?>">#<?php echo (int) $do['numero_defi']; ?> (<?php echo (int) $do['annee']; ?>) — <?php echo e($do['titre']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-accent small fw-bold">Image / schéma d'illustration (max 4 Mo)</label>
                            <input type="file" name="image_couverture" class="form-control form-control-glass" accept="image/jpeg,image/png,image/webp">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-accent small fw-bold">Lien cahier des charges / dossier (optionnel)</label>
                            <input type="url" name="document_url" class="form-control form-control-glass" placeholder="https://...">
                        </div>
                        <div class="col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="recrute_collaborateurs" id="new_recrute" value="1" checked>
                                <label class="form-check-label small" for="new_recrute">Je recherche des binômes / coéquipiers pour construire ce projet</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-secondary">
                    <button type="button" class="btn btn-glass" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" name="soumettre_idee" class="btn btn-accent rounded-pill px-4"><i class="fas fa-paper-plane me-2"></i>Soumettre l'idée</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>
