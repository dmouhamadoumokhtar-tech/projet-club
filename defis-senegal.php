<?php
/**
 * Défi des 12 problèmes du Sénégal — Programme annuel phare du CSLMDB
 * Publication de défis concrets, équipes, propositions, prototypes, preuves de test et bilan annuel.
 * Ne prétend jamais qu'une solution a été testée sans preuve vérifiée.
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
session_start();

if (!estAdmin()) {
    rediriger('projets.php');
}

$membre_connecte_id = (!estAdmin() && estConnecte() && !empty($_SESSION['utilisateur_id'])) ? (int) $_SESSION['utilisateur_id'] : 0;
$csrf_token         = cslmdb_csrf_token();

$domaines_liste  = cslmdb_domaines_scientifiques();
$statuts_defi    = cslmdb_statuts_defi_labels();
$statuts_soum    = cslmdb_statuts_soumission_defi_labels();

$message_page = '';
$type_message_page = '';

// Soumission d'une proposition / équipe sur un défi
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['soumettre_defi'])) {
    $did = (int) ($_POST['defi_id'] ?? 0);
    if ($membre_connecte_id <= 0) {
        rediriger('connexion.php?redirect=' . urlencode('defis-senegal.php?id=' . $did));
    }
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $message_page = "Jeton de sécurité expiré. Veuillez réessayer.";
        $type_message_page = "danger";
    } elseif (!($rl = cslmdb_rate_limit_check($mysqli, 'soumettre_defi', (string) $membre_connecte_id, 5, 1800))['ok']) {
        $message_page = "Trop de soumissions récentes. Veuillez patienter avant de réessayer.";
        $type_message_page = "danger";
    } else {
        $nom_equipe  = nettoyer($_POST['nom_equipe'] ?? '');
        $projet_id   = (isset($_POST['projet_id']) && ctype_digit((string) $_POST['projet_id']) && (int) $_POST['projet_id'] > 0) ? (int) $_POST['projet_id'] : null;
        $coequipiers = trim((string) ($_POST['membres_equipe'] ?? ''));
        $proposition = trim((string) ($_POST['proposition'] ?? ''));
        $proto_url   = trim((string) ($_POST['prototype_url'] ?? ''));
        $preuve_url  = trim((string) ($_POST['preuve_test_url'] ?? ''));
        $preuve_res  = trim((string) ($_POST['preuve_test_resume'] ?? ''));

        if ($nom_equipe === '' || $proposition === '') {
            $message_page = "Le nom de l'équipe et la description de la proposition sont obligatoires.";
            $type_message_page = "danger";
        } elseif (($proto_url !== '' && !preg_match('#^https?://#i', $proto_url)) || ($preuve_url !== '' && !preg_match('#^https?://#i', $preuve_url))) {
            $message_page = "Les liens prototype et preuve doivent commencer par http:// ou https://.";
            $type_message_page = "danger";
        } else {
            try {
                $stmtDV = $mysqli->prepare("SELECT id, titre, statut FROM defis_senegal WHERE id = ? AND publie = 1 LIMIT 1");
                $stmtDV->bind_param("i", $did);
                $stmtDV->execute();
                $defV = $stmtDV->get_result()->fetch_assoc();
                $stmtDV->close();

                if (!$defV || in_array($defV['statut'], ['cloture', 'archive'], true)) {
                    $message_page = "Ce défi n'accepte plus de nouvelles soumissions.";
                    $type_message_page = "warning";
                } else {
                    $protoBdd  = ($proto_url !== '') ? substr($proto_url, 0, 500) : null;
                    $preuveBdd = ($preuve_url !== '') ? substr($preuve_url, 0, 500) : null;
                    $stmtIn = $mysqli->prepare("
                        INSERT INTO defi_soumissions
                            (defi_id, projet_id, nom_equipe, porteur_membre_id, membres_equipe, proposition,
                             prototype_url, preuve_test_url, preuve_test_resume, test_verifie_admin, statut)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'soumis')
                    ");
                    $stmtIn->bind_param(
                        "iisisssss",
                        $did,
                        $projet_id,
                        $nom_equipe,
                        $membre_connecte_id,
                        $coequipiers,
                        $proposition,
                        $protoBdd,
                        $preuveBdd,
                        $preuve_res
                    );
                    $stmtIn->execute();
                    $sid = (int) $stmtIn->insert_id;
                    $stmtIn->close();

                    cslmdb_log_audit($mysqli, 'defi_soumission', 'defi_soumissions', $sid, $nom_equipe, 'membre', $membre_connecte_id);
                    cslmdb_notifier_admins_par_permission(
                        $mysqli,
                        'defis',
                        'defi',
                        'Nouvelle proposition Défi Sénégal',
                        "L'équipe \"$nom_equipe\" a soumis une proposition sur \"" . $defV['titre'] . "\".",
                        'gestion-defis.php?tab=soumissions'
                    );
                    $_SESSION['message'] = "Votre proposition d'équipe a été enregistrée pour ce défi.";
                    $_SESSION['type_message'] = "success";
                    rediriger('defis-senegal.php?id=' . $did);
                }
            } catch (Throwable $e) {
                error_log('CSLMDB soumettre_defi error: ' . $e->getMessage());
                $message_page = "Erreur lors de l'enregistrement de votre proposition.";
                $type_message_page = "danger";
            }
        }
    }
}

$mode = 'liste';
$defi_detail = null;
$soumissions_defi = [];
$mes_projets_select = [];

$annees_dispo = [];
$defis_liste  = [];
$stats_defis  = ['defis' => 0, 'equipes' => 0, 'tests_verifies' => 0];
$annee_sel    = (int) ($_GET['annee'] ?? 0);
$filtre_dom   = trim((string) ($_GET['domaine'] ?? ''));
$filtre_st    = trim((string) ($_GET['statut'] ?? ''));

try {
    if (isset($_GET['id']) && is_numeric($_GET['id'])) {
        $did = (int) $_GET['id'];
        $stmtD = $mysqli->prepare("SELECT * FROM defis_senegal WHERE id = ? AND publie = 1 LIMIT 1");
        $stmtD->bind_param("i", $did);
        $stmtD->execute();
        $defi_detail = $stmtD->get_result()->fetch_assoc();
        $stmtD->close();

        if (!$defi_detail) {
            $_SESSION['message'] = "Défi introuvable.";
            $_SESSION['type_message'] = "error";
            rediriger('defis-senegal.php');
        }
        $mode = 'detail';

        $stmtS = $mysqli->prepare("
            SELECT s.*, m.prenom AS porteur_prenom, m.nom AS porteur_nom, p.titre AS projet_titre
            FROM defi_soumissions s
            LEFT JOIN membres m ON m.id = s.porteur_membre_id
            LEFT JOIN projets p ON p.id = s.projet_id
            WHERE s.defi_id = ? AND s.statut <> 'refuse'
            ORDER BY s.test_verifie_admin DESC, s.created_at DESC
        ");
        $stmtS->bind_param("i", $did);
        $stmtS->execute();
        $soumissions_defi = $stmtS->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmtS->close();

        if ($membre_connecte_id > 0) {
            $stmtMP = $mysqli->prepare("SELECT id, titre FROM projets WHERE porteur_membre_id = ? ORDER BY date_creation DESC");
            $stmtMP->bind_param("i", $membre_connecte_id);
            $stmtMP->execute();
            $mes_projets_select = $stmtMP->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmtMP->close();
        }
    } else {
        if ($resAn = $mysqli->query("SELECT DISTINCT annee FROM defis_senegal WHERE publie = 1 ORDER BY annee DESC")) {
            while ($ra = $resAn->fetch_assoc()) {
                $annees_dispo[] = (int) $ra['annee'];
            }
        }
        if ($annee_sel === 0 && !empty($annees_dispo)) {
            $annee_sel = $annees_dispo[0];
        }

        $where = " WHERE d.publie = 1 ";
        $types = '';
        $params = [];
        if ($annee_sel > 0) {
            $where .= " AND d.annee = ? ";
            $types .= 'i';
            $params[] = $annee_sel;
        }
        if ($filtre_dom !== '' && in_array($filtre_dom, $domaines_liste, true)) {
            $where .= " AND d.domaine = ? ";
            $types .= 's';
            $params[] = $filtre_dom;
        }
        if ($filtre_st !== '' && array_key_exists($filtre_st, $statuts_defi)) {
            $where .= " AND d.statut = ? ";
            $types .= 's';
            $params[] = $filtre_st;
        }

        $sql = "
            SELECT d.*,
                   (SELECT COUNT(*) FROM defi_soumissions s WHERE s.defi_id = d.id AND s.statut <> 'refuse') AS nb_soumissions,
                   (SELECT COUNT(*) FROM defi_soumissions s WHERE s.defi_id = d.id AND s.test_verifie_admin = 1 AND (s.preuve_test_url IS NOT NULL OR (s.preuve_test_resume IS NOT NULL AND s.preuve_test_resume <> ''))) AS nb_tests_verifies
            FROM defis_senegal d
            {$where}
            ORDER BY d.annee DESC, d.numero_defi ASC, d.id ASC
        ";
        $stmt = $mysqli->prepare($sql);
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $defis_liste = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $stats_defis['defis'] = count($defis_liste);
        foreach ($defis_liste as $df) {
            $stats_defis['equipes'] += (int) $df['nb_soumissions'];
            $stats_defis['tests_verifies'] += (int) $df['nb_tests_verifies'];
        }
    }
} catch (Throwable $e) {
    error_log('CSLMDB defis-senegal error: ' . $e->getMessage());
}

$titre_page = ($mode === 'detail' && $defi_detail) ? $defi_detail['titre'] : "Défi des 12 problèmes du Sénégal";
require_once 'includes/header.php';
?>

<div class="container py-5" style="margin-top: 40px;">
<?php if ($message_page !== ''): ?>
    <div class="alert alert-<?php echo e($type_message_page); ?> glass-alert mb-4"><?php echo e($message_page); ?></div>
<?php endif; ?>

<?php if ($mode === 'liste'): ?>
    <div class="text-center mb-5">
        <div class="ecosystem-pill mb-3"><i class="fas fa-flag"></i> PROGRAMME ANNUEL PHARE • SÉNÉGAL</div>
        <h1 class="page-title-glass mb-3">Défi des <span class="text-accent">12 problèmes du Sénégal</span></h1>
        <p class="lead text-secondary mx-auto" style="max-width: 800px;">
            Douze défis concrets soumis par les écoles, collectivités, associations et agriculteurs. Les membres constituent des équipes, prototypent et documentent leurs tests avec preuve vérifiable.
        </p>
    </div>

    <!-- Indicateurs réels -->
    <div class="row g-3 mb-5">
        <div class="col-md-4">
            <div class="ecosystem-stat-card">
                <div class="ecosystem-stat-val"><?php echo (int) $stats_defis['defis']; ?> <span class="fs-5 text-secondary">/ 12</span></div>
                <div class="small text-secondary text-uppercase mt-1">Défis publiés <?php echo $annee_sel > 0 ? "($annee_sel)" : ''; ?></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="ecosystem-stat-card">
                <div class="ecosystem-stat-val"><?php echo (int) $stats_defis['equipes']; ?></div>
                <div class="small text-secondary text-uppercase mt-1">Équipes &amp; propositions</div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="ecosystem-stat-card">
                <div class="ecosystem-stat-val"><?php echo (int) $stats_defis['tests_verifies']; ?></div>
                <div class="small text-secondary text-uppercase mt-1">Tests terrain vérifiés (avec preuve)</div>
            </div>
        </div>
    </div>

    <!-- Filtres -->
    <div class="card-glass p-4 mb-5">
        <form method="get" action="defis-senegal.php" class="row g-3 align-items-end">
            <div class="col-md-3">
                <label class="form-label text-accent small fw-bold">Édition / Année</label>
                <select name="annee" class="form-select form-control-glass">
                    <option value="0">Toutes les années</option>
                    <?php foreach ($annees_dispo as $an): ?>
                        <option value="<?php echo (int) $an; ?>" <?php echo ($annee_sel === (int) $an) ? 'selected' : ''; ?>>Édition <?php echo (int) $an; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label text-accent small fw-bold">Domaine</label>
                <select name="domaine" class="form-select form-control-glass">
                    <option value="">Tous les domaines</option>
                    <?php foreach ($domaines_liste as $dom): ?>
                        <option value="<?php echo e($dom); ?>" <?php echo ($filtre_dom === $dom) ? 'selected' : ''; ?>><?php echo e($dom); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label text-accent small fw-bold">Statut</label>
                <select name="statut" class="form-select form-control-glass">
                    <option value="">Tous les statuts</option>
                    <?php foreach ($statuts_defi as $kS => $vS): ?>
                        <option value="<?php echo e($kS); ?>" <?php echo ($filtre_st === $kS) ? 'selected' : ''; ?>><?php echo e($vS['label']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-accent flex-grow-1 rounded-pill"><i class="fas fa-filter"></i></button>
                <a href="defis-senegal.php" class="btn btn-glass rounded-pill"><i class="fas fa-times"></i></a>
            </div>
        </form>
    </div>

    <?php if (empty($defis_liste)): ?>
        <div class="card-glass p-5 text-center">
            <i class="fas fa-flag-checkered fa-3x text-accent mb-3"></i>
            <h2 class="h4 text-white mb-2">Aucun défi publié pour ce filtre</h2>
            <p class="text-secondary mb-0">Les 12 problématiques annuelles validées par l'administration (soumises avec des acteurs locaux) seront publiées ici.</p>
        </div>
    <?php else: ?>
        <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
            <?php foreach ($defis_liste as $d):
                $sMeta = $statuts_defi[$d['statut']] ?? $statuts_defi['ouvert'];
            ?>
            <div class="col">
                <div class="card-glass h-100 p-4 d-flex flex-column">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="badge bg-info text-dark text-mono">Défi #<?php echo (int) $d['numero_defi']; ?> • <?php echo (int) $d['annee']; ?></span>
                        <span class="badge bg-<?php echo e($sMeta['badge']); ?>"><?php echo e($sMeta['label']); ?></span>
                    </div>
                    <span class="small text-accent mb-1"><?php echo e($d['domaine']); ?></span>
                    <h2 class="h5 text-white mb-2"><?php echo e($d['titre']); ?></h2>
                    <?php if (!empty($d['source_acteur'])): ?>
                        <div class="small text-muted mb-2"><i class="fas fa-building me-1"></i>Soumis par : <?php echo e($d['source_acteur']); ?></div>
                    <?php endif; ?>
                    <p class="small text-secondary flex-grow-1"><?php echo e(tronquerTexte($d['contexte'], 135)); ?></p>
                    <div class="d-flex justify-content-between small text-muted mb-3">
                        <span><i class="fas fa-users text-accent me-1"></i><?php echo (int) $d['nb_soumissions']; ?> équipe(s)</span>
                        <?php if (!empty($d['date_limite'])): ?>
                            <span>Limite : <?php echo formaterDate($d['date_limite']); ?></span>
                        <?php endif; ?>
                    </div>
                    <a href="defis-senegal.php?id=<?php echo (int) $d['id']; ?>" class="btn btn-glass rounded-pill w-100 mt-auto">
                        Voir le défi &amp; participer <i class="fas fa-arrow-right ms-1"></i>
                    </a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

<?php else:
    $sMeta = $statuts_defi[$defi_detail['statut']] ?? $statuts_defi['ouvert'];
?>
    <nav aria-label="breadcrumb" class="mb-4">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="defis-senegal.php" class="text-accent text-decoration-none">12 Problèmes du Sénégal</a></li>
            <li class="breadcrumb-item active text-secondary">Défi #<?php echo (int) $defi_detail['numero_defi']; ?></li>
        </ol>
    </nav>

    <div class="card-glass p-4 p-md-5 mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 border-bottom border-secondary pb-3 mb-4">
            <div>
                <div class="d-flex flex-wrap gap-2 mb-2">
                    <span class="badge bg-info text-dark text-mono">Défi #<?php echo (int) $defi_detail['numero_defi']; ?> • Édition <?php echo (int) $defi_detail['annee']; ?></span>
                    <span class="badge bg-dark border border-info text-accent"><?php echo e($defi_detail['domaine']); ?></span>
                    <span class="badge bg-<?php echo e($sMeta['badge']); ?>"><?php echo e($sMeta['label']); ?></span>
                </div>
                <h1 class="h2 text-white mb-1"><?php echo e($defi_detail['titre']); ?></h1>
                <?php if (!empty($defi_detail['source_acteur'])): ?>
                    <div class="small text-muted">Problématique soumise par : <strong class="text-white"><?php echo e($defi_detail['source_acteur']); ?></strong></div>
                <?php endif; ?>
            </div>
            <?php if (!empty($defi_detail['date_limite'])): ?>
                <span class="badge bg-dark border border-warning text-warning px-3 py-2">Date limite : <?php echo formaterDate($defi_detail['date_limite']); ?></span>
            <?php endif; ?>
        </div>

        <div class="row g-4">
            <div class="col-lg-7">
                <h2 class="h5 text-accent">Contexte terrain</h2>
                <p class="text-secondary"><?php echo nl2br(e($defi_detail['contexte'])); ?></p>

                <h2 class="h5 text-accent mt-4">Description du défi</h2>
                <p class="text-secondary"><?php echo nl2br(e($defi_detail['description'])); ?></p>

                <?php if (!empty($defi_detail['criteres'])): ?>
                    <h2 class="h5 text-accent mt-4">Critères d'évaluation</h2>
                    <p class="text-secondary"><?php echo nl2br(e($defi_detail['criteres'])); ?></p>
                <?php endif; ?>

                <?php if (!empty($defi_detail['ressources_url'])): ?>
                    <a href="<?php echo e($defi_detail['ressources_url']); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-glass rounded-pill mt-2">
                        <i class="fas fa-folder-open me-1"></i>Ressources du défi
                    </a>
                <?php endif; ?>

                <?php if (!empty($defi_detail['bilan'])): ?>
                    <div class="mt-4 p-3 rounded border border-success border-opacity-50">
                        <h2 class="h5 text-success"><i class="fas fa-clipboard-check me-2"></i>Bilan annuel vérifié</h2>
                        <p class="small text-secondary mb-0"><?php echo nl2br(e($defi_detail['bilan'])); ?></p>
                    </div>
                <?php endif; ?>
            </div>

            <div class="col-lg-5">
                <div class="p-4 rounded border border-info border-opacity-25 bg-dark bg-opacity-50">
                    <h2 class="h5 text-white mb-3"><i class="fas fa-paper-plane text-accent me-2"></i>Soumettre une solution / équipe</h2>
                    <?php if (in_array($defi_detail['statut'], ['cloture', 'archive'], true)): ?>
                        <p class="small text-secondary mb-0">Ce défi est clôturé.</p>
                    <?php elseif ($membre_connecte_id <= 0): ?>
                        <p class="small text-secondary mb-3">Connectez-vous avec votre compte membre pour inscrire une équipe ou déposer un prototype.</p>
                        <a href="connexion.php?redirect=<?php echo urlencode('defis-senegal.php?id=' . (int) $defi_detail['id']); ?>" class="btn btn-accent rounded-pill w-100">Se connecter</a>
                    <?php else: ?>
                        <form method="post" action="defis-senegal.php?id=<?php echo (int) $defi_detail['id']; ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo e($csrf_token); ?>">
                            <input type="hidden" name="defi_id" value="<?php echo (int) $defi_detail['id']; ?>">
                            <div class="mb-2">
                                <label class="form-label small text-accent fw-bold">Nom de l'équipe *</label>
                                <input type="text" name="nom_equipe" class="form-control form-control-sm form-control-glass" required>
                            </div>
                            <?php if (!empty($mes_projets_select)): ?>
                            <div class="mb-2">
                                <label class="form-label small text-accent fw-bold">Projet Innovation Lab lié (optionnel)</label>
                                <select name="projet_id" class="form-select form-select-sm form-control-glass">
                                    <option value="">Aucun projet lié</option>
                                    <?php foreach ($mes_projets_select as $mp): ?>
                                        <option value="<?php echo (int) $mp['id']; ?>"><?php echo e($mp['titre']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php endif; ?>
                            <div class="mb-2">
                                <label class="form-label small text-accent fw-bold">Coéquipiers</label>
                                <input type="text" name="membres_equipe" class="form-control form-control-sm form-control-glass" placeholder="Noms des membres de l'équipe">
                            </div>
                            <div class="mb-2">
                                <label class="form-label small text-accent fw-bold">Proposition technique *</label>
                                <textarea name="proposition" rows="3" class="form-control form-control-sm form-control-glass" required></textarea>
                            </div>
                            <div class="mb-2">
                                <label class="form-label small text-accent fw-bold">Lien prototype (optionnel)</label>
                                <input type="url" name="prototype_url" class="form-control form-control-sm form-control-glass" placeholder="https://...">
                            </div>
                            <div class="mb-2">
                                <label class="form-label small text-accent fw-bold">Lien preuve de test terrain (optionnel)</label>
                                <input type="url" name="preuve_test_url" class="form-control form-control-sm form-control-glass" placeholder="Vidéo, rapport, mesures...">
                            </div>
                            <div class="mb-3">
                                <label class="form-label small text-accent fw-bold">Résumé des tests effectués</label>
                                <textarea name="preuve_test_resume" rows="2" class="form-control form-control-sm form-control-glass" placeholder="Protocole et résultats observés (obligatoire pour vérification admin)"></textarea>
                            </div>
                            <button type="submit" name="soumettre_defi" class="btn btn-accent rounded-pill w-100">Envoyer la proposition</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Équipes et propositions soumises -->
        <div class="mt-5 pt-4 border-top border-secondary">
            <h2 class="h4 text-white mb-3">Équipes mobilisées (<?php echo count($soumissions_defi); ?>)</h2>
            <?php if (empty($soumissions_defi)): ?>
                <p class="small text-secondary mb-0">Aucune équipe n'a encore déposé de proposition sur ce défi.</p>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($soumissions_defi as $s):
                        $sm = $statuts_soum[$s['statut']] ?? $statuts_soum['soumis'];
                        $a_preuve = (!empty($s['preuve_test_url']) || !empty($s['preuve_test_resume']));
                    ?>
                    <div class="col-md-6">
                        <div class="p-3 rounded border border-secondary bg-dark bg-opacity-50 h-100">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-1 mb-2">
                                <strong class="text-white"><?php echo e($s['nom_equipe']); ?></strong>
                                <div class="d-flex gap-1">
                                    <span class="badge bg-<?php echo e($sm['badge']); ?>"><?php echo e($sm['label']); ?></span>
                                    <?php if (!empty($s['test_verifie_admin']) && $a_preuve): ?>
                                        <span class="badge bg-success"><i class="fas fa-check-circle me-1"></i>Test vérifié</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="small text-muted mb-2">
                                Porteur : <?php echo e($s['porteur_prenom'] . ' ' . $s['porteur_nom']); ?>
                                <?php if (!empty($s['projet_titre'])): ?> • <a href="projets.php?id=<?php echo (int) $s['projet_id']; ?>" class="text-accent"><?php echo e($s['projet_titre']); ?></a><?php endif; ?>
                            </div>
                            <p class="small text-secondary mb-2"><?php echo nl2br(e($s['proposition'])); ?></p>
                            <div class="d-flex flex-wrap gap-2 small">
                                <?php if (!empty($s['prototype_url'])): ?>
                                    <a href="<?php echo e($s['prototype_url']); ?>" target="_blank" rel="noopener noreferrer" class="text-accent"><i class="fas fa-cube me-1"></i>Prototype</a>
                                <?php endif; ?>
                                <?php if (!empty($s['preuve_test_url'])): ?>
                                    <a href="<?php echo e($s['preuve_test_url']); ?>" target="_blank" rel="noopener noreferrer" class="text-info"><i class="fas fa-vial me-1"></i>Preuve de test</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="text-center">
        <a href="defis-senegal.php" class="btn btn-glass rounded-pill px-4"><i class="fas fa-arrow-left me-2"></i>Retour aux 12 Défis</a>
    </div>
<?php endif; ?>
</div>

<?php require_once 'includes/footer.php'; ?>
