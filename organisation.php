<?php
/**
 * Organisation du club, Bureau exécutif, Commissions & Historique des mandats — CSLMDB
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';

session_start();

cslmdb_assurer_schema_phase1($mysqli);

$annee_demandee = trim((string) ($_GET['annee'] ?? ''));

// Lister toutes les années disponibles dans l'historique des bureaux
$annees_disponibles = [];
$annee_actuelle = '';
try {
    $resAn = $mysqli->query("SELECT annee_academique, MAX(est_actuel) AS est_actuel FROM bureaux_mandats GROUP BY annee_academique ORDER BY est_actuel DESC, annee_academique DESC");
    if ($resAn) {
        while ($r = $resAn->fetch_assoc()) {
            $annees_disponibles[] = $r['annee_academique'];
            if ((int) $r['est_actuel'] === 1 && $annee_actuelle === '') {
                $annee_actuelle = $r['annee_academique'];
            }
        }
    }
} catch (Throwable $e) {
    error_log('CSLMDB organisation annees error: ' . $e->getMessage());
}

if ($annee_actuelle === '' && !empty($annees_disponibles)) {
    $annee_actuelle = $annees_disponibles[0];
}
$annee_selectionnee = ($annee_demandee !== '' && in_array($annee_demandee, $annees_disponibles, true))
    ? $annee_demandee
    : $annee_actuelle;

// Charger les postes du mandat sélectionné
$bureau_executif = [];
$responsables_comm = [];
$professeurs_encadreurs = [];

if ($annee_selectionnee !== '') {
    try {
        $stmtB = $mysqli->prepare("
            SELECT b.*, m.photo AS membre_photo, m.classe AS membre_classe, m.serie AS membre_serie,
                   m.profession AS membre_profession, m.profile_type AS membre_type,
                   co.nom AS commission_nom, co.slug AS commission_slug
            FROM bureaux_mandats b
            LEFT JOIN membres m ON m.id = b.membre_id
            LEFT JOIN commissions co ON co.id = b.commission_id
            WHERE b.annee_academique = ?
            ORDER BY b.ordre_affichage ASC, b.id ASC
        ");
        $stmtB->bind_param("s", $annee_selectionnee);
        $stmtB->execute();
        $rowsB = $stmtB->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmtB->close();

        foreach ($rowsB as $rb) {
            if ($rb['categorie_poste'] === 'professeur_encadreur') {
                $professeurs_encadreurs[] = $rb;
            } elseif ($rb['categorie_poste'] === 'responsable_commission') {
                $responsables_comm[] = $rb;
            } else {
                $bureau_executif[] = $rb;
            }
        }
    } catch (Throwable $e) {
        error_log('CSLMDB organisation bureau error: ' . $e->getMessage());
    }
}

// Charger les commissions actives et leurs effectifs
$commissions = [];
try {
    $resCo = $mysqli->query("
        SELECT co.*,
               m.prenom AS resp_prenom, m.nom AS resp_nom, m.photo AS resp_photo,
               (SELECT COUNT(*) FROM membres mm WHERE mm.commission_id = co.id AND mm.statut = 'valide') AS nb_membres
        FROM commissions co
        LEFT JOIN membres m ON m.id = co.responsable_membre_id
        WHERE co.actif = 1
        ORDER BY co.ordre_affichage ASC, co.nom ASC
    ");
    if ($resCo) {
        $commissions = $resCo->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
    error_log('CSLMDB organisation commissions error: ' . $e->getMessage());
}

function cslmdb_photo_poste($row) {
    return cslmdb_resoudre_photo_profil('bureau', $row['photo'] ?? null, $row['membre_photo'] ?? null, '');
}

$titre_page = "Organisation & Commissions";
require_once 'includes/header.php';
?>

<div class="container py-5" style="margin-top: 40px;">
    <div class="text-center mb-5">
        <div class="text-mono text-accent small mb-2">
            <i class="fas fa-sitemap me-2"></i>GOUVERNANCE &amp; PÔLES SCIENTIFIQUES
        </div>
        <h1 class="page-title-glass mb-3">Organisation du <span class="text-accent">CSLMDB</span></h1>
        <p class="lead text-secondary mx-auto" style="max-width: 760px;">
            Découvrez la structure dirigeante du Club Scientifique du Lycée Maba Diakhou Ba, ses professeurs encadreurs, ses commissions spécialisées et l'historique de ses bureaux.
        </p>

        <?php if (!empty($annees_disponibles)): ?>
        <form method="get" action="organisation.php" class="d-inline-flex align-items-center gap-2 mt-3 card-glass px-4 py-2">
            <label for="annee" class="text-accent text-mono small fw-bold mb-0">Mandat :</label>
            <select name="annee" id="annee" class="form-select form-select-sm form-control-glass py-1" onchange="this.form.submit()" style="min-width: 170px;">
                <?php foreach ($annees_disponibles as $an): ?>
                    <option value="<?php echo e($an); ?>" <?php echo $annee_selectionnee === $an ? 'selected' : ''; ?>>
                        <?php echo e($an) . ($an === $annee_actuelle ? ' (Actuel)' : ' (Archive)'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
        <?php endif; ?>
    </div>

    <!-- 1. Bureau Exécutif -->
    <section class="mb-5">
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
            <h2 class="h3 text-white mb-0">
                <i class="fas fa-crown text-accent me-2"></i>Bureau Exécutif
                <?php if ($annee_selectionnee !== ''): ?>
                    <span class="badge bg-dark border border-info text-accent ms-2 fs-6"><?php echo e($annee_selectionnee); ?></span>
                <?php endif; ?>
            </h2>
            <a href="annuaire.php" class="btn btn-sm btn-glass rounded-pill">
                <i class="fas fa-address-book me-1"></i>Voir l'annuaire complet
            </a>
        </div>

        <?php if (empty($bureau_executif)): ?>
            <div class="card-glass p-4 text-center text-secondary">
                Les membres du bureau exécutif pour ce mandat seront publiés prochainement par l'administration.
            </div>
        <?php else: ?>
            <div class="row row-cols-1 row-cols-sm-2 row-cols-lg-4 g-4">
                <?php foreach ($bureau_executif as $b):
                    $photoB = cslmdb_photo_poste($b);
                    $detailB = !empty($b['classe_ou_profession'])
                        ? $b['classe_ou_profession']
                        : (!empty($b['membre_classe']) ? cslmdb_formater_classe($b['membre_classe']) . ' ' . ($b['membre_serie'] ?? '') : '');
                ?>
                <div class="col">
                    <div class="card-glass text-center h-100 p-4 d-flex flex-column align-items-center">
                        <div class="directory-avatar-wrap mb-3" style="width:88px;height:88px;">
                            <img src="<?php echo e($photoB); ?>" onerror="this.src='assets/default-avatar.svg'" alt="<?php echo e($b['nom_complet']); ?>">
                        </div>
                        <span class="badge bg-info text-dark mb-2 px-3 py-1"><?php echo e($b['poste']); ?></span>
                        <h3 class="h5 text-white mb-1"><?php echo e($b['nom_complet']); ?></h3>
                        <?php if ($detailB !== ''): ?>
                            <div class="small text-secondary"><?php echo e($detailB); ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- 2. Professeurs encadreurs & Responsables de commissions -->
    <?php if (!empty($professeurs_encadreurs) || !empty($responsables_comm)): ?>
    <section class="mb-5">
        <div class="row g-4">
            <?php if (!empty($professeurs_encadreurs)): ?>
            <div class="col-lg-6">
                <div class="card-glass h-100 p-4">
                    <h2 class="h4 text-white mb-4"><i class="fas fa-chalkboard-teacher text-warning me-2"></i>Professeurs Encadreurs</h2>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($professeurs_encadreurs as $p):
                            $photoP = cslmdb_photo_poste($p);
                            $spec = !empty($p['classe_ou_profession']) ? $p['classe_ou_profession'] : ($p['membre_profession'] ?? '');
                        ?>
                        <div class="d-flex align-items-center gap-3 p-3 rounded-3" style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08);">
                            <div class="directory-avatar-wrap flex-shrink-0" style="width:60px;height:60px;">
                                <img src="<?php echo e($photoP); ?>" onerror="this.src='assets/default-avatar.svg'" alt="<?php echo e($p['nom_complet']); ?>">
                            </div>
                            <div class="min-w-0">
                                <span class="badge bg-warning text-dark mb-1"><?php echo e($p['poste']); ?></span>
                                <div class="fw-bold text-white"><?php echo e($p['nom_complet']); ?></div>
                                <?php if ($spec !== ''): ?>
                                    <div class="small text-secondary"><?php echo e($spec); ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!empty($responsables_comm)): ?>
            <div class="col-lg-<?php echo empty($professeurs_encadreurs) ? '12' : '6'; ?>">
                <div class="card-glass h-100 p-4">
                    <h2 class="h4 text-white mb-4"><i class="fas fa-user-tie text-accent me-2"></i>Responsables des Commissions</h2>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($responsables_comm as $rc):
                            $photoR = cslmdb_photo_poste($rc);
                            $detR = !empty($rc['classe_ou_profession']) ? $rc['classe_ou_profession'] : (!empty($rc['commission_nom']) ? $rc['commission_nom'] : '');
                        ?>
                        <div class="d-flex align-items-center gap-3 p-3 rounded-3" style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08);">
                            <div class="directory-avatar-wrap flex-shrink-0" style="width:60px;height:60px;">
                                <img src="<?php echo e($photoR); ?>" onerror="this.src='assets/default-avatar.svg'" alt="<?php echo e($rc['nom_complet']); ?>">
                            </div>
                            <div class="min-w-0">
                                <span class="badge bg-primary mb-1"><?php echo e($rc['poste']); ?></span>
                                <div class="fw-bold text-white"><?php echo e($rc['nom_complet']); ?></div>
                                <?php if (!empty($rc['commission_slug'])): ?>
                                    <a href="commission.php?slug=<?php echo urlencode($rc['commission_slug']); ?>" class="small text-accent text-decoration-none">
                                        <?php echo e($rc['commission_nom']); ?> <i class="fas fa-arrow-right ms-1"></i>
                                    </a>
                                <?php elseif ($detR !== ''): ?>
                                    <div class="small text-secondary"><?php echo e($detR); ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- 3. Nos Commissions -->
    <section>
        <h2 class="h3 text-white mb-4">
            <i class="fas fa-atom text-accent me-2"></i>Nos Commissions Scientifiques &amp; Pôles
        </h2>

        <?php if (empty($commissions)): ?>
            <div class="card-glass p-5 text-center text-secondary">
                Les commissions du club seront configurées très prochainement.
            </div>
        <?php else: ?>
            <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
                <?php foreach ($commissions as $co):
                    $respNom = !empty($co['resp_prenom'])
                        ? trim($co['resp_prenom'] . ' ' . $co['resp_nom'])
                        : ($co['responsable_nom'] ?? '');
                ?>
                <div class="col">
                    <div class="card-glass h-100 p-4 d-flex flex-column">
                        <div class="d-flex align-items-center justify-content-between mb-3">
                            <div class="rounded-circle d-flex align-items-center justify-content-center"
                                 style="width:52px;height:52px;background:rgba(100,255,218,0.12);border:1px solid <?php echo e($co['couleur'] ?: '#64ffda'); ?>;color:<?php echo e($co['couleur'] ?: '#64ffda'); ?>;font-size:1.35rem;">
                                <i class="fas <?php echo e($co['icone'] ?: 'fa-atom'); ?>"></i>
                            </div>
                            <span class="badge bg-dark border border-info text-accent">
                                <i class="fas fa-users me-1"></i><?php echo (int) $co['nb_membres']; ?> membre(s)
                            </span>
                        </div>
                        <h3 class="h4 text-white mb-2"><?php echo e($co['nom']); ?></h3>
                        <p class="text-secondary small flex-grow-1">
                            <?php echo e(tronquerTexte($co['description'] ?: 'Pôle d\'activité du Club Scientifique LMDB.', 140)); ?>
                        </p>
                        <?php if ($respNom !== ''):
                            $respPhotoUrl = cslmdb_resoudre_photo_profil('membres', null, $co['resp_photo'] ?? null, '');
                        ?>
                            <div class="d-flex align-items-center gap-2 small text-muted mb-3">
                                <img src="<?php echo e($respPhotoUrl); ?>" onerror="this.src='assets/default-avatar.svg'" alt="<?php echo e($respNom); ?>" class="rounded-circle border border-info border-opacity-50" style="width:28px;height:28px;object-fit:cover;object-position:center top;">
                                <span><strong class="text-white">Responsable :</strong> <?php echo e($respNom); ?></span>
                            </div>
                        <?php endif; ?>
                        <a href="commission.php?slug=<?php echo urlencode($co['slug']); ?>" class="btn btn-glass w-100 rounded-pill mt-auto">
                            Découvrir la commission <i class="fas fa-arrow-right ms-2"></i>
                        </a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php require_once 'includes/footer.php'; ?>
