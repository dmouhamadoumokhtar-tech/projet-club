<?php
/**
 * Annuaire intelligent des membres du CSLMDB
 * - Confidentialité stricte : aucun e-mail ni numéro de téléphone n'est jamais exposé.
 * - Respecte les préférences globales (administration) et individuelles de visibilité.
 * - Filtres dynamiques par promotion, classe, commission, fonction, type et statut.
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';

session_start();

if (!estConnecte()) {
    $_SESSION['message'] = "L'annuaire des membres est réservé aux membres connectés. Veuillez vous connecter avec votre compte pour y accéder.";
    $_SESSION['type_message'] = "info";
    rediriger('connexion.php?redirect=annuaire.php');
}

cslmdb_assurer_schema_phase1($mysqli);
$settings = cslmdb_get_settings($mysqli);

// Paramètres de recherche & filtres
$q              = trim((string) ($_GET['q'] ?? ''));
$filtre_promo   = trim((string) ($_GET['promotion'] ?? ''));
$filtre_classe  = trim((string) ($_GET['classe'] ?? ''));
$filtre_comm    = (int) ($_GET['commission'] ?? 0);
$filtre_fonc    = trim((string) ($_GET['fonction'] ?? ''));
$filtre_type    = strtolower(trim((string) ($_GET['type'] ?? '')));
if (!in_array($filtre_type, ['', 'eleve', 'professeur', 'autre'], true)) {
    $filtre_type = '';
}
$filtre_statut  = strtolower(trim((string) ($_GET['statut_membre'] ?? 'tous')));
if (!in_array($filtre_statut, ['tous', 'actifs', 'alumni'], true)) {
    $filtre_statut = 'tous';
}

// Options de filtres disponibles
$commissions_liste = [];
$promotions_liste  = [];
$fonctions_liste   = [];
$classes_liste     = ['Seconde', 'Première', 'Terminale', 'Supérieur'];

try {
    $resComm = $mysqli->query("SELECT id, nom, slug FROM commissions WHERE actif = 1 ORDER BY ordre_affichage ASC, nom ASC");
    if ($resComm) {
        $commissions_liste = $resComm->fetch_all(MYSQLI_ASSOC);
    }

    $resPromo = $mysqli->query("SELECT DISTINCT promotion FROM membres WHERE statut = 'valide' AND COALESCE(afficher_dans_annuaire, 1) = 1 AND promotion IS NOT NULL AND promotion <> '' ORDER BY promotion DESC");
    if ($resPromo) {
        while ($r = $resPromo->fetch_assoc()) {
            $promotions_liste[] = $r['promotion'];
        }
    }

    $resFonc = $mysqli->query("SELECT DISTINCT fonction_club FROM membres WHERE statut = 'valide' AND COALESCE(afficher_dans_annuaire, 1) = 1 AND fonction_club IS NOT NULL AND fonction_club <> '' ORDER BY fonction_club ASC");
    if ($resFonc) {
        while ($r = $resFonc->fetch_assoc()) {
            $fonctions_liste[] = $r['fonction_club'];
        }
    }
} catch (Throwable $e) {
    error_log('CSLMDB annuaire options error: ' . $e->getMessage());
}

// Requête principale (projection STRICTEMENT PUBLIQUE — sans email ni telephone)
$membres = [];
$stats_annuaire = ['total' => 0, 'actifs' => 0, 'alumni' => 0];

try {
    $sql = "
        SELECT
            m.id, m.prenom, m.nom, m.profile_type, m.classe, m.serie, m.profession,
            m.photo, m.statut, m.est_alumni, m.commission_id, m.fonction_club,
            m.promotion, m.annee_adhesion, m.date_candidature,
            m.afficher_photo_annuaire, m.afficher_classe_annuaire, m.afficher_commission_annuaire,
            c.numero_membre, c.statut_carte,
            co.nom AS commission_nom, co.slug AS commission_slug
        FROM membres m
        LEFT JOIN cartes_membres c ON c.membre_id = m.id
        LEFT JOIN commissions co ON co.id = m.commission_id
        WHERE m.statut = 'valide'
          AND COALESCE(m.afficher_dans_annuaire, 1) = 1
    ";
    $types = '';
    $params = [];

    if ($filtre_type !== '') {
        $sql .= " AND COALESCE(m.profile_type, 'eleve') = ? ";
        $types .= 's';
        $params[] = $filtre_type;
    }

    if ($filtre_statut === 'actifs') {
        $sql .= " AND COALESCE(m.est_alumni, 0) = 0 ";
    } elseif ($filtre_statut === 'alumni') {
        $sql .= " AND COALESCE(m.est_alumni, 0) = 1 ";
    }

    if ($filtre_promo !== '') {
        $sql .= " AND m.promotion = ? ";
        $types .= 's';
        $params[] = $filtre_promo;
    }

    if ($filtre_classe !== '') {
        $classe_norm = cslmdb_normaliser_classe_pour_bdd($mysqli, $filtre_classe);
        $sql .= " AND (m.classe = ? OR m.classe = ?) ";
        $types .= 'ss';
        $params[] = $filtre_classe;
        $params[] = ($classe_norm !== '') ? $classe_norm : $filtre_classe;
    }

    if ($filtre_comm > 0) {
        $sql .= " AND m.commission_id = ? ";
        $types .= 'i';
        $params[] = $filtre_comm;
    }

    if ($filtre_fonc !== '') {
        $sql .= " AND m.fonction_club = ? ";
        $types .= 's';
        $params[] = $filtre_fonc;
    }

    if ($q !== '') {
        $sql .= " AND (m.nom LIKE ? OR m.prenom LIKE ? OR CONCAT(m.prenom, ' ', m.nom) LIKE ? OR COALESCE(c.numero_membre, '') LIKE ? OR COALESCE(m.profession, '') LIKE ? OR COALESCE(m.fonction_club, '') LIKE ?) ";
        $like = '%' . $q . '%';
        $types .= 'ssssss';
        $params = array_merge($params, [$like, $like, $like, $like, $like, $like]);
    }

    $sql .= " ORDER BY COALESCE(m.est_alumni, 0) ASC, m.nom ASC, m.prenom ASC";

    $stmt = $mysqli->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $membres = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $resStats = $mysqli->query("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN COALESCE(est_alumni, 0) = 0 THEN 1 ELSE 0 END) AS actifs,
            SUM(CASE WHEN COALESCE(est_alumni, 0) = 1 THEN 1 ELSE 0 END) AS alumni
        FROM membres
        WHERE statut = 'valide' AND COALESCE(afficher_dans_annuaire, 1) = 1
    ");
    if ($resStats && ($sr = $resStats->fetch_assoc())) {
        $stats_annuaire = [
            'total'  => (int) ($sr['total'] ?? 0),
            'actifs' => (int) ($sr['actifs'] ?? 0),
            'alumni' => (int) ($sr['alumni'] ?? 0),
        ];
    }
} catch (Throwable $e) {
    error_log('CSLMDB annuaire query error: ' . $e->getMessage());
}

$a_filtres = ($q !== '' || $filtre_promo !== '' || $filtre_classe !== '' || $filtre_comm > 0 || $filtre_fonc !== '' || $filtre_type !== '' || $filtre_statut !== 'tous');

$titre_page = "Annuaire des membres";
require_once 'includes/header.php';
?>

<div class="container py-5" style="margin-top: 40px;">
    <div class="text-center mb-5">
        <div class="text-mono text-accent small mb-2">
            <i class="fas fa-address-book me-2"></i>RÉPERTOIRE OFFICIEL CSLMDB
        </div>
        <h1 class="page-title-glass mb-3">Annuaire des <span class="text-accent">Membres</span></h1>
        <p class="lead text-secondary mx-auto" style="max-width: 740px;">
            Découvrez les élèves, professeurs encadreurs et membres qui animent la communauté scientifique du Lycée Maba Diakhou Ba.
        </p>

        <div class="d-flex justify-content-center flex-wrap gap-3 mt-4">
            <span class="badge bg-dark border border-info text-accent px-3 py-2 fs-6">
                <i class="fas fa-users me-2"></i><?php echo $stats_annuaire['total']; ?> membre(s) dans l'annuaire
            </span>
            <span class="badge bg-dark border border-success text-success px-3 py-2 fs-6">
                <i class="fas fa-user-check me-2"></i><?php echo $stats_annuaire['actifs']; ?> actif(s)
            </span>
            <span class="badge bg-dark border border-warning text-warning px-3 py-2 fs-6">
                <i class="fas fa-user-graduate me-2"></i><?php echo $stats_annuaire['alumni']; ?> ancien(s) membre(s)
            </span>
        </div>
    </div>

    <!-- Panneau de recherche & filtres intelligents -->
    <div class="card-glass mb-5 p-4">
        <form method="get" action="annuaire.php" class="row g-3 align-items-end">
            <div class="col-lg-4 col-md-6">
                <label for="q" class="form-label text-accent small text-uppercase fw-bold">Recherche rapide</label>
                <div class="input-group">
                    <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.2);">
                        <i class="fas fa-search"></i>
                    </span>
                    <input type="text" class="form-control form-control-glass border-start-0 ps-0" id="q" name="q"
                           value="<?php echo e($q); ?>" placeholder="Nom, prénom, n° membre, fonction...">
                </div>
            </div>

            <div class="col-lg-2 col-md-3 col-6">
                <label for="type" class="form-label text-accent small text-uppercase fw-bold">Type</label>
                <select class="form-select form-control-glass" id="type" name="type">
                    <option value="">Tous</option>
                    <option value="eleve" <?php echo $filtre_type === 'eleve' ? 'selected' : ''; ?>>Élèves</option>
                    <option value="professeur" <?php echo $filtre_type === 'professeur' ? 'selected' : ''; ?>>Professeurs</option>
                    <option value="autre" <?php echo $filtre_type === 'autre' ? 'selected' : ''; ?>>Autres</option>
                </select>
            </div>

            <div class="col-lg-2 col-md-3 col-6">
                <label for="classe" class="form-label text-accent small text-uppercase fw-bold">Classe</label>
                <select class="form-select form-control-glass" id="classe" name="classe">
                    <option value="">Toutes</option>
                    <?php foreach ($classes_liste as $cl): ?>
                        <option value="<?php echo e($cl); ?>" <?php echo $filtre_classe === $cl ? 'selected' : ''; ?>><?php echo e($cl); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-2 col-md-4 col-6">
                <label for="commission" class="form-label text-accent small text-uppercase fw-bold">Commission</label>
                <select class="form-select form-control-glass" id="commission" name="commission">
                    <option value="0">Toutes</option>
                    <?php foreach ($commissions_liste as $co): ?>
                        <option value="<?php echo (int) $co['id']; ?>" <?php echo $filtre_comm === (int) $co['id'] ? 'selected' : ''; ?>>
                            <?php echo e($co['nom']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-2 col-md-4 col-6">
                <label for="statut_membre" class="form-label text-accent small text-uppercase fw-bold">Statut</label>
                <select class="form-select form-control-glass" id="statut_membre" name="statut_membre">
                    <option value="tous" <?php echo $filtre_statut === 'tous' ? 'selected' : ''; ?>>Tous</option>
                    <option value="actifs" <?php echo $filtre_statut === 'actifs' ? 'selected' : ''; ?>>Membres actifs</option>
                    <option value="alumni" <?php echo $filtre_statut === 'alumni' ? 'selected' : ''; ?>>Anciens membres</option>
                </select>
            </div>

            <div class="col-lg-3 col-md-4 col-6">
                <label for="promotion" class="form-label text-accent small text-uppercase fw-bold">Promotion</label>
                <select class="form-select form-control-glass" id="promotion" name="promotion">
                    <option value="">Toutes les promotions</option>
                    <?php foreach ($promotions_liste as $pr): ?>
                        <option value="<?php echo e($pr); ?>" <?php echo $filtre_promo === $pr ? 'selected' : ''; ?>><?php echo e($pr); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-3 col-md-6 col-6">
                <label for="fonction" class="form-label text-accent small text-uppercase fw-bold">Fonction au club</label>
                <select class="form-select form-control-glass" id="fonction" name="fonction">
                    <option value="">Toutes les fonctions</option>
                    <?php foreach ($fonctions_liste as $fn): ?>
                        <option value="<?php echo e($fn); ?>" <?php echo $filtre_fonc === $fn ? 'selected' : ''; ?>><?php echo e($fn); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-6 col-md-6 d-flex gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-accent rounded-pill px-4">
                    <i class="fas fa-filter me-2"></i>Appliquer les filtres
                </button>
                <?php if ($a_filtres): ?>
                    <a href="annuaire.php" class="btn btn-glass rounded-pill px-3">
                        <i class="fas fa-times me-1"></i>Réinitialiser
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- Résultats -->
    <?php if (empty($membres)): ?>
        <div class="card-glass text-center p-5">
            <i class="fas fa-user-slash fa-3x text-accent mb-3"></i>
            <h3 class="h4 text-white">Aucun membre trouvé</h3>
            <p class="text-secondary mb-3">
                <?php echo $a_filtres
                    ? "Aucun profil ne correspond à vos critères de recherche actuels."
                    : "Les membres validés apparaîtront automatiquement ici."; ?>
            </p>
            <?php if ($a_filtres): ?>
                <a href="annuaire.php" class="btn btn-glass rounded-pill px-4">Afficher tous les membres</a>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
            <?php foreach ($membres as $m):
                $ptype = cslmdb_normaliser_profile_type($m['profile_type'] ?? 'eleve');
                $badgeP = cslmdb_badge_profile_type($ptype);
                $est_ancien = ((int) ($m['est_alumni'] ?? 0)) === 1;

                $voir_photo = ($settings['annuaire_afficher_photo'] === '1') && ((int) ($m['afficher_photo_annuaire'] ?? 1) === 1);
                $voir_num   = ($settings['annuaire_afficher_numero'] === '1') && !empty($m['numero_membre']);
                $voir_cls   = ($settings['annuaire_afficher_classe'] === '1') && ((int) ($m['afficher_classe_annuaire'] ?? 1) === 1);
                $voir_comm  = ($settings['annuaire_afficher_commission'] === '1') && ((int) ($m['afficher_commission_annuaire'] ?? 1) === 1);
                $voir_fonc  = ($settings['annuaire_afficher_fonction'] === '1') && !empty($m['fonction_club']);
                $voir_annee = ($settings['annuaire_afficher_annee'] === '1');

                $photo_url = $voir_photo ? (cslmdb_url_photo_membre($m['photo'] ?? null, '') ?: 'assets/default-avatar.svg') : 'assets/default-avatar.svg';
                $annee_val = !empty($m['annee_adhesion']) ? (string) $m['annee_adhesion'] : (!empty($m['date_candidature']) ? date('Y', strtotime($m['date_candidature'])) : '');
            ?>
            <div class="col">
                <div class="card-glass directory-card h-100 p-4 d-flex flex-column">
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <div class="directory-avatar-wrap flex-shrink-0">
                            <img src="<?php echo e($photo_url); ?>" onerror="this.src='assets/default-avatar.svg'" alt="Photo de <?php echo e($m['prenom'] . ' ' . $m['nom']); ?>">
                        </div>
                        <div class="min-w-0 flex-grow-1">
                            <div class="d-flex flex-wrap gap-1 mb-1">
                                <span class="badge bg-<?php echo e($badgeP['bs_class']); ?>">
                                    <i class="fas <?php echo e($badgeP['icon']); ?> me-1"></i><?php echo e($badgeP['label']); ?>
                                </span>
                                <?php if ($est_ancien): ?>
                                    <span class="badge bg-secondary">Ancien membre</span>
                                <?php else: ?>
                                    <span class="badge bg-success">Actif</span>
                                <?php endif; ?>
                            </div>
                            <h3 class="h5 text-white mb-0 text-truncate" title="<?php echo e($m['prenom'] . ' ' . $m['nom']); ?>">
                                <?php echo e($m['prenom']); ?> <span class="text-uppercase"><?php echo e($m['nom']); ?></span>
                            </h3>
                            <?php if ($voir_num): ?>
                                <div class="text-mono text-accent small mt-1"><?php echo e($m['numero_membre']); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="directory-meta-list flex-grow-1">
                        <?php if ($voir_cls): ?>
                            <?php if ($ptype === 'eleve'): ?>
                                <div class="directory-meta-row">
                                    <span class="directory-meta-label"><i class="fas fa-graduation-cap me-2 text-accent"></i>Classe &amp; Série</span>
                                    <span class="directory-meta-val"><?php echo e(cslmdb_formater_classe($m['classe'] ?? '') . (!empty($m['serie']) ? ' — ' . $m['serie'] : '')); ?></span>
                                </div>
                            <?php else: ?>
                                <div class="directory-meta-row">
                                    <span class="directory-meta-label"><i class="fas fa-briefcase me-2 text-accent"></i>Profession</span>
                                    <span class="directory-meta-val"><?php echo e(!empty($m['profession']) ? $m['profession'] : $badgeP['label']); ?></span>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>

                        <?php if ($voir_comm && !empty($m['commission_nom'])): ?>
                            <div class="directory-meta-row">
                                <span class="directory-meta-label"><i class="fas fa-sitemap me-2 text-accent"></i>Commission</span>
                                <a href="commission.php?slug=<?php echo urlencode($m['commission_slug']); ?>" class="directory-meta-val text-accent text-decoration-none">
                                    <?php echo e($m['commission_nom']); ?>
                                </a>
                            </div>
                        <?php endif; ?>

                        <?php if ($voir_fonc): ?>
                            <div class="directory-meta-row">
                                <span class="directory-meta-label"><i class="fas fa-award me-2 text-accent"></i>Fonction</span>
                                <span class="directory-meta-val"><?php echo e($m['fonction_club']); ?></span>
                            </div>
                        <?php endif; ?>

                        <?php if ($voir_annee && ($annee_val !== '' || !empty($m['promotion']))): ?>
                            <div class="directory-meta-row">
                                <span class="directory-meta-label"><i class="fas fa-calendar-check me-2 text-accent"></i>Adhésion / Promo</span>
                                <span class="directory-meta-val">
                                    <?php
                                    $parts = [];
                                    if ($annee_val !== '') $parts[] = 'Depuis ' . $annee_val;
                                    if (!empty($m['promotion'])) $parts[] = 'Promo ' . $m['promotion'];
                                    echo e(implode(' • ', $parts));
                                    ?>
                                </span>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="card-glass mt-5 p-4 text-center">
        <p class="mb-2 text-secondary small">
            <i class="fas fa-shield-alt text-accent me-2"></i>
            Conformément à la politique de confidentialité du CSLMDB, les numéros de téléphone et adresses e-mail personnelles ne sont jamais affichés dans l'annuaire des membres (accès réservé aux membres connectés).
        </p>
        <div class="d-flex justify-content-center flex-wrap gap-2 mt-2">
            <a href="alumni.php" class="btn btn-sm btn-glass rounded-pill px-3">
                <i class="fas fa-user-graduate me-1"></i>Voir l'espace Alumni
            </a>
            <a href="organisation.php" class="btn btn-sm btn-glass rounded-pill px-3">
                <i class="fas fa-sitemap me-1"></i>Organisation &amp; Commissions
            </a>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
