<?php
/**
 * Gestion des messages de contact (Admin) — CSLMDB
 */
require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
session_start();

cslmdb_exiger_permission('messages');

// Actions POST sécurisées par CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger('gestion-messages.php');
    }

    $action = $_POST['action'] ?? '';
    $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;

    try {
        if ($action === 'marquer_lu' && $id > 0) {
            $stmt = $mysqli->prepare("UPDATE messages_contact SET lu = 1 WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $_SESSION['message'] = "Message marqué comme lu.";
            $_SESSION['type_message'] = "success";
        } elseif ($action === 'marquer_non_lu' && $id > 0) {
            $stmt = $mysqli->prepare("UPDATE messages_contact SET lu = 0 WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $_SESSION['message'] = "Message marqué comme non lu.";
            $_SESSION['type_message'] = "info";
        } elseif ($action === 'tout_marquer_lu') {
            $mysqli->query("UPDATE messages_contact SET lu = 1 WHERE lu = 0");
            $_SESSION['message'] = "Tous les messages ont été marqués comme lus.";
            $_SESSION['type_message'] = "success";
        } elseif ($action === 'supprimer' && $id > 0) {
            $stmt = $mysqli->prepare("DELETE FROM messages_contact WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            cslmdb_log_audit($mysqli, 'message_supprimer', 'messages_contact', $id, '');
            $_SESSION['message'] = "Message supprimé définitivement.";
            $_SESSION['type_message'] = "success";
        } elseif ($action === 'supprimer_selection' && !empty($_POST['ids']) && is_array($_POST['ids'])) {
            $ids = array_values(array_filter(array_map('intval', $_POST['ids']), function ($v) { return $v > 0; }));
            if (!empty($ids)) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $types = str_repeat('i', count($ids));
                $stmt = $mysqli->prepare("DELETE FROM messages_contact WHERE id IN ($placeholders)");
                $stmt->bind_param($types, ...$ids);
                $stmt->execute();
                cslmdb_log_audit($mysqli, 'message_supprimer_lot', 'messages_contact', null, 'count=' . count($ids));
                $_SESSION['message'] = count($ids) . " message(s) supprimé(s).";
                $_SESSION['type_message'] = "success";
            }
        }
    } catch (Throwable $e) {
        error_log('CSLMDB gestion-messages error: ' . $e->getMessage());
        $_SESSION['message'] = "Erreur lors du traitement du message.";
        $_SESSION['type_message'] = "error";
    }

    rediriger('gestion-messages.php' . (!empty($_GET['filtre']) ? '?filtre=' . urlencode($_GET['filtre']) : ''));
}

$filtre = $_GET['filtre'] ?? 'tous';
if (!in_array($filtre, ['tous', 'non_lus', 'lus'], true)) {
    $filtre = 'tous';
}

$messages = [];
$nb_total = 0;
$nb_non_lus = 0;

try {
    $nb_total = (int) $mysqli->query("SELECT COUNT(*) FROM messages_contact")->fetch_row()[0];
    $nb_non_lus = (int) $mysqli->query("SELECT COUNT(*) FROM messages_contact WHERE lu = 0")->fetch_row()[0];

    $where = '';
    if ($filtre === 'non_lus') {
        $where = 'WHERE lu = 0';
    } elseif ($filtre === 'lus') {
        $where = 'WHERE lu = 1';
    }

    $res = $mysqli->query("SELECT * FROM messages_contact $where ORDER BY date_envoi DESC LIMIT 200");
    $messages = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
} catch (Throwable $e) {
    error_log('CSLMDB gestion-messages fetch error: ' . $e->getMessage());
}

$titre_page = "Messages de contact";
require_once '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
    <div>
        <h1 class="h2 mb-1"><i class="fas fa-envelope me-2 text-info"></i>Messages de contact</h1>
        <p class="text-muted mb-0">
            Total : <strong><?php echo $nb_total; ?></strong> • Non lus : <strong class="text-warning"><?php echo $nb_non_lus; ?></strong>
        </p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($nb_non_lus > 0): ?>
            <form method="post" action="" class="d-inline">
                <?php echo cslmdb_csrf_input(); ?>
                <input type="hidden" name="action" value="tout_marquer_lu">
                <button type="submit" class="btn btn-outline-success btn-sm">
                    <i class="fas fa-check-double me-1"></i>Tout marquer comme lu
                </button>
            </form>
        <?php endif; ?>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-arrow-left me-1"></i>Tableau de bord
        </a>
    </div>
</div>

<div class="btn-group mb-4" role="group">
    <a href="gestion-messages.php?filtre=tous" class="btn btn-sm <?php echo $filtre === 'tous' ? 'btn-primary' : 'btn-outline-primary'; ?>">Tous (<?php echo $nb_total; ?>)</a>
    <a href="gestion-messages.php?filtre=non_lus" class="btn btn-sm <?php echo $filtre === 'non_lus' ? 'btn-warning' : 'btn-outline-warning'; ?>">Non lus (<?php echo $nb_non_lus; ?>)</a>
    <a href="gestion-messages.php?filtre=lus" class="btn btn-sm <?php echo $filtre === 'lus' ? 'btn-success' : 'btn-outline-success'; ?>">Lus (<?php echo max(0, $nb_total - $nb_non_lus); ?>)</a>
</div>

<?php if (empty($messages)): ?>
    <div class="alert alert-info">Aucun message dans cette catégorie.</div>
<?php else: ?>
    <form method="post" action="?filtre=<?php echo urlencode($filtre); ?>" id="form-bulk-messages">
        <?php echo cslmdb_csrf_input(); ?>
        <input type="hidden" name="action" value="supprimer_selection">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="check-all-msg">
                <label class="form-check-label small" for="check-all-msg">Tout sélectionner</label>
            </div>
            <button type="submit" class="btn btn-danger btn-sm" onclick="return confirm('Supprimer définitivement les messages sélectionnés ?');">
                <i class="fas fa-trash me-1"></i>Supprimer la sélection
            </button>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th style="width:36px;"></th>
                            <th>Expéditeur</th>
                            <th>Objet & Message</th>
                            <th style="width:120px;">Date</th>
                            <th style="width:170px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($messages as $msg): ?>
                            <tr class="<?php echo empty($msg['lu']) ? 'table-warning' : ''; ?>">
                                <td>
                                    <input class="form-check-input msg-checkbox" type="checkbox" name="ids[]" value="<?php echo (int) $msg['id']; ?>">
                                </td>
                                <td>
                                    <div class="fw-semibold"><?php echo e($msg['nom']); ?></div>
                                    <a href="mailto:<?php echo e($msg['email']); ?>" class="small text-decoration-none"><?php echo e($msg['email']); ?></a>
                                    <?php if (empty($msg['lu'])): ?>
                                        <div><span class="badge bg-warning text-dark mt-1">Non lu</span></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="fw-bold"><?php echo e($msg['objet']); ?></div>
                                    <div class="small text-muted" style="white-space: pre-wrap; max-height: 110px; overflow-y: auto;"><?php echo e($msg['message']); ?></div>
                                </td>
                                <td class="small text-nowrap"><?php echo formaterDate($msg['date_envoi']); ?></td>
                                <td>
                                    <div class="d-flex gap-1 flex-wrap">
                                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="submitMsgAction('<?php echo empty($msg['lu']) ? 'marquer_lu' : 'marquer_non_lu'; ?>', <?php echo (int) $msg['id']; ?>)" title="<?php echo empty($msg['lu']) ? 'Marquer lu' : 'Marquer non lu'; ?>">
                                            <i class="fas fa-<?php echo empty($msg['lu']) ? 'envelope-open' : 'envelope'; ?>"></i>
                                        </button>
                                        <a href="mailto:<?php echo e($msg['email']); ?>?subject=<?php echo rawurlencode('Re: ' . html_entity_decode((string) $msg['objet'], ENT_QUOTES | ENT_HTML5, 'UTF-8')); ?>" class="btn btn-sm btn-outline-success" title="Répondre par e-mail">
                                            <i class="fas fa-reply"></i>
                                        </a>
                                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="if(confirm('Supprimer ce message ?')) submitMsgAction('supprimer', <?php echo (int) $msg['id']; ?>);" title="Supprimer">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </form>

    <form method="post" action="?filtre=<?php echo urlencode($filtre); ?>" id="form-single-msg" style="display:none;">
        <?php echo cslmdb_csrf_input(); ?>
        <input type="hidden" name="action" id="single-msg-action">
        <input type="hidden" name="id" id="single-msg-id">
    </form>

    <script>
    function submitMsgAction(action, id) {
        document.getElementById('single-msg-action').value = action;
        document.getElementById('single-msg-id').value = id;
        document.getElementById('form-single-msg').submit();
    }
    const checkAll = document.getElementById('check-all-msg');
    if (checkAll) {
        checkAll.addEventListener('change', function() {
            document.querySelectorAll('.msg-checkbox').forEach(cb => { cb.checked = checkAll.checked; });
        });
    }
    </script>
<?php endif; ?>

<?php require_once '../includes/footer.php'; ?>
