<?php
/**
 * Palmarès & Distinctions vérifiées — « NOS DISTINCTIONS – L'EXCELLENCE EN ACTION » (Étape 5)
 * Règle stricte : aucun prix, palmarès ou chiffre inventé — uniquement les distinctions enregistrées et vérifiées.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/fonctions.php';
require_once __DIR__ . '/includes/plateforme.php';
require_once __DIR__ . '/includes/modules/etape5_presences_palmares.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape5($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$cats = cslmdb_distinction_categories();
$filtre_cat = trim((string)($_GET['cat'] ?? ''));
$filtre_annee = (int)($_GET['annee'] ?? 0);

$where = ["d.est_verifie = 1"];
$params = [];
$types = '';
if ($filtre_cat !== '' && isset($cats[$filtre_cat])) {
    $where[] = "d.categorie = ?";
    $params[] = $filtre_cat;
    $types .= 's';
}
if ($filtre_annee > 1990) {
    $where[] = "d.annee = ?";
    $params[] = $filtre_annee;
    $types .= 'i';
}

$distinctions = [];
$st = $mysqli->prepare("SELECT d.*, m.prenom AS laureat_prenom, m.nom AS laureat_nom, p.titre AS projet_titre
                        FROM distinctions d
                        LEFT JOIN membres m ON m.id = d.membre_id
                        LEFT JOIN projets p ON p.id = d.projet_id
                        WHERE " . implode(' AND ', $where) . "
                        ORDER BY d.annee DESC, d.id DESC");
if ($st) {
    if ($types !== '') $st->bind_param($types, ...$params);
    $st->execute();
    $res = $st->get_result();
    while ($r = $res->fetch_assoc()) $distinctions[] = $r;
    $st->close();
}

$annees = [];
$ra = $mysqli->query("SELECT DISTINCT annee FROM distinctions WHERE est_verifie = 1 ORDER BY annee DESC");
if ($ra) while ($r = $ra->fetch_assoc()) $annees[] = (int)$r['annee'];

$jdas_aastic = array_filter($distinctions, static function ($d) {
    return in_array($d['categorie'], ['jdas', 'aastic'], true);
});

$titre_page = "Nos Distinctions — Palmarès Officiel CSLMDB";
include __DIR__ . '/includes/header.php';
?>

<div class="container py-5">
    <div class="row align-items-center mb-4 g-3">
        <div class="col-lg-8">
            <span class="badge bg-warning bg-opacity-10 text-warning border border-warning border-opacity-25 px-3 py-2 mb-2">
                <i class="fas fa-medal me-2"></i>NOS DISTINCTIONS – L'EXCELLENCE EN ACTION
            </span>
            <h1 class="display-6 fw-bold text-white mb-2">Palmarès Officiel &amp; Prix Vérifiés</h1>
            <p class="text-secondary mb-0">
                Retrouvez exclusivement les prix, mentions et distinctions vérifiés remportés par les membres et équipes du Club Scientifique du Lycée Maba Diakhou Ba.
            </p>
        </div>
        <div class="col-lg-4 text-lg-end">
            <a href="challenges.php" class="btn btn-outline-warning me-2"><i class="fas fa-trophy me-1"></i>Challenges</a>
            <a href="impact.php" class="btn btn-outline-info"><i class="fas fa-chart-line me-1"></i>Impact 2030</a>
        </div>
    </div>

    <!-- Section JDAS / AASTIC -->
    <div class="card card-glass border-warning border-opacity-25 mb-5">
        <div class="card-body p-4">
            <h2 class="h5 text-warning fw-bold mb-2">
                <i class="fas fa-award me-2"></i>Journées des Activités Scientifiques (JDAS) &amp; AASTIC
            </h2>
            <p class="small text-secondary mb-3">
                Valorisation des participations et distinctions officielles du club lors des rendez-vous scientifiques scolaires, académiques et régionaux.
            </p>
            <?php if (empty($jdas_aastic)): ?>
                <div class="p-3 rounded bg-dark bg-opacity-50 small text-secondary">
                    Les archives et procès-verbaux vérifiés JDAS / AASTIC sont en cours d'enregistrement par l'administration.
                </div>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($jdas_aastic as $ja): ?>
                        <div class="col-md-6">
                            <div class="p-3 rounded bg-dark bg-opacity-50 border border-warning border-opacity-25 h-100">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="badge bg-warning text-dark"><?= e($ja['rang_ou_prix']) ?></span>
                                    <span class="small text-info fw-bold"><?= (int)$ja['annee'] ?></span>
                                </div>
                                <h3 class="h6 text-white fw-bold mb-1"><?= e($ja['titre']) ?></h3>
                                <div class="small text-secondary"><?= e($ja['evenement_nom']) ?> · <?= e(ucfirst($ja['niveau'])) ?></div>
                                <?php if (!empty($ja['laureats_noms']) || !empty($ja['laureat_nom'])): ?>
                                    <div class="small text-light mt-1">
                                        Lauréat(s) : <?= e($ja['laureats_noms'] ?: trim(($ja['laureat_prenom'] ?? '') . ' ' . ($ja['laureat_nom'] ?? ''))) ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Filtres -->
    <form method="GET" class="row g-2 mb-4">
        <div class="col-md-5">
            <select name="cat" class="form-select bg-dark text-white border-secondary">
                <option value="">Toutes les catégories</option>
                <?php foreach ($cats as $k => $l): ?><option value="<?= e($k) ?>" <?= $filtre_cat === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-5">
            <select name="annee" class="form-select bg-dark text-white border-secondary">
                <option value="0">Toutes les années</option>
                <?php foreach ($annees as $an): ?><option value="<?= $an ?>" <?= $filtre_annee === $an ? 'selected' : '' ?>><?= $an ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2 d-grid"><button type="submit" class="btn btn-warning text-dark fw-semibold">Filtrer</button></div>
    </form>

    <?php if (empty($distinctions)): ?>
        <div class="card card-glass text-center p-5">
            <i class="fas fa-medal fa-3x text-warning opacity-50 mb-3"></i>
            <h2 class="h5 text-white">Aucune distinction enregistrée pour ces critères</h2>
            <p class="text-secondary mb-0">Par rigueur documentaire, seules les distinctions vérifiées saisies par l'administration figurent sur cette page.</p>
        </div>
    <?php else: ?>
        <div class="row g-4">
            <?php foreach ($distinctions as $d): ?>
                <div class="col-md-6 col-lg-4">
                    <div class="card card-glass h-100">
                        <div class="card-body p-4 d-flex flex-column">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="badge bg-warning text-dark fw-bold"><?= e($d['rang_ou_prix']) ?></span>
                                <span class="badge bg-info bg-opacity-10 text-info"><?= (int)$d['annee'] ?></span>
                            </div>
                            <h2 class="h5 text-white fw-bold mb-1"><?= e($d['titre']) ?></h2>
                            <div class="small text-info mb-2"><?= e($d['evenement_nom']) ?> (<?= e(ucfirst($d['niveau'])) ?>)</div>
                            <?php if (!empty($d['description'])): ?>
                                <p class="small text-secondary flex-grow-1"><?= nl2br(e($d['description'])) ?></p>
                            <?php endif; ?>
                            <div class="small text-light opacity-75 mt-2">
                                <?php if (!empty($d['laureats_noms']) || !empty($d['laureat_nom'])): ?>
                                    <div><i class="fas fa-user-graduate text-warning me-2"></i><?= e($d['laureats_noms'] ?: trim(($d['laureat_prenom'] ?? '') . ' ' . ($d['laureat_nom'] ?? ''))) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($d['projet_titre'])): ?>
                                    <div><i class="fas fa-flask text-info me-2"></i>Projet : <?= e($d['projet_titre']) ?></div>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($d['preuve_url'])): ?>
                                <a href="<?= e($d['preuve_url']) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-warning mt-3">
                                    <i class="fas fa-file-certificate me-1"></i>Voir l'attestation / preuve
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
