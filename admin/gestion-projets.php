<?php
/**
 * Administration Innovation Lab & Projets (Admin) — CSLMDB
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
session_start();

cslmdb_exiger_permission('projets');

$workflows = cslmdb_workflow_projet_labels();
$active_tab = (isset($_GET['tab']) && in_array($_GET['tab'], ['attente', 'valides', 'refuses'], true)) ? $_GET['tab'] : 'valides';

// Traitement POST sécurisé CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ret_tab = (string) ($_POST['tab'] ?? $active_tab);
    if (!in_array($ret_tab, ['attente', 'valides', 'refuses'], true)) {
        $ret_tab = 'valides';
    }

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger('gestion-projets.php?tab=' . urlencode($ret_tab));
    }

    $action = (string) ($_POST['action'] ?? '');
    $id     = isset($_POST['id']) ? (int) $_POST['id'] : 0;

    if ($id > 0) {
        try {
            $stmtCur = $mysqli->prepare("SELECT id, titre, porteur_membre_id, image_couverture FROM projets WHERE id = ? LIMIT 1");
            $stmtCur->bind_param("i", $id);
            $stmtCur->execute();
            $curP = $stmtCur->get_result()->fetch_assoc();
            $stmtCur->close();

            if ($curP) {
                if ($action === 'valider') {
                    $stmtUp = $mysqli->prepare("UPDATE projets SET statut_validation = 'valide' WHERE id = ?");
                    $stmtUp->bind_param("i", $id);
                    $stmtUp->execute();
                    $stmtUp->close();
                    cslmdb_log_audit($mysqli, 'projet_valider', 'projets', $id, $curP['titre']);
                    if (!empty($curP['porteur_membre_id'])) {
                        cslmdb_notifier($mysqli, 'membre', (int) $curP['porteur_membre_id'], 'projet', 'Projet validé dans l\'Innovation Lab', "Votre projet \"" . $curP['titre'] . "\" a été validé et publié dans l'Innovation Lab.", 'projets.php?id=' . $id);
                    }
                    $_SESSION['message'] = "Projet validé et publié.";
                    $_SESSION['type_message'] = "success";
                } elseif ($action === 'refuser') {
                    $stmtUp = $mysqli->prepare("UPDATE projets SET statut_validation = 'refuse' WHERE id = ?");
                    $stmtUp->bind_param("i", $id);
                    $stmtUp->execute();
                    $stmtUp->close();
                    cslmdb_log_audit($mysqli, 'projet_refuser', 'projets', $id, $curP['titre']);
                    if (!empty($curP['porteur_membre_id'])) {
                        cslmdb_notifier($mysqli, 'membre', (int) $curP['porteur_membre_id'], 'projet', 'Idée de projet non retenue', "Votre proposition \"" . $curP['titre'] . "\" n'a pas été retenue pour publication.", 'projets.php?id=' . $id);
                    }
                    $_SESSION['message'] = "Projet refusé / retiré de la publication.";
                    $_SESSION['type_message'] = "warning";
                } elseif ($action === 'changer_workflow') {
                    $wf = array_key_exists($_POST['statut_workflow'] ?? '', $workflows) ? $_POST['statut_workflow'] : '';
                    if ($wf !== '') {
                        $stmtUp = $mysqli->prepare("UPDATE projets SET statut_workflow = ? WHERE id = ?");
                        $stmtUp->bind_param("si", $wf, $id);
                        $stmtUp->execute();
                        $stmtUp->close();
                        cslmdb_log_audit($mysqli, 'projet_workflow', 'projets', $id, $wf);
                        $_SESSION['message'] = "Étape workflow mise à jour : " . e($workflows[$wf]['label']) . ".";
                        $_SESSION['type_message'] = "success";
                    }
                } elseif ($action === 'toggle_vedette') {
                    $stmtUp = $mysqli->prepare("UPDATE projets SET mis_en_avant = 1 - mis_en_avant WHERE id = ?");
                    $stmtUp->bind_param("i", $id);
                    $stmtUp->execute();
                    $stmtUp->close();
                    cslmdb_log_audit($mysqli, 'projet_toggle_vedette', 'projets', $id, '');
                    $_SESSION['message'] = "Mise en avant du projet actualisée.";
                    $_SESSION['type_message'] = "success";
                } elseif ($action === 'toggle_preuve_test') {
                    $stmtUp = $mysqli->prepare("UPDATE projets SET preuve_test_verifiee = 1 - preuve_test_verifiee WHERE id = ?");
                    $stmtUp->bind_param("i", $id);
                    $stmtUp->execute();
                    $stmtUp->close();
                    cslmdb_log_audit($mysqli, 'projet_toggle_preuve', 'projets', $id, '');
                    $_SESSION['message'] = "Badge « Preuve de test vérifiée » mis à jour.";
                    $_SESSION['type_message'] = "success";
                } elseif ($action === 'supprimer') {
                    $mysqli->query("DELETE FROM projet_membres WHERE projet_id = " . $id);
                    $mysqli->query("DELETE FROM projet_etapes WHERE projet_id = " . $id);
                    $stmt = $mysqli->prepare("DELETE FROM projets WHERE id = ?");
                    $stmt->bind_param("i", $id);
                    $stmt->execute();
                    $stmt->close();

                    if (!empty($curP['image_couverture'])) {
                        supprimer_media('../uploads/projets/' . basename($curP['image_couverture']), $curP['image_couverture']);
                    }

                    cslmdb_log_audit($mysqli, 'projet_supprimer', 'projets', $id, $curP['titre']);
                    $_SESSION['message'] = "Le projet a été supprimé avec succès.";
                    $_SESSION['type_message'] = "success";
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB gestion-projets action error: ' . $e->getMessage());
            $_SESSION['message'] = "Une erreur est survenue lors du traitement du projet.";
            $_SESSION['type_message'] = "error";
        }
    }

    rediriger('gestion-projets.php?tab=' . urlencode($ret_tab));
}

$projets_attente = [];
$projets_valides = [];
$projets_refuses = [];

try {
    $sqlAll = "
        SELECT p.*, m.prenom AS porteur_prenom, m.nom AS porteur_nom
        FROM projets p
        LEFT JOIN membres m ON m.id = p.porteur_membre_id
        ORDER BY p.mis_en_avant DESC, p.date_creation DESC, p.id DESC
    ";
    if ($res = $mysqli->query($sqlAll)) {
        foreach ($res->fetch_all(MYSQLI_ASSOC) as $p) {
            $st = (string) ($p['statut_validation'] ?? 'valide');
            if ($st === 'en_attente') {
                $projets_attente[] = $p;
            } elseif ($st === 'refuse') {
                $projets_refuses[] = $p;
            } else {
                $projets_valides[] = $p;
            }
        }
    }
} catch (Throwable $e) {
    error_log('CSLMDB list projets error: ' . $e->getMessage());
}

if (!isset($_GET['tab']) && count($projets_attente) > 0) {
    $active_tab = 'attente';
}

$liste_courante = ($active_tab === 'attente') ? $projets_attente : (($active_tab === 'refuses') ? $projets_refuses : $projets_valides);

$titre_page = "Gestion Innovation Lab & Projets";
require_once '../includes/header.php';
?>

<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
    <div>
        <h1 class="h2 mb-0">Gestion Innovation Lab &amp; Projets</h1>
        <small class="text-muted">Validation des idées membres, suivi workflow (9 étapes) et certification des preuves de test.</small>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="../projets.php" target="_blank" rel="noopener noreferrer" class="btn btn-outline-info">
            <i class="fas fa-external-link-alt me-1"></i> Voir Innovation Lab
        </a>
        <a href="ajouter-projet.php" class="btn btn-success">
            <i class="fas fa-plus me-1"></i> Ajouter un projet
        </a>
        <a href="index.php" class="btn btn-outline-secondary">
            <i class="fas fa-arrow-left me-1"></i> Tableau de bord
        </a>
    </div>
</div>

<div class="card shadow-sm border-0">
    <div class="card-header bg-white">
        <ul class="nav nav-tabs card-header-tabs">
            <li class="nav-item">
                <a class="nav-link <?php echo $active_tab === 'attente' ? 'active' : ''; ?>" href="gestion-projets.php?tab=attente">
                    Idées en attente <span class="badge bg-warning text-dark ms-1"><?php echo count($projets_attente); ?></span>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo $active_tab === 'valides' ? 'active' : ''; ?>" href="gestion-projets.php?tab=valides">
                    Projets publiés <span class="badge bg-success ms-1"><?php echo count($projets_valides); ?></span>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo $active_tab === 'refuses' ? 'active' : ''; ?>" href="gestion-projets.php?tab=refuses">
                    Refusés <span class="badge bg-danger ms-1"><?php echo count($projets_refuses); ?></span>
                </a>
            </li>
        </ul>
    </div>
    <div class="card-body p-0">
        <?php if (count($liste_courante) > 0): ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Projet &amp; Domaine</th>
                        <th>Porteur</th>
                        <th>Étape workflow</th>
                        <th>Badges</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($liste_courante as $projet):
                        $pid = (int) $projet['id'];
                        $wf  = (string) ($projet['statut_workflow'] ?? 'developpement');
                    ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?php echo e($projet['titre']); ?></div>
                            <small class="text-muted"><?php echo e($projet['domaine'] ?? 'Programmation'); ?> • <?php echo formaterDate($projet['date_creation']); ?></small>
                        </td>
                        <td>
                            <?php if (!empty($projet['porteur_prenom'])): ?>
                                <span class="small"><?php echo e($projet['porteur_prenom'] . ' ' . $projet['porteur_nom']); ?></span>
                            <?php else: ?>
                                <span class="text-muted small">Administration</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <form method="post" action="gestion-projets.php" class="d-flex gap-1">
                                <?php echo cslmdb_csrf_input(); ?>
                                <input type="hidden" name="action" value="changer_workflow">
                                <input type="hidden" name="id" value="<?php echo $pid; ?>">
                                <input type="hidden" name="tab" value="<?php echo e($active_tab); ?>">
                                <select name="statut_workflow" class="form-select form-select-sm" style="min-width:155px;" onchange="this.form.submit()">
                                    <?php foreach ($workflows as $kW => $vW): ?>
                                        <option value="<?php echo e($kW); ?>" <?php echo ($wf === $kW) ? 'selected' : ''; ?>><?php echo e($vW['label']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                        </td>
                        <td>
                            <div class="d-flex flex-wrap gap-1">
                                <form method="post" action="gestion-projets.php" class="d-inline">
                                    <?php echo cslmdb_csrf_input(); ?>
                                    <input type="hidden" name="action" value="toggle_vedette">
                                    <input type="hidden" name="id" value="<?php echo $pid; ?>">
                                    <input type="hidden" name="tab" value="<?php echo e($active_tab); ?>">
                                    <button type="submit" class="btn btn-sm <?php echo !empty($projet['mis_en_avant']) ? 'btn-warning' : 'btn-outline-warning'; ?>" title="Mettre en avant">
                                        <i class="fas fa-star"></i>
                                    </button>
                                </form>
                                <form method="post" action="gestion-projets.php" class="d-inline">
                                    <?php echo cslmdb_csrf_input(); ?>
                                    <input type="hidden" name="action" value="toggle_preuve_test">
                                    <input type="hidden" name="id" value="<?php echo $pid; ?>">
                                    <input type="hidden" name="tab" value="<?php echo e($active_tab); ?>">
                                    <button type="submit" class="btn btn-sm <?php echo !empty($projet['preuve_test_verifiee']) ? 'btn-success' : 'btn-outline-secondary'; ?>" title="Preuve de test vérifiée">
                                        <i class="fas fa-vial"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                        <td>
                            <div class="d-flex flex-wrap gap-1">
                                <?php if ($active_tab !== 'valides'): ?>
                                    <form method="post" action="gestion-projets.php" class="d-inline">
                                        <?php echo cslmdb_csrf_input(); ?>
                                        <input type="hidden" name="action" value="valider">
                                        <input type="hidden" name="id" value="<?php echo $pid; ?>">
                                        <input type="hidden" name="tab" value="<?php echo e($active_tab); ?>">
                                        <button type="submit" class="btn btn-sm btn-success" title="Valider et publier"><i class="fas fa-check"></i></button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($active_tab !== 'refuses'): ?>
                                    <form method="post" action="gestion-projets.php" class="d-inline">
                                        <?php echo cslmdb_csrf_input(); ?>
                                        <input type="hidden" name="action" value="refuser">
                                        <input type="hidden" name="id" value="<?php echo $pid; ?>">
                                        <input type="hidden" name="tab" value="<?php echo e($active_tab); ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-warning" title="Refuser"><i class="fas fa-ban"></i></button>
                                    </form>
                                <?php endif; ?>
                                <a href="../projets.php?id=<?php echo $pid; ?>" class="btn btn-sm btn-secondary" target="_blank" rel="noopener noreferrer" title="Voir">
                                    <i class="fas fa-eye"></i>
                                </a>
                                <a href="modifier-projet.php?id=<?php echo $pid; ?>" class="btn btn-sm btn-primary" title="Modifier">
                                    <i class="fas fa-edit"></i>
                                </a>
                                <form method="post" action="gestion-projets.php" class="d-inline" onsubmit="return confirm('Supprimer définitivement ce projet ?');">
                                    <?php echo cslmdb_csrf_input(); ?>
                                    <input type="hidden" name="action" value="supprimer">
                                    <input type="hidden" name="id" value="<?php echo $pid; ?>">
                                    <input type="hidden" name="tab" value="<?php echo e($active_tab); ?>">
                                    <button type="submit" class="btn btn-sm btn-danger" title="Supprimer">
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
        <?php else: ?>
        <div class="alert alert-info m-3 mb-3">
            Aucun projet dans cet onglet. <a href="ajouter-projet.php" class="alert-link">Créer un projet</a>.
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>
