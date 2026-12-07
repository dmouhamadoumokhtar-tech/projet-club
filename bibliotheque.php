<?php
/**
 * Bibliothèque Scientifique Numérique du CSLMDB (Étape 6)
 * - Cours, fiches TP, guides méthodologiques, rapports annuels, actes JDAS
 * - Vérification explicite des droits de diffusion + compteur de téléchargements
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

// Téléchargement sécurisé avec vérification droits de diffusion
if (isset($_GET['dl'])) {
    $dl_id = (int)$_GET['dl'];
    $st = $mysqli->prepare("SELECT id, fichier, lien_externe, diffusion_autorisee FROM bibliotheque_ressources WHERE id = ? AND est_publie = 1 LIMIT 1");
    if ($st) {
        $st->bind_param('i', $dl_id);
        $st->execute();
        $doc = $st->get_result()->fetch_assoc();
        $st->close();
        if ($doc && (int)$doc['diffusion_autorisee'] === 1) {
            $mysqli->query("UPDATE bibliotheque_ressources SET nb_telechargements = nb_telechargements + 1 WHERE id = " . (int)$dl_id);
            $cible = !empty($doc['fichier']) ? media_url('bibliotheque', $doc['fichier']) : (string)($doc['lien_externe'] ?? '');
            if ($cible !== '') {
                header('Location: ' . $cible);
                exit;
            }
        }
    }
    rediriger('bibliotheque.php?err=droits');
}

$categories = cslmdb_biblio_categories();
$domaines = cslmdb_domaines_scientifiques();
$filtre_cat = trim((string)($_GET['cat'] ?? ''));
$filtre_q = trim((string)($_GET['q'] ?? ''));

$where = ["est_publie = 1"];
$params = [];
$types = '';
if ($filtre_cat !== '' && isset($categories[$filtre_cat])) {
    $where[] = "categorie = ?";
    $params[] = $filtre_cat;
    $types .= 's';
}
if ($filtre_q !== '') {
    $where[] = "(titre LIKE ? OR description LIKE ?)";
    $like = '%' . $filtre_q . '%';
    $params[] = $like;
    $params[] = $like;
    $types .= 'ss';
}

$ressources = [];
$st = $mysqli->prepare("SELECT * FROM bibliotheque_ressources WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC");
if ($st) {
    if ($types !== '') $st->bind_param($types, ...$params);
    $st->execute();
    $res = $st->get_result();
    while ($r = $res->fetch_assoc()) $ressources[] = $r;
    $st->close();
}

$titre_page = "Bibliothèque Scientifique Numérique — CSLMDB";
include __DIR__ . '/includes/header.php';
?>

<div class="container py-5">
    <div class="row align-items-center mb-4 g-3">
        <div class="col-lg-8">
            <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-3 py-2 mb-2">
                <i class="fas fa-book-reader me-2"></i>Bibliothèque Scientifique Numérique
            </span>
            <h1 class="display-6 fw-bold text-white mb-2">Supports de Cours, Fiches TP &amp; Rapports Annuels</h1>
            <p class="text-secondary mb-0">
                Ressources vérifiées et autorisées à la diffusion pédagogique pour les élèves, encadreurs et partenaires.
            </p>
        </div>
        <div class="col-lg-4 text-lg-end">
            <a href="academy.php" class="btn btn-outline-info"><i class="fas fa-graduation-cap me-2"></i>CSLMDB Academy</a>
        </div>
    </div>

    <?php if (isset($_GET['err']) && $_GET['err'] === 'droits'): ?>
        <div class="alert alert-warning border-0 mb-4">Ce document n'est pas autorisé en téléchargement direct.</div>
    <?php endif; ?>

    <form method="GET" class="card card-glass mb-4">
        <div class="card-body row g-2 align-items-end">
            <div class="col-md-5">
                <label class="form-label text-light small">Rechercher un document</label>
                <input type="text" name="q" value="<?= e($filtre_q) ?>" class="form-control bg-dark text-white border-secondary" placeholder="Titre, thème, rapport...">
            </div>
            <div class="col-md-5">
                <label class="form-label text-light small">Catégorie</label>
                <select name="cat" class="form-select bg-dark text-white border-secondary">
                    <option value="">Toutes les catégories</option>
                    <?php foreach ($categories as $k => $l): ?><option value="<?= e($k) ?>" <?= $filtre_cat === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-grid"><button type="submit" class="btn btn-info text-dark fw-semibold">Filtrer</button></div>
        </div>
    </form>

    <?php if (empty($ressources)): ?>
        <div class="card card-glass text-center p-5">
            <i class="fas fa-folder-open fa-3x text-info opacity-50 mb-3"></i>
            <h2 class="h5 text-white">Aucune ressource publiée dans la bibliothèque</h2>
            <p class="text-secondary mb-0">Les supports de cours, guides méthodologiques et rapports annuels du club seront ajoutés par l'administration.</p>
        </div>
    <?php else: ?>
        <div class="row g-4">
            <?php foreach ($ressources as $r): ?>
                <div class="col-md-6 col-lg-4">
                    <div class="card card-glass h-100 d-flex flex-column">
                        <div class="card-body p-4 d-flex flex-column">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="badge bg-info bg-opacity-10 text-info"><?= e($categories[$r['categorie']] ?? $r['categorie']) ?></span>
                                <span class="small text-secondary"><i class="fas fa-download me-1"></i><?= (int)$r['nb_telechargements'] ?></span>
                            </div>
                            <h2 class="h5 text-white fw-bold mb-2"><?= e($r['titre']) ?></h2>
                            <p class="small text-secondary flex-grow-1"><?= nl2br(e(tronquerTexte($r['description'] ?? '', 140))) ?></p>
                            <div class="small text-light opacity-75 mb-3">
                                <div><i class="fas fa-balance-scale text-info me-2"></i><?= e($r['droits_diffusion']) ?></div>
                                <div><i class="fas fa-layer-group text-info me-2"></i>Niveau : <?= e(ucfirst($r['niveau'])) ?></div>
                            </div>
                            <?php if ((int)$r['diffusion_autorisee'] === 1 && (!empty($r['fichier']) || !empty($r['lien_externe']))): ?>
                                <a href="bibliotheque.php?dl=<?= (int)$r['id'] ?>" target="_blank" rel="noopener" class="btn btn-sm btn-info text-dark fw-bold mt-auto">
                                    <i class="fas fa-file-download me-2"></i>Télécharger / Ouvrir
                                </a>
                            <?php else: ?>
                                <span class="badge bg-secondary mt-auto py-2">Consultation sur place au club</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
