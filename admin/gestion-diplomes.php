<?php
/**
 * Administration — Gestion des distinctions et attestations des Alumni CSLMDB
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/plateforme.php';
require_once '../includes/modules/diplomes.php';
require_once '../includes/mail_diplome.php';

session_start();

cslmdb_exiger_permission('alumni');
cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_diplomes($mysqli);

// Garantir que tous les Alumni validés ont leur attestation de participation obligatoire
cslmdb_synchroniser_attestations_tous_alumni($mysqli);

$catalogue = cslmdb_catalogue_distinctions();
$admin_id = !empty($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null;
$admin_nom = trim((string) ($_SESSION['admin_nom'] ?? $_SESSION['admin_username'] ?? 'Administrateur CSLMDB'));

$filtre_q = trim((string) ($_GET['q'] ?? ''));
$filtre_promo = trim((string) ($_GET['promo'] ?? ''));
$selected_alumni_id = (int) ($_GET['alumni_id'] ?? $_POST['alumni_id'] ?? 0);

function cslmdb_admin_diplomes_url($alumni_id = 0, $q = '', $promo = '') {
    $params = [];
    if ($alumni_id > 0) $params['alumni_id'] = (int) $alumni_id;
    if ($q !== '') $params['q'] = $q;
    if ($promo !== '') $params['promo'] = $promo;
    return 'gestion-diplomes.php' . (!empty($params) ? ('?' . http_build_query($params)) : '');
}

// Traitement POST sécurisé CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ret_q = trim((string) ($_POST['ret_q'] ?? ''));
    $ret_promo = trim((string) ($_POST['ret_promo'] ?? ''));
    $aid = (int) ($_POST['alumni_id'] ?? 0);

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré. Veuillez réessayer.";
        $_SESSION['type_message'] = "error";
        rediriger(cslmdb_admin_diplomes_url($aid, $ret_q, $ret_promo));
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'enregistrer_distinctions' || $action === 'generer_documents') {
        $types = is_array($_POST['distinctions'] ?? null) ? $_POST['distinctions'] : [];
        $motifs = is_array($_POST['motifs'] ?? null) ? $_POST['motifs'] : [];
        $options = [
            'date_delivrance'     => trim((string) ($_POST['date_delivrance'] ?? date('Y-m-d'))),
            'periode_ou_promo'    => trim((string) ($_POST['periode_ou_promo'] ?? '')),
            'signataire_nom'      => trim((string) ($_POST['signataire_nom'] ?? 'Le Président du CSLMDB')),
            'signataire_fonction' => trim((string) ($_POST['signataire_fonction'] ?? 'Club Scientifique du Lycée Maba Diakhou Ba')),
            'motifs'              => $motifs,
            'generer_pdf'         => ($action === 'generer_documents'),
        ];

        $res = cslmdb_enregistrer_distinctions_alumni($mysqli, $aid, $types, $options, $admin_id, $admin_nom);
        if (!empty($res['ok'])) {
            if ($action === 'generer_documents') {
                $_SESSION['message'] = "Les documents PDF officiels ont été générés pour les distinctions sélectionnées (" . count($res['types']) . " document(s)).";
            } else {
                $_SESSION['message'] = "Distinctions enregistrées avec succès (" . count($res['types']) . " distinction(s) active(s), incluant l'attestation obligatoire).";
            }
            $_SESSION['type_message'] = "success";
        } else {
            $_SESSION['message'] = $res['erreur'] ?? "Erreur lors de l'enregistrement.";
            $_SESSION['type_message'] = "error";
        }
        rediriger(cslmdb_admin_diplomes_url($aid, $ret_q, $ret_promo));
    } elseif ($action === 'envoyer_mail_alumni') {
        $resMail = cslmdb_envoyer_mail_diplomes_alumni($mysqli, $aid, $admin_id, $admin_nom);
        if (!empty($resMail['ok'])) {
            $_SESSION['message'] = "E-mail envoyé à <strong>" . e($resMail['email']) . "</strong> avec l'accès à " . (int) $resMail['count'] . " document(s) officiel(s).";
            $_SESSION['type_message'] = "success";
        } else {
            $_SESSION['message'] = "Envoi impossible : " . e($resMail['error']);
            $_SESSION['type_message'] = "error";
        }
        rediriger(cslmdb_admin_diplomes_url($aid, $ret_q, $ret_promo));
    } elseif ($action === 'envoyer_lot_participation') {
        $resLot = cslmdb_envoyer_lot_attestations_participation($mysqli, $admin_id, $admin_nom);
        if ((int) ($resLot['sent'] ?? 0) > 0) {
            $_SESSION['message'] = "<strong>" . (int) $resLot['sent'] . "</strong> e-mail(s) d'Attestation de participation envoyé(s) avec succès"
                . ((int) ($resLot['failed'] ?? 0) > 0 ? " (" . (int) $resLot['failed'] . " échec(s))." : ".");
            $_SESSION['type_message'] = "success";
        } else {
            $_SESSION['message'] = !empty($resLot['error']) ? e($resLot['error']) : "Aucun e-mail envoyé.";
            $_SESSION['type_message'] = "error";
        }
        rediriger(cslmdb_admin_diplomes_url(0, $ret_q, $ret_promo));
    }
}

// Promotions disponibles pour filtre
$promotions = [];
if ($resP = $mysqli->query("SELECT DISTINCT promotion FROM alumni_profiles WHERE promotion <> '' ORDER BY promotion DESC")) {
    while ($rp = $resP->fetch_assoc()) {
        $promotions[] = $rp['promotion'];
    }
}

// Liste des Alumni avec compteurs de distinctions et génération
$sqlWhere = [];
$params = [];
$typesBind = '';

if ($filtre_q !== '') {
    $sqlWhere[] = "(a.prenom LIKE ? OR a.nom LIKE ? OR CONCAT(a.prenom, ' ', a.nom) LIKE ?)";
    $likeQ = '%' . $filtre_q . '%';
    $params[] = $likeQ;
    $params[] = $likeQ;
    $params[] = $likeQ;
    $typesBind .= 'sss';
}
if ($filtre_promo !== '') {
    $sqlWhere[] = "a.promotion = ?";
    $params[] = $filtre_promo;
    $typesBind .= 's';
}

$whereClause = !empty($sqlWhere) ? ('WHERE ' . implode(' AND ', $sqlWhere)) : '';
$sqlList = "
    SELECT a.*,
           MAX(m.email) AS membre_email,
           MAX(CASE WHEN d.type_diplome = 'participation' THEN d.jeton_acces ELSE NULL END) AS participation_jeton,
           COUNT(d.id) AS nb_distinctions,
           SUM(CASE WHEN d.genere = 1 THEN 1 ELSE 0 END) AS nb_generes,
           MAX(d.mail_envoye_at) AS dernier_mail_at,
           GROUP_CONCAT(d.type_diplome ORDER BY FIELD(d.type_diplome,'participation','merite','honneur','haute_distinction','membre_honneur')) AS types_liste
    FROM alumni_profiles a
    LEFT JOIN membres m ON m.id = a.membre_id
    LEFT JOIN alumni_distinctions d ON d.alumni_id = a.id
    {$whereClause}
    GROUP BY a.id
    ORDER BY (a.statut = 'valide') DESC, a.promotion DESC, a.nom ASC, a.prenom ASC
";
$stmtList = $mysqli->prepare($sqlList);
if ($stmtList && !empty($params)) {
    $stmtList->bind_param($typesBind, ...$params);
}
$alumniList = [];
if ($stmtList) {
    $stmtList->execute();
    $alumniList = $stmtList->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtList->close();
}

// Alumni sélectionné pour attribution / génération
$alumniSel = null;
$distSelMap = [];
$histSel = [];
if ($selected_alumni_id > 0) {
    $stSel = $mysqli->prepare("SELECT * FROM alumni_profiles WHERE id = ? LIMIT 1");
    if ($stSel) {
        $stSel->bind_param("i", $selected_alumni_id);
        $stSel->execute();
        $alumniSel = $stSel->get_result()->fetch_assoc();
        $stSel->close();
    }
    if ($alumniSel) {
        cslmdb_assurer_attestation_participation($mysqli, $selected_alumni_id, $admin_id, $admin_nom, false);
        foreach (cslmdb_lister_distinctions_alumni($mysqli, $selected_alumni_id, false) as $dRow) {
            $distSelMap[$dRow['type_diplome']] = $dRow;
        }
        $stHist = $mysqli->prepare("SELECT * FROM alumni_distinctions_historique WHERE alumni_id = ? ORDER BY created_at DESC LIMIT 20");
        if ($stHist) {
            $stHist->bind_param("i", $selected_alumni_id);
            $stHist->execute();
            $histSel = $stHist->get_result()->fetch_all(MYSQLI_ASSOC);
            $stHist->close();
        }
    }
}

$csrf_token = cslmdb_csrf_token();
$titre_page = "Gestion des distinctions des Alumni";
require_once '../includes/header.php';
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
    <div>
        <span class="text-mono text-accent small">ADMINISTRATION • ALUMNI &amp; RECONNAISSANCE</span>
        <h1 class="h2 mb-1 text-white">Gestion des distinctions des Alumni</h1>
        <p class="text-secondary small mb-0">
            Tous les Alumni validés reçoivent obligatoirement l'<strong>Attestation de participation</strong>. Les distinctions complémentaires sont attribuées exclusivement par l'administration.
        </p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="gestion-alumni.php" class="btn btn-outline-light btn-sm"><i class="fas fa-user-graduate me-1"></i>Fiches Alumni</a>
        <a href="index.php" class="btn btn-outline-info btn-sm"><i class="fas fa-arrow-left me-1"></i>Dashboard</a>
    </div>
</div>

<!-- Galerie de prévisualisation des 5 modèles avant validation -->
<div class="card bg-dark border-secondary mb-4">
    <div class="card-header border-secondary d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="fw-bold text-white"><i class="fas fa-palette text-warning me-2"></i>Prévisualisation des 5 modèles officiels (A4 Paysage)</span>
        <span class="small text-secondary">Inspectez le rendu graphique de chaque distinction avant génération</span>
    </div>
    <div class="card-body">
        <div class="row g-2">
            <?php foreach ($catalogue as $key => $cat): ?>
                <div class="col-12 col-sm-6 col-lg">
                    <div class="p-3 rounded border border-secondary h-100 d-flex flex-column justify-content-between" style="background: rgba(255,255,255,0.03);">
                        <div>
                            <div class="d-flex align-items-center justify-content-between gap-1 mb-2">
                                <span class="badge <?php echo e($cat['badge_class']); ?>"><?php echo e($cat['code']); ?></span>
                                <?php if (!empty($cat['obligatoire'])): ?>
                                    <span class="badge bg-secondary">Obligatoire</span>
                                <?php endif; ?>
                            </div>
                            <div class="fw-bold text-white small mb-1"><?php echo e($cat['titre']); ?></div>
                            <div class="text-secondary" style="font-size: 11px;"><?php echo e($cat['description']); ?></div>
                        </div>
                        <a href="../diplome.php?preview=1&type=<?php echo urlencode($key); ?>" target="_blank" class="btn btn-sm btn-outline-warning mt-3 w-100">
                            <i class="fas fa-eye me-1"></i>Prévisualiser
                        </a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<?php if ($alumniSel): ?>
    <?php
    $nomCompletSel = trim(($alumniSel['prenom'] ?? '') . ' ' . ($alumniSel['nom'] ?? ''));
    $photoSel = cslmdb_resoudre_photo_profil('alumni', $alumniSel['photo'] ?? null, null, '../');
    $partRow = $distSelMap['participation'] ?? [];
    $defDateDeliv = $partRow['date_delivrance'] ?? date('Y-m-d');
    $defPeriode = $partRow['periode_ou_promo'] ?? cslmdb_formater_periode_alumni($alumniSel);
    $defSigNom = $partRow['signataire_nom'] ?? 'Le Président du CSLMDB';
    $defSigFonc = $partRow['signataire_fonction'] ?? 'Club Scientifique du Lycée Maba Diakhou Ba';
    $nbGeneresSel = 0;
    foreach ($distSelMap as $dm) {
        if ((int) ($dm['genere'] ?? 0) === 1) $nbGeneresSel++;
    }
    ?>
    <!-- Panneau d'attribution pour l'Alumni sélectionné -->
    <div class="card bg-dark border-info mb-4 shadow-lg" id="panneau-attribution">
        <div class="card-header border-info d-flex flex-wrap align-items-center justify-content-between gap-2" style="background: rgba(13, 110, 253, 0.12);">
            <span class="fw-bold text-white"><i class="fas fa-award text-warning me-2"></i>Attribuer des distinctions — <?php echo e($nomCompletSel); ?></span>
            <a href="<?php echo e(cslmdb_admin_diplomes_url(0, $filtre_q, $filtre_promo)); ?>" class="btn btn-sm btn-outline-light">
                <i class="fas fa-times me-1"></i>Fermer
            </a>
        </div>
        <div class="card-body">
            <div class="row g-4">
                <!-- Profil Alumni -->
                <div class="col-lg-4">
                    <div class="p-3 rounded border border-secondary h-100" style="background: rgba(255,255,255,0.02);">
                        <div class="d-flex align-items-center gap-3 mb-3">
                            <img src="<?php echo e($photoSel ?: '../assets/default-avatar.svg'); ?>"
                                 alt="<?php echo e($nomCompletSel); ?>"
                                 class="rounded-circle border border-info"
                                 style="width:68px;height:68px;object-fit:cover;background:#0b2545;">
                            <div>
                                <h2 class="h5 text-white mb-1"><?php echo e($nomCompletSel); ?></h2>
                                <span class="badge <?php echo ($alumniSel['statut'] === 'valide') ? 'bg-success' : 'bg-warning text-dark'; ?>">
                                    <?php echo e($alumniSel['statut']); ?>
                                </span>
                            </div>
                        </div>
                        <ul class="list-unstyled small text-secondary mb-3 d-flex flex-column gap-2">
                            <li><strong class="text-light">E-mail :</strong> <?php echo !empty($alumniSel['email']) ? e($alumniSel['email']) : '<span class="text-warning">Non renseigné</span>'; ?></li>
                            <li><strong class="text-light">Ancienne fonction :</strong> <?php echo !empty($alumniSel['ancienne_fonction']) ? e($alumniSel['ancienne_fonction']) : 'Membre'; ?></li>
                            <li><strong class="text-light">Promotion / Année :</strong> <?php echo e(cslmdb_formater_periode_alumni($alumniSel)); ?></li>
                        </ul>

                        <?php if ($nbGeneresSel > 0): ?>
                            <div class="border-top border-secondary pt-3">
                                <div class="small fw-bold text-accent mb-2"><i class="fas fa-file-pdf me-1"></i>Documents générés (<?php echo $nbGeneresSel; ?>) :</div>
                                <div class="d-flex flex-column gap-2 mb-3">
                                    <?php foreach ($distSelMap as $typeKey => $dRow): ?>
                                        <?php if ((int) ($dRow['genere'] ?? 0) === 1): ?>
                                            <a href="../diplome.php?token=<?php echo urlencode($dRow['jeton_acces']); ?>" target="_blank" class="btn btn-sm btn-outline-info text-start d-flex justify-content-between align-items-center">
                                                <span><i class="fas fa-external-link-alt me-1"></i><?php echo e($catalogue[$typeKey]['titre'] ?? $typeKey); ?></span>
                                                <span class="font-monospace" style="font-size:10px;"><?php echo e($dRow['reference_numero']); ?></span>
                                            </a>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                                <form method="post" onsubmit="return confirm('Envoyer les <?php echo $nbGeneresSel; ?> document(s) officiel(s) par e-mail à <?php echo e(addslashes($nomCompletSel)); ?> ?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo e($csrf_token); ?>">
                                    <input type="hidden" name="action" value="envoyer_mail_alumni">
                                    <input type="hidden" name="alumni_id" value="<?php echo (int) $alumniSel['id']; ?>">
                                    <input type="hidden" name="ret_q" value="<?php echo e($filtre_q); ?>">
                                    <input type="hidden" name="ret_promo" value="<?php echo e($filtre_promo); ?>">
                                    <button type="submit" class="btn btn-sm btn-success w-100 fw-semibold">
                                        <i class="fas fa-paper-plane me-1"></i>Envoyer par e-mail à l'Alumni
                                    </button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Formulaire à cases à cocher -->
                <div class="col-lg-8">
                    <form method="post" id="formAttributionDistinctions" onsubmit="return confirm('Confirmez-vous la mise à jour des distinctions pour <?php echo e(addslashes($nomCompletSel)); ?> ? Seules les distinctions cochées seront générées.');">
                        <input type="hidden" name="csrf_token" value="<?php echo e($csrf_token); ?>">
                        <input type="hidden" name="alumni_id" value="<?php echo (int) $alumniSel['id']; ?>">
                        <input type="hidden" name="ret_q" value="<?php echo e($filtre_q); ?>">
                        <input type="hidden" name="ret_promo" value="<?php echo e($filtre_promo); ?>">

                        <h3 class="h6 text-accent text-uppercase mb-3">Distinctions à attribuer</h3>
                        <div class="d-flex flex-column gap-2 mb-4">
                            <?php foreach ($catalogue as $typeKey => $cat): ?>
                                <?php
                                $isOblig = !empty($cat['obligatoire']);
                                $isChecked = $isOblig || isset($distSelMap[$typeKey]);
                                $exRow = $distSelMap[$typeKey] ?? null;
                                ?>
                                <div class="p-3 rounded border <?php echo $isChecked ? 'border-info' : 'border-secondary'; ?>" style="background: rgba(255,255,255,0.03);">
                                    <div class="d-flex align-items-start justify-content-between gap-2 flex-wrap">
                                        <div class="form-check">
                                            <?php if ($isOblig): ?>
                                                <input type="hidden" name="distinctions[]" value="participation">
                                                <input class="form-check-input" type="checkbox" id="chk_<?php echo e($typeKey); ?>" checked disabled>
                                            <?php else: ?>
                                                <input class="form-check-input" type="checkbox" name="distinctions[]" value="<?php echo e($typeKey); ?>" id="chk_<?php echo e($typeKey); ?>" <?php echo $isChecked ? 'checked' : ''; ?>>
                                            <?php endif; ?>
                                            <label class="form-check-label fw-bold text-white" for="chk_<?php echo e($typeKey); ?>">
                                                <?php echo e($cat['titre']); ?>
                                                <?php if ($isOblig): ?>
                                                    <span class="badge bg-info text-dark ms-1">Obligatoire — non désactivable</span>
                                                <?php endif; ?>
                                            </label>
                                            <div class="small text-secondary mt-1"><?php echo e($cat['description']); ?></div>
                                        </div>
                                        <div class="text-end">
                                            <?php if ($exRow): ?>
                                                <span class="badge <?php echo ((int)$exRow['genere'] === 1) ? 'bg-success' : 'bg-secondary'; ?>">
                                                    <?php echo ((int)$exRow['genere'] === 1) ? 'PDF Généré' : 'Attribué (non généré)'; ?>
                                                </span>
                                                <div class="font-monospace text-secondary mt-1" style="font-size:11px;"><?php echo e($exRow['reference_numero']); ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label small text-light">Période / Promotion affichée *</label>
                                <input type="text" name="periode_ou_promo" class="form-control form-control-sm bg-dark text-white border-secondary" value="<?php echo e($defPeriode); ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-light">Date de délivrance *</label>
                                <input type="date" name="date_delivrance" class="form-control form-control-sm bg-dark text-white border-secondary" value="<?php echo e($defDateDeliv); ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-light">Nom du signataire *</label>
                                <input type="text" name="signataire_nom" class="form-control form-control-sm bg-dark text-white border-secondary" value="<?php echo e($defSigNom); ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-light">Fonction du signataire *</label>
                                <input type="text" name="signataire_fonction" class="form-control form-control-sm bg-dark text-white border-secondary" value="<?php echo e($defSigFonc); ?>" required>
                            </div>
                        </div>

                        <div class="d-flex flex-wrap gap-2">
                            <button type="submit" name="action" value="enregistrer_distinctions" class="btn btn-outline-info fw-semibold">
                                <i class="fas fa-save me-2"></i>Enregistrer les distinctions
                            </button>
                            <button type="submit" name="action" value="generer_documents" class="btn btn-warning text-dark fw-bold">
                                <i class="fas fa-file-pdf me-2"></i>Générer les documents PDF
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <?php if (!empty($histSel)): ?>
                <div class="mt-4 pt-3 border-top border-secondary">
                    <h4 class="h6 text-secondary mb-2"><i class="fas fa-history me-1"></i>Historique des modifications pour cet Alumni</h4>
                    <div class="table-responsive">
                        <table class="table table-dark table-sm align-middle mb-0" style="font-size:12px;">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Action</th>
                                    <th>Distinction</th>
                                    <th>Administrateur</th>
                                    <th>Détails</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($histSel as $h): ?>
                                    <tr>
                                        <td><?php echo date('d/m/Y H:i', strtotime($h['created_at'])); ?></td>
                                        <td><span class="badge bg-secondary"><?php echo e($h['action']); ?></span></td>
                                        <td><?php echo e($catalogue[$h['type_diplome']]['titre'] ?? $h['type_diplome']); ?></td>
                                        <td><?php echo e($h['admin_nom'] ?: 'Système'); ?></td>
                                        <td class="text-secondary"><?php echo e($h['details']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<!-- Recherche & Filtres -->
<div class="card bg-dark border-secondary mb-4">
    <div class="card-body">
        <form method="get" class="row g-2 align-items-end">
            <div class="col-md-5">
                <label class="form-label small text-secondary mb-1">Rechercher par nom ou prénom</label>
                <input type="text" name="q" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="Ex: Moussa, Dramé..." value="<?php echo e($filtre_q); ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label small text-secondary mb-1">Filtrer par promotion / année</label>
                <select name="promo" class="form-select form-select-sm bg-dark text-white border-secondary">
                    <option value="">Toutes les promotions</option>
                    <?php foreach ($promotions as $p): ?>
                        <option value="<?php echo e($p); ?>" <?php echo ($filtre_promo === $p) ? 'selected' : ''; ?>><?php echo e($p); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-info flex-grow-1"><i class="fas fa-search me-1"></i>Filtrer</button>
                <a href="gestion-diplomes.php" class="btn btn-sm btn-outline-secondary">Réinitialiser</a>
            </div>
        </form>
    </div>
</div>

<!-- Liste de tous les Alumni -->
<?php
$nbParticipationAEnvoyer = 0;
foreach ($alumniList as $alCnt) {
    $emChk = trim((string) ($alCnt['email'] ?? ''));
    if ($emChk === '') $emChk = trim((string) ($alCnt['membre_email'] ?? ''));
    if (($alCnt['statut'] ?? '') === 'valide' && empty($alCnt['dernier_mail_at']) && $emChk !== '' && filter_var($emChk, FILTER_VALIDATE_EMAIL)) {
        $nbParticipationAEnvoyer++;
    }
}
?>
<div class="card bg-dark border-secondary">
    <div class="card-header border-secondary d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-bold text-white">Liste des Alumni (<?php echo count($alumniList); ?>)</span>
        <form method="post" class="m-0" onsubmit="return confirm('Envoyer l\'Attestation de participation par e-mail à tous les Alumni validés non encore notifiés (<?php echo $nbParticipationAEnvoyer; ?>) ?');">
            <input type="hidden" name="csrf_token" value="<?php echo e($csrf_token); ?>">
            <input type="hidden" name="action" value="envoyer_lot_participation">
            <input type="hidden" name="ret_q" value="<?php echo e($filtre_q); ?>">
            <input type="hidden" name="ret_promo" value="<?php echo e($filtre_promo); ?>">
            <button type="submit" class="btn btn-sm btn-success fw-semibold" <?php echo $nbParticipationAEnvoyer === 0 ? 'disabled' : ''; ?>>
                <i class="fas fa-paper-plane me-1"></i>Envoyer l'Attestation de participation à tous (<?php echo $nbParticipationAEnvoyer; ?> en attente)
            </button>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table table-dark table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Alumni</th>
                    <th>Promotion &amp; Fonction</th>
                    <th>Distinctions attribuées</th>
                    <th>Documents PDF</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($alumniList)): ?>
                    <tr><td colspan="5" class="text-center text-secondary py-4">Aucun Alumni trouvé pour ces critères.</td></tr>
                <?php else: ?>
                    <?php foreach ($alumniList as $al): ?>
                        <?php
                        $aid = (int) $al['id'];
                        $nomAl = trim(($al['prenom'] ?? '') . ' ' . ($al['nom'] ?? ''));
                        $nbDist = (int) ($al['nb_distinctions'] ?? 0);
                        $nbGen = (int) ($al['nb_generes'] ?? 0);
                        $typesArr = !empty($al['types_liste']) ? explode(',', (string) $al['types_liste']) : [];
                        $photoAl = cslmdb_resoudre_photo_profil('alumni', $al['photo'] ?? null, null, '../');
                        ?>
                        <tr>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <img src="<?php echo e($photoAl ?: '../assets/default-avatar.svg'); ?>" alt="" class="rounded-circle" style="width:40px;height:40px;object-fit:cover;background:#0b2545;">
                                    <div>
                                        <div class="fw-bold text-white"><?php echo e($nomAl); ?></div>
                                        <div class="small text-secondary"><?php echo !empty($al['email']) ? e($al['email']) : 'Sans e-mail'; ?></div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div class="small text-white"><?php echo e(cslmdb_formater_periode_alumni($al)); ?></div>
                                <div class="small text-secondary"><?php echo !empty($al['ancienne_fonction']) ? e($al['ancienne_fonction']) : 'Membre'; ?></div>
                            </td>
                            <td>
                                <div class="d-flex flex-wrap gap-1">
                                    <?php foreach ($typesArr as $tk): ?>
                                        <?php if (isset($catalogue[$tk])): ?>
                                            <span class="badge <?php echo e($catalogue[$tk]['badge_class']); ?>" style="font-size:10px;">
                                                <?php echo e($catalogue[$tk]['titre']); ?>
                                            </span>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td>
                                <?php if ($nbDist > 0 && $nbGen === $nbDist): ?>
                                    <span class="badge bg-success"><i class="fas fa-check-circle me-1"></i>Générés (<?php echo $nbGen; ?>/<?php echo $nbDist; ?>)</span>
                                <?php elseif ($nbGen > 0): ?>
                                    <span class="badge bg-warning text-dark">Partiel (<?php echo $nbGen; ?>/<?php echo $nbDist; ?>)</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">Non générés</span>
                                <?php endif; ?>
                                <?php if (!empty($al['dernier_mail_at'])): ?>
                                    <div class="small text-info mt-1" style="font-size:11px;">
                                        <i class="fas fa-envelope-open-text me-1"></i>Mail envoyé le <?php echo date('d/m/Y', strtotime($al['dernier_mail_at'])); ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
                                    <?php if (!empty($al['participation_jeton'])): ?>
                                        <a href="../diplome.php?token=<?php echo urlencode((string) $al['participation_jeton']); ?>" target="_blank" class="btn btn-sm btn-outline-info" title="Voir l'Attestation de participation">
                                            <i class="fas fa-eye me-1"></i>Voir Attestation
                                        </a>
                                    <?php endif; ?>
                                    <a href="<?php echo e(cslmdb_admin_diplomes_url($aid, $filtre_q, $filtre_promo)); ?>#panneau-attribution" class="btn btn-sm btn-outline-warning">
                                        <i class="fas fa-award me-1"></i>Attribuer des distinctions
                                    </a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>
