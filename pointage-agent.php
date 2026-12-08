<?php
/**
 * CSLMDB Attendance Manager — Espace Agent de Pointage (Mobile-First)
 *
 * Sécurité & Isolation :
 * - Réutilise l'authentification membre existante ($_SESSION['utilisateur_id'])
 * - L'agent ne voit et ne pointe QUE les réunions où son statut dans `reunion_agents` est `actif`
 * - Aucun droit d'administrateur général (impossible de créer/supprimer une réunion, modifier un membre ou clôturer)
 * - Validation serveur systématique + horodatage serveur + anti-doublon DB + file hors-ligne chiffrée AES-GCM
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/fonctions.php';
require_once __DIR__ . '/includes/cartes_membres.php';
require_once __DIR__ . '/includes/plateforme.php';
require_once __DIR__ . '/includes/modules/etape5_presences_palmares.php';
require_once __DIR__ . '/includes/modules/attendance_manager.php';

cslmdb_assurer_schema_cartes($mysqli);
cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_attendance_manager($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$membre_id = (!empty($_SESSION['utilisateur_id'])) ? (int)$_SESSION['utilisateur_id'] : 0;

// Endpoints AJAX sécurisés
if (isset($_GET['ajax_scan']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if ($membre_id <= 0) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'message' => 'Session membre expirée. Veuillez vous reconnecter.']);
        exit;
    }
    $raw = file_get_contents('php://input');
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        $data = $_POST;
    }
    if (!cslmdb_verifier_csrf($data['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Jeton CSRF invalide.']);
        exit;
    }

    $res = cslmdb_attendance_traiter_scan(
        $mysqli,
        (int)($data['seance_id'] ?? 0),
        (string)($data['code'] ?? ''),
        'agent',
        $membre_id,
        [
            'client_scan_uuid' => (string)($data['client_scan_uuid'] ?? ''),
            'source_scan' => (string)($data['source_scan'] ?? 'online'),
            'captured_at' => (string)($data['captured_at'] ?? ''),
            'prefixe_photo' => ''
        ]
    );
    http_response_code((int)($res['http_code'] ?? 200));
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

if (isset($_GET['ajax_offline_pack'])) {
    header('Content-Type: application/json; charset=utf-8');
    if ($membre_id <= 0) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'message' => 'Session membre requise.']);
        exit;
    }
    $sid_p = (int)($_GET['seance'] ?? 0);
    if (!cslmdb_attendance_verifier_agent($mysqli, $sid_p, $membre_id)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => "Vous n'êtes pas autorisé à pointer cette réunion"]);
        exit;
    }
    echo json_encode([
        'ok' => true,
        'seance_id' => $sid_p,
        'generated_at' => date('c'),
        'cartes' => cslmdb_attendance_pack_hors_ligne($mysqli)
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (isset($_GET['ajax_list'])) {
    header('Content-Type: application/json; charset=utf-8');
    if ($membre_id <= 0) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'message' => 'Session membre requise.']);
        exit;
    }
    $sid_l = (int)($_GET['seance'] ?? 0);
    if (!cslmdb_attendance_verifier_agent($mysqli, $sid_l, $membre_id)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => "Vous n'êtes pas autorisé à pointer cette réunion"]);
        exit;
    }
    $suivi_l = cslmdb_attendance_donnees_suivi($mysqli, $sid_l, '');
    if (!$suivi_l) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'Réunion introuvable.']);
        exit;
    }
    $mes_scans = 0;
    foreach ($suivi_l['presences'] as $pr) {
        if ((int)($pr['agent_membre_id'] ?? 0) === $membre_id) {
            $mes_scans++;
        }
    }
    $pointes = array_values(array_filter($suivi_l['presences'], static fn($p) => $p['statut_presence'] !== 'absent'));
    echo json_encode([
        'ok' => true,
        'ouvert' => cslmdb_attendance_est_pointage_ouvert($suivi_l['seance']),
        'total_pointes' => count($pointes),
        'mes_scans' => $mes_scans,
        'liste' => array_map(static function ($p) {
            return [
                'nom_complet' => trim($p['prenom'] . ' ' . $p['nom']),
                'numero_membre' => $p['numero_membre'] ?: '-',
                'classe_serie' => trim((string)($p['classe'] ?: ucfirst($p['profile_type'])) . (!empty($p['serie']) ? ' ' . $p['serie'] : '')),
                'heure' => date('H:i:s', strtotime($p['heure_pointage'])),
                'statut' => $p['statut_presence'],
                'photo_url' => $p['photo_url']
            ];
        }, array_slice($pointes, 0, 100))
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Authentification page
if ($membre_id <= 0) {
    $redir = 'pointage-agent.php';
    if (!empty($_GET['seance'])) {
        $redir .= '?seance=' . (int)$_GET['seance'];
    }
    rediriger('connexion.php?redirect=' . urlencode($redir));
}

// Charger uniquement les réunions où ce membre est agent ACTIF
$mes_reunions = [];
$st_mr = $mysqli->prepare("SELECT s.*, ra.date_designation,
                                  (SELECT COUNT(*) FROM presences p WHERE p.seance_id = s.id AND p.statut_presence IN ('present','retard')) AS nb_pointes,
                                  (SELECT COUNT(*) FROM presences p WHERE p.seance_id = s.id AND p.agent_membre_id = ?) AS mes_pointages
                           FROM reunion_agents ra
                           INNER JOIN seances_presence s ON s.id = ra.seance_id
                           INNER JOIN membres m ON m.id = ra.membre_id
                           WHERE ra.membre_id = ? AND ra.statut = 'actif' AND m.statut = 'valide'
                           ORDER BY s.date_seance DESC");
if ($st_mr) {
    $st_mr->bind_param('ii', $membre_id, $membre_id);
    $st_mr->execute();
    $rmr = $st_mr->get_result();
    while ($r = $rmr->fetch_assoc()) {
        $mes_reunions[(int)$r['id']] = $r;
    }
    $st_mr->close();
}

$seance_demandee = (int)($_GET['seance'] ?? 0);
$mode = ($_GET['mode'] ?? 'scan') === 'liste' ? 'liste' : 'scan';
$acces_refuse_msg = '';
$reunion_active = null;
$suivi_active = null;

if ($seance_demandee > 0) {
    if (!isset($mes_reunions[$seance_demandee])) {
        http_response_code(403);
        $acces_refuse_msg = "Vous n'êtes pas autorisé à pointer cette réunion";
    } else {
        $reunion_active = $mes_reunions[$seance_demandee];
        $suivi_active = cslmdb_attendance_donnees_suivi($mysqli, $seance_demandee, '');
    }
}

$titre_page = "Espace Agent de Pointage — CSLMDB";
include __DIR__ . '/includes/header.php';
?>

<div class="container py-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-3 py-1 mb-1">
                <i class="fas fa-user-check me-2"></i>ESPACE AGENT DE POINTAGE
            </span>
            <h1 class="h3 fw-bold text-white mb-1">Pointage QR Délégué des Réunions</h1>
            <p class="text-secondary small mb-0">Autorisation strictement limitée aux réunions qui vous sont attribuées.</p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <span id="netStatusBadge" class="badge bg-success px-3 py-2"><i class="fas fa-wifi me-1"></i>En ligne</span>
            <a href="mon-espace.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-left me-1"></i>Mon espace</a>
        </div>
    </div>

    <?php if ($acces_refuse_msg !== ''): ?>
        <div class="alert alert-danger border-0 shadow-sm mb-4">
            <i class="fas fa-ban me-2"></i><strong>Accès refusé :</strong> <?= e($acces_refuse_msg) ?>
        </div>
    <?php endif; ?>

    <?php if ($reunion_active && $suivi_active):
        $sid = (int)$reunion_active['id'];
        $ouvert = cslmdb_attendance_est_pointage_ouvert($reunion_active);
        $pointes_init = array_values(array_filter($suivi_active['presences'], static fn($p) => $p['statut_presence'] !== 'absent'));
    ?>
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
            <a href="pointage-agent.php" class="btn btn-sm btn-outline-light"><i class="fas fa-th-list me-1"></i>Toutes mes réunions</a>
            <div class="btn-group">
                <a href="pointage-agent.php?seance=<?= $sid ?>&mode=scan" class="btn btn-sm <?= $mode === 'scan' ? 'btn-info text-dark fw-bold' : 'btn-outline-info' ?>"><i class="fas fa-qrcode me-1"></i>Scanner</a>
                <a href="pointage-agent.php?seance=<?= $sid ?>&mode=liste" class="btn btn-sm <?= $mode === 'liste' ? 'btn-info text-dark fw-bold' : 'btn-outline-info' ?>"><i class="fas fa-users me-1"></i>Pointages (<?= count($pointes_init) ?>)</a>
            </div>
        </div>

        <div class="card card-glass border-info border-opacity-25 mb-4">
            <div class="card-body p-3 p-md-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div>
                        <span class="badge <?= $ouvert ? 'bg-success' : 'bg-danger' ?> mb-1"><?= $ouvert ? 'Pointage ouvert' : 'Pointage fermé' ?></span>
                        <h2 class="h5 text-white fw-bold mb-0"><?= e($reunion_active['titre']) ?></h2>
                        <small class="text-secondary"><?= e(date('d/m/Y H:i', strtotime($reunion_active['date_seance']))) ?> · <?= e($reunion_active['lieu']) ?></small>
                    </div>
                    <div class="d-flex gap-2 text-center">
                        <div class="px-3 py-2 rounded bg-dark bg-opacity-50 border border-info border-opacity-25">
                            <div class="h5 text-info mb-0" id="agentTotalPointes"><?= count($pointes_init) ?></div>
                            <small class="text-secondary" style="font-size:.7rem;">Total pointés</small>
                        </div>
                        <div class="px-3 py-2 rounded bg-dark bg-opacity-50 border border-success border-opacity-25">
                            <div class="h5 text-success mb-0" id="agentMesScans"><?= (int)$reunion_active['mes_pointages'] ?></div>
                            <small class="text-secondary" style="font-size:.7rem;">Mes scans</small>
                        </div>
                    </div>
                </div>

                <!-- Préparation & File d'attente hors-ligne chiffrée -->
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 p-2 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25">
                    <div class="small" id="offlineReadyStatus">
                        <i class="fas fa-database text-info me-1"></i>Préparation du mode hors-ligne...
                    </div>
                    <button type="button" id="btnPrepareOffline" class="btn btn-sm btn-outline-info">
                        <i class="fas fa-download me-1"></i>Mettre à jour cache hors-ligne
                    </button>
                </div>

                <div id="offlineQueueBanner" class="alert alert-warning border-0 d-none mb-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="small">
                            <i class="fas fa-exclamation-triangle me-2"></i>
                            <strong>Mode hors ligne chiffré :</strong> <span id="offlineQueueCount">0</span> pointage(s) en attente de validation serveur (non encore confirmés).
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" id="btnSyncOffline" class="btn btn-sm btn-dark fw-semibold"><i class="fas fa-sync me-1"></i>Synchroniser maintenant</button>
                            <button type="button" id="btnExportOfflineJson" class="btn btn-sm btn-outline-dark fw-semibold"><i class="fas fa-file-export me-1"></i>Exporter fichier (.json)</button>
                        </div>
                    </div>
                    <div id="offlineSyncReport" class="small mt-2"></div>
                </div>

                <?php if ($mode === 'scan'): ?>
                    <?php if (!$ouvert): ?>
                        <div class="alert alert-danger border-0 mb-3">
                            <i class="fas fa-lock me-2"></i>Le pointage de cette réunion est fermé. Aucun nouveau scan ordinaire ne peut être validé.
                        </div>
                    <?php else: ?>
                        <div class="row g-3">
                            <div class="col-lg-6">
                                <div class="p-3 rounded bg-dark bg-opacity-75 border border-info border-opacity-25">
                                    <div class="d-grid gap-2 mb-3">
                                        <button type="button" id="btnStartAgentScan" class="btn btn-info text-dark fw-bold btn-lg py-3">
                                            <i class="fas fa-camera me-2"></i>Démarrer le scanner
                                        </button>
                                        <label for="agentQrFileInput" class="btn btn-outline-info btn-sm mb-0 py-2">
                                            <i class="fas fa-image me-2"></i>Scanner depuis une photo du badge
                                        </label>
                                        <input type="file" id="agentQrFileInput" accept="image/*" capture="environment" class="d-none">
                                        <button type="button" id="btnStopAgentScan" class="btn btn-outline-danger btn-sm d-none">
                                            <i class="fas fa-stop-circle me-1"></i>Arrêter le scanner
                                        </button>
                                    </div>
                                    <div id="agent-qr-reader" class="rounded overflow-hidden mb-3" style="width:100%;"></div>

                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <label class="small text-secondary mb-0" for="toggleSoundScan"><i class="fas fa-volume-up me-1"></i>Son de confirmation</label>
                                        <div class="form-check form-switch mb-0">
                                            <input class="form-check-input" type="checkbox" id="toggleSoundScan" checked>
                                        </div>
                                    </div>

                                    <div class="input-group">
                                        <input type="text" id="agentManualInput" class="form-control bg-dark text-white border-secondary" placeholder="N° carte (CSLMDB-2026-...) ou jeton QR">
                                        <button type="button" id="btnAgentManual" class="btn btn-success fw-semibold">Valider</button>
                                    </div>
                                </div>
                            </div>

                            <div class="col-lg-6 d-flex flex-column gap-3">
                                <div id="agentScanFeedback" class="p-4 rounded bg-dark bg-opacity-75 border border-secondary border-opacity-25">
                                    <div class="text-center text-secondary py-3">
                                        <i class="fas fa-qrcode fa-2x text-info opacity-50 mb-2"></i>
                                        <div class="small">Prêt pour le contrôle. Scannez la carte numérique d'un membre.</div>
                                    </div>
                                </div>

                                <button class="btn btn-outline-info btn-sm w-100" type="button" data-bs-toggle="collapse" data-bs-target="#collapseQuickList">
                                    <i class="fas fa-list me-2"></i>Accès rapide : membres déjà pointés (<span id="quickListCnt"><?= count($pointes_init) ?></span>)
                                </button>
                                <div class="collapse" id="collapseQuickList">
                                    <div class="p-2 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25" style="max-height:240px; overflow-y:auto;" id="quickListBody">
                                        <?php foreach (array_slice($pointes_init, 0, 20) as $pi): ?>
                                            <div class="d-flex justify-content-between align-items-center py-1 border-bottom border-secondary border-opacity-25 small">
                                                <span><strong><?= e($pi['prenom'] . ' ' . $pi['nom']) ?></strong> <span class="text-info font-monospace"><?= e($pi['numero_membre'] ?: '') ?></span></span>
                                                <span class="badge <?= $pi['statut_presence'] === 'present' ? 'bg-success' : 'bg-warning text-dark' ?>"><?= e(date('H:i', strtotime($pi['heure_pointage']))) ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <!-- Mode consultation des pointages -->
                    <h3 class="h6 text-info fw-bold mb-3">Membres déjà pointés sur cette réunion (<?= count($pointes_init) ?>)</h3>
                    <?php if (empty($pointes_init)): ?>
                        <p class="text-secondary small mb-0">Aucun membre encore pointé sur cette réunion.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-dark table-sm align-middle mb-0">
                                <thead><tr class="text-info small"><th>Membre</th><th>N° Carte</th><th>Classe</th><th>Heure</th><th>Statut</th></tr></thead>
                                <tbody>
                                    <?php foreach ($pointes_init as $pi): ?>
                                        <tr>
                                            <td>
                                                <div class="d-flex align-items-center gap-2">
                                                    <img src="<?= e($pi['photo_url']) ?>" onerror="this.src='assets/default-avatar.svg'" class="rounded-circle" style="width:30px;height:30px;object-fit:cover;">
                                                    <strong class="small"><?= e($pi['prenom'] . ' ' . $pi['nom']) ?></strong>
                                                </div>
                                            </td>
                                            <td class="small font-monospace text-info"><?= e($pi['numero_membre'] ?: '-') ?></td>
                                            <td class="small text-secondary"><?= e($pi['classe'] ?: ucfirst($pi['profile_type'])) ?></td>
                                            <td class="small"><?= e(date('H:i:s', strtotime($pi['heure_pointage']))) ?></td>
                                            <td><span class="badge <?= $pi['statut_presence'] === 'present' ? 'bg-success' : 'bg-warning text-dark' ?>"><?= e($pi['statut_presence']) ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- Liste des réunions attribuées à l'agent -->
    <div class="card card-glass">
        <div class="card-body p-4">
            <h2 class="h5 text-white fw-bold mb-3"><i class="fas fa-calendar-check text-info me-2"></i>Mes réunions attribuées (<?= count($mes_reunions) ?>)</h2>
            <?php if (empty($mes_reunions)): ?>
                <div class="text-center py-4">
                    <i class="fas fa-user-clock fa-2x text-secondary mb-2"></i>
                    <p class="text-secondary mb-0">Aucune réunion ne vous est actuellement attribuée en tant qu'agent actif.</p>
                </div>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($mes_reunions as $r):
                        $ouvert_r = cslmdb_attendance_est_pointage_ouvert($r);
                        $clot_r = (($r['statut_reunion'] ?? '') === 'cloturee' || !empty($r['cloturee_at']));
                    ?>
                        <div class="col-md-6">
                            <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 h-100 d-flex flex-column">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="badge <?= $clot_r ? 'bg-secondary' : ($ouvert_r ? 'bg-success' : 'bg-warning text-dark') ?>">
                                        <?= $clot_r ? 'Clôturée' : ($ouvert_r ? 'Ouverte au pointage' : 'Planifiée / En pause') ?>
                                    </span>
                                    <span class="badge bg-info text-dark"><?= (int)$r['nb_pointes'] ?> pointé(s)</span>
                                </div>
                                <h3 class="h6 text-white fw-bold mb-1"><?= e($r['titre']) ?></h3>
                                <div class="small text-secondary mb-3 flex-grow-1">
                                    <div><i class="fas fa-clock text-info me-1"></i><?= e(date('d/m/Y H:i', strtotime($r['date_seance']))) ?></div>
                                    <div><i class="fas fa-map-marker-alt text-info me-1"></i><?= e($r['lieu']) ?></div>
                                    <div><i class="fas fa-check-double text-success me-1"></i>Mes pointages : <strong><?= (int)$r['mes_pointages'] ?></strong></div>
                                </div>
                                <div class="d-flex flex-wrap gap-2 mt-auto">
                                    <?php if ($ouvert_r): ?>
                                        <a href="pointage-agent.php?seance=<?= (int)$r['id'] ?>&mode=scan" class="btn btn-sm btn-info text-dark fw-bold flex-grow-1">
                                            <i class="fas fa-qrcode me-1"></i>Ouvrir le scanner
                                        </a>
                                    <?php endif; ?>
                                    <a href="pointage-agent.php?seance=<?= (int)$r['id'] ?>&mode=liste" class="btn btn-sm btn-outline-light flex-grow-1">
                                        <i class="fas fa-list me-1"></i>Consulter les pointages
                                    </a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($reunion_active && $mode === 'scan'): ?>
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
(function () {
    const seanceId = <?= (int)$reunion_active['id'] ?>;
    const agentMembreId = <?= (int)$membre_id ?>;
    const csrfToken = <?= json_encode(cslmdb_csrf_token()) ?>;
    const feedbackBox = document.getElementById('agentScanFeedback');
    const netBadge = document.getElementById('netStatusBadge');
    const queueBanner = document.getElementById('offlineQueueBanner');
    const queueCntEl = document.getElementById('offlineQueueCount');
    const syncReportEl = document.getElementById('offlineSyncReport');
    const readyStatusEl = document.getElementById('offlineReadyStatus');
    const QUEUE_KEY = 'cslmdb_offline_scans_v2_' + seanceId;
    const AES_KEY_STORE = 'cslmdb_offline_aes_v2';
    const PACK_KEY = 'cslmdb_offline_pack_v2_' + seanceId;

    let lastCode = '', lastAt = 0;
    let qrScanner = null;

    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/sw-pointage.js').catch(() => {});
    }

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = String(s || '');
        return d.innerHTML;
    }

    function playBeep(ok) {
        const chk = document.getElementById('toggleSoundScan');
        if (!chk || !chk.checked) return;
        try {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!AudioCtx) return;
            const ctx = new AudioCtx();
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.connect(gain); gain.connect(ctx.destination);
            osc.type = ok ? 'sine' : 'triangle';
            osc.frequency.value = ok ? 880 : 320;
            gain.gain.setValueAtTime(0.12, ctx.currentTime);
            osc.start();
            osc.stop(ctx.currentTime + (ok ? 0.12 : 0.22));
        } catch (e) {}
    }

    function updateNetUI() {
        const on = navigator.onLine;
        if (netBadge) {
            netBadge.className = 'badge px-3 py-2 ' + (on ? 'bg-success' : 'bg-danger');
            netBadge.innerHTML = on ? '<i class="fas fa-wifi me-1"></i>En ligne' : '<i class="fas fa-exclamation-triangle me-1"></i>Hors ligne';
        }
    }
    window.addEventListener('online', () => { updateNetUI(); syncOfflineQueue(); });
    window.addEventListener('offline', updateNetUI);
    updateNetUI();

    async function sha256Hex(str) {
        if (!window.crypto || !window.crypto.subtle) return '';
        const buf = await window.crypto.subtle.digest('SHA-256', new TextEncoder().encode(String(str || '')));
        return Array.from(new Uint8Array(buf)).map(b => b.toString(16).padStart(2, '0')).join('');
    }

    function extractTokenOrNum(code) {
        const s = String(code || '').trim();
        let m = s.match(/[?&]token=([a-f0-9]{16,64})(?:&|$)/i)
            || s.match(/\/verification-membre\/([a-f0-9]{16,64})\/?(?:\?.*)?$/i)
            || s.match(/^([a-f0-9]{16,64})$/i);
        if (m) return { type: 'token', val: m[1].toLowerCase() };
        return { type: 'num', val: s.toUpperCase() };
    }

    function renderPackStatus() {
        if (!readyStatusEl) return;
        try {
            const raw = localStorage.getItem(PACK_KEY);
            if (!raw) {
                readyStatusEl.innerHTML = '<span class="text-warning"><i class="fas fa-exclamation-circle me-1"></i>Cache hors-ligne vide : cliquez « Mettre à jour » tant que vous avez Internet.</span>';
                return;
            }
            const p = JSON.parse(raw);
            readyStatusEl.innerHTML = '<span class="text-success"><i class="fas fa-check-circle me-1"></i>Prêt hors-ligne (' + (p.cartes ? p.cartes.length : 0) + ' carte(s) en cache)</span>';
        } catch (e) {}
    }

    async function preparerPackHorsLigne() {
        if (!navigator.onLine) {
            renderPackStatus();
            return;
        }
        try {
            const r = await fetch('pointage-agent.php?ajax_offline_pack=1&seance=' + seanceId, { cache: 'no-store' });
            if (!r.ok) return;
            const d = await r.json();
            if (d.ok && Array.isArray(d.cartes)) {
                localStorage.setItem(PACK_KEY, JSON.stringify({ generated_at: d.generated_at, cartes: d.cartes }));
                renderPackStatus();
            }
        } catch (e) { renderPackStatus(); }
    }
    const btnPrep = document.getElementById('btnPrepareOffline');
    if (btnPrep) btnPrep.addEventListener('click', preparerPackHorsLigne);
    renderPackStatus();
    preparerPackHorsLigne();

    async function lookupLocalCard(code) {
        try {
            const raw = localStorage.getItem(PACK_KEY);
            if (!raw) return null;
            const pack = JSON.parse(raw);
            if (!pack || !Array.isArray(pack.cartes)) return null;
            const parsed = extractTokenOrNum(code);
            if (parsed.type === 'token') {
                const h = await sha256Hex(parsed.val);
                return pack.cartes.find(c => c.t === h) || null;
            }
            return pack.cartes.find(c => c.n === parsed.val) || null;
        } catch (e) { return null; }
    }

    // Chiffrement AES-GCM 256 bits persistant dans localStorage (survit fermeture / redémarrage)
    async function getAesKey() {
        if (!window.crypto || !window.crypto.subtle) return null;
        let rawB64 = localStorage.getItem(AES_KEY_STORE);
        if (!rawB64) {
            const bytes = window.crypto.getRandomValues(new Uint8Array(32));
            rawB64 = btoa(String.fromCharCode(...bytes));
            localStorage.setItem(AES_KEY_STORE, rawB64);
        }
        const rawBytes = Uint8Array.from(atob(rawB64), c => c.charCodeAt(0));
        return await window.crypto.subtle.importKey('raw', rawBytes, { name: 'AES-GCM' }, false, ['encrypt', 'decrypt']);
    }

    async function loadQueue() {
        const raw = localStorage.getItem(QUEUE_KEY);
        if (!raw) return [];
        try {
            const pkg = JSON.parse(raw);
            if (pkg.plain) return pkg.items || [];
            const key = await getAesKey();
            if (!key) return [];
            const iv = Uint8Array.from(atob(pkg.iv), c => c.charCodeAt(0));
            const ct = Uint8Array.from(atob(pkg.ct), c => c.charCodeAt(0));
            const buf = await window.crypto.subtle.decrypt({ name: 'AES-GCM', iv: iv }, key, ct);
            return JSON.parse(new TextDecoder().decode(buf));
        } catch (e) { return []; }
    }

    async function saveQueue(items) {
        if (!items.length) {
            localStorage.removeItem(QUEUE_KEY);
            refreshQueueBanner(0);
            return;
        }
        const key = await getAesKey();
        if (key) {
            const iv = window.crypto.getRandomValues(new Uint8Array(12));
            const pt = new TextEncoder().encode(JSON.stringify(items));
            const ct = new Uint8Array(await window.crypto.subtle.encrypt({ name: 'AES-GCM', iv: iv }, key, pt));
            localStorage.setItem(QUEUE_KEY, JSON.stringify({
                iv: btoa(String.fromCharCode(...iv)),
                ct: btoa(String.fromCharCode(...ct))
            }));
        } else {
            localStorage.setItem(QUEUE_KEY, JSON.stringify({ plain: true, items: items }));
        }
        refreshQueueBanner(items.length);
    }

    function refreshQueueBanner(len) {
        if (!queueBanner || !queueCntEl) return;
        queueCntEl.textContent = len;
        if (len > 0) queueBanner.classList.remove('d-none');
        else queueBanner.classList.add('d-none');
    }

    async function enqueueOfflineScan(code) {
        const items = await loadQueue();
        const parsed = extractTokenOrNum(code);
        const dupLocal = items.find(it => extractTokenOrNum(it.code).val === parsed.val);
        const localCard = await lookupLocalCard(code);

        if (dupLocal) {
            if (feedbackBox) {
                feedbackBox.innerHTML = '<div class="alert alert-warning mb-0">'
                    + '<strong><i class="fas fa-exclamation-triangle me-2"></i>Déjà scanné localement sur cet appareil (en attente de synchro)</strong>'
                    + (localCard ? '<div class="small mt-1 text-dark fw-semibold">' + esc(localCard.nom) + ' (' + esc(localCard.n) + ')</div>' : '')
                    + '</div>';
            }
            return;
        }

        const uuid = 'sc_' + Date.now() + '_' + Math.random().toString(36).slice(2, 10);
        const capIso = new Date().toISOString();
        items.push({ uuid: uuid, seance_id: seanceId, code: code, captured_at: capIso });
        await saveQueue(items);
        if (feedbackBox) {
            let infoHtml = '';
            if (localCard) {
                infoHtml = '<div class="mt-2 p-2 rounded bg-dark text-white small">'
                    + '<strong>' + esc(localCard.nom) + '</strong> · <span class="text-info font-monospace">' + esc(localCard.n) + '</span>'
                    + (localCard.cs ? ' · ' + esc(localCard.cs) : '')
                    + (!localCard.ok ? ' <span class="badge bg-danger ms-1">Carte inactive dans le cache</span>' : '')
                    + '</div>';
            }
            feedbackBox.innerHTML = '<div class="alert alert-warning mb-0">'
                + '<strong><i class="fas fa-cloud-upload-alt me-2"></i>Hors ligne — Scan sauvegardé localement (non encore confirmé par le serveur)</strong>'
                + '<div class="small mt-1">Stocké en file chiffrée AES-GCM. La validation finale se fera dès la reconnexion ou via export JSON au responsable.</div>'
                + infoHtml
                + '</div>';
        }
    }

    async function syncOfflineQueue() {
        const items = await loadQueue();
        if (!items.length || !navigator.onLine) {
            refreshQueueBanner(items.length);
            return;
        }
        const rest = [];
        const logs = [];
        for (const it of items) {
            try {
                const resp = await fetch('pointage-agent.php?ajax_scan=1', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        seance_id: it.seance_id,
                        code: it.code,
                        csrf_token: csrfToken,
                        client_scan_uuid: it.uuid,
                        captured_at: it.captured_at,
                        source_scan: 'offline_sync'
                    })
                });
                const d = await resp.json();
                logs.push(esc(d.message) + (d.membre ? ' (' + esc(d.membre.nom_complet) + ')' : ''));
            } catch (e) {
                rest.push(it);
            }
        }
        await saveQueue(rest);
        if (syncReportEl && logs.length) {
            syncReportEl.innerHTML = 'Dernière synchro : ' + logs.join(' · ');
        }
        refreshLiveList();
    }

    const btnExportJson = document.getElementById('btnExportOfflineJson');
    if (btnExportJson) {
        btnExportJson.addEventListener('click', async () => {
            const items = await loadQueue();
            if (!items.length) return;
            const payload = {
                format: 'cslmdb-offline-scans-v1',
                seance_id: seanceId,
                agent_membre_id: agentMembreId,
                exported_at: new Date().toISOString(),
                scans: items
            };
            const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'pointage-hors-ligne-reunion-' + seanceId + '-agent-' + agentMembreId + '.json';
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
        });
    }

    const btnSync = document.getElementById('btnSyncOffline');
    if (btnSync) btnSync.addEventListener('click', syncOfflineQueue);
    loadQueue().then(items => refreshQueueBanner(items.length));

    async function refreshLiveList() {
        if (!navigator.onLine) return;
        try {
            const r = await fetch('pointage-agent.php?ajax_list=1&seance=' + seanceId, { cache: 'no-store' });
            if (!r.ok) return;
            const d = await r.json();
            if (!d.ok) return;
            const totEl = document.getElementById('agentTotalPointes');
            const mesEl = document.getElementById('agentMesScans');
            const qCntEl = document.getElementById('quickListCnt');
            const qBody = document.getElementById('quickListBody');
            if (totEl) totEl.textContent = d.total_pointes;
            if (mesEl) mesEl.textContent = d.mes_scans;
            if (qCntEl) qCntEl.textContent = d.total_pointes;
            if (qBody && Array.isArray(d.liste)) {
                qBody.innerHTML = d.liste.slice(0, 25).map(p =>
                    '<div class="d-flex justify-content-between align-items-center py-1 border-bottom border-secondary border-opacity-25 small">'
                    + '<span><strong>' + esc(p.nom_complet) + '</strong> <span class="text-info font-monospace">' + esc(p.numero_membre) + '</span></span>'
                    + '<span class="badge ' + (p.statut === 'present' ? 'bg-success' : 'bg-warning text-dark') + '">' + esc(p.heure) + '</span></div>'
                ).join('');
            }
        } catch (e) {}
    }
    setInterval(refreshLiveList, 6000);

    async function traiterScanAgent(code) {
        code = String(code || '').trim();
        if (!code) return;
        const now = Date.now();
        if (code === lastCode && (now - lastAt) < 2500) return;
        lastCode = code; lastAt = now;

        if (!navigator.onLine) {
            playBeep(false);
            await enqueueOfflineScan(code);
            return;
        }

        if (feedbackBox) {
            feedbackBox.innerHTML = '<div class="text-info text-center py-3"><i class="fas fa-spinner fa-spin me-2"></i>Validation serveur en cours...</div>';
        }
        try {
            const uuid = 'on_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8);
            const resp = await fetch('pointage-agent.php?ajax_scan=1', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ seance_id: seanceId, code: code, csrf_token: csrfToken, client_scan_uuid: uuid, source_scan: 'agent_online' })
            });
            const data = await resp.json();
            playBeep(!!data.ok);

            const m = data.membre || null;
            const cls = data.ok ? 'border-success bg-success bg-opacity-10' : (data.duplicate ? 'border-warning bg-warning bg-opacity-10' : 'border-danger bg-danger bg-opacity-10');
            const txtCls = data.ok ? 'text-success' : (data.duplicate ? 'text-warning' : 'text-danger');

            let html = '<div class="p-3 rounded border ' + cls + '">';
            html += '<div class="h6 fw-bold mb-2 ' + txtCls + '">' + esc(data.message) + '</div>';
            if (data.detail) html += '<div class="small text-secondary mb-2">' + esc(data.detail) + '</div>';
            if (m) {
                html += '<div class="d-flex align-items-center gap-3">';
                if (m.photo_url) html += '<img src="' + esc(m.photo_url) + '" class="rounded-circle border border-info" style="width:62px;height:62px;object-fit:cover;">';
                html += '<div>';
                html += '<div class="fw-bold text-white">' + esc(m.nom_complet) + '</div>';
                html += '<div class="small text-info font-monospace">' + esc(m.numero_membre) + '</div>';
                html += '<div class="small text-light">' + esc(m.classe_serie || m.type_membre || '') + '</div>';
                if (m.heure) html += '<div class="small text-secondary">' + esc((m.statut_presence || '').toUpperCase()) + ' · ' + esc(m.heure) + '</div>';
                html += '</div></div>';
            }
            html += '</div>';
            if (feedbackBox) feedbackBox.innerHTML = html;
            refreshLiveList();
        } catch (err) {
            playBeep(false);
            await enqueueOfflineScan(code);
        }
    }

    const btnManual = document.getElementById('btnAgentManual');
    const inputManual = document.getElementById('agentManualInput');
    if (btnManual && inputManual) {
        btnManual.addEventListener('click', () => { traiterScanAgent(inputManual.value); inputManual.value = ''; inputManual.focus(); });
        inputManual.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); traiterScanAgent(inputManual.value); inputManual.value = ''; } });
    }

    const btnStart = document.getElementById('btnStartAgentScan');
    const btnStop = document.getElementById('btnStopAgentScan');
    const agentScanCfg = {
        fps: 10,
        qrbox: (w, h) => {
            const s = Math.max(170, Math.floor(Math.min(w, h) * 0.72));
            return { width: s, height: s };
        }
    };
    if (btnStart && btnStop && window.Html5Qrcode) {
        btnStart.addEventListener('click', async () => {
            if (qrScanner) return;
            qrScanner = new Html5Qrcode('agent-qr-reader');
            try {
                await qrScanner.start({ facingMode: 'environment' }, agentScanCfg, (decoded) => traiterScanAgent(decoded));
                btnStart.classList.add('d-none');
                btnStop.classList.remove('d-none');
            } catch (e) {
                try {
                    const cams = await Html5Qrcode.getCameras();
                    if (cams && cams.length) {
                        const back = cams.find(c => /back|rear|environment|arrière/i.test(c.label || '')) || cams[0];
                        await qrScanner.start(back.id, agentScanCfg, (decoded) => traiterScanAgent(decoded));
                        btnStart.classList.add('d-none');
                        btnStop.classList.remove('d-none');
                        return;
                    }
                } catch (e2) {}
                qrScanner = null;
                if (feedbackBox) feedbackBox.innerHTML = '<div class="alert alert-warning mb-0">Caméra bloquée ou absente : utilisez « Scanner depuis une photo du badge » ou la saisie manuelle du N° de carte.</div>';
            }
        });
        btnStop.addEventListener('click', async () => {
            if (!qrScanner) return;
            try { await qrScanner.stop(); } catch (e) {}
            qrScanner = null;
            btnStop.classList.add('d-none');
            btnStart.classList.remove('d-none');
        });
    }
    const agentFileInput = document.getElementById('agentQrFileInput');
    if (agentFileInput && window.Html5Qrcode) {
        agentFileInput.addEventListener('change', async (ev) => {
            const f = ev.target.files && ev.target.files[0];
            if (!f) return;
            const fileScanner = new Html5Qrcode('agent-qr-reader');
            try {
                const decoded = await fileScanner.scanFile(f, false);
                traiterScanAgent(decoded);
            } catch (err) {
                playBeep(false);
                if (feedbackBox) feedbackBox.innerHTML = '<div class="alert alert-danger mb-0">QR code non détecté sur cette photo. Rapprochez-vous du QR du badge et réessayez.</div>';
            } finally {
                agentFileInput.value = '';
            }
        });
    }
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
