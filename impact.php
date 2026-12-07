<?php
/**
 * CSLMDB Impact — Indicateurs Réels & Trajectoire Horizon 2030 (Étape 6)
 * Règle absolue : 100 % des compteurs et graphiques sont calculés à partir de la base réelle.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/fonctions.php';
require_once __DIR__ . '/includes/plateforme.php';
require_once __DIR__ . '/includes/modules/etape3_formation_agenda.php';
require_once __DIR__ . '/includes/modules/etape4_communaute_mentorat.php';
require_once __DIR__ . '/includes/modules/etape5_presences_palmares.php';
require_once __DIR__ . '/includes/modules/etape6_media_impact_reseau.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape3($mysqli);
cslmdb_assurer_schema_etape4($mysqli);
cslmdb_assurer_schema_etape5($mysqli);
cslmdb_assurer_schema_etape6($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!estAdmin()) {
    rediriger('admin/connexion.php');
}

function cslmdb_compter_table_impact($mysqli, $sql)
{
    try {
        $r = $mysqli->query($sql);
        if ($r && ($row = $r->fetch_row())) {
            return (int)$row[0];
        }
    } catch (Throwable $e) {
        return 0;
    }
    return 0;
}

$kpi = [
    'membres_actifs' => cslmdb_compter_table_impact($mysqli, "SELECT COUNT(*) FROM membres WHERE statut = 'valide'"),
    'alumni_valides' => cslmdb_compter_table_impact($mysqli, "SELECT COUNT(*) FROM alumni_profiles WHERE statut = 'valide'"),
    'projets_total' => cslmdb_compter_table_impact($mysqli, "SELECT COUNT(*) FROM projets WHERE COALESCE(statut_validation, 'valide') = 'valide'"),
    'projets_prototypes_finis' => cslmdb_compter_table_impact($mysqli, "SELECT COUNT(*) FROM projets WHERE COALESCE(statut_validation, 'valide') = 'valide' AND statut_workflow IN ('prototype','test','termine')"),
    'defis_soumissions' => cslmdb_compter_table_impact($mysqli, "SELECT COUNT(*) FROM defi_soumissions"),
    'defis_testes_verifies' => cslmdb_compter_table_impact($mysqli, "SELECT COUNT(*) FROM defi_soumissions WHERE test_verifie_admin = 1"),
    'formations_academy' => cslmdb_compter_table_impact($mysqli, "SELECT COUNT(*) FROM formations WHERE statut != 'archivee'"),
    'formations_inscrits' => cslmdb_compter_table_impact($mysqli, "SELECT COUNT(*) FROM academy_inscriptions WHERE statut != 'annulee'"),
    'presences_pointees' => cslmdb_compter_table_impact($mysqli, "SELECT COUNT(*) FROM presences WHERE statut_presence IN ('present','retard')"),
    'distinctions_verifiees' => cslmdb_compter_table_impact($mysqli, "SELECT COUNT(*) FROM distinctions WHERE est_verifie = 1"),
    'ressources_biblio' => cslmdb_compter_table_impact($mysqli, "SELECT COUNT(*) FROM bibliotheque_ressources WHERE est_publie = 1"),
    'clubs_partenaires' => cslmdb_compter_table_impact($mysqli, "SELECT COUNT(*) FROM clubs_partenaires WHERE statut_validation = 'valide'")
];

$domaines_labels = cslmdb_domaines_scientifiques();
$projets_par_domaine = [];
try {
    $rp = $mysqli->query("SELECT COALESCE(domaine, 'autres') AS dom, COUNT(*) AS nb FROM projets WHERE COALESCE(statut_validation, 'valide') = 'valide' GROUP BY dom ORDER BY nb DESC");
    if ($rp) {
        while ($row = $rp->fetch_assoc()) {
            $k = $row['dom'];
            $projets_par_domaine[$domaines_labels[$k] ?? ucfirst($k)] = (int)$row['nb'];
        }
    }
} catch (Throwable $e) {
}

$rapports_annuels = [];
try {
    $rr = $mysqli->query("SELECT id, titre, droits_diffusion, created_at FROM bibliotheque_ressources WHERE categorie = 'rapport_annuel' AND est_publie = 1 ORDER BY created_at DESC LIMIT 6");
    if ($rr) while ($r = $rr->fetch_assoc()) $rapports_annuels[] = $r;
} catch (Throwable $e) {
}

$titre_page = "CSLMDB Impact — Données Réelles & Horizon 2030";
include __DIR__ . '/includes/header.php';
?>

<div class="container py-5">
    <div class="row align-items-center mb-4 g-3">
        <div class="col-lg-8">
            <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-3 py-2 mb-2">
                <i class="fas fa-chart-line me-2"></i>Observatoire d'Impact Réel
            </span>
            <h1 class="display-6 fw-bold text-white mb-2">CSLMDB Impact &amp; Vision Sénégal 2030</h1>
            <p class="text-secondary mb-0">
                Indicateurs 100 % calculés en temps réel depuis la base officielle du club : réalisations vérifiées aujourd'hui vs objectifs stratégiques 2030.
            </p>
        </div>
        <div class="col-lg-4 text-lg-end">
            <a href="partenaires.php" class="btn btn-info text-dark fw-bold"><i class="fas fa-network-wired me-2"></i>Réseau National 2030</a>
        </div>
    </div>

    <!-- KPI Grid (100% SQL réel) -->
    <div class="row g-3 mb-5">
        <div class="col-6 col-md-3"><div class="card card-glass p-3 text-center h-100"><div class="h2 fw-bold text-info mb-1"><?= $kpi['membres_actifs'] ?></div><div class="small text-light">Membres actifs validés</div></div></div>
        <div class="col-6 col-md-3"><div class="card card-glass p-3 text-center h-100"><div class="h2 fw-bold text-info mb-1"><?= $kpi['projets_total'] ?></div><div class="small text-light">Projets Innovation Lab</div><div class="text-secondary" style="font-size:.75rem;"><?= $kpi['projets_prototypes_finis'] ?> prototype(s)/terminé(s)</div></div></div>
        <div class="col-6 col-md-3"><div class="card card-glass p-3 text-center h-100"><div class="h2 fw-bold text-warning mb-1"><?= $kpi['distinctions_verifiees'] ?></div><div class="small text-light">Distinctions vérifiées</div><div class="text-secondary" style="font-size:.75rem;"><?= $kpi['alumni_valides'] ?> alumni référencés</div></div></div>
        <div class="col-6 col-md-3"><div class="card card-glass p-3 text-center h-100"><div class="h2 fw-bold text-success mb-1"><?= $kpi['clubs_partenaires'] ?></div><div class="small text-light">Clubs &amp; partenaires validés</div><div class="text-secondary" style="font-size:.75rem;"><?= $kpi['presences_pointees'] ?> pointages QR vérifiés</div></div></div>
    </div>

    <div class="row g-4 mb-5">
        <div class="col-lg-6">
            <div class="card card-glass h-100">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3"><i class="fas fa-flask text-info me-2"></i>Répartition réelle des projets par domaine</h2>
                    <?php if (empty($projets_par_domaine)): ?>
                        <p class="text-secondary small mb-0">Aucun projet publié pour tracer le graphique pour le moment.</p>
                    <?php else: ?>
                        <canvas id="impactDomaineChart" height="220"></canvas>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card card-glass h-100">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3"><i class="fas fa-compass text-warning me-2"></i>Réalisations actuelles vs Objectifs Horizon 2030</h2>
                    <div class="table-responsive">
                        <table class="table table-dark table-sm align-middle mb-0">
                            <thead><tr class="text-info small"><th>Axe stratégique</th><th>État réel vérifié</th><th>Cible 2030</th></tr></thead>
                            <tbody class="small">
                                <tr>
                                    <td>Innovation Lab (projets &amp; prototypes)</td>
                                    <td><strong><?= $kpi['projets_total'] ?></strong> projet(s), <strong><?= $kpi['projets_prototypes_finis'] ?></strong> prototype(s)</td>
                                    <td>100 prototypes documentés</td>
                                </tr>
                                <tr>
                                    <td>Défi des 12 problèmes du Sénégal</td>
                                    <td><strong><?= $kpi['defis_soumissions'] ?></strong> équipe(s), <strong><?= $kpi['defis_testes_verifies'] ?></strong> test(s) vérifié(s)</td>
                                    <td>12 solutions terrain / an</td>
                                </tr>
                                <tr>
                                    <td>CSLMDB Academy &amp; Bibliothèque</td>
                                    <td><strong><?= $kpi['formations_academy'] ?></strong> cours (<?= $kpi['formations_inscrits'] ?> inscrits), <strong><?= $kpi['ressources_biblio'] ?></strong> doc(s)</td>
                                    <td>Accès libre multi-régions</td>
                                </tr>
                                <tr>
                                    <td>Réseau National Jeunes Innovateurs</td>
                                    <td><strong><?= $kpi['clubs_partenaires'] ?></strong> club(s)/partenaire(s) validé(s)</td>
                                    <td>14 régions du Sénégal</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Rapports annuels -->
    <div class="card card-glass">
        <div class="card-body p-4">
            <h2 class="h5 text-white fw-bold mb-3"><i class="fas fa-file-alt text-info me-2"></i>Rapports annuels &amp; bilans vérifiés</h2>
            <?php if (empty($rapports_annuels)): ?>
                <p class="text-secondary small mb-0">Aucun rapport annuel PDF publié pour le moment. Les bilans officiels seront déposés dans la <a href="bibliotheque.php?cat=rapport_annuel" class="text-info">Bibliothèque scientifique</a>.</p>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($rapports_annuels as $rap): ?>
                        <div class="col-md-4">
                            <div class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 d-flex justify-content-between align-items-center">
                                <div>
                                    <div class="text-white fw-semibold small"><?= e($rap['titre']) ?></div>
                                    <small class="text-secondary"><?= e(date('Y', strtotime($rap['created_at']))) ?></small>
                                </div>
                                <a href="bibliotheque.php?dl=<?= (int)$rap['id'] ?>" class="btn btn-sm btn-outline-info"><i class="fas fa-download"></i></a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (!empty($projets_par_domaine)): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
(function () {
    const ctx = document.getElementById('impactDomaineChart');
    if (!ctx || !window.Chart) return;
    new Chart(ctx, {
        type: 'bar',
        data: {
            labels: <?= json_encode(array_keys($projets_par_domaine), JSON_UNESCAPED_UNICODE) ?>,
            datasets: [{
                label: 'Projets vérifiés',
                data: <?= json_encode(array_values($projets_par_domaine)) ?>,
                backgroundColor: 'rgba(100, 255, 218, 0.55)',
                borderColor: '#64ffda',
                borderWidth: 1
            }]
        },
        options: {
            responsive: true,
            plugins: { legend: { display: false } },
            scales: {
                y: { beginAtZero: true, ticks: { stepSize: 1, color: '#cbd5e1' } },
                x: { ticks: { color: '#cbd5e1' } }
            }
        }
    });
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
