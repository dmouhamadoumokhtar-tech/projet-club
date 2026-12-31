<?php
/**
 * Gestion administrative des Cartes de Membres CSLMDB
 *
 * - Statistiques (total générées, actifs, suspendus, expirées)
 * - Recherche par nom, prénom ou numéro de membre (CSLMDB-YYYY-NNNN)
 * - Filtre par statut de carte
 * - Consultation interactive Recto / Verso
 * - Suspension, réactivation, expiration et réédition (sans changer le numéro)
 * - Téléchargement PDF & Image HD
 * - Génération par lot des cartes manquantes pour les membres déjà validés
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/cartes_membres.php';
require_once '../includes/plateforme.php';

session_start();

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_exiger_permission('cartes');
$admin_id = (int) $_SESSION['admin_id'];
$csrf_token = cslmdb_csrf_token();

// Traitement sécurisé des actions POST (avec vérification CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $token_soumis = $_POST['csrf_token'] ?? '';

    if (!cslmdb_verifier_csrf($token_soumis)) {
        $_SESSION['message'] = "Requête rejetée (jeton de sécurité invalide). Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger('gestion-cartes.php');
    }

    $membre_id = (int) ($_POST['membre_id'] ?? 0);

    if ($action === 'generer_manquantes') {
        $resBatch = cslmdb_generer_cartes_membres_valides_manquantes($mysqli, $admin_id);
        cslmdb_log_audit($mysqli, 'cartes_batch_generer', 'cartes_membres', null, 'crees=' . (int) $resBatch['crees']);
        $_SESSION['message'] = $resBatch['crees'] . " carte(s) générée(s) automatiquement pour les membres déjà validés"
            . ($resBatch['erreurs'] > 0 ? " (" . $resBatch['erreurs'] . " profil(s) incomplet(s) ignoré(s))." : ".");
        $_SESSION['type_message'] = "success";
    } elseif ($action === 'suspendre' && $membre_id > 0) {
        $motif = nettoyer($_POST['motif'] ?? '');
        if (cslmdb_suspendre_carte($mysqli, $membre_id, $motif)) {
            cslmdb_log_audit($mysqli, 'carte_suspendre', 'membre', $membre_id, $motif);
            cslmdb_notifier($mysqli, 'membre', $membre_id, 'carte', 'Carte numérique suspendue', $motif !== '' ? "Motif : $motif" : "Votre carte officielle a été suspendue par l'administration.", 'mon-espace.php?tab=carte');
            $_SESSION['message'] = "La carte a été suspendue. Tout scan du QR code la signalera immédiatement comme non valide.";
            $_SESSION['type_message'] = "warning";
        } else {
            $_SESSION['message'] = "Erreur lors de la suspension de la carte.";
            $_SESSION['type_message'] = "error";
        }
    } elseif ($action === 'reactiver' && $membre_id > 0) {
        if (cslmdb_reactiver_carte($mysqli, $membre_id)) {
            cslmdb_log_audit($mysqli, 'carte_reactiver', 'membre', $membre_id, '');
            cslmdb_notifier($mysqli, 'membre', $membre_id, 'carte', 'Carte numérique réactivée', "Votre carte officielle CSLMDB est de nouveau ACTIVE.", 'mon-espace.php?tab=carte');
            $_SESSION['message'] = "La carte a été réactivée avec succès (statut ACTIF).";
            $_SESSION['type_message'] = "success";
        } else {
            $_SESSION['message'] = "Erreur lors de la réactivation de la carte.";
            $_SESSION['type_message'] = "error";
        }
    } elseif ($action === 'expirer' && $membre_id > 0) {
        if (cslmdb_expirer_carte($mysqli, $membre_id)) {
            cslmdb_log_audit($mysqli, 'carte_expirer', 'membre', $membre_id, '');
            $_SESSION['message'] = "La carte a été marquée comme EXPIRÉE.";
            $_SESSION['type_message'] = "warning";
        } else {
            $_SESSION['message'] = "Erreur lors de la mise en expiration.";
            $_SESSION['type_message'] = "error";
        }
    } elseif ($action === 'reediter' && $membre_id > 0) {
        if (cslmdb_reediter_carte($mysqli, $membre_id, $admin_id)) {
            cslmdb_log_audit($mysqli, 'carte_reediter', 'membre', $membre_id, '');
            cslmdb_notifier($mysqli, 'membre', $membre_id, 'carte', 'Carte numérique rééditée', "Votre carte officielle CSLMDB a été rééditée et actualisée.", 'mon-espace.php?tab=carte');
            $_SESSION['message'] = "Carte rééditée avec succès ! Le numéro de membre unique a été conservé à l'identique.";
            $_SESSION['type_message'] = "success";
        } else {
            $_SESSION['message'] = "Erreur lors de la réédition de la carte.";
            $_SESSION['type_message'] = "error";
        }
    }

    $redir = 'gestion-cartes.php';
    if (!empty($_POST['return_q']) || !empty($_POST['return_statut']) || !empty($_POST['return_profil'])) {
        $redir .= '?' . http_build_query([
            'q'      => $_POST['return_q'] ?? '',
            'statut' => $_POST['return_statut'] ?? '',
            'profil' => $_POST['return_profil'] ?? '',
        ]);
    }
    rediriger($redir);
}

// Statistiques globales
$stats = cslmdb_statistiques_cartes($mysqli);

// Recherche & filtres
$q = trim((string) ($_GET['q'] ?? ''));
$filtre_statut = trim((string) ($_GET['statut'] ?? ''));
$filtre_profil = strtolower(trim((string) ($_GET['profil'] ?? '')));
if (!in_array($filtre_profil, ['', 'eleve', 'professeur', 'autre'], true)) {
    $filtre_profil = '';
}
$voir_membre_id = (int) ($_GET['voir'] ?? 0);

$sql = "
    SELECT
        m.id AS membre_id, m.nom, m.prenom, m.profile_type, m.email, m.telephone, m.classe, m.serie, m.profession, m.photo, m.statut, m.date_candidature,
        c.id AS carte_id, c.numero_membre, c.token_verification, c.statut_carte,
        c.annee_academique, c.date_emission, c.date_expiration, c.date_reedition,
        c.nb_reeditions, c.motif_suspension, c.afficher_photo_publique
    FROM cartes_membres c
    INNER JOIN membres m ON m.id = c.membre_id
    WHERE 1=1
";
$params = [];
$types = '';

if ($q !== '') {
    $sql .= " AND (m.nom LIKE ? OR m.prenom LIKE ? OR CONCAT(m.prenom, ' ', m.nom) LIKE ? OR CONCAT(m.nom, ' ', m.prenom) LIKE ? OR c.numero_membre LIKE ? OR COALESCE(m.profession, '') LIKE ?)";
    $like = '%' . $q . '%';
    $params = array_merge($params, [$like, $like, $like, $like, $like, $like]);
    $types .= 'ssssss';
}

if ($filtre_profil !== '') {
    $sql .= " AND COALESCE(m.profile_type, 'eleve') = ?";
    $params[] = $filtre_profil;
    $types .= 's';
}

$sql .= " ORDER BY c.date_emission DESC, c.id DESC";

$stmt = $mysqli->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$toutes_cartes = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Filtrage par statut effectif (tient compte de l'expiration automatique par date)
$cartes_filtrees = [];
$payloads_js = [];
foreach ($toutes_cartes as $row) {
    $eff = cslmdb_calculer_statut_effectif($row);
    $row['_effectif'] = $eff;
    if ($filtre_statut !== '' && $eff['code'] !== $filtre_statut) {
        continue;
    }
    $cartes_filtrees[] = $row;
    $payloads_js[(int) $row['membre_id']] = cslmdb_preparer_payload_carte($row, '../');
}

// Si demandé via ?voir=<id> et hors filtre courant, charger quand même son payload pour la modale
if ($voir_membre_id > 0 && !isset($payloads_js[$voir_membre_id])) {
    $directRow = cslmdb_obtenir_carte_par_membre($mysqli, $voir_membre_id);
    if ($directRow && !empty($directRow['carte_id'])) {
        $payloads_js[$voir_membre_id] = cslmdb_preparer_payload_carte($directRow, '../');
    }
}

$titre_page = "Gestion des cartes de membres";
require_once '../includes/header.php';
?>

<style>
.admin-cards-kpi {
    border-radius: 14px;
    border: 1px solid rgba(56, 189, 248, 0.22);
    background: linear-gradient(145deg, #071b3a 0%, #0b2957 100%);
    color: #fff;
}
.admin-cards-table-wrap {
    background: #ffffff;
    color: #1e293b;
    border-radius: 14px;
    overflow: hidden;
}
.admin-cards-table-wrap .table {
    color: #1e293b;
    margin-bottom: 0;
}
.admin-cards-table-wrap .table thead th {
    background: #f1f5f9;
    color: #0f172a;
    font-size: 0.78rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    white-space: nowrap;
}
.admin-card-thumb {
    width: 42px;
    height: 42px;
    border-radius: 50%;
    object-fit: cover;
    object-position: center top;
    border: 2px solid #0ea5e9;
    background: #0b2545;
}
</style>

<div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
    <div>
        <h1 class="h2 mb-1 text-white">
            <i class="fas fa-id-card text-info me-2"></i>Gestion des Cartes de Membres
        </h1>
        <p class="text-muted mb-0">Administration officielle des cartes numériques CSLMDB, statuts et rééditions</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($stats['valides_sans_carte'] > 0): ?>
            <form method="post" onsubmit="return confirm('Générer automatiquement une carte officielle pour les <?php echo $stats['valides_sans_carte']; ?> membre(s) déjà validé(s) ?');">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <input type="hidden" name="action" value="generer_manquantes">
                <button type="submit" class="btn btn-success">
                    <i class="fas fa-magic me-1"></i> Générer les <?php echo $stats['valides_sans_carte']; ?> carte(s) manquante(s)
                </button>
            </form>
        <?php endif; ?>
        <a href="gestion-membres.php" class="btn btn-outline-info">
            <i class="fas fa-users me-1"></i> Membres
        </a>
        <a href="index.php" class="btn btn-outline-light">
            <i class="fas fa-arrow-left me-1"></i> Dashboard
        </a>
    </div>
</div>

<!-- KPI Statistiques -->
<div class="row row-cols-2 row-cols-lg-4 g-3 mb-4">
    <div class="col">
        <div class="card admin-cards-kpi h-100 shadow-sm">
            <div class="card-body">
                <div class="small text-info text-uppercase fw-bold">Total cartes générées</div>
                <div class="display-5 fw-bold mt-1"><?php echo $stats['total_cartes']; ?></div>
                <div class="small text-white-50 mt-1">Année <?php echo htmlspecialchars(cslmdb_annee_academique_actuelle()); ?></div>
            </div>
        </div>
    </div>
    <div class="col">
        <div class="card admin-cards-kpi h-100 shadow-sm" style="background:linear-gradient(145deg,#062f26,#0b4d3e);border-color:rgba(52,211,153,0.35);">
            <div class="card-body">
                <div class="small text-success text-uppercase fw-bold">Membres actifs</div>
                <div class="display-5 fw-bold mt-1"><?php echo $stats['actifs']; ?></div>
                <div class="small text-white-50 mt-1">Valides au scan QR</div>
            </div>
        </div>
    </div>
    <div class="col">
        <div class="card admin-cards-kpi h-100 shadow-sm" style="background:linear-gradient(145deg,#3b1219,#5c1a24);border-color:rgba(248,113,113,0.35);">
            <div class="card-body">
                <div class="small text-danger text-uppercase fw-bold">Membres suspendus</div>
                <div class="display-5 fw-bold mt-1"><?php echo $stats['suspendus']; ?></div>
                <div class="small text-white-50 mt-1">Signalés non valides</div>
            </div>
        </div>
    </div>
    <div class="col">
        <div class="card admin-cards-kpi h-100 shadow-sm" style="background:linear-gradient(145deg,#1e293b,#334155);border-color:rgba(148,163,184,0.35);">
            <div class="card-body">
                <div class="small text-warning text-uppercase fw-bold">Expirées / En attente</div>
                <div class="display-5 fw-bold mt-1"><?php echo $stats['expires'] + $stats['en_attente']; ?></div>
                <div class="small text-white-50 mt-1">Expirées : <?php echo $stats['expires']; ?> • Attente : <?php echo $stats['en_attente']; ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Recherche et filtres -->
<div class="card border-0 shadow-sm mb-4" style="background:rgba(10,25,47,0.85);border:1px solid rgba(56,189,248,0.25) !important;">
    <div class="card-body">
        <form method="get" class="row g-2 align-items-center">
            <div class="col-md-5">
                <div class="input-group">
                    <span class="input-group-text bg-dark text-info border-secondary"><i class="fas fa-search"></i></span>
                    <input type="text" class="form-control bg-dark text-white border-secondary" name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="Nom, prénom, profession ou n° (CSLMDB-2026-0001)">
                </div>
            </div>
            <div class="col-md-2">
                <select class="form-select bg-dark text-white border-secondary" name="profil">
                    <option value="">Tous les profils</option>
                    <option value="eleve" <?php echo $filtre_profil === 'eleve' ? 'selected' : ''; ?>>Élèves</option>
                    <option value="professeur" <?php echo $filtre_profil === 'professeur' ? 'selected' : ''; ?>>Professeurs</option>
                    <option value="autre" <?php echo $filtre_profil === 'autre' ? 'selected' : ''; ?>>Autres</option>
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select bg-dark text-white border-secondary" name="statut">
                    <option value="">Tous les statuts</option>
                    <option value="ACTIF" <?php echo $filtre_statut === 'ACTIF' ? 'selected' : ''; ?>>ACTIF</option>
                    <option value="SUSPENDU" <?php echo $filtre_statut === 'SUSPENDU' ? 'selected' : ''; ?>>SUSPENDU</option>
                    <option value="EXPIRE" <?php echo $filtre_statut === 'EXPIRE' ? 'selected' : ''; ?>>EXPIRÉ</option>
                    <option value="EN_ATTENTE" <?php echo $filtre_statut === 'EN_ATTENTE' ? 'selected' : ''; ?>>EN ATTENTE</option>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-info text-dark fw-bold flex-grow-1">
                    <i class="fas fa-filter me-1"></i> Filtrer
                </button>
                <?php if ($q !== '' || $filtre_statut !== '' || $filtre_profil !== ''): ?>
                    <a href="gestion-cartes.php" class="btn btn-outline-light" title="Réinitialiser">
                        <i class="fas fa-times"></i>
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<!-- Barre de téléchargement groupé (Cartes avec photos en ZIP) -->
<?php if (!empty($cartes_filtrees)): ?>
<div class="card border-0 shadow-sm mb-4" style="background:rgba(10,25,47,0.88);border:1px solid rgba(100,255,218,0.28) !important;">
    <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3 py-3">
        <div>
            <div class="fw-bold text-white"><i class="fas fa-file-archive text-info me-2"></i>Téléchargement groupé des cartes avec photos (<?php echo count($cartes_filtrees); ?> affichée(s))</div>
            <div class="small text-secondary">Exportez toutes les cartes filtrées (ou uniquement les cartes cochées) en HD 300 DPI avec photo du membre.</div>
            <div class="form-check mt-2">
                <input class="form-check-input" type="checkbox" id="chkIncludeRawPhotos" checked>
                <label class="form-check-label small text-light" for="chkIncludeRawPhotos">
                    Inclure aussi les photos d'identité originales dans le dossier <code>photos/</code> du ZIP
                </label>
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-info text-dark fw-bold" id="btnBatchPdfZip" onclick="telechargerLotCartesZip('pdf')">
                <i class="fas fa-file-pdf me-1"></i> Télécharger PDF (.ZIP)
            </button>
            <button type="button" class="btn btn-outline-info fw-semibold" id="btnBatchPngZip" onclick="telechargerLotCartesZip('png')">
                <i class="fas fa-images me-1"></i> Télécharger PNG (.ZIP)
            </button>
        </div>
    </div>
    <div id="batchCardsProgressWrap" class="px-3 pb-3 d-none">
        <div class="d-flex justify-content-between small text-info mb-1">
            <span id="batchCardsProgressLabel">Préparation des cartes avec photos...</span>
            <span id="batchCardsProgressPct" class="font-monospace">0%</span>
        </div>
        <div class="progress" style="height: 7px; background: rgba(255,255,255,0.08);">
            <div id="batchCardsProgressBar" class="progress-bar bg-info" style="width: 0%;"></div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Liste des cartes délivrées -->
<div class="admin-cards-table-wrap shadow-sm mb-5">
    <?php if (empty($cartes_filtrees)): ?>
        <div class="p-5 text-center text-muted">
            <i class="fas fa-id-card fa-3x mb-3 text-secondary"></i>
            <h5 class="text-dark">Aucune carte trouvée</h5>
            <p class="mb-0">
                <?php if ($q !== '' || $filtre_statut !== ''): ?>
                    Aucun résultat ne correspond à votre recherche.
                <?php else: ?>
                    Les cartes apparaissent automatiquement dès qu'une inscription est validée.
                <?php endif; ?>
            </p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th style="width:36px;"><input type="checkbox" class="form-check-input" id="chkAllCards" title="Tout sélectionner"></th>
                        <th>Membre</th>
                        <th>N° de membre</th>
                        <th>Type &amp; Profil</th>
                        <th>Année</th>
                        <th>Statut</th>
                        <th>Émission / Réédition</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($cartes_filtrees as $c):
                        $eff = $c['_effectif'];
                        $badge_p = cslmdb_badge_profile_type($c['profile_type'] ?? 'eleve');
                        $thumb = cslmdb_url_photo_membre($c['photo'] ?? null, '../') ?: '../assets/default-avatar.svg';
                        $mid = (int) $c['membre_id'];
                    ?>
                    <tr>
                        <td>
                            <input type="checkbox" class="form-check-input card-select-chk" value="<?php echo $mid; ?>" aria-label="Sélectionner la carte">
                        </td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <img src="<?php echo htmlspecialchars($thumb); ?>" onerror="this.src='../assets/default-avatar.svg'" alt="" class="admin-card-thumb">
                                <div>
                                    <div class="fw-bold text-dark"><?php echo htmlspecialchars($c['prenom'] . ' ' . $c['nom']); ?></div>
                                    <div class="small text-secondary"><?php echo htmlspecialchars($c['email'] ?: 'Sans e-mail'); ?></div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="badge bg-dark text-info font-monospace px-2 py-2"><?php echo htmlspecialchars($c['numero_membre']); ?></span>
                        </td>
                        <td>
                            <span class="badge bg-<?php echo htmlspecialchars($badge_p['bs_class']); ?> mb-1">
                                <i class="fas <?php echo htmlspecialchars($badge_p['icon']); ?> me-1"></i><?php echo htmlspecialchars($badge_p['label']); ?>
                            </span>
                            <div class="small text-dark fw-semibold"><?php echo htmlspecialchars(cslmdb_resumer_profil_membre($c)); ?></div>
                        </td>
                        <td><?php echo htmlspecialchars($c['annee_academique']); ?></td>
                        <td>
                            <span class="badge bg-<?php echo htmlspecialchars($eff['bs_class']); ?>">
                                <?php echo htmlspecialchars($eff['label']); ?>
                            </span>
                            <?php if (!empty($c['motif_suspension']) && $eff['code'] === 'SUSPENDU'): ?>
                                <div class="small text-danger mt-1" style="max-width:160px;white-space:normal;"><?php echo htmlspecialchars($c['motif_suspension']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="small">
                            <div>Émise : <?php echo !empty($c['date_emission']) ? date('d/m/Y', strtotime($c['date_emission'])) : '—'; ?></div>
                            <?php if ((int) $c['nb_reeditions'] > 0 && !empty($c['date_reedition'])): ?>
                                <div class="text-primary">Rééditée (<?php echo (int) $c['nb_reeditions']; ?>×) : <?php echo date('d/m/Y', strtotime($c['date_reedition'])); ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-end" style="white-space:nowrap;">
                            <div class="btn-group btn-group-sm" role="group">
                                <button type="button" class="btn btn-primary" onclick="ouvrirApercuCarte(<?php echo $mid; ?>)" title="Consulter la carte (Recto/Verso)">
                                    <i class="fas fa-eye"></i>
                                </button>
                                <button type="button" class="btn btn-info text-white" onclick="telechargerCartePdf(<?php echo $mid; ?>)" title="Télécharger en PDF">
                                    <i class="fas fa-file-pdf"></i>
                                </button>
                                <button type="button" class="btn btn-outline-primary" onclick="telechargerCartePng(<?php echo $mid; ?>)" title="Télécharger en Image PNG">
                                    <i class="fas fa-image"></i>
                                </button>
                                <?php if (!empty($c['photo'])): ?>
                                <a href="../media-photo.php?t=<?php echo urlencode((string) $c['token_verification']); ?>&amp;dl=1" class="btn btn-outline-success" title="Télécharger la photo d'identité du membre">
                                    <i class="fas fa-camera"></i>
                                </a>
                                <?php endif; ?>
                                <button type="button" class="btn btn-outline-dark" onclick="imprimerCarte(<?php echo $mid; ?>)" title="Imprimer la carte (Recto/Verso)">
                                    <i class="fas fa-print"></i>
                                </button>
                                <a href="<?php echo htmlspecialchars(cslmdb_url_verification_carte($c['token_verification'])); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-secondary" title="Ouvrir la page de vérification QR">
                                    <i class="fas fa-qrcode"></i>
                                </a>
                            </div>

                            <div class="btn-group btn-group-sm ms-1" role="group">
                                <?php if ($eff['code'] === 'ACTIF'): ?>
                                    <button type="button" class="btn btn-danger" onclick="ouvrirModalSuspension(<?php echo $mid; ?>)" title="Suspendre la carte">
                                        <i class="fas fa-ban"></i>
                                    </button>
                                    <form method="post" class="d-inline" onsubmit="return confirm('Marquer cette carte comme EXPIRÉE ?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                        <input type="hidden" name="action" value="expirer">
                                        <input type="hidden" name="membre_id" value="<?php echo $mid; ?>">
                                        <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($q); ?>">
                                        <input type="hidden" name="return_statut" value="<?php echo htmlspecialchars($filtre_statut); ?>">
                                        <input type="hidden" name="return_profil" value="<?php echo htmlspecialchars($filtre_profil); ?>">
                                        <button type="submit" class="btn btn-secondary" title="Marquer expirée">
                                            <i class="fas fa-hourglass-end"></i>
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <form method="post" class="d-inline" onsubmit="return confirm('Réactiver cette carte (statut ACTIF) ?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                        <input type="hidden" name="action" value="reactiver">
                                        <input type="hidden" name="membre_id" value="<?php echo $mid; ?>">
                                        <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($q); ?>">
                                        <input type="hidden" name="return_statut" value="<?php echo htmlspecialchars($filtre_statut); ?>">
                                        <input type="hidden" name="return_profil" value="<?php echo htmlspecialchars($filtre_profil); ?>">
                                        <button type="submit" class="btn btn-success" title="Réactiver la carte">
                                            <i class="fas fa-check-circle"></i>
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <form method="post" class="d-inline" onsubmit="return confirm('Rééditer cette carte pour l\'année académique courante ? Le numéro <?php echo htmlspecialchars($c['numero_membre']); ?> restera inchangé.');">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                    <input type="hidden" name="action" value="reediter">
                                    <input type="hidden" name="membre_id" value="<?php echo $mid; ?>">
                                    <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($q); ?>">
                                    <input type="hidden" name="return_statut" value="<?php echo htmlspecialchars($filtre_statut); ?>">
                                    <input type="hidden" name="return_profil" value="<?php echo htmlspecialchars($filtre_profil); ?>">
                                    <button type="submit" class="btn btn-warning text-dark" title="Rééditer la carte sans changer le numéro">
                                        <i class="fas fa-redo"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<!-- Modale Consultation de Carte (Recto / Verso + Téléchargements) -->
<div class="modal fade" id="modalApercuCarte" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content" style="background:#041229;border:1px solid rgba(56,189,248,0.35);color:#fff;">
            <div class="modal-header border-secondary">
                <h5 class="modal-title" id="modalApercuCarteTitre">
                    <i class="fas fa-id-card text-info me-2"></i>Carte Officielle de Membre
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body p-4">
                <div id="admin-card-preview-mount"></div>
            </div>
        </div>
    </div>
</div>

<!-- Modale Suspension de Carte -->
<div class="modal fade" id="modalSuspendreCarte" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content text-dark">
            <form method="post">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title"><i class="fas fa-ban me-2"></i>Suspendre une carte</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="action" value="suspendre">
                    <input type="hidden" name="membre_id" id="suspend-membre-id" value="">
                    <input type="hidden" name="return_q" value="<?php echo htmlspecialchars($q); ?>">
                    <input type="hidden" name="return_statut" value="<?php echo htmlspecialchars($filtre_statut); ?>">
                    <input type="hidden" name="return_profil" value="<?php echo htmlspecialchars($filtre_profil); ?>">
                    <p class="mb-3">
                        Vous êtes sur le point de suspendre la carte <strong id="suspend-numero" class="font-monospace"></strong> appartenant à <strong id="suspend-nom"></strong>.
                        Elle sera immédiatement déclarée <strong>NON VALIDE</strong> lors de tout scan du QR code.
                    </p>
                    <div class="mb-2">
                        <label for="motif-suspension" class="form-label fw-bold">Motif (facultatif)</label>
                        <input type="text" class="form-control" id="motif-suspension" name="motif" maxlength="200" placeholder="Ex : Carte déclarée perdue, fin de scolarité...">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-danger">Confirmer la suspension</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="../js/qrcode-gen.js"></script>
<script src="../js/carte-membre.js?v=20261231h"></script>
<script src="https://cdn.jsdelivr.net/npm/jszip@3.10.1/dist/jszip.min.js"></script>
<script>
const CSLMDB_CARDS_DATA = <?php echo json_encode($payloads_js, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function ouvrirApercuCarte(membreId) {
    const data = CSLMDB_CARDS_DATA[membreId];
    if (!data) return;
    const titleEl = document.getElementById('modalApercuCarteTitre');
    if (titleEl) {
        titleEl.textContent = '';
        const icon = document.createElement('i');
        icon.className = 'fas fa-id-card text-info me-2';
        titleEl.appendChild(icon);
        titleEl.appendChild(document.createTextNode((data.prenom || '') + ' ' + (data.nom || '') + ' — '));
        const badge = document.createElement('span');
        badge.className = 'font-monospace text-info';
        badge.textContent = data.numeroMembre || '';
        titleEl.appendChild(badge);
    }
    window.CSLMDBCard.mount('#admin-card-preview-mount', data, { showDownloadButtons: true, showVerifyLink: true });
    const modal = new bootstrap.Modal(document.getElementById('modalApercuCarte'));
    modal.show();
}

function telechargerCartePdf(membreId) {
    const data = CSLMDB_CARDS_DATA[membreId];
    if (data && window.CSLMDBCard) window.CSLMDBCard.downloadPDF(data);
}

function telechargerCartePng(membreId) {
    const data = CSLMDB_CARDS_DATA[membreId];
    if (data && window.CSLMDBCard) window.CSLMDBCard.downloadPNG(data);
}

function imprimerCarte(membreId) {
    const data = CSLMDB_CARDS_DATA[membreId];
    if (data && window.CSLMDBCard) window.CSLMDBCard.printCard(data);
}

function ouvrirModalSuspension(membreId) {
    const data = CSLMDB_CARDS_DATA[membreId] || {};
    document.getElementById('suspend-membre-id').value = membreId;
    document.getElementById('suspend-nom').textContent = ((data.prenom || '') + ' ' + (data.nom || '')).trim();
    document.getElementById('suspend-numero').textContent = data.numeroMembre || '';
    document.getElementById('motif-suspension').value = '';
    const modal = new bootstrap.Modal(document.getElementById('modalSuspendreCarte'));
    modal.show();
}

const chkAllCards = document.getElementById('chkAllCards');
if (chkAllCards) {
    chkAllCards.addEventListener('change', function() {
        document.querySelectorAll('.card-select-chk').forEach(function(el) {
            el.checked = chkAllCards.checked;
        });
    });
}

async function telechargerLotCartesZip(format) {
    if (typeof JSZip === 'undefined' || !window.CSLMDBCard) {
        alert('Module ZIP ou générateur de carte indisponible.');
        return;
    }
    const checkedIds = Array.from(document.querySelectorAll('.card-select-chk:checked')).map(el => parseInt(el.value, 10)).filter(Boolean);
    const ids = checkedIds.length > 0 ? checkedIds : Object.keys(CSLMDB_CARDS_DATA).map(id => parseInt(id, 10));
    if (ids.length === 0) {
        alert('Aucune carte à télécharger.');
        return;
    }

    const inclurePhotos = !!(document.getElementById('chkIncludeRawPhotos') && document.getElementById('chkIncludeRawPhotos').checked);
    const wrap = document.getElementById('batchCardsProgressWrap');
    const bar = document.getElementById('batchCardsProgressBar');
    const pctEl = document.getElementById('batchCardsProgressPct');
    const lblEl = document.getElementById('batchCardsProgressLabel');
    const btnPdf = document.getElementById('btnBatchPdfZip');
    const btnPng = document.getElementById('btnBatchPngZip');

    wrap.classList.remove('d-none');
    if (btnPdf) btnPdf.disabled = true;
    if (btnPng) btnPng.disabled = true;

    try {
        const zip = new JSZip();
        const ext = (format === 'png') ? 'png' : 'pdf';
        for (let i = 0; i < ids.length; i++) {
            const data = CSLMDB_CARDS_DATA[ids[i]];
            if (!data) continue;
            const pct = Math.round((i / ids.length) * 100);
            bar.style.width = pct + '%';
            pctEl.textContent = pct + '%';
            lblEl.textContent = 'Génération ' + (i + 1) + '/' + ids.length + ' : ' + (data.prenom || '') + ' ' + (data.nom || '');

            const safeNum = (data.numeroMembre || ('membre-' + ids[i])).replace(/[^a-zA-Z0-9_-]/g, '');
            const safeNom = ((data.prenom || '') + '_' + (data.nom || '')).normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-zA-Z0-9_-]+/g, '_').replace(/^_+|_+$/g, '');
            const baseName = 'carte-' + safeNum + (safeNom ? ('-' + safeNom) : '');

            const blob = (format === 'png')
                ? await window.CSLMDBCard.renderPngBlob(data)
                : await window.CSLMDBCard.renderPdfBlob(data);
            zip.file(baseName + '.' + ext, blob);

            if (inclurePhotos && data.hasPhoto) {
                try {
                    const photoSource = data.photoProxyUrl || data.photoUrl;
                    const resp = await fetch(photoSource, { credentials: 'same-origin', cache: 'no-store' });
                    if (resp.ok) {
                        const pBlob = await resp.blob();
                        const pExt = (pBlob.type && pBlob.type.indexOf('png') !== -1) ? 'png' : ((pBlob.type && pBlob.type.indexOf('webp') !== -1) ? 'webp' : 'jpg');
                        zip.file('photos/' + safeNum + (safeNom ? ('-' + safeNom) : '') + '.' + pExt, pBlob);
                    }
                } catch (photoErr) {}
            }
        }

        bar.style.width = '100%';
        pctEl.textContent = '100%';
        lblEl.textContent = 'Compression de l\'archive ZIP...';
        const zipBlob = await zip.generateAsync({ type: 'blob' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(zipBlob);
        a.download = 'CSLMDB-Cartes-Membres-' + ext.toUpperCase() + '.zip';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 5000);
        lblEl.textContent = 'Archive ZIP téléchargée (' + ids.length + ' carte(s)).';
    } catch (err) {
        alert('Erreur lors de la génération du ZIP : ' + (err && err.message ? err.message : err));
    } finally {
        if (btnPdf) btnPdf.disabled = false;
        if (btnPng) btnPng.disabled = false;
    }
}

<?php if ($voir_membre_id > 0 && isset($payloads_js[$voir_membre_id])): ?>
document.addEventListener('DOMContentLoaded', function() {
    ouvrirApercuCarte(<?php echo $voir_membre_id; ?>);
});
<?php endif; ?>
</script>

<?php require_once '../includes/footer.php'; ?>
