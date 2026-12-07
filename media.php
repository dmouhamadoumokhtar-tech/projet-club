<?php
/**
 * CSLMDB Media — Vulgarisation scientifique, Vidéos, Podcasts & Interviews (Étape 6)
 * Filtres multilingues : Français / Wolof / Bilingue
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/fonctions.php';
require_once __DIR__ . '/includes/plateforme.php';
require_once __DIR__ . '/includes/modules/etape6_media_impact_reseau.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape6($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$types_media = cslmdb_media_types();
$langues = ['fr' => 'Français', 'wolof' => 'Wolof', 'bilingue' => 'Bilingue (FR / Wolof)'];

$filtre_lang = trim((string)($_GET['lang'] ?? ''));
$filtre_type = trim((string)($_GET['type'] ?? ''));
$detail_id = (int)($_GET['id'] ?? 0);

$detail_media = null;
if ($detail_id > 0) {
    $st_d = $mysqli->prepare("SELECT * FROM media_contenus WHERE id = ? AND est_publie = 1 LIMIT 1");
    if ($st_d) {
        $st_d->bind_param('i', $detail_id);
        $st_d->execute();
        $detail_media = $st_d->get_result()->fetch_assoc();
        $st_d->close();
        if ($detail_media) {
            $mysqli->query("UPDATE media_contenus SET vues = vues + 1 WHERE id = " . (int)$detail_id);
        }
    }
}

$where = ["est_publie = 1"];
$params = [];
$types = '';
if ($filtre_lang !== '' && isset($langues[$filtre_lang])) {
    $where[] = "langue = ?";
    $params[] = $filtre_lang;
    $types .= 's';
}
if ($filtre_type !== '' && isset($types_media[$filtre_type])) {
    $where[] = "type_media = ?";
    $params[] = $filtre_type;
    $types .= 's';
}

$contenus = [];
$st = $mysqli->prepare("SELECT * FROM media_contenus WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC");
if ($st) {
    if ($types !== '') $st->bind_param($types, ...$params);
    $st->execute();
    $res = $st->get_result();
    while ($r = $res->fetch_assoc()) $contenus[] = $r;
    $st->close();
}

$titre_page = "CSLMDB Media — Vulgarisation Scientifique";
include __DIR__ . '/includes/header.php';
?>

<div class="container py-5">
    <div class="row align-items-center mb-4 g-3">
        <div class="col-lg-8">
            <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-3 py-2 mb-2">
                <i class="fas fa-broadcast-tower me-2"></i>CSLMDB Media
            </span>
            <h1 class="display-6 fw-bold text-white mb-2">Science Expliquée, Vidéos &amp; Interviews</h1>
            <p class="text-secondary mb-0">
                Rendre la science accessible à tous les élèves et au grand public de Nioro du Rip et du Sénégal, en français et en wolof.
            </p>
        </div>
        <div class="col-lg-4 text-lg-end">
            <a href="bibliotheque.php" class="btn btn-outline-info"><i class="fas fa-book me-2"></i>Bibliothèque scientifique</a>
        </div>
    </div>

    <?php if ($detail_media): ?>
        <div class="mb-3"><a href="media.php" class="btn btn-sm btn-outline-light"><i class="fas fa-arrow-left me-1"></i>Tous les contenus media</a></div>
        <div class="card card-glass border-info border-opacity-25 mb-5">
            <div class="card-body p-4 p-lg-5">
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <span class="badge bg-info text-dark"><?= e($types_media[$detail_media['type_media']] ?? $detail_media['type_media']) ?></span>
                    <span class="badge bg-warning text-dark"><?= e($langues[$detail_media['langue']] ?? $detail_media['langue']) ?></span>
                    <span class="badge bg-secondary"><?= (int)$detail_media['vues'] ?> vue(s)</span>
                </div>
                <h2 class="h3 text-white fw-bold mb-2"><?= e($detail_media['titre']) ?></h2>
                <div class="small text-secondary mb-4">
                    Par <strong class="text-light"><?= e($detail_media['auteur_nom'] ?: 'Rédaction CSLMDB') ?></strong> · <?= e(date('d/m/Y', strtotime($detail_media['created_at']))) ?>
                </div>

                <?php if (!empty($detail_media['media_url'])):
                    $murl = $detail_media['media_url'];
                    $yt_id = '';
                    if (preg_match('#(?:youtube\.com/watch\?v=|youtu\.be/)([a-zA-Z0-9_-]{6,})#', $murl, $ym)) {
                        $yt_id = $ym[1];
                    }
                ?>
                    <div class="mb-4">
                        <?php if ($yt_id): ?>
                            <div class="ratio ratio-16x9 rounded overflow-hidden">
                                <iframe src="https://www.youtube-nocookie.com/embed/<?= e($yt_id) ?>" title="<?= e($detail_media['titre']) ?>" allowfullscreen></iframe>
                            </div>
                        <?php elseif (preg_match('/\.(mp4|webm)(\?|$)/i', $murl)): ?>
                            <video controls class="w-100 rounded" style="max-height:460px;"><source src="<?= e($murl) ?>"></video>
                        <?php elseif (preg_match('/\.(mp3|ogg|wav|m4a)(\?|$)/i', $murl)): ?>
                            <audio controls class="w-100"><source src="<?= e($murl) ?>"></audio>
                        <?php else: ?>
                            <a href="<?= e($murl) ?>" target="_blank" rel="noopener" class="btn btn-info text-dark fw-semibold">
                                <i class="fas fa-external-link-alt me-2"></i>Ouvrir la ressource média
                            </a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($detail_media['resume'])): ?>
                    <p class="lead text-info fs-6 mb-3"><?= nl2br(e($detail_media['resume'])) ?></p>
                <?php endif; ?>
                <?php if (!empty($detail_media['contenu'])): ?>
                    <div class="text-light lh-lg"><?= nl2br(e($detail_media['contenu'])) ?></div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- Filtres -->
    <div class="card card-glass mb-4">
        <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div class="d-flex flex-wrap gap-2">
                <a href="media.php<?= $filtre_type ? '?type=' . e($filtre_type) : '' ?>" class="btn btn-sm <?= $filtre_lang === '' ? 'btn-info text-dark fw-semibold' : 'btn-outline-light' ?>">Toutes langues</a>
                <?php foreach ($langues as $lk => $ll): ?>
                    <a href="media.php?lang=<?= e($lk) ?><?= $filtre_type ? '&type=' . e($filtre_type) : '' ?>" class="btn btn-sm <?= $filtre_lang === $lk ? 'btn-info text-dark fw-semibold' : 'btn-outline-light' ?>"><?= e($ll) ?></a>
                <?php endforeach; ?>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a href="media.php<?= $filtre_lang ? '?lang=' . e($filtre_lang) : '' ?>" class="btn btn-sm <?= $filtre_type === '' ? 'btn-warning text-dark fw-semibold' : 'btn-outline-light' ?>">Tous formats</a>
                <?php foreach ($types_media as $tk => $tl): ?>
                    <a href="media.php?type=<?= e($tk) ?><?= $filtre_lang ? '&lang=' . e($filtre_lang) : '' ?>" class="btn btn-sm <?= $filtre_type === $tk ? 'btn-warning text-dark fw-semibold' : 'btn-outline-light' ?>"><?= e($tl) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <?php if (empty($contenus)): ?>
        <div class="card card-glass text-center p-5">
            <i class="fas fa-photo-video fa-3x text-info opacity-50 mb-3"></i>
            <h2 class="h5 text-white">Aucun contenu media publié pour le moment</h2>
            <p class="text-secondary mb-0">Les premiers articles scientifiques, vidéos et capsules en français et wolof seront publiés prochainement.</p>
        </div>
    <?php else: ?>
        <div class="row g-4">
            <?php foreach ($contenus as $c):
                $cov = !empty($c['couverture']) ? media_url('media', $c['couverture']) : '';
            ?>
                <div class="col-md-6 col-lg-4">
                    <div class="card card-glass h-100 d-flex flex-column overflow-hidden">
                        <?php if ($cov): ?>
                            <img src="<?= e($cov) ?>" alt="<?= e($c['titre']) ?>" style="height:170px;object-fit:cover;">
                        <?php endif; ?>
                        <div class="card-body p-4 d-flex flex-column">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="badge bg-info bg-opacity-10 text-info"><?= e($types_media[$c['type_media']] ?? $c['type_media']) ?></span>
                                <span class="badge bg-warning bg-opacity-10 text-warning"><?= e($langues[$c['langue']] ?? $c['langue']) ?></span>
                            </div>
                            <h2 class="h5 text-white fw-bold mb-2"><?= e($c['titre']) ?></h2>
                            <p class="small text-secondary flex-grow-1"><?= e(tronquerTexte($c['resume'] ?: ($c['contenu'] ?? ''), 120)) ?></p>
                            <div class="d-flex justify-content-between align-items-center small text-secondary mb-3">
                                <span><?= e($c['auteur_nom'] ?: 'CSLMDB Media') ?></span>
                                <span><?= (int)$c['vues'] ?> vue(s)</span>
                            </div>
                            <a href="media.php?id=<?= (int)$c['id'] ?>" class="btn btn-sm btn-outline-info mt-auto">Consulter <i class="fas fa-arrow-right ms-1"></i></a>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
