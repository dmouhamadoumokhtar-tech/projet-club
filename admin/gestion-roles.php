<?php
/**
 * Administration avancée : Rôles RBAC, Validation des Compétences, Rapports annuels & Journal d'audit
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
session_start();

if (!estAdmin() || (!cslmdb_a_permission('roles') && !cslmdb_a_permission('audit') && !cslmdb_a_permission('membres'))) {
    cslmdb_exiger_permission('roles');
}

$peut_gerer_roles = cslmdb_a_permission('roles');
$peut_gerer_comp  = cslmdb_a_permission('membres') || $peut_gerer_roles;
$peut_voir_audit  = cslmdb_a_permission('audit') || $peut_gerer_roles;
$admin_courant_id = (int) ($_SESSION['admin_id'] ?? 0);
$roles_labels     = cslmdb_roles_admin_labels();

$tab_demande = (string) ($_GET['tab'] ?? $_POST['tab'] ?? 'admins');
$active_tab = in_array($tab_demande, ['admins', 'competences', 'rapports', 'audit'], true) ? $tab_demande : 'admins';
if ($active_tab === 'admins' && !$peut_gerer_roles) {
    $active_tab = $peut_gerer_comp ? 'competences' : 'audit';
}

$audit_q = trim((string) ($_GET['audit_q'] ?? ''));

function cslmdb_roles_url($tab = 'admins', $audit_q = '') {
    $params = ['tab' => in_array($tab, ['admins', 'competences', 'rapports', 'audit'], true) ? $tab : 'admins'];
    if ($audit_q !== '') {
        $params['audit_q'] = $audit_q;
    }
    return 'gestion-roles.php?' . http_build_query($params);
}

// Traitement POST sécurisé CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ret_tab = (string) ($_POST['tab'] ?? $active_tab);
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger(cslmdb_roles_url($ret_tab));
    }

    $action = (string) ($_POST['action'] ?? '');

    // 1. Créer un compte administrateur
    if ($action === 'creer_admin' && $peut_gerer_roles) {
        $ret_tab = 'admins';
        $nom    = nettoyer($_POST['nom'] ?? '');
        $prenom = nettoyer($_POST['prenom'] ?? '');
        $email  = nettoyer($_POST['email'] ?? '');
        $mdp    = (string) ($_POST['mot_de_passe'] ?? '');
        $role   = isset($roles_labels[$_POST['role_admin'] ?? '']) ? $_POST['role_admin'] : 'administrateur';
        $comm   = (isset($_POST['commission_id']) && ctype_digit((string) $_POST['commission_id']) && (int) $_POST['commission_id'] > 0)
            ? (int) $_POST['commission_id'] : null;

        if ($nom === '' || $prenom === '' || !estEmailValide($email) || strlen($mdp) < 8) {
            $_SESSION['message'] = "Nom, prénom, e-mail valide et mot de passe (min. 8 caractères) sont obligatoires.";
            $_SESSION['type_message'] = "error";
        } else {
            try {
                $stmtDup = $mysqli->prepare("SELECT id FROM admins WHERE LOWER(email) = LOWER(?) LIMIT 1");
                $stmtDup->bind_param("s", $email);
                $stmtDup->execute();
                $existe = $stmtDup->get_result()->num_rows > 0;
                $stmtDup->close();

                if ($existe) {
                    $_SESSION['message'] = "Un administrateur utilise déjà cette adresse e-mail.";
                    $_SESSION['type_message'] = "error";
                } else {
                    $hash = password_hash($mdp, PASSWORD_DEFAULT);
                    $stmtIn = $mysqli->prepare("
                        INSERT INTO admins (nom, prenom, email, mot_de_passe, role_admin, commission_id, actif, date_creation)
                        VALUES (?, ?, ?, ?, ?, ?, 1, NOW())
                    ");
                    $stmtIn->bind_param("sssssi", $nom, $prenom, $email, $hash, $role, $comm);
                    $stmtIn->execute();
                    $newId = (int) $stmtIn->insert_id;
                    $stmtIn->close();
                    cslmdb_log_audit($mysqli, 'admin_creer', 'admins', $newId, "$prenom $nom ($role)");
                    $_SESSION['message'] = "Administrateur <strong>" . e($prenom . ' ' . $nom) . "</strong> créé avec le rôle <strong>" . e($roles_labels[$role]) . "</strong>.";
                    $_SESSION['type_message'] = "success";
                }
            } catch (Throwable $e) {
                error_log('CSLMDB creer_admin error: ' . $e->getMessage());
                $_SESSION['message'] = "Erreur lors de la création de l'administrateur.";
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'maj_admin' && $peut_gerer_roles) {
        $ret_tab = 'admins';
        $aid   = (int) ($_POST['admin_id'] ?? 0);
        $role  = isset($roles_labels[$_POST['role_admin'] ?? '']) ? $_POST['role_admin'] : '';
        $comm  = (isset($_POST['commission_id']) && ctype_digit((string) $_POST['commission_id']) && (int) $_POST['commission_id'] > 0)
            ? (int) $_POST['commission_id'] : null;
        $actif = isset($_POST['actif']) ? 1 : 0;
        $nouv_mdp = (string) ($_POST['nouveau_mdp'] ?? '');

        if ($aid <= 0 || $role === '') {
            $_SESSION['message'] = "Paramètres invalides.";
            $_SESSION['type_message'] = "error";
        } elseif ($aid === $admin_courant_id && $actif === 0) {
            $_SESSION['message'] = "Vous ne pouvez pas désactiver votre propre compte en cours de session.";
            $_SESSION['type_message'] = "error";
        } else {
            try {
                $stmtUp = $mysqli->prepare("UPDATE admins SET role_admin = ?, commission_id = ?, actif = ? WHERE id = ?");
                $stmtUp->bind_param("siii", $role, $comm, $actif, $aid);
                $stmtUp->execute();
                $stmtUp->close();

                if ($nouv_mdp !== '') {
                    if (strlen($nouv_mdp) < 8) {
                        $_SESSION['message'] = "Rôle mis à jour, mais le nouveau mot de passe a été ignoré (minimum 8 caractères).";
                        $_SESSION['type_message'] = "warning";
                    } else {
                        $hash = password_hash($nouv_mdp, PASSWORD_DEFAULT);
                        $stmtPw = $mysqli->prepare("UPDATE admins SET mot_de_passe = ? WHERE id = ?");
                        $stmtPw->bind_param("si", $hash, $aid);
                        $stmtPw->execute();
                        $stmtPw->close();
                        $_SESSION['message'] = "Compte administrateur et mot de passe mis à jour.";
                        $_SESSION['type_message'] = "success";
                    }
                } else {
                    $_SESSION['message'] = "Droits de l'administrateur mis à jour.";
                    $_SESSION['type_message'] = "success";
                }
                cslmdb_log_audit($mysqli, 'admin_role_maj', 'admins', $aid, "role=$role actif=$actif");
            } catch (Throwable $e) {
                error_log('CSLMDB maj_admin error: ' . $e->getMessage());
                $_SESSION['message'] = "Erreur lors de la mise à jour du compte administrateur.";
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'statut_competence' && $peut_gerer_comp) {
        $ret_tab = 'competences';
        $cid = (int) ($_POST['comp_id'] ?? 0);
        $st  = in_array($_POST['statut'] ?? '', ['valide', 'refuse', 'en_attente'], true) ? $_POST['statut'] : '';
        if ($cid > 0 && $st !== '') {
            try {
                $stmtSel = $mysqli->prepare("SELECT membre_id, domaine, competence FROM membre_competences WHERE id = ? LIMIT 1");
                $stmtSel->bind_param("i", $cid);
                $stmtSel->execute();
                $rowC = $stmtSel->get_result()->fetch_assoc();
                $stmtSel->close();

                if ($rowC) {
                    $val_dt = ($st === 'valide') ? date('Y-m-d H:i:s') : null;
                    $stmtUp = $mysqli->prepare("UPDATE membre_competences SET statut_validation = ?, valide_par_admin_id = ?, validated_at = ? WHERE id = ?");
                    $stmtUp->bind_param("sisi", $st, $admin_courant_id, $val_dt, $cid);
                    $stmtUp->execute();
                    $stmtUp->close();

                    $lbl = ($st === 'valide') ? 'validée' : (($st === 'refuse') ? 'refusée' : 'placée en attente');
                    cslmdb_log_audit($mysqli, 'competence_' . $st, 'membre_competences', $cid, $rowC['domaine'] . ' - ' . $rowC['competence']);
                    cslmdb_notifier(
                        $mysqli,
                        'membre',
                        (int) $rowC['membre_id'],
                        'competence',
                        'Compétence ' . $lbl,
                        'Votre compétence "' . $rowC['competence'] . '" (' . $rowC['domaine'] . ') a été ' . $lbl . ' par l\'administration.',
                        'mon-espace.php?tab=competences'
                    );
                    $_SESSION['message'] = "Compétence « " . e($rowC['competence']) . " » $lbl.";
                    $_SESSION['type_message'] = "success";
                }
            } catch (Throwable $e) {
                error_log('CSLMDB statut_competence error: ' . $e->getMessage());
                $_SESSION['message'] = "Impossible de mettre à jour cette compétence.";
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'ajouter_rapport' && $peut_gerer_roles) {
        $ret_tab = 'rapports';
        $annee  = nettoyer($_POST['annee_academique'] ?? '');
        $titre  = nettoyer($_POST['titre'] ?? '');
        $resume = trim((string) ($_POST['resume'] ?? ''));
        $url    = trim((string) ($_POST['fichier_url'] ?? ''));
        $publie = isset($_POST['publie']) ? 1 : 0;

        if ($annee === '' || $titre === '') {
            $_SESSION['message'] = "Année académique et titre sont obligatoires pour le rapport annuel.";
            $_SESSION['type_message'] = "error";
        } elseif ($url !== '' && !preg_match('#^https?://#i', $url)) {
            $_SESSION['message'] = "Le lien du document doit commencer par http:// ou https://.";
            $_SESSION['type_message'] = "error";
        } else {
            try {
                $urlBdd = ($url !== '') ? $url : null;
                $stmtR = $mysqli->prepare("INSERT INTO rapports_annuels (annee_academique, titre, resume, fichier_url, publie) VALUES (?, ?, ?, ?, ?)");
                $stmtR->bind_param("ssssi", $annee, $titre, $resume, $urlBdd, $publie);
                $stmtR->execute();
                $rid = (int) $stmtR->insert_id;
                $stmtR->close();
                cslmdb_log_audit($mysqli, 'rapport_creer', 'rapports_annuels', $rid, "$annee - $titre");
                $_SESSION['message'] = "Rapport annuel ajouté.";
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB ajouter_rapport error: ' . $e->getMessage());
                $_SESSION['message'] = "Erreur lors de l'ajout du rapport annuel.";
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'supprimer_rapport' && $peut_gerer_roles) {
        $ret_tab = 'rapports';
        $rid = (int) ($_POST['id'] ?? 0);
        if ($rid > 0) {
            try {
                $stmtD = $mysqli->prepare("DELETE FROM rapports_annuels WHERE id = ?");
                $stmtD->bind_param("i", $rid);
                $stmtD->execute();
                $stmtD->close();
                cslmdb_log_audit($mysqli, 'rapport_supprimer', 'rapports_annuels', $rid, '');
                $_SESSION['message'] = "Rapport annuel supprimé.";
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB supprimer_rapport error: ' . $e->getMessage());
            }
        }
    }

    rediriger(cslmdb_roles_url($ret_tab, $audit_q));
}

// Charger les données pour les onglets
$admins_liste = [];
$commissions_liste = [];
$competences_liste = [];
$rapports_liste = [];
$audits_liste = [];

try {
    if ($resC = $mysqli->query("SELECT id, nom FROM commissions WHERE actif = 1 ORDER BY nom ASC")) {
        $commissions_liste = $resC->fetch_all(MYSQLI_ASSOC);
    }
    if ($peut_gerer_roles) {
        if ($resA = $mysqli->query("SELECT a.*, c.nom AS commission_nom FROM admins a LEFT JOIN commissions c ON c.id = a.commission_id ORDER BY a.id ASC")) {
            $admins_liste = $resA->fetch_all(MYSQLI_ASSOC);
        }
        if ($resR = $mysqli->query("SELECT * FROM rapports_annuels ORDER BY annee_academique DESC, id DESC")) {
            $rapports_liste = $resR->fetch_all(MYSQLI_ASSOC);
        }
    }
    if ($peut_gerer_comp) {
        $sqlMC = "
            SELECT mc.*, m.prenom, m.nom, m.profile_type
            FROM membre_competences mc
            INNER JOIN membres m ON m.id = mc.membre_id
            ORDER BY FIELD(mc.statut_validation, 'en_attente', 'valide', 'refuse'), mc.created_at DESC
            LIMIT 200
        ";
        if ($resMC = $mysqli->query($sqlMC)) {
            $competences_liste = $resMC->fetch_all(MYSQLI_ASSOC);
        }
    }
    if ($peut_voir_audit) {
        if ($audit_q !== '') {
            $like = '%' . $audit_q . '%';
            $stmtAu = $mysqli->prepare("SELECT * FROM audit_logs WHERE action LIKE ? OR entity_type LIKE ? OR COALESCE(details,'') LIKE ? ORDER BY created_at DESC LIMIT 100");
            $stmtAu->bind_param("sss", $like, $like, $like);
            $stmtAu->execute();
            $audits_liste = $stmtAu->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmtAu->close();
        } else {
            if ($resAu = $mysqli->query("SELECT * FROM audit_logs ORDER BY created_at DESC LIMIT 100")) {
                $audits_liste = $resAu->fetch_all(MYSQLI_ASSOC);
            }
        }
    }
} catch (Throwable $e) {
    error_log('CSLMDB gestion-roles load error: ' . $e->getMessage());
}

$nb_comp_attente = 0;
foreach ($competences_liste as $cl) {
    if ($cl['statut_validation'] === 'en_attente') {
        $nb_comp_attente++;
    }
}
$niveaux_labels = cslmdb_niveaux_competence();
$titre_page = "Rôles, Compétences & Audit";
require_once '../includes/header.php';
?>

<div class="container-fluid py-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div>
            <h1 class="h2 mb-1"><i class="fas fa-user-shield text-primary me-2"></i>Gouvernance, Rôles &amp; Audit</h1>
            <p class="text-muted mb-0">Gestion des droits RBAC (moindre privilège), validation des compétences, rapports annuels et traçabilité.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($peut_gerer_roles): ?>
                <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modalNouvelAdmin">
                    <i class="fas fa-user-plus me-1"></i> Nouvel administrateur
                </button>
            <?php endif; ?>
            <a href="index.php" class="btn btn-outline-secondary"><i class="fas fa-arrow-left me-1"></i> Tableau de bord</a>
        </div>
    </div>

    <div class="card shadow-sm border-0">
        <div class="card-header bg-white">
            <ul class="nav nav-tabs card-header-tabs" role="tablist">
                <?php if ($peut_gerer_roles): ?>
                    <li class="nav-item"><a class="nav-link <?php echo $active_tab === 'admins' ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(cslmdb_roles_url('admins')); ?>"><i class="fas fa-users-cog me-1"></i> Rôles RBAC (<?php echo count($admins_liste); ?>)</a></li>
                <?php endif; ?>
                <?php if ($peut_gerer_comp): ?>
                    <li class="nav-item"><a class="nav-link <?php echo $active_tab === 'competences' ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(cslmdb_roles_url('competences')); ?>"><i class="fas fa-award me-1"></i> Compétences <?php if ($nb_comp_attente > 0): ?><span class="badge bg-warning text-dark ms-1"><?php echo $nb_comp_attente; ?></span><?php endif; ?></a></li>
                <?php endif; ?>
                <?php if ($peut_gerer_roles): ?>
                    <li class="nav-item"><a class="nav-link <?php echo $active_tab === 'rapports' ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(cslmdb_roles_url('rapports')); ?>"><i class="fas fa-file-alt me-1"></i> Rapports annuels (<?php echo count($rapports_liste); ?>)</a></li>
                <?php endif; ?>
                <?php if ($peut_voir_audit): ?>
                    <li class="nav-item"><a class="nav-link <?php echo $active_tab === 'audit' ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(cslmdb_roles_url('audit', $audit_q)); ?>"><i class="fas fa-clipboard-list me-1"></i> Journal d'audit</a></li>
                <?php endif; ?>
            </ul>
        </div>
        <div class="card-body">
            <?php if ($active_tab === 'admins' && $peut_gerer_roles): ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Compte</th>
                                <th>Rôle RBAC</th>
                                <th>Pôle / Commission</th>
                                <th>Statut</th>
                                <th>Nouveau mot de passe (optionnel)</th>
                                <th>Enregistrer</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($admins_liste as $adm):
                                $aid = (int) $adm['id'];
                                $rAct = (string) ($adm['role_admin'] ?? 'super_admin');
                            ?>
                            <tr>
                                <form method="post" action="gestion-roles.php?tab=admins">
                                    <?php echo cslmdb_csrf_input(); ?>
                                    <input type="hidden" name="action" value="maj_admin">
                                    <input type="hidden" name="tab" value="admins">
                                    <input type="hidden" name="admin_id" value="<?php echo $aid; ?>">
                                    <td>
                                        <div class="fw-bold"><?php echo htmlspecialchars($adm['prenom'] . ' ' . $adm['nom']); ?> <?php if ($aid === $admin_courant_id): ?><span class="badge bg-info text-dark">Vous</span><?php endif; ?></div>
                                        <small class="text-muted"><?php echo htmlspecialchars($adm['email']); ?></small>
                                    </td>
                                    <td>
                                        <select name="role_admin" class="form-select form-select-sm">
                                            <?php foreach ($roles_labels as $rCode => $rNom): ?>
                                                <option value="<?php echo htmlspecialchars($rCode); ?>" <?php echo ($rAct === $rCode) ? 'selected' : ''; ?>><?php echo htmlspecialchars($rNom); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td>
                                        <select name="commission_id" class="form-select form-select-sm">
                                            <option value="">Aucune</option>
                                            <?php foreach ($commissions_liste as $co): ?>
                                                <option value="<?php echo (int) $co['id']; ?>" <?php echo ((int) ($adm['commission_id'] ?? 0) === (int) $co['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($co['nom']); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td>
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" name="actif" value="1" <?php echo ((int) ($adm['actif'] ?? 1) === 1) ? 'checked' : ''; ?> <?php echo ($aid === $admin_courant_id) ? 'onclick="return false;"' : ''; ?>>
                                            <label class="form-check-label small"><?php echo ((int) ($adm['actif'] ?? 1) === 1) ? 'Actif' : 'Désactivé'; ?></label>
                                        </div>
                                    </td>
                                    <td>
                                        <input type="password" name="nouveau_mdp" class="form-control form-control-sm" placeholder="Min. 8 car.">
                                    </td>
                                    <td>
                                        <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-save"></i></button>
                                    </td>
                                </form>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php elseif ($active_tab === 'competences' && $peut_gerer_comp): ?>
                <?php if (empty($competences_liste)): ?>
                    <div class="alert alert-info mb-0">Aucune compétence déclarée par les membres pour le moment.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Membre</th>
                                    <th>Domaine</th>
                                    <th>Compétence &amp; Niveau</th>
                                    <th>Mentorat</th>
                                    <th>Statut</th>
                                    <th>Décision</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($competences_liste as $mc):
                                    $st = $mc['statut_validation'];
                                    $stBadge = ($st === 'valide') ? 'bg-success' : (($st === 'refuse') ? 'bg-danger' : 'bg-warning text-dark');
                                ?>
                                <tr>
                                    <td class="fw-semibold"><?php echo htmlspecialchars($mc['prenom'] . ' ' . $mc['nom']); ?></td>
                                    <td><span class="badge bg-dark"><?php echo htmlspecialchars($mc['domaine']); ?></span></td>
                                    <td>
                                        <div class="fw-bold"><?php echo htmlspecialchars($mc['competence']); ?></div>
                                        <small class="text-muted">Niveau : <?php echo htmlspecialchars($niveaux_labels[$mc['niveau']] ?? $mc['niveau']); ?></small>
                                    </td>
                                    <td><?php echo !empty($mc['peut_mentorer']) ? '<span class="badge bg-info text-dark">Souhaite mentorer</span>' : '<span class="text-muted small">—</span>'; ?></td>
                                    <td><span class="badge <?php echo $stBadge; ?>"><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $st))); ?></span></td>
                                    <td>
                                        <div class="btn-group btn-group-sm">
                                            <?php if ($st !== 'valide'): ?>
                                            <form method="post" action="gestion-roles.php?tab=competences" class="d-inline">
                                                <?php echo cslmdb_csrf_input(); ?>
                                                <input type="hidden" name="action" value="statut_competence">
                                                <input type="hidden" name="tab" value="competences">
                                                <input type="hidden" name="comp_id" value="<?php echo (int) $mc['id']; ?>">
                                                <input type="hidden" name="statut" value="valide">
                                                <button type="submit" class="btn btn-success" title="Valider"><i class="fas fa-check"></i></button>
                                            </form>
                                            <?php endif; ?>
                                            <?php if ($st !== 'refuse'): ?>
                                            <form method="post" action="gestion-roles.php?tab=competences" class="d-inline">
                                                <?php echo cslmdb_csrf_input(); ?>
                                                <input type="hidden" name="action" value="statut_competence">
                                                <input type="hidden" name="tab" value="competences">
                                                <input type="hidden" name="comp_id" value="<?php echo (int) $mc['id']; ?>">
                                                <input type="hidden" name="statut" value="refuse">
                                                <button type="submit" class="btn btn-outline-danger" title="Refuser"><i class="fas fa-times"></i></button>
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
            <?php elseif ($active_tab === 'rapports' && $peut_gerer_roles): ?>
                <div class="row g-4">
                    <div class="col-lg-5">
                        <form method="post" action="gestion-roles.php?tab=rapports" class="p-3 bg-light rounded border">
                            <?php echo cslmdb_csrf_input(); ?>
                            <input type="hidden" name="action" value="ajouter_rapport">
                            <input type="hidden" name="tab" value="rapports">
                            <h2 class="h6 fw-bold mb-3">Publier un rapport annuel vérifié</h2>
                            <div class="mb-2">
                                <label class="form-label small fw-bold">Année académique *</label>
                                <input type="text" name="annee_academique" class="form-control form-control-sm" placeholder="Ex: 2025-2026" required>
                            </div>
                            <div class="mb-2">
                                <label class="form-label small fw-bold">Titre du rapport *</label>
                                <input type="text" name="titre" class="form-control form-control-sm" placeholder="Bilan annuel d'activités CSLMDB" required>
                            </div>
                            <div class="mb-2">
                                <label class="form-label small fw-bold">Résumé</label>
                                <textarea name="resume" rows="3" class="form-control form-control-sm"></textarea>
                            </div>
                            <div class="mb-2">
                                <label class="form-label small fw-bold">Lien du document (PDF / Drive)</label>
                                <input type="url" name="fichier_url" class="form-control form-control-sm" placeholder="https://...">
                            </div>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" name="publie" id="rap_publie" value="1" checked>
                                <label class="form-check-label small" for="rap_publie">Publier sur la page À propos</label>
                            </div>
                            <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-plus me-1"></i> Enregistrer le rapport</button>
                        </form>
                    </div>
                    <div class="col-lg-7">
                        <?php if (empty($rapports_liste)): ?>
                            <div class="alert alert-info mb-0">Aucun rapport annuel enregistré.</div>
                        <?php else: ?>
                            <div class="list-group">
                                <?php foreach ($rapports_liste as $rap): ?>
                                    <div class="list-group-item d-flex justify-content-between align-items-start gap-2">
                                        <div>
                                            <span class="badge bg-primary me-1"><?php echo htmlspecialchars($rap['annee_academique']); ?></span>
                                            <span class="fw-bold"><?php echo htmlspecialchars($rap['titre']); ?></span>
                                            <?php if (!empty($rap['resume'])): ?>
                                                <div class="small text-muted mt-1"><?php echo htmlspecialchars($rap['resume']); ?></div>
                                            <?php endif; ?>
                                        </div>
                                        <form method="post" action="gestion-roles.php?tab=rapports" onsubmit="return confirm('Supprimer ce rapport ?');">
                                            <?php echo cslmdb_csrf_input(); ?>
                                            <input type="hidden" name="action" value="supprimer_rapport">
                                            <input type="hidden" name="tab" value="rapports">
                                            <input type="hidden" name="id" value="<?php echo (int) $rap['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
                                        </form>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <form method="get" action="gestion-roles.php" class="d-flex gap-2 mb-3" style="max-width:420px;">
                    <input type="hidden" name="tab" value="audit">
                    <input type="text" name="audit_q" class="form-control form-control-sm" value="<?php echo htmlspecialchars($audit_q); ?>" placeholder="Filtrer par action, table ou détail...">
                    <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-search"></i></button>
                </form>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Date</th>
                                <th>Acteur</th>
                                <th>Action</th>
                                <th>Entité</th>
                                <th>Détails</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($audits_liste as $aud): ?>
                            <tr>
                                <td class="small text-muted"><?php echo htmlspecialchars($aud['created_at']); ?></td>
                                <td class="small"><?php echo htmlspecialchars($aud['actor_type'] . ($aud['actor_id'] ? ' #' . (int) $aud['actor_id'] : '')); ?></td>
                                <td><span class="badge bg-dark font-monospace"><?php echo htmlspecialchars($aud['action']); ?></span></td>
                                <td class="small"><?php echo htmlspecialchars($aud['entity_type'] . ($aud['entity_id'] ? ' #' . (int) $aud['entity_id'] : '')); ?></td>
                                <td class="small text-muted"><?php echo htmlspecialchars(mb_strimwidth((string) ($aud['details'] ?? ''), 0, 120, '...')); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($peut_gerer_roles): ?>
<div class="modal fade" id="modalNouvelAdmin" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content text-dark">
            <form method="post" action="gestion-roles.php?tab=admins">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title"><i class="fas fa-user-plus me-2"></i>Créer un compte administrateur</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <?php echo cslmdb_csrf_input(); ?>
                    <input type="hidden" name="action" value="creer_admin">
                    <input type="hidden" name="tab" value="admins">
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">Prénom *</label>
                            <input type="text" name="prenom" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">Nom *</label>
                            <input type="text" name="nom" class="form-control" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold small">E-mail *</label>
                            <input type="email" name="email" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">Rôle RBAC *</label>
                            <select name="role_admin" class="form-select">
                                <?php foreach ($roles_labels as $rCode => $rNom): ?>
                                    <option value="<?php echo htmlspecialchars($rCode); ?>"><?php echo htmlspecialchars($rNom); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">Commission / Pôle (optionnel)</label>
                            <select name="commission_id" class="form-select">
                                <option value="">Aucune</option>
                                <?php foreach ($commissions_liste as $co): ?>
                                    <option value="<?php echo (int) $co['id']; ?>"><?php echo htmlspecialchars($co['nom']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold small">Mot de passe (min. 8 caractères) *</label>
                            <input type="password" name="mot_de_passe" class="form-control" minlength="8" required>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-primary">Créer le compte</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php require_once '../includes/footer.php'; ?>
