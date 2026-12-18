<?php
/**
 * Espace personnel des distinctions et attestations Alumni — CSLMDB.
 *
 * Sécurité :
 * - Un alumni ne voit et ne peut télécharger QUE ses propres documents.
 * - Authentification par session membre (membre_id lié) OU jeton personnel sécurisé (?access_token=...)
 *   ou administrateur autorisé (?alumni_id=...).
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

$catalogue = cslmdb_catalogue_distinctions();
$accessToken = trim((string) ($_GET['access_token'] ?? ''));
$alumni = null;

if (estAdmin() && (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('alumni')) && !empty($_GET['alumni_id'])) {
    $aidReq = (int) $_GET['alumni_id'];
    $st = $mysqli->prepare("SELECT * FROM alumni_profiles WHERE id = ? LIMIT 1");
    if ($st) {
        $st->bind_param("i", $aidReq);
        $st->execute();
        $alumni = $st->get_result()->fetch_assoc();
        $st->close();
    }
} elseif ($accessToken !== '' && preg_match('/^[a-f0-9]{24,64}$/i', $accessToken)) {
    $st = $mysqli->prepare("SELECT * FROM alumni_profiles WHERE edit_token = ? LIMIT 1");
    if ($st) {
        $st->bind_param("s", $accessToken);
        $st->execute();
        $alumni = $st->get_result()->fetch_assoc();
        $st->close();
    }
} elseif (estConnecte() && !empty($_SESSION['utilisateur_id'])) {
    $uid = (int) $_SESSION['utilisateur_id'];
    $st = $mysqli->prepare("SELECT * FROM alumni_profiles WHERE membre_id = ? LIMIT 1");
    if ($st) {
        $st->bind_param("i", $uid);
        $st->execute();
        $alumni = $st->get_result()->fetch_assoc();
        $st->close();
    }
}

$distinctions = [];
if ($alumni) {
    if (($alumni['statut'] ?? '') === 'valide') {
        cslmdb_assurer_attestation_participation($mysqli, (int) $alumni['id'], null, 'Système CSLMDB', false);
    }
    // Seuls les documents générés (genere = 1) sont téléchargeables par l'alumni
    $distinctions = cslmdb_lister_distinctions_alumni($mysqli, (int) $alumni['id'], true);
}

$titre_page = "Mes attestations et diplômes Alumni";
require_once __DIR__ . '/includes/header.php';
?>
<style>
<?php echo cslmdb_diplome_css_base(); ?>
.offscreen-render-pool {
    position: fixed;
    left: -99999px;
    top: 0;
    width: 297mm;
    pointer-events: none;
    z-index: -1;
}
</style>

<div class="container py-5">
    <?php if (!$alumni): ?>
        <div class="card-glass p-4 p-md-5 text-center mx-auto" style="max-width: 680px;">
            <i class="fas fa-award fa-3x text-accent mb-3"></i>
            <h1 class="h3 text-white mb-3">Espace Attestations &amp; Diplômes Alumni</h1>
            <p class="text-secondary mb-4">
                Pour garantir la confidentialité de vos documents officiels, cet espace est strictement personnel.
                Connectez-vous à votre compte membre ou utilisez le lien personnel reçu par e-mail.
            </p>
            <div class="d-flex justify-content-center gap-2 flex-wrap">
                <a href="connexion.php" class="btn btn-accent rounded-pill px-4"><i class="fas fa-sign-in-alt me-2"></i>Se connecter</a>
                <a href="alumni.php" class="btn btn-glass rounded-pill px-4"><i class="fas fa-user-graduate me-2"></i>Espace Alumni</a>
            </div>
        </div>
    <?php else: ?>
        <?php
        $nomComplet = trim(($alumni['prenom'] ?? '') . ' ' . ($alumni['nom'] ?? ''));
        $slugNom = preg_replace('/[^a-zA-Z0-9_-]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nomComplet) ?: 'Alumni');
        $zipFilename = 'CSLMDB_Distinctions_' . trim($slugNom, '_') . '.zip';
        $baseUrl = function_exists('cslmdb_base_url') ? rtrim(cslmdb_base_url(), '/') : 'https://cslmdb.vercel.app';
        ?>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
            <div>
                <span class="text-mono text-accent small">ESPACE PERSONNEL ALUMNI</span>
                <h1 class="h2 text-white mb-1">Mes Attestations &amp; Diplômes</h1>
                <p class="text-secondary mb-0">
                    <strong><?php echo e($nomComplet); ?></strong> — <?php echo e(cslmdb_formater_periode_alumni($alumni)); ?>
                    <?php if (!empty($alumni['ancienne_fonction'])): ?>
                        • <?php echo e($alumni['ancienne_fonction']); ?>
                    <?php endif; ?>
                </p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <?php if (count($distinctions) > 0): ?>
                    <button type="button" id="btnDownloadZip" class="btn btn-accent rounded-pill px-4 fw-bold">
                        <i class="fas fa-file-archive me-2"></i>Tout télécharger (.ZIP)
                    </button>
                <?php endif; ?>
                <a href="mon-espace.php" class="btn btn-glass rounded-pill px-3">
                    <i class="fas fa-arrow-left me-1"></i>Mon espace
                </a>
            </div>
        </div>

        <div id="zipProgressWrap" class="alert glass-alert d-none mb-4">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <strong class="text-accent"><i class="fas fa-cog fa-spin me-2"></i>Préparation de votre archive ZIP (PDF haute résolution A4)...</strong>
                <span id="zipProgressText" class="text-mono small">0%</span>
            </div>
            <div class="progress" style="height: 8px; background: rgba(255,255,255,0.08);">
                <div id="zipProgressBar" class="progress-bar bg-info" style="width: 0%;"></div>
            </div>
        </div>

        <?php if (empty($distinctions)): ?>
            <div class="card-glass p-5 text-center">
                <i class="fas fa-hourglass-half fa-3x text-warning mb-3"></i>
                <h2 class="h4 text-white mb-2">Documents en cours de préparation</h2>
                <p class="text-secondary mb-0">
                    Votre Attestation de participation et vos éventuelles distinctions seront disponibles ici dès leur génération officielle par l'administration du CSLMDB.
                </p>
            </div>
        <?php else: ?>
            <div class="row g-4">
                <?php foreach ($distinctions as $d): ?>
                    <?php
                    $type = $d['type_diplome'];
                    $meta = $catalogue[$type] ?? $catalogue['participation'];
                    $docUrl = 'diplome.php?token=' . urlencode($d['jeton_acces']) . ($accessToken !== '' ? '&access=' . urlencode($accessToken) : '');
                    $pdfName = 'CSLMDB_' . $meta['code'] . '_' . trim($slugNom, '_') . '.pdf';
                    ?>
                    <div class="col-md-6">
                        <div class="card-glass h-100 p-4 d-flex flex-column justify-content-between">
                            <div>
                                <div class="d-flex align-items-start justify-content-between gap-2 mb-3">
                                    <span class="badge <?php echo e($meta['badge_class']); ?>">
                                        <?php echo !empty($meta['obligatoire']) ? 'Obligatoire' : 'Distinction officielle'; ?>
                                    </span>
                                    <span class="text-mono small text-secondary"><?php echo e($d['reference_numero']); ?></span>
                                </div>
                                <h3 class="h5 text-white mb-2"><?php echo e($meta['titre']); ?></h3>
                                <p class="small text-secondary mb-3">
                                    <?php echo e(cslmdb_texte_distinction($type, $nomComplet, $alumni, $d['motif_personnalise'] ?? '')); ?>
                                </p>
                            </div>
                            <div>
                                <div class="small text-muted mb-3">
                                    <i class="fas fa-calendar-check me-1 text-accent"></i>
                                    Délivré le <?php echo date('d/m/Y', strtotime($d['date_delivrance'])); ?> • <?php echo e($d['periode_ou_promo']); ?>
                                </div>
                                <div class="d-flex gap-2 flex-wrap">
                                    <a href="<?php echo e($docUrl); ?>" target="_blank" class="btn btn-sm btn-glass-primary">
                                        <i class="fas fa-eye me-1"></i> Voir &amp; Imprimer
                                    </a>
                                    <button type="button"
                                            class="btn btn-sm btn-accent btn-single-pdf"
                                            data-ref="<?php echo e($d['reference_numero']); ?>"
                                            data-filename="<?php echo e($pdfName); ?>">
                                        <i class="fas fa-file-pdf me-1"></i> Télécharger PDF
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Planches hors-écran pour génération PDF & ZIP haute résolution -->
            <div class="offscreen-render-pool" id="offscreenPool" aria-hidden="true">
                <?php foreach ($distinctions as $d): ?>
                    <?php
                    $rowMerge = array_merge($alumni, $d, ['nom_complet' => $nomComplet]);
                    $vUrl = $baseUrl . '/diplome.php?token=' . urlencode((string) $d['jeton_acces']);
                    echo cslmdb_render_diplome_sheet($rowMerge, [
                        'logo_src' => '/assets/logo-cslmdb.png',
                        'qr_id'    => 'offqr_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $d['reference_numero']),
                        'verify_url' => $vUrl,
                    ]);
                    ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php if ($alumni && !empty($distinctions)): ?>
<script src="/js/qrcode-gen.js"></script>
<script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/jszip@3.10.1/dist/jszip.min.js"></script>
<script>
(function() {
    document.querySelectorAll('#offscreenPool .cslmdb-cert-qr-box[data-qr-url]').forEach(function(box) {
        var url = box.getAttribute('data-qr-url') || '';
        if (!url || typeof qrcode === 'undefined') return;
        try {
            var qr = qrcode(0, 'M');
            qr.addData(url);
            qr.make();
            box.innerHTML = qr.createSvgTag({ cellSize: 2, margin: 0 });
            var svg = box.querySelector('svg');
            if (svg) { svg.style.width = '100%'; svg.style.height = '100%'; }
        } catch (e) {}
    });

    async function renderSheetToPdfBlob(ref) {
        var sheet = document.querySelector('#offscreenPool .cslmdb-cert-sheet[data-ref="' + ref + '"]');
        if (!sheet) throw new Error('Planche introuvable');
        if (document.fonts && document.fonts.ready) {
            await document.fonts.ready;
        }
        var canvas = await html2canvas(sheet, { scale: 2.2, useCORS: true, backgroundColor: null, logging: false });
        var imgData = canvas.toDataURL('image/jpeg', 0.95);
        var pdf = new window.jspdf.jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4' });
        pdf.addImage(imgData, 'JPEG', 0, 0, 297, 210, undefined, 'FAST');
        return pdf;
    }

    document.querySelectorAll('.btn-single-pdf').forEach(function(btn) {
        btn.addEventListener('click', async function() {
            var ref = btn.getAttribute('data-ref');
            var filename = btn.getAttribute('data-filename');
            var old = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> PDF...';
            try {
                var pdf = await renderSheetToPdfBlob(ref);
                pdf.save(filename);
            } catch (e) {
                alert('Erreur lors de la génération PDF. Utilisez « Voir & Imprimer ».');
            } finally {
                btn.disabled = false;
                btn.innerHTML = old;
            }
        });
    });

    var btnZip = document.getElementById('btnDownloadZip');
    if (btnZip) {
        btnZip.addEventListener('click', async function() {
            if (typeof JSZip === 'undefined') {
                alert('Module ZIP indisponible.');
                return;
            }
            var buttons = Array.from(document.querySelectorAll('.btn-single-pdf'));
            var wrap = document.getElementById('zipProgressWrap');
            var bar = document.getElementById('zipProgressBar');
            var txt = document.getElementById('zipProgressText');
            wrap.classList.remove('d-none');
            btnZip.disabled = true;
            try {
                var zip = new JSZip();
                for (var i = 0; i < buttons.length; i++) {
                    var ref = buttons[i].getAttribute('data-ref');
                    var fname = buttons[i].getAttribute('data-filename');
                    var pct = Math.round(((i) / buttons.length) * 100);
                    bar.style.width = pct + '%';
                    txt.textContent = pct + '%';
                    var pdf = await renderSheetToPdfBlob(ref);
                    zip.file(fname, pdf.output('blob'));
                }
                bar.style.width = '100%';
                txt.textContent = '100%';
                var content = await zip.generateAsync({ type: 'blob' });
                var a = document.createElement('a');
                a.href = URL.createObjectURL(content);
                a.download = <?php echo json_encode($zipFilename); ?>;
                document.body.appendChild(a);
                a.click();
                a.remove();
            } catch (e) {
                alert('Erreur lors de la création du ZIP : ' + (e.message || e));
            } finally {
                btnZip.disabled = false;
            }
        });
    }
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
