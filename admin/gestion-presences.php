<?php
/**
 * Administration — Présences QR sécurisées & Statistiques (Étape 5)
 * - Validation serveur par token_verification OU numero_membre
 * - Vérification carte ACTIF (bloque SUSPENDU / EXPIRE / EN_ATTENTE)
 * - Anti-double pointage + heure d'arrivée + retard automatique + corrections tracées dans audit_logs
 * - Export CSV (Excel) + vue imprimable PDF
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/cartes_membres.php';
require_once __DIR__ . '/../includes/plateforme.php';
require_once __DIR__ . '/../includes/modules/etape5_presences_palmares.php';

cslmdb_assurer_schema_cartes($mysqli);
cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape5($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
cslmdb_exiger_permission('presences');

$admin_id = (int)($_SESSION['admin_id'] ?? ($_SESSION['utilisateur_id'] ?? 0));
$types_act = cslmdb_activite_types_presence();

/**
 * Résout un membre + statut carte depuis un code scanné (URL QR, token hex 64c ou numero_membre)
 */
function cslmdb_resoudre_carte_pour_pointage($mysqli, $scan_input)
{
    $scan_input = trim((string)$scan_input);
    if ($scan_input === '') return null;

    $token = '';
    if (preg_match('/([a-f0-9]{16,64})\/?$/i', $scan_input, $m)) {
        $token = $m[1];
    }

    if ($token !== '') {
        $st = $mysqli->prepare("SELECT cm.*, m.id AS membre_id, m.prenom, m.nom, m.profile_type, m.classe, m.serie, m.profession, m.photo, m.statut AS membre_statut
                                FROM cartes_membres cm
                                JOIN membres m ON m.id = cm.membre_id
                                WHERE cm.token_verification = ? LIMIT 1");
        if ($st) {
            $st->bind_param('s', $token);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
            $st->close();
            if ($row) return $row;
        }
    }

    // Fallback par numero_membre exact
    $num = strtoupper($scan_input);
    $st2 = $mysqli->prepare("SELECT cm.*, m.id AS membre_id, m.prenom, m.nom, m.profile_type, m.classe, m.serie, m.profession, m.photo, m.statut AS membre_statut
                             FROM cartes_membres cm
                             JOIN membres m ON m.id = cm.membre_id
                             WHERE UPPER(cm.numero_membre) = ? LIMIT 1");
    if ($st2) {
        $st2->bind_param('s', $num);
        $st2->execute();
        $row = $st2->get_result()->fetch_assoc();
        $st2->close();
        if ($row) return $row;
    }

    return null;
}

// Endpoint AJAX Scan QR sécurisé
if (isset($_GET['ajax_scan']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $raw = file_get_contents('php://input');
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) $data = $_POST;

    if (!cslmdb_verifier_csrf($data['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Jeton CSRF invalide.']);
        exit;
    }

    $seance_id = (int)($data['seance_id'] ?? 0);
    $code = trim((string)($data['code'] ?? ''));

    $st_s = $mysqli->prepare("SELECT * FROM seances_presence WHERE id = ? LIMIT 1");
    $st_s->bind_param('i', $seance_id);
    $st_s->execute();
    $seance = $st_s->get_result()->fetch_assoc();
    $st_s->close();

    if (!$seance || !(int)$seance['pointage_actif']) {
        echo json_encode(['ok' => false, 'message' => 'Séance introuvable ou pointage désactivé.']);
        exit;
    }

    $carte = cslmdb_resoudre_carte_pour_pointage($mysqli, $code);
    if (!$carte) {
        echo json_encode(['ok' => false, 'message' => 'Carte ou QR code non reconnu dans la base CSLMDB.']);
        exit;
    }

    $eff = cslmdb_calculer_statut_effectif($carte);
    if (!$eff['valide']) {
        echo json_encode([
            'ok' => false,
            'message' => "Carte refusée : statut « {$eff['label']} » ({$carte['numero_membre']}).",
            'membre' => [
                'nom_complet' => $carte['prenom'] . ' ' . $carte['nom'],
                'numero_membre' => $carte['numero_membre'],
                'statut_carte' => $eff['label']
            ]
        ]);
        exit;
    }

    $mid = (int)$carte['membre_id'];
    $st_dup = $mysqli->prepare("SELECT id, statut_presence, heure_pointage FROM presences WHERE seance_id = ? AND membre_id = ? LIMIT 1");
    $st_dup->bind_param('ii', $seance_id, $mid);
    $st_dup->execute();
    $ex_p = $st_dup->get_result()->fetch_assoc();
    $st_dup->close();

    $photo_url = cslmdb_url_photo_membre($carte['photo'] ?? null, '../') ?: '../assets/default-avatar.svg';
    $type_lbl = cslmdb_label_profile_type(cslmdb_normaliser_profile_type($carte['profile_type'] ?? 'eleve'));

    if ($ex_p) {
        echo json_encode([
            'ok' => false,
            'duplicate' => true,
            'message' => "Double pointage détecté ! Déjà pointé à " . date('H:i:s', strtotime($ex_p['heure_pointage'])),
            'membre' => [
                'nom_complet' => $carte['prenom'] . ' ' . $carte['nom'],
                'numero_membre' => $carte['numero_membre'],
                'type_membre' => $type_lbl,
                'statut_carte' => $eff['label'],
                'statut_presence' => $ex_p['statut_presence'],
                'heure' => date('H:i:s', strtotime($ex_p['heure_pointage'])),
                'photo_url' => $photo_url
            ]
        ]);
        exit;
    }

    $limite_ts = strtotime($seance['date_seance']) + ((int)$seance['tolerance_retard_min'] * 60);
    $statut_p = (time() > $limite_ts) ? 'retard' : 'present';
    $methode = (strpos($code, 'http') !== false || preg_match('/^[a-f0-9]{16,64}$/i', $code)) ? 'qr' : 'manuel_numero';

    $st_in = $mysqli->prepare("INSERT INTO presences (seance_id, membre_id, statut_presence, heure_pointage, methode, pointe_par) VALUES (?, ?, ?, NOW(), ?, ?)");
    $st_in->bind_param('iissi', $seance_id, $mid, $statut_p, $methode, $admin_id);
    $st_in->execute();
    $st_in->close();

    cslmdb_log_audit($mysqli, 'presence_pointee', 'presences', $seance_id, "Membre #{$mid} ({$carte['numero_membre']}) : $statut_p ($methode)");

    echo json_encode([
        'ok' => true,
        'message' => $statut_p === 'retard' ? "Pointé avec retard." : "Présence validée à l'heure !",
        'membre' => [
            'nom_complet' => $carte['prenom'] . ' ' . $carte['nom'],
            'numero_membre' => $carte['numero_membre'],
            'type_membre' => $type_lbl,
            'statut_carte' => $eff['label'],
            'statut_presence' => $statut_p,
            'heure' => date('H:i:s'),
            'photo_url' => $photo_url
        ]
    ]);
    exit;
}

// Export CSV (Excel UTF-8 BOM)
if (isset($_GET['export_csv'])) {
    $sid_exp = (int)$_GET['export_csv'];
    $st_s = $mysqli->prepare("SELECT * FROM seances_presence WHERE id = ? LIMIT 1");
    $st_s->bind_param('i', $sid_exp);
    $st_s->execute();
    $seance_exp = $st_s->get_result()->fetch_assoc();
    $st_s->close();

    if ($seance_exp) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="presences-seance-' . $sid_exp . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Séance', 'Date', 'Numéro Membre', 'Prénom', 'Nom', 'Profil', 'Classe', 'Statut', 'Heure d\'arrivée', 'Méthode', 'Justification'], ';');

        $st_l = $mysqli->prepare("SELECT p.*, m.prenom, m.nom, m.profile_type, m.classe, cm.numero_membre
                                  FROM presences p
                                  JOIN membres m ON m.id = p.membre_id
                                  LEFT JOIN cartes_membres cm ON cm.membre_id = m.id
                                  WHERE p.seance_id = ?
                                  ORDER BY p.heure_pointage ASC");
        $st_l->bind_param('i', $sid_exp);
        $st_l->execute();
        $rl = $st_l->get_result();
        while ($r = $rl->fetch_assoc()) {
            fputcsv($out, [
                $seance_exp['titre'],
                $seance_exp['date_seance'],
                $r['numero_membre'] ?: '-',
                $r['prenom'],
                $r['nom'],
                $r['profile_type'],
                $r['classe'] ?: '-',
                $r['statut_presence'],
                $r['heure_pointage'],
                $r['methode'],
                $r['justification'] ?: ''
            ], ';');
        }
        $st_l->close();
        fclose($out);
        exit;
    }
}

$msg_succes = '';
$msg_erreur = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'creer_seance') {
        $titre = trim((string)($_POST['titre'] ?? ''));
        $type_a = array_key_exists($_POST['type_activite'] ?? '', $types_act) ? $_POST['type_activite'] : 'reunion';
        $ds = trim((string)($_POST['date_seance'] ?? ''));
        $tol = max(0, min(180, (int)($_POST['tolerance_retard_min'] ?? 15)));
        $lieu = trim((string)($_POST['lieu'] ?? 'Lycée Maba Diakhou Ba'));
        if ($titre !== '' && $ds !== '') {
            $ds_sql = date('Y-m-d H:i:s', strtotime($ds));
            $st = $mysqli->prepare("INSERT INTO seances_presence (titre, type_activite, date_seance, tolerance_retard_min, lieu, pointage_actif, cree_par) VALUES (?, ?, ?, ?, ?, 1, ?)");
            $st->bind_param('sssisi', $titre, $type_a, $ds_sql, $tol, $lieu, $admin_id);
            $st->execute();
            $new_sid = (int)$mysqli->insert_id;
            $st->close();
            cslmdb_log_audit($mysqli, 'seance_presence_creee', 'seances_presence', $new_sid, "Séance : $titre");
            rediriger("gestion-presences.php?seance=$new_sid");
        } else {
            $msg_erreur = "Titre et date/heure obligatoires.";
        }
    } elseif ($action === 'toggle_pointage') {
        $sid = (int)($_POST['seance_id'] ?? 0);
        $actif = (int)($_POST['pointage_actif'] ?? 0);
        $st = $mysqli->prepare("UPDATE seances_presence SET pointage_actif = ? WHERE id = ?");
        $st->bind_param('ii', $actif, $sid);
        $st->execute();
        $st->close();
        cslmdb_log_audit($mysqli, 'seance_pointage_toggle', 'seances_presence', $sid, "Pointage actif=$actif");
        $msg_succes = $actif ? "Pointage activé." : "Pointage clôturé.";
    } elseif ($action === 'cloturer_absents') {
        $sid = (int)($_POST['seance_id'] ?? 0);
        // Marquer les membres actifs sans pointage sur cette séance comme 'absent'
        $st = $mysqli->prepare("INSERT IGNORE INTO presences (seance_id, membre_id, statut_presence, heure_pointage, methode, pointe_par)
                                SELECT ?, cm.membre_id, 'absent', NOW(), 'correction_admin', ?
                                FROM cartes_membres cm WHERE cm.statut_carte = 'ACTIF'");
        $st->bind_param('ii', $sid, $admin_id);
        $st->execute();
        $nb_abs = $st->affected_rows;
        $st->close();
        cslmdb_log_audit($mysqli, 'presences_absents_generes', 'seances_presence', $sid, "$nb_abs absent(s) marqués");
        $msg_succes = "$nb_abs absence(s) enregistrée(s) pour les détenteurs de carte active non pointés.";
    } elseif ($action === 'corriger_presence') {
        $pid = (int)($_POST['presence_id'] ?? 0);
        $st_p = in_array($_POST['statut_presence'] ?? '', ['present', 'retard', 'absent', 'excuse'], true) ? $_POST['statut_presence'] : 'present';
        $justif = trim((string)($_POST['justification'] ?? ''));
        $st = $mysqli->prepare("UPDATE presences SET statut_presence = ?, justification = ?, methode = 'correction_admin' WHERE id = ?");
        $st->bind_param('ssi', $st_p, $justif, $pid);
        $st->execute();
        $st->close();
        cslmdb_log_audit($mysqli, 'presence_corrigee', 'presences', $pid, "Statut=$st_p | $justif");
        $msg_succes = "Pointage corrigé et journalisé.";
    }
}

$seances = [];
$rs = $mysqli->query("SELECT s.*, (SELECT COUNT(*) FROM presences p WHERE p.seance_id = s.id AND p.statut_presence IN ('present','retard')) AS nb_presents FROM seances_presence s ORDER BY s.date_seance DESC");
if ($rs) while ($r = $rs->fetch_assoc()) $seances[] = $r;

$seance_id_active = (int)($_GET['seance'] ?? ($seances[0]['id'] ?? 0));
$seance_active = null;
foreach ($seances as $sc) {
    if ((int)$sc['id'] === $seance_id_active) {
        $seance_active = $sc;
        break;
    }
}

$liste_presences = [];
$stats = ['present' => 0, 'retard' => 0, 'absent' => 0, 'excuse' => 0];
if ($seance_active) {
    $st_lp = $mysqli->prepare("SELECT p.*, m.prenom, m.nom, m.profile_type, m.classe, cm.numero_membre
                               FROM presences p
                               JOIN membres m ON m.id = p.membre_id
                               LEFT JOIN cartes_membres cm ON cm.membre_id = m.id
                               WHERE p.seance_id = ?
                               ORDER BY p.heure_pointage DESC");
    $st_lp->bind_param('i', $seance_id_active);
    $st_lp->execute();
    $rlp = $st_lp->get_result();
    while ($r = $rlp->fetch_assoc()) {
        $liste_presences[] = $r;
        if (isset($stats[$r['statut_presence']])) $stats[$r['statut_presence']]++;
    }
    $st_lp->close();
}

$titre_page = "Présences QR & Statistiques — Admin CSLMDB";
include __DIR__ . '/../includes/header.php';
?>

<style>
@media print {
    header, nav, footer, .no-print { display: none !important; }
    body { background: #fff !important; color: #000 !important; }
    .card-glass { background: #fff !important; border: 1px solid #ccc !important; color: #000 !important; }
    .text-white, .text-light, .text-info { color: #000 !important; }
}
</style>

<div class="container py-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3 no-print">
        <div>
            <h1 class="h3 fw-bold text-white mb-1"><i class="fas fa-qrcode text-info me-2"></i>Présences Intelligentes par QR Code</h1>
            <p class="text-secondary small mb-0">Validation serveur des cartes numériques, détection des doubles pointages et exports Excel/PDF.</p>
        </div>
        <a href="index.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-left me-1"></i>Tableau de bord</a>
    </div>

    <?php if ($msg_succes): ?><div class="alert alert-success border-0 mb-4 no-print"><?= e($msg_succes) ?></div><?php endif; ?>
    <?php if ($msg_erreur): ?><div class="alert alert-danger border-0 mb-4 no-print"><?= e($msg_erreur) ?></div><?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-4 no-print">
            <div class="card card-glass mb-4">
                <div class="card-body p-4">
                    <h2 class="h6 text-white fw-bold mb-3">Créer une nouvelle séance</h2>
                    <form method="POST">
                        <?= cslmdb_csrf_input() ?>
                        <input type="hidden" name="action" value="creer_seance">
                        <div class="mb-2"><input type="text" name="titre" required class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="Ex: Atelier IA hebdomadaire"></div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <select name="type_activite" class="form-select form-select-sm bg-dark text-white border-secondary">
                                    <?php foreach ($types_act as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6"><input type="number" name="tolerance_retard_min" value="15" min="0" class="form-control form-control-sm bg-dark text-white border-secondary" title="Tolérance retard (min)"></div>
                        </div>
                        <div class="mb-2"><input type="datetime-local" name="date_seance" required class="form-control form-control-sm bg-dark text-white border-secondary"></div>
                        <div class="mb-3"><input type="text" name="lieu" value="Lycée Maba Diakhou Ba" class="form-control form-control-sm bg-dark text-white border-secondary"></div>
                        <button type="submit" class="btn btn-info text-dark fw-bold btn-sm w-100">Créer &amp; Activer le pointage</button>
                    </form>
                </div>
            </div>

            <div class="card card-glass">
                <div class="card-body p-4">
                    <h2 class="h6 text-white fw-bold mb-3">Séances (<?= count($seances) ?>)</h2>
                    <div class="list-group list-group-flush">
                        <?php foreach ($seances as $sc): ?>
                            <a href="gestion-presences.php?seance=<?= (int)$sc['id'] ?>" class="list-group-item list-group-item-action bg-transparent text-light border-secondary border-opacity-25 px-2 <?= (int)$sc['id'] === $seance_id_active ? 'border-start border-info border-3' : '' ?>">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="fw-semibold small"><?= e($sc['titre']) ?></span>
                                    <span class="badge bg-info text-dark"><?= (int)$sc['nb_presents'] ?></span>
                                </div>
                                <small class="text-secondary"><?= e(date('d/m/Y H:i', strtotime($sc['date_seance']))) ?> · <?= (int)$sc['pointage_actif'] ? 'Actif' : 'Clôturé' ?></small>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-8">
            <?php if (!$seance_active): ?>
                <div class="card card-glass text-center p-5">
                    <i class="fas fa-qrcode fa-3x text-info opacity-50 mb-3"></i>
                    <h2 class="h5 text-white">Aucune séance sélectionnée</h2>
                    <p class="text-secondary mb-0">Créez votre première séance pour démarrer le pointage QR en direct.</p>
                </div>
            <?php else: ?>
                <div class="card card-glass border-info border-opacity-25 mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
                            <div>
                                <span class="badge <?= (int)$seance_active['pointage_actif'] ? 'bg-success' : 'bg-secondary' ?> mb-1">
                                    <?= (int)$seance_active['pointage_actif'] ? 'Pointage en direct ACTIF' : 'Pointage clôturé' ?>
                                </span>
                                <h2 class="h4 text-white fw-bold mb-1"><?= e($seance_active['titre']) ?></h2>
                                <div class="small text-secondary">
                                    <?= e(date('d/m/Y H:i', strtotime($seance_active['date_seance']))) ?> · <?= e($seance_active['lieu']) ?> (Tolérance retard : <?= (int)$seance_active['tolerance_retard_min'] ?> min)
                                </div>
                            </div>
                            <div class="d-flex flex-wrap gap-2 no-print">
                                <a href="gestion-presences.php?export_csv=<?= $seance_id_active ?>" class="btn btn-sm btn-outline-success"><i class="fas fa-file-excel me-1"></i>CSV Excel</a>
                                <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-light"><i class="fas fa-file-pdf me-1"></i>PDF / Imprimer</button>
                                <form method="POST" class="d-inline">
                                    <?= cslmdb_csrf_input() ?>
                                    <input type="hidden" name="action" value="toggle_pointage">
                                    <input type="hidden" name="seance_id" value="<?= $seance_id_active ?>">
                                    <input type="hidden" name="pointage_actif" value="<?= (int)$seance_active['pointage_actif'] ? 0 : 1 ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-warning"><?= (int)$seance_active['pointage_actif'] ? 'Clôturer scan' : 'Réactiver scan' ?></button>
                                </form>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Marquer absents les membres actifs non pointés ?');">
                                    <?= cslmdb_csrf_input() ?>
                                    <input type="hidden" name="action" value="cloturer_absents">
                                    <input type="hidden" name="seance_id" value="<?= $seance_id_active ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Marquer absents</button>
                                </form>
                            </div>
                        </div>

                        <?php if ((int)$seance_active['pointage_actif']): ?>
                            <div class="row g-3 align-items-start mb-4 no-print">
                                <div class="col-md-6">
                                    <div class="p-3 rounded bg-dark bg-opacity-50 border border-info border-opacity-25">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <span class="small fw-bold text-info"><i class="fas fa-camera me-1"></i>Scanner QR Caméra</span>
                                            <button type="button" id="btnStartScan" class="btn btn-sm btn-info text-dark fw-semibold">Démarrer caméra</button>
                                        </div>
                                        <div id="qr-reader" style="width:100%;"></div>
                                        <div class="input-group input-group-sm mt-2">
                                            <input type="text" id="manualCodeInput" class="form-control bg-dark text-white border-secondary" placeholder="N° membre (CSLMDB-2026-...) ou URL QR">
                                            <button type="button" id="btnManualScan" class="btn btn-success">Valider</button>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div id="scanResultBox" class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 h-100">
                                        <div class="text-secondary small text-center py-4">En attente du prochain scan QR ou numéro de carte...</div>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- KPI & Graphique -->
                        <div class="row g-2 mb-4 text-center">
                            <div class="col-3"><div class="p-2 rounded bg-success bg-opacity-10 border border-success border-opacity-25"><div class="h4 text-success mb-0"><?= $stats['present'] ?></div><small class="text-light">Présents</small></div></div>
                            <div class="col-3"><div class="p-2 rounded bg-warning bg-opacity-10 border border-warning border-opacity-25"><div class="h4 text-warning mb-0"><?= $stats['retard'] ?></div><small class="text-light">Retards</small></div></div>
                            <div class="col-3"><div class="p-2 rounded bg-danger bg-opacity-10 border border-danger border-opacity-25"><div class="h4 text-danger mb-0"><?= $stats['absent'] ?></div><small class="text-light">Absents</small></div></div>
                            <div class="col-3"><div class="p-2 rounded bg-info bg-opacity-10 border border-info border-opacity-25"><div class="h4 text-info mb-0"><?= $stats['excuse'] ?></div><small class="text-light">Excusés</small></div></div>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-dark table-sm align-middle mb-0">
                                <thead><tr class="text-info small"><th>Membre</th><th>N° Carte</th><th>Heure</th><th>Statut</th><th class="no-print">Correction</th></tr></thead>
                                <tbody>
                                    <?php foreach ($liste_presences as $lp): ?>
                                        <tr>
                                            <td><strong><?= e($lp['prenom'] . ' ' . $lp['nom']) ?></strong><small class="d-block text-secondary"><?= e($lp['classe'] ?: ucfirst($lp['profile_type'])) ?></small></td>
                                            <td class="font-monospace small text-info"><?= e($lp['numero_membre'] ?: '-') ?></td>
                                            <td class="small"><?= e(date('H:i:s', strtotime($lp['heure_pointage']))) ?></td>
                                            <td><span class="badge <?= $lp['statut_presence'] === 'present' ? 'bg-success' : ($lp['statut_presence'] === 'retard' ? 'bg-warning text-dark' : ($lp['statut_presence'] === 'excuse' ? 'bg-info text-dark' : 'bg-danger')) ?>"><?= e($lp['statut_presence']) ?></span></td>
                                            <td class="no-print">
                                                <form method="POST" class="d-flex gap-1">
                                                    <?= cslmdb_csrf_input() ?>
                                                    <input type="hidden" name="action" value="corriger_presence">
                                                    <input type="hidden" name="presence_id" value="<?= (int)$lp['id'] ?>">
                                                    <select name="statut_presence" class="form-select form-select-sm bg-dark text-white border-secondary" style="width:auto;">
                                                        <?php foreach (['present', 'retard', 'absent', 'excuse'] as $sp): ?><option value="<?= $sp ?>" <?= $lp['statut_presence'] === $sp ? 'selected' : '' ?>><?= $sp ?></option><?php endforeach; ?>
                                                    </select>
                                                    <input type="text" name="justification" value="<?= e($lp['justification'] ?? '') ?>" placeholder="Motif" class="form-control form-control-sm bg-dark text-white border-secondary" style="width:110px;">
                                                    <button type="submit" class="btn btn-sm btn-outline-info">OK</button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($seance_active && (int)$seance_active['pointage_actif']): ?>
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
(function () {
    const seanceId = <?= (int)$seance_id_active ?>;
    const csrfToken = <?= json_encode(cslmdb_csrf_token()) ?>;
    const resultBox = document.getElementById('scanResultBox');
    let lastCode = '';
    let lastAt = 0;

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = String(s || '');
        return d.innerHTML;
    }

    async function envoyerPointage(code) {
        code = String(code || '').trim();
        if (!code) return;
        const now = Date.now();
        if (code === lastCode && (now - lastAt) < 3500) return;
        lastCode = code;
        lastAt = now;

        resultBox.innerHTML = '<div class="text-info small"><i class="fas fa-spinner fa-spin me-2"></i>Vérification serveur en cours...</div>';
        try {
            const resp = await fetch('gestion-presences.php?ajax_scan=1', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ seance_id: seanceId, code: code, csrf_token: csrfToken })
            });
            const data = await resp.json();
            const m = data.membre || null;
            const cls = data.ok ? 'border-success bg-success bg-opacity-10' : (data.duplicate ? 'border-warning bg-warning bg-opacity-10' : 'border-danger bg-danger bg-opacity-10');
            let html = '<div class="p-3 rounded border ' + cls + '">';
            html += '<div class="fw-bold mb-2 ' + (data.ok ? 'text-success' : (data.duplicate ? 'text-warning' : 'text-danger')) + '">' + esc(data.message) + '</div>';
            if (m) {
                html += '<div class="d-flex align-items-center gap-3">';
                if (m.photo_url) {
                    html += '<img src="' + esc(m.photo_url) + '" class="rounded-circle border border-info" style="width:54px;height:54px;object-fit:cover;">';
                }
                html += '<div class="small">';
                html += '<div class="text-white fw-bold">' + esc(m.nom_complet) + '</div>';
                html += '<div class="text-info font-monospace">' + esc(m.numero_membre) + '</div>';
                html += '<div class="text-secondary">' + esc(m.type_membre || '') + ' · Carte : ' + esc(m.statut_carte || '') + (m.heure ? ' · ' + esc(m.heure) : '') + '</div>';
                html += '</div></div>';
            }
            html += '</div>';
            resultBox.innerHTML = html;
        } catch (err) {
            resultBox.innerHTML = '<div class="alert alert-danger small mb-0">Erreur réseau lors du pointage.</div>';
        }
    }

    const btnManual = document.getElementById('btnManualScan');
    const inputManual = document.getElementById('manualCodeInput');
    if (btnManual && inputManual) {
        btnManual.addEventListener('click', () => envoyerPointage(inputManual.value));
        inputManual.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') { e.preventDefault(); envoyerPointage(inputManual.value); }
        });
    }

    const btnStart = document.getElementById('btnStartScan');
    if (btnStart && window.Html5Qrcode) {
        let qrScanner = null;
        btnStart.addEventListener('click', async () => {
            if (qrScanner) return;
            qrScanner = new Html5Qrcode('qr-reader');
            try {
                await qrScanner.start({ facingMode: 'environment' }, { fps: 8, qrbox: 220 }, (decoded) => {
                    envoyerPointage(decoded);
                });
                btnStart.textContent = 'Caméra active';
                btnStart.disabled = true;
            } catch (e) {
                resultBox.innerHTML = '<div class="alert alert-warning small mb-0">Caméra indisponible sur cet appareil : utilisez la saisie du N° de carte ci-contre.</div>';
                qrScanner = null;
            }
        });
    }
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
