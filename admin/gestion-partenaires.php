<?php
/**
 * Administration — Clubs Partenaires & Demandes de Partenariat (Étape 6)
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/plateforme.php';
require_once __DIR__ . '/../includes/modules/etape6_media_impact_reseau.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape6($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
cslmdb_exiger_permission('partenaires');

$admin_id = (int)($_SESSION['admin_id'] ?? ($_SESSION['utilisateur_id'] ?? 0));
$msg_succes = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'statut_club') {
        $cid = (int)($_POST['club_id'] ?? 0);
        $st_v = in_array($_POST['statut_validation'] ?? '', ['valide', 'refuse', 'en_attente'], true) ? $_POST['statut_validation'] : 'en_attente';
        $st = $mysqli->prepare("UPDATE clubs_partenaires SET statut_validation = ? WHERE id = ?");
        $st->bind_param('si', $st_v, $cid);
        $st->execute();
        $st->close();
        cslmdb_log_audit($mysqli, 'club_partenaire_statut', 'clubs_partenaires', $cid, "Statut=$st_v");
        $msg_succes = "Statut du club mis à jour.";
    } elseif ($action === 'statut_partenariat') {
        $pid = (int)($_POST['demande_id'] ?? 0);
        $st_p = in_array($_POST['statut'] ?? '', ['en_etude', 'validee', 'refusee'], true) ? $_POST['statut'] : 'en_etude';
        $st = $mysqli->prepare("UPDATE partenariats_demandes SET statut = ?, traite_par = ? WHERE id = ?");
        $st->bind_param('sii', $st_p, $admin_id, $pid);
        $st->execute();
        $st->close();
        cslmdb_log_audit($mysqli, 'partenariat_statut', 'partenariats_demandes', $pid, "Statut=$st_p");
        $msg_succes = "Statut de la demande de partenariat mis à jour.";
    }
}

$clubs = [];
$rc = $mysqli->query("SELECT * FROM clubs_partenaires ORDER BY FIELD(statut_validation, 'en_attente', 'valide', 'refuse'), id DESC");
if ($rc) while ($r = $rc->fetch_assoc()) $clubs[] = $r;

$demandes = [];
$rd = $mysqli->query("SELECT * FROM partenariats_demandes ORDER BY id DESC");
if ($rd) while ($r = $rd->fetch_assoc()) $demandes[] = $r;

$titre_page = "Gestion Réseau & Partenaires — Admin CSLMDB";
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h1 class="h3 fw-bold text-white mb-1"><i class="fas fa-network-wired text-info me-2"></i>Gestion Réseau National &amp; Partenaires</h1>
            <p class="text-secondary small mb-0">Validation des clubs scientifiques candidats et suivi des demandes de partenariats.</p>
        </div>
        <a href="index.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-left me-1"></i>Tableau de bord</a>
    </div>

    <?php if ($msg_succes): ?><div class="alert alert-success border-0 mb-4"><?= e($msg_succes) ?></div><?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-6">
            <div class="card card-glass h-100"><div class="card-body p-4">
                <h2 class="h5 text-white fw-bold mb-3">Clubs candidats &amp; validés (<?= count($clubs) ?>)</h2>
                <?php if (empty($clubs)): ?>
                    <p class="text-secondary small mb-0">Aucun club enregistré.</p>
                <?php else: ?>
                    <?php foreach ($clubs as $c): ?>
                        <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 mb-2">
                            <div class="d-flex justify-content-between small mb-1">
                                <strong class="text-white"><?= e($c['nom_club']) ?></strong>
                                <span class="badge <?= $c['statut_validation'] === 'valide' ? 'bg-success' : ($c['statut_validation'] === 'refuse' ? 'bg-danger' : 'bg-warning text-dark') ?>"><?= e($c['statut_validation']) ?></span>
                            </div>
                            <div class="small text-secondary mb-2"><?= e($c['etablissement']) ?> · <?= e($c['region']) ?> (<?= e($c['contact_email'] ?? '') ?>)</div>
                            <form method="POST" class="d-flex gap-2">
                                <?= cslmdb_csrf_input() ?>
                                <input type="hidden" name="action" value="statut_club">
                                <input type="hidden" name="club_id" value="<?= (int)$c['id'] ?>">
                                <button type="submit" name="statut_validation" value="valide" class="btn btn-sm btn-success">Valider</button>
                                <button type="submit" name="statut_validation" value="refuse" class="btn btn-sm btn-outline-danger">Refuser</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div></div>
        </div>

        <div class="col-lg-6">
            <div class="card card-glass h-100"><div class="card-body p-4">
                <h2 class="h5 text-white fw-bold mb-3">Demandes de partenariats (<?= count($demandes) ?>)</h2>
                <?php if (empty($demandes)): ?>
                    <p class="text-secondary small mb-0">Aucune demande de partenariat.</p>
                <?php else: ?>
                    <?php foreach ($demandes as $d): ?>
                        <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 mb-2">
                            <div class="d-flex justify-content-between small mb-1">
                                <strong class="text-white"><?= e($d['organisation']) ?></strong>
                                <span class="badge bg-info text-dark"><?= e($d['statut']) ?></span>
                            </div>
                            <div class="small text-warning mb-1"><?= e($d['objet']) ?></div>
                            <div class="small text-secondary mb-2"><?= e($d['nom_contact']) ?> · <?= e($d['email_contact']) ?> <?= $d['telephone_contact'] ? '· ' . e($d['telephone_contact']) : '' ?></div>
                            <p class="small text-light opacity-75 mb-2"><?= nl2br(e($d['message'])) ?></p>
                            <form method="POST" class="d-flex gap-2">
                                <?= cslmdb_csrf_input() ?>
                                <input type="hidden" name="action" value="statut_partenariat">
                                <input type="hidden" name="demande_id" value="<?= (int)$d['id'] ?>">
                                <button type="submit" name="statut" value="en_etude" class="btn btn-sm btn-outline-info">En étude</button>
                                <button type="submit" name="statut" value="validee" class="btn btn-sm btn-success">Valider</button>
                                <button type="submit" name="statut" value="refusee" class="btn btn-sm btn-outline-danger">Refuser</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div></div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
