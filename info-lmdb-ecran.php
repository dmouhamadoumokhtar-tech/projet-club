<?php
/**
 * Info-LMDB — Écran d'affichage numérique du Hall (Lycée Maba Diakhou Ba)
 * Actualisation automatique toutes les 45s, reconnexion auto, horloge temps réel,
 * QR code vers le portail mobile et cache local en cas de coupure Internet.
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_info_lmdb($mysqli);

if (isset($_GET['ajax_feed'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    $flux = cslmdb_info_lmdb_charger_flux_public($mysqli, [], 12);
    $categories = cslmdb_info_lmdb_categories();
    $clean = function ($rows) use ($categories) {
        return array_map(function ($r) use ($categories) {
            $cat = $categories[$r['categorie']] ?? $categories['autre'];
            $cible = ($r['portee'] === 'niveau' && !empty($r['niveau_cible']))
                ? 'Niveau ' . $r['niveau_cible']
                : (($r['portee'] === 'classes' && !empty($r['classes_cibles']))
                    ? trim(str_replace(',', ', ', trim((string) $r['classes_cibles'], ',')))
                    : 'Tout le lycée');
            return [
                'id'         => (int) $r['id'],
                'titre'      => (string) $r['titre'],
                'contenu'    => tronquerTexte((string) $r['contenu'], 190),
                'cat_label'  => $cat['label'],
                'cat_badge'  => $cat['badge'],
                'cible'      => $cible,
                'club_nom'   => (string) ($r['club_nom'] ?? ''),
                'est_urgent' => !empty($r['est_urgent']),
                'expire_at'  => !empty($r['expire_at']) ? date('d/m à H\hi', strtotime($r['expire_at'])) : '',
                'auteur'     => (string) $r['auteur_nom'],
                'date'       => date('d/m/Y H:i', strtotime($r['created_at'])),
            ];
        }, $rows);
    };
    echo json_encode([
        'ok'       => true,
        'alertes'  => $clean($flux['alertes']),
        'annonces' => $clean($flux['annonces']),
        'emplois'  => array_slice(array_map(function ($e) {
            return [
                'classe_nom' => (string) $e['classe_nom'],
                'titre'      => (string) $e['titre'],
                'updated'    => date('d/m à H\hi', strtotime($e['updated_at'])),
            ];
        }, $flux['emplois']), 0, 8),
        'sync_at'  => date('H:i:s'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$fluxInit = cslmdb_info_lmdb_charger_flux_public($mysqli, [], 12);
$portailUrl = rtrim(cslmdb_base_url(), '/') . '/info-lmdb.php';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Info-LMDB — Écran du Hall | Lycée Maba Diakhou Ba</title>
    <link rel="icon" type="image/png" href="/assets/logo-cslmdb.png?v=20261213">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;600;800&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <style>
        body {
            background: radial-gradient(circle at top right, #0f2d56 0%, #020c1b 65%);
            color: #e2e8f0;
            font-family: 'Outfit', sans-serif;
            min-height: 100vh;
            overflow-x: hidden;
        }
        .hall-header {
            background: rgba(10, 25, 47, 0.9);
            border-bottom: 2px solid rgba(100, 255, 218, 0.35);
            padding: 1rem 1.75rem;
        }
        .hall-clock {
            font-family: 'Space Mono', monospace;
            font-size: clamp(1.8rem, 3.2vw, 2.8rem);
            font-weight: 700;
            color: #64ffda;
            line-height: 1;
        }
        .hall-card {
            background: rgba(17, 34, 64, 0.72);
            border: 1px solid rgba(100, 255, 218, 0.18);
            border-radius: 14px;
            padding: 1.1rem 1.25rem;
        }
        .hall-urgent {
            background: linear-gradient(135deg, rgba(153, 27, 27, 0.45), rgba(127, 29, 29, 0.25));
            border: 1.5px solid #ef4444;
        }
        .qr-frame {
            background: #ffffff;
            border-radius: 14px;
            padding: 12px;
            display: inline-block;
            box-shadow: 0 10px 28px rgba(0, 0, 0, 0.4);
        }
    </style>
</head>
<body class="d-flex flex-column">
    <header class="hall-header d-flex flex-wrap align-items-center justify-content-between gap-3">
        <div class="d-flex align-items-center gap-3">
            <img src="assets/logo-cslmdb.png" alt="Logo CSLMDB" style="width:54px;height:54px;border-radius:50%;background:#fff;padding:2px;">
            <div>
                <div class="text-uppercase fw-bold" style="color:#64ffda;letter-spacing:0.1em;font-size:0.8rem;">
                    LYCÉE MABA DIAKHOU BA • LABORATOIRE NUMÉRIQUE CSLMDB
                </div>
                <h1 class="h3 text-white fw-bold mb-0">INFO-LMDB — TABLEAU D'AFFICHAGE DU HALL</h1>
            </div>
        </div>
        <div class="d-flex align-items-center gap-4">
            <div class="text-end">
                <div class="hall-clock" id="hallClock">--:--:--</div>
                <div class="small text-info" id="hallDate">—</div>
            </div>
            <div class="text-end">
                <span class="badge bg-success mb-1 d-inline-block" id="hallNetBadge"><i class="fas fa-circle me-1"></i>En direct</span>
                <div class="small text-muted" id="hallLastSync">Synchro : <?php echo date('H:i:s'); ?></div>
                <a href="info-lmdb.php" class="small text-info text-decoration-none"><i class="fas fa-arrow-left me-1"></i>Portail mobile</a>
            </div>
        </div>
    </header>

    <main class="container-fluid px-4 py-4 flex-grow-1">
        <div class="row g-4">
            <!-- Colonne principale : Alertes + Annonces -->
            <div class="col-lg-8 d-flex flex-column gap-3">
                <div id="hallAlertesZone"></div>

                <div class="hall-card flex-grow-1">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h2 class="h5 text-white fw-bold mb-0">
                            <i class="fas fa-bullhorn me-2" style="color:#64ffda;"></i>Dernières annonces &amp; activités des clubs
                        </h2>
                        <span class="small text-muted">Actualisation auto toutes les 45 s</span>
                    </div>
                    <div id="hallAnnoncesGrid" class="row g-3"></div>
                </div>
            </div>

            <!-- Colonne latérale : QR Code + Emplois du temps récents -->
            <div class="col-lg-4 d-flex flex-column gap-4">
                <div class="hall-card text-center">
                    <div class="small text-uppercase fw-bold mb-2" style="color:#64ffda;letter-spacing:0.08em;">
                        <i class="fas fa-mobile-alt me-1"></i>Consulter sur votre téléphone
                    </div>
                    <div class="qr-frame my-2">
                        <canvas id="hallQrCanvas" width="170" height="170"></canvas>
                    </div>
                    <p class="small text-secondary mb-1">
                        Scannez ce QR code pour filtrer par classe, télécharger les emplois du temps et partager sur WhatsApp.
                    </p>
                    <div class="small font-monospace text-info"><?php echo e($portailUrl); ?></div>
                </div>

                <div class="hall-card flex-grow-1">
                    <h2 class="h5 text-white fw-bold mb-3">
                        <i class="fas fa-calendar-week me-2" style="color:#64ffda;"></i>Emplois du temps publiés
                    </h2>
                    <div id="hallEmploisList" class="d-flex flex-column gap-2"></div>
                </div>
            </div>
        </div>
    </main>

    <script src="js/qrcode-gen.js"></script>
    <script>
    (function () {
        const CACHE_KEY = 'cslmdb_info_hall_cache_v1';
        const portailUrl = <?php echo json_encode($portailUrl, JSON_UNESCAPED_SLASHES); ?>;

        // Horloge temps réel
        function tickClock() {
            const now = new Date();
            document.getElementById('hallClock').textContent = now.toLocaleTimeString('fr-FR');
            document.getElementById('hallDate').textContent = now.toLocaleDateString('fr-FR', {
                weekday: 'long', day: 'numeric', month: 'long', year: 'numeric'
            });
        }
        tickClock();
        setInterval(tickClock, 1000);

        // QR Code natif sans dépendance externe
        const qrCanvas = document.getElementById('hallQrCanvas');
        if (qrCanvas && window.CSLMDBQr) {
            window.CSLMDBQr.drawToCanvas(qrCanvas, portailUrl, {
                size: 170, quietZone: 2, darkColor: '#041229', lightColor: '#ffffff'
            });
        }

        function escHtml(s) {
            return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
        }

        function renderFeed(data) {
            const alertesZone = document.getElementById('hallAlertesZone');
            const annGrid = document.getElementById('hallAnnoncesGrid');
            const empList = document.getElementById('hallEmploisList');
            const syncEl = document.getElementById('hallLastSync');

            if (syncEl && data.sync_at) {
                syncEl.textContent = 'Synchro : ' + data.sync_at;
            }

            if (data.alertes && data.alertes.length > 0) {
                alertesZone.innerHTML = data.alertes.slice(0, 3).map(a => `
                    <div class="hall-card hall-urgent mb-2">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                            <span class="badge bg-danger fs-6"><i class="fas fa-bolt me-1"></i>ALERTE URGENTE</span>
                            <span class="badge bg-dark border border-danger">${escHtml(a.cible)}</span>
                            ${a.expire_at ? `<span class="small text-warning">Expire : ${escHtml(a.expire_at)}</span>` : ''}
                        </div>
                        <div class="h4 text-white fw-bold mb-1">${escHtml(a.titre)}</div>
                        <div class="text-light">${escHtml(a.contenu)}</div>
                    </div>
                `).join('');
            } else {
                alertesZone.innerHTML = '';
            }

            if (data.annonces && data.annonces.length > 0) {
                annGrid.innerHTML = data.annonces.slice(0, 6).map(a => `
                    <div class="col-md-6">
                        <div class="p-3 rounded-3 h-100" style="background: rgba(2, 12, 27, 0.65); border: 1px solid rgba(100,255,218,0.14);">
                            <div class="d-flex flex-wrap gap-1 mb-2">
                                <span class="badge bg-${escHtml(a.cat_badge)}">${escHtml(a.cat_label)}</span>
                                <span class="badge bg-dark border border-info text-info">${escHtml(a.cible)}</span>
                                ${a.club_nom ? `<span class="badge bg-success bg-opacity-25 text-success">${escHtml(a.club_nom)}</span>` : ''}
                            </div>
                            <div class="h6 text-white fw-bold mb-1">${escHtml(a.titre)}</div>
                            <div class="small text-secondary mb-2">${escHtml(a.contenu)}</div>
                            <div class="small text-muted">${escHtml(a.auteur)} • ${escHtml(a.date)}</div>
                        </div>
                    </div>
                `).join('');
            } else {
                annGrid.innerHTML = '<div class="col-12 text-center text-secondary py-5">Aucune annonce active pour le moment.</div>';
            }

            if (data.emplois && data.emplois.length > 0) {
                empList.innerHTML = data.emplois.map(e => `
                    <div class="d-flex justify-content-between align-items-center p-2 px-3 rounded-3" style="background: rgba(2,12,27,0.6); border: 1px solid rgba(255,255,255,0.08);">
                        <div>
                            <span class="badge bg-primary me-2">${escHtml(e.classe_nom)}</span>
                            <span class="small text-white">${escHtml(e.titre)}</span>
                        </div>
                        <span class="small text-muted">${escHtml(e.updated)}</span>
                    </div>
                `).join('');
            } else {
                empList.innerHTML = '<div class="small text-secondary">Les emplois du temps publiés apparaîtront ici.</div>';
            }
        }

        const initialData = <?php
            $categories = cslmdb_info_lmdb_categories();
            $fmt = function ($rows) use ($categories) {
                return array_map(function ($r) use ($categories) {
                    $cat = $categories[$r['categorie']] ?? $categories['autre'];
                    $cible = ($r['portee'] === 'niveau' && !empty($r['niveau_cible']))
                        ? 'Niveau ' . $r['niveau_cible']
                        : (($r['portee'] === 'classes' && !empty($r['classes_cibles']))
                            ? trim(str_replace(',', ', ', trim((string) $r['classes_cibles'], ',')))
                            : 'Tout le lycée');
                    return [
                        'id' => (int) $r['id'],
                        'titre' => (string) $r['titre'],
                        'contenu' => tronquerTexte((string) $r['contenu'], 190),
                        'cat_label' => $cat['label'],
                        'cat_badge' => $cat['badge'],
                        'cible' => $cible,
                        'club_nom' => (string) ($r['club_nom'] ?? ''),
                        'est_urgent' => !empty($r['est_urgent']),
                        'expire_at' => !empty($r['expire_at']) ? date('d/m à H\hi', strtotime($r['expire_at'])) : '',
                        'auteur' => (string) $r['auteur_nom'],
                        'date' => date('d/m/Y H:i', strtotime($r['created_at'])),
                    ];
                }, $rows);
            };
            echo json_encode([
                'ok' => true,
                'alertes' => $fmt($fluxInit['alertes']),
                'annonces' => $fmt($fluxInit['annonces']),
                'emplois' => array_slice(array_map(function ($e) {
                    return [
                        'classe_nom' => (string) $e['classe_nom'],
                        'titre' => (string) $e['titre'],
                        'updated' => date('d/m à H\hi', strtotime($e['updated_at'])),
                    ];
                }, $fluxInit['emplois']), 0, 8),
                'sync_at' => date('H:i:s'),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        ?>;

        renderFeed(initialData);
        try { localStorage.setItem(CACHE_KEY, JSON.stringify(initialData)); } catch (_) {}

        async function refreshHall() {
            const badge = document.getElementById('hallNetBadge');
            try {
                const resp = await fetch('info-lmdb-ecran.php?ajax_feed=1', { cache: 'no-store' });
                if (!resp.ok) throw new Error('HTTP ' + resp.status);
                const json = await resp.json();
                if (json && json.ok) {
                    renderFeed(json);
                    try { localStorage.setItem(CACHE_KEY, JSON.stringify(json)); } catch (_) {}
                    if (badge) {
                        badge.className = 'badge bg-success mb-1 d-inline-block';
                        badge.innerHTML = '<i class="fas fa-circle me-1"></i>En direct';
                    }
                }
            } catch (_) {
                if (badge) {
                    badge.className = 'badge bg-warning text-dark mb-1 d-inline-block';
                    badge.innerHTML = '<i class="fas fa-exclamation-triangle me-1"></i>Repli cache hors-ligne';
                }
                try {
                    const cached = localStorage.getItem(CACHE_KEY);
                    if (cached) renderFeed(JSON.parse(cached));
                } catch (__) {}
            }
        }

        setInterval(refreshHall, 45000);
        window.addEventListener('online', refreshHall);
    })();
    </script>
</body>
</html>
