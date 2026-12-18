<?php
/**
 * Visionneuse & Exportateur PDF A4 Paysage d'un Diplôme / Attestation CSLMDB.
 *
 * Modes :
 * - ?token=<jeton_acces>[&access=<edit_token>] : document officiel vérifié (contrôle d'accès strict)
 * - ?preview=1&type=<type_diplome>             : prévisualisation admin avant validation
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/fonctions.php';
require_once __DIR__ . '/includes/plateforme.php';
require_once __DIR__ . '/includes/modules/diplomes.php';
require_once __DIR__ . '/includes/diplome_renderer.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_diplomes($mysqli);

$isPreview = (($_GET['preview'] ?? '') === '1');
$catalogue = cslmdb_catalogue_distinctions();
$doc = null;
$erreurAcces = '';

if ($isPreview) {
    if (!estAdmin() || (function_exists('cslmdb_a_permission') && !cslmdb_a_permission('alumni'))) {
        http_response_code(403);
        $erreurAcces = "Accès réservé à l'administration pour la prévisualisation des modèles.";
    } else {
        $typePrev = (string) ($_GET['type'] ?? 'participation');
        if (!isset($catalogue[$typePrev])) {
            $typePrev = 'participation';
        }
        $exemples = [
            'participation' => ['nom' => 'Aïssatou Ndiaye', 'promo' => 'Promotion 2023', 'fonction' => 'Membre Commission Mathématiques'],
            'merite' => ['nom' => 'Cheikh Tidiane Diop', 'promo' => 'Promotion 2022', 'fonction' => 'Animateur Atelier Robotique'],
            'honneur' => ['nom' => 'Mouhamadou Abib Dramé', 'promo' => 'Promotion 2021', 'fonction' => 'Ancien Trésorier & Co-fondateur'],
            'haute_distinction' => ['nom' => 'Fatou Bintou Sow', 'promo' => 'Promotion 2020', 'fonction' => 'Ancienne Présidente du CSLMDB'],
            'membre_honneur' => ['nom' => 'Prof. Abdoulaye Fall', 'promo' => 'Promotion Fondatrice', 'fonction' => 'Professeur Encadreur Honoraire'],
        ];
        $ex = $exemples[$typePrev];
        $doc = [
            'type_diplome'        => $typePrev,
            'nom_complet'         => $ex['nom'],
            'ancienne_fonction'   => $ex['fonction'],
            'periode_ou_promo'    => $ex['promo'],
            'reference_numero'    => 'CSLMDB-' . $catalogue[$typePrev]['code'] . '-' . date('Y') . '-APERCU',
            'date_delivrance'     => date('Y-m-d'),
            'signataire_nom'      => 'Le Président du CSLMDB',
            'signataire_fonction' => 'Club Scientifique du Lycée Maba Diakhou Ba',
            'jeton_acces'         => 'preview',
        ];
    }
} else {
    $jeton = trim((string) ($_GET['token'] ?? ''));
    $accessToken = trim((string) ($_GET['access'] ?? ''));
    $row = ($jeton !== '') ? cslmdb_trouver_distinction_par_jeton($mysqli, $jeton) : null;

    if (!$row) {
        http_response_code(404);
        $erreurAcces = "Ce document officiel est introuvable ou le lien n'est plus valide.";
    } elseif (!cslmdb_utilisateur_peut_acceder_diplome($row, $accessToken)) {
        http_response_code(403);
        $erreurAcces = "Accès refusé : vous n'êtes pas autorisé à consulter ou télécharger le document personnel d'un autre Alumni.";
    } elseif ((int) ($row['genere'] ?? 0) !== 1 && !estAdmin()) {
        http_response_code(403);
        $erreurAcces = "Ce document n'a pas encore été généré définitivement par l'administration.";
    } else {
        $doc = $row;
    }
}

$titreDoc = $doc ? ($catalogue[$doc['type_diplome']]['titre'] ?? 'Diplôme CSLMDB') : 'Accès refusé';
$nomFichierPdf = 'CSLMDB_Document.pdf';
if ($doc) {
    $nomBrut = trim((string) ($doc['nom_complet'] ?? (($doc['prenom'] ?? '') . ' ' . ($doc['nom'] ?? ''))));
    $slugNom = preg_replace('/[^a-zA-Z0-9_-]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nomBrut) ?: 'Alumni');
    $nomFichierPdf = 'CSLMDB_' . ($catalogue[$doc['type_diplome']]['code'] ?? 'DOC') . '_' . trim($slugNom, '_') . '.pdf';
}
$baseUrl = function_exists('cslmdb_base_url') ? rtrim(cslmdb_base_url(), '/') : 'https://cslmdb.vercel.app';
$verifyUrl = $doc ? ($baseUrl . '/diplome.php?token=' . urlencode((string) ($doc['jeton_acces'] ?? ''))) : $baseUrl;

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($titreDoc, ENT_QUOTES, 'UTF-8'); ?> — CSLMDB</title>
    <link rel="icon" type="image/png" href="/assets/logo-cslmdb.png?v=20261213">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        <?php echo cslmdb_diplome_css_base(); ?>

        body {
            margin: 0;
            background: #0b1322;
            color: #e2e8f0;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        .toolbar-diplome {
            background: rgba(7, 20, 40, 0.96);
            border-bottom: 1px solid rgba(212, 175, 55, 0.35);
            padding: 12px 20px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            position: sticky;
            top: 0;
            z-index: 100;
        }
        .stage-diplome {
            flex: 1 1 auto;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px 16px 40px 16px;
            overflow: hidden;
        }
        .scale-frame {
            transform-origin: top center;
            box-shadow: 0 24px 64px rgba(0, 0, 0, 0.55);
            border-radius: 2px;
        }

        @media print {
            @page {
                size: A4 landscape;
                margin: 0;
            }
            html, body {
                width: 297mm;
                height: 210mm;
                margin: 0 !important;
                padding: 0 !important;
                background: #ffffff !important;
            }
            .toolbar-diplome, .no-print {
                display: none !important;
            }
            .stage-diplome {
                padding: 0 !important;
                margin: 0 !important;
                display: block !important;
            }
            .scale-frame {
                transform: none !important;
                box-shadow: none !important;
                width: 297mm !important;
                height: 210mm !important;
            }
        }
    </style>
</head>
<body>
    <?php if ($erreurAcces !== ''): ?>
        <div class="container py-5">
            <div class="card bg-dark text-white border-danger mx-auto" style="max-width: 560px;">
                <div class="card-body p-4 text-center">
                    <i class="fas fa-shield-alt fa-3x text-danger mb-3"></i>
                    <h1 class="h4 mb-3">Accès protégé</h1>
                    <p class="text-secondary mb-4"><?php echo htmlspecialchars($erreurAcces, ENT_QUOTES, 'UTF-8'); ?></p>
                    <div class="d-flex justify-content-center gap-2 flex-wrap">
                        <a href="/connexion.php" class="btn btn-info btn-sm"><i class="fas fa-sign-in-alt me-1"></i>Connexion membre</a>
                        <a href="/index.php" class="btn btn-outline-light btn-sm"><i class="fas fa-home me-1"></i>Accueil</a>
                    </div>
                </div>
            </div>
        </div>
    <?php else: ?>
        <div class="toolbar-diplome no-print">
            <div class="d-flex align-items-center gap-3">
                <img src="/assets/logo-cslmdb.png" alt="Logo CSLMDB" style="height:34px;width:34px;border-radius:50%;background:#fff;padding:2px;">
                <div>
                    <div class="fw-bold text-white small">
                        <?php echo htmlspecialchars($titreDoc, ENT_QUOTES, 'UTF-8'); ?>
                        <?php if ($isPreview): ?>
                            <span class="badge bg-warning text-dark ms-2">PRÉVISUALISATION MODÈLE</span>
                        <?php else: ?>
                            <span class="badge bg-success ms-2"><i class="fas fa-check-circle me-1"></i>Officiel</span>
                        <?php endif; ?>
                    </div>
                    <div class="text-secondary" style="font-size:12px;">
                        Réf. <?php echo htmlspecialchars((string) $doc['reference_numero'], ENT_QUOTES, 'UTF-8'); ?> • Format A4 Paysage (297 × 210 mm)
                    </div>
                </div>
            </div>

            <div class="d-flex align-items-center gap-2 flex-wrap">
                <?php if (!$isPreview): ?>
                    <button type="button" id="btnDownloadPdf" class="btn btn-warning btn-sm fw-bold">
                        <i class="fas fa-file-pdf me-1"></i> Télécharger PDF
                    </button>
                <?php endif; ?>
                <button type="button" onclick="window.print()" class="btn btn-info btn-sm fw-semibold">
                    <i class="fas fa-print me-1"></i> Imprimer / PDF Vectoriel
                </button>
                <?php if (estAdmin()): ?>
                    <a href="/admin/gestion-diplomes.php" class="btn btn-outline-light btn-sm">
                        <i class="fas fa-arrow-left me-1"></i> Console Admin
                    </a>
                <?php else: ?>
                    <a href="/alumni-diplomes.php<?php echo !empty($_GET['access']) ? '?access_token=' . urlencode((string) $_GET['access']) : ''; ?>" class="btn btn-outline-light btn-sm">
                        <i class="fas fa-arrow-left me-1"></i> Mes distinctions
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <div class="stage-diplome" id="stageDiplome">
            <div class="scale-frame" id="scaleFrame">
                <?php echo cslmdb_render_diplome_sheet($doc, ['logo_src' => '/assets/logo-cslmdb.png', 'verify_url' => $verifyUrl]); ?>
            </div>
        </div>

        <script src="/js/qrcode-gen.js"></script>
        <script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
        <script src="https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js"></script>
        <script>
        (function() {
            // Générer le QR code net via qrcode-gen.js
            document.querySelectorAll('.cslmdb-cert-qr-box[data-qr-url]').forEach(function(box) {
                var url = box.getAttribute('data-qr-url') || '';
                if (!url || typeof qrcode === 'undefined') return;
                try {
                    var qr = qrcode(0, 'M');
                    qr.addData(url);
                    qr.make();
                    box.innerHTML = qr.createSvgTag({ cellSize: 2, margin: 0 });
                    var svg = box.querySelector('svg');
                    if (svg) {
                        svg.style.width = '100%';
                        svg.style.height = '100%';
                    }
                } catch (e) {}
            });

            // Adapter l'échelle A4 paysage à la taille d'écran sans couper
            var stage = document.getElementById('stageDiplome');
            var frame = document.getElementById('scaleFrame');
            function fitSheet() {
                if (!stage || !frame) return;
                var sheet = frame.querySelector('.cslmdb-cert-sheet');
                if (!sheet) return;
                frame.style.transform = 'none';
                var availW = Math.max(280, stage.clientWidth - 28);
                var sheetW = sheet.offsetWidth || 1122;
                var ratio = Math.min(1, availW / sheetW);
                frame.style.transform = 'scale(' + ratio + ')';
                stage.style.minHeight = Math.round((sheet.offsetHeight || 794) * ratio + 48) + 'px';
            }
            window.addEventListener('resize', fitSheet);
            window.addEventListener('load', fitSheet);
            fitSheet();

            // Export PDF haute résolution A4 Paysage (297 x 210 mm)
            var btnPdf = document.getElementById('btnDownloadPdf');
            if (btnPdf) {
                btnPdf.addEventListener('click', async function() {
                    if (typeof html2canvas === 'undefined' || !window.jspdf || !window.jspdf.jsPDF) {
                        window.print();
                        return;
                    }
                    var oldHtml = btnPdf.innerHTML;
                    btnPdf.disabled = true;
                    btnPdf.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Génération PDF...';
                    try {
                        var sheet = frame.querySelector('.cslmdb-cert-sheet');
                        var prevTransform = frame.style.transform;
                        frame.style.transform = 'none';
                        if (document.fonts && document.fonts.ready) {
                            await document.fonts.ready;
                        }
                        var canvas = await html2canvas(sheet, {
                            scale: 2.5,
                            useCORS: true,
                            backgroundColor: null,
                            logging: false
                        });
                        frame.style.transform = prevTransform;

                        var imgData = canvas.toDataURL('image/jpeg', 0.96);
                        var pdf = new window.jspdf.jsPDF({
                            orientation: 'landscape',
                            unit: 'mm',
                            format: 'a4'
                        });
                        pdf.addImage(imgData, 'JPEG', 0, 0, 297, 210, undefined, 'FAST');
                        pdf.save(<?php echo json_encode($nomFichierPdf); ?>);
                    } catch (err) {
                        alert('Impossible de générer le PDF directement, ouverture de l\'impression vectorielle.');
                        window.print();
                    } finally {
                        btnPdf.disabled = false;
                        btnPdf.innerHTML = oldHtml;
                    }
                });
            }
        })();
        </script>
    <?php endif; ?>
</body>
</html>
