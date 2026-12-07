<?php
/**
 * Administration du programme « Défi des 12 problèmes du Sénégal » — CSLMDB
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
session_start();

cslmdb_exiger_permission('defis');

$domaines_liste = cslmdb_domaines_scientifiques();
$statuts_defi   = cslmdb_statuts_defi_labels();
$statuts_soum   = cslmdb_statuts_soumission_defi_labels();

$active_tab = (isset($_GET['tab']) && in_array($_GET['tab'], ['defis', 'soumissions'], true)) ? $_GET['tab'] : 'defis';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ret_tab = (string) ($_POST['tab'] ?? $active_tab);
    if (!in_array($ret_tab, ['defis', 'soumissions'], true)) {
        $ret_tab = 'defis';
    }

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['message'] = "Jeton de sécurité expiré.";
        $_SESSION['type_message'] = "error";
        rediriger('gestion-defis.php?tab=' . urlencode($ret_tab));
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'sauver_defi') {
        $ret_tab = 'defis';
        $did     = (int) ($_POST['defi_id'] ?? 0);
        $annee   = (int) ($_POST['annee'] ?? date('Y'));
        $num     = max(1, min(12, (int) ($_POST['numero_defi'] ?? 1)));
        $titre   = nettoyer($_POST['titre'] ?? '');
        $source  = nettoyer($_POST['source_acteur'] ?? '');
        $domaine = in_array($_POST['domaine'] ?? '', $domaines_liste, true) ? $_POST['domaine'] : $domaines_liste[0];
        $ctx     = trim((string) ($_POST['contexte'] ?? ''));
        $desc    = trim((string) ($_POST['description'] ?? ''));
        $crit    = trim((string) ($_POST['criteres'] ?? ''));
        $ress    = trim((string) ($_POST['ressources_url'] ?? ''));
        $dl      = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['date_limite'] ?? '')) ? $_POST['date_limite'] : null;
        $statut  = array_key_exists($_POST['statut'] ?? '', $statuts_defi) ? $_POST['statut'] : 'ouvert';
        $bilan   = trim((string) ($_POST['bilan'] ?? ''));
        $publie  = isset($_POST['publie']) ? 1 : 0;

        if ($titre === '' || $ctx === '' || $desc === '') {
            $_SESSION['message'] = "Titre, contexte et description sont obligatoires.";
            $_SESSION['type_message'] = "error";
        } elseif ($ress !== '' && !preg_match('#^https?://#i', $ress)) {
            $_SESSION['message'] = "Le lien ressources doit commencer par http:// ou https://.";
            $_SESSION['type_message'] = "error";
        } else {
            try {
                $ressBdd = ($ress !== '') ? substr($ress, 0, 500) : null;
                if ($did > 0) {
                    $stmtU = $mysqli->prepare("
                        UPDATE defis_senegal
                        SET annee = ?, numero_defi = ?, titre = ?, source_acteur = ?, domaine = ?,
                            contexte = ?, description = ?, criteres = ?, ressources_url = ?,
                            date_limite = ?, statut = ?, bilan = ?, publie = ?
                        WHERE id = ?
                    ");
                    $stmtU->bind_param("iissssssssssii", $annee, $num, $titre, $source, $domaine, $ctx, $desc, $crit, $ressBdd, $dl, $statut, $bilan, $publie, $did);
                    $stmtU->execute();
                    $stmtU->close();
                    cslmdb_log_audit($mysqli, 'defi_modifier', 'defis_senegal', $did, "#$num ($annee) $titre");
                    $_SESSION['message'] = "Défi #$num mis à jour.";
                } else {
                    $stmtI = $mysqli->prepare("
                        INSERT INTO defis_senegal
                            (annee, numero_defi, titre, source_acteur, domaine, contexte, description,
                             criteres, ressources_url, date_limite, statut, bilan, publie)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmtI->bind_param("iissssssssssi", $annee, $num, $titre, $source, $domaine, $ctx, $desc, $crit, $ressBdd, $dl, $statut, $bilan, $publie);
                    $stmtI->execute();
                    $newId = (int) $stmtI->insert_id;
                    $stmtI->close();
                    cslmdb_log_audit($mysqli, 'defi_creer', 'defis_senegal', $newId, "#$num ($annee) $titre");
                    $_SESSION['message'] = "Défi #$num ajouté.";
                }
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB sauver_defi error: ' . $e->getMessage());
                $_SESSION['message'] = "Erreur lors de l'enregistrement du défi.";
                $_SESSION['type_message'] = "error";
            }
        }
    } elseif ($action === 'supprimer_defi' && isset($_POST['id'])) {
        $ret_tab = 'defis';
        $did = (int) $_POST['id'];
        if ($did > 0) {
            try {
                $mysqli->query("DELETE FROM defi_soumissions WHERE defi_id = " . $did);
                $stmtD = $mysqli->prepare("DELETE FROM defis_senegal WHERE id = ?");
                $stmtD->bind_param("i", $did);
                $stmtD->execute();
                $stmtD->close();
                cslmdb_log_audit($mysqli, 'defi_supprimer', 'defis_senegal', $did, '');
                $_SESSION['message'] = "Défi supprimé.";
                $_SESSION['type_message'] = "success";
            } catch (Throwable $e) {
                error_log('CSLMDB supprimer_defi error: ' . $e->getMessage());
            }
        }
    } elseif ($action === 'maj_soumission' && isset($_POST['id'])) {
        $ret_tab = 'soumissions';
        $sid = (int) $_POST['id'];
        $st  = array_key_exists($_POST['statut'] ?? '', $statuts_soum) ? $_POST['statut'] : 'soumis';
        $ver = isset($_POST['test_verifie_admin']) ? 1 : 0;
        if ($sid > 0) {
            try {
                $stmtS = $mysqli->prepare("SELECT defi_id, nom_equipe, porteur_membre_id, preuve_test_url, preuve_test_resume FROM defi_soumissions WHERE id = ? LIMIT 1");
                $stmtS->bind_param("i", $sid);
                $stmtS->execute();
                $rowS = $stmtS->get_result()->fetch_assoc();
                $stmtS->close();

                if ($rowS) {
                    $a_preuve = (!empty($rowS['preuve_test_url']) || !empty($rowS['preuve_test_resume']));
                    if ($ver === 1 && !$a_preuve) {
                        $_SESSION['message'] = "Impossible de certifier le test : l'équipe n'a joint aucune preuve ni résumé de test.";
                        $_SESSION['type_message'] = "error";
                    } else {
                        $stmtUp = $mysqli->prepare("UPDATE defi_soumissions SET statut = ?, test_verifie_admin = ? WHERE id = ?");
                        $stmtUp->bind_param("sii", $st, $ver, $sid);
                        $stmtUp->execute();
                        $stmtUp->close();
                        cslmdb_log_audit($mysqli, 'defi_soumission_maj', 'defi_soumissions', $sid, "statut=$st verifie=$ver");
                        cslmdb_notifier($mysqli, 'membre', (int) $rowS['porteur_membre_id'], 'defi', 'Mise à jour Défi Sénégal', "Le statut de votre équipe \"" . $rowS['nom_equipe'] . "\" est désormais : " . ($statuts_soum[$st]['label'] ?? $st) . ".", 'defis-senegal.php?id=' . (int) $rowS['defi_id']);
                        $_SESSION['message'] = "Soumission mise à jour.";
                        $_SESSION['type_message'] = "success";
                    }
                }
            } catch (Throwable $e) {
                error_log('CSLMDB maj_soumission error: ' . $e->getMessage());
            }
        }
    }

    rediriger('gestion-defis.php?tab=' . urlencode($ret_tab));
}

$defis_liste = [];
$defis_js_map = [];
$soumissions_liste = [];

try {
    if ($resD = $mysqli->query("SELECT * FROM defis_senegal ORDER BY annee DESC, numero_defi ASC, id ASC")) {
        $defis_liste = $resD->fetch_all(MYSQLI_ASSOC);
        foreach ($defis_liste as $d) {
            $did = (int) $d['id'];
            $defis_js_map[$did] = [
                'id'           => $did,
                'annee'        => (int) $d['annee'],
                'numeroDefi'   => (int) $d['numero_defi'],
                'titre'        => (string) $d['titre'],
                'sourceActeur' => (string) ($d['source_acteur'] ?? ''),
                'domaine'      => (string) $d['domaine'],
                'contexte'     => (string) $d['contexte'],
                'description'  => (string) $d['description'],
                'criteres'     => (string) ($d['criteres'] ?? ''),
                'ressourcesUrl'=> (string) ($d['ressources_url'] ?? ''),
                'dateLimite'   => (string) ($d['date_limite'] ?? ''),
                'statut'       => (string) $d['statut'],
                'bilan'        => (string) ($d['bilan'] ?? ''),
                'publie'       => !empty($d['publie']),
            ];
        }
    }
    $sqlS = "
        SELECT s.*, d.numero_defi, d.annee, d.titre AS defi_titre, m.prenom AS porteur_prenom, m.nom AS porteur_nom
        FROM defi_soumissions s
        INNER JOIN defis_senegal d ON d.id = s.defi_id
        LEFT JOIN membres m ON m.id = s.porteur_membre_id
        ORDER BY s.created_at DESC
    ";
    if ($resS = $mysqli->query($sqlS)) {
        $soumissions_liste = $resS->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
    error_log('CSLMDB gestion-defis load error: ' . $e->getMessage());
}

$titre_page = "Gestion des 12 Défis du Sénégal";
require_once '../includes/header.php';
?>

<div class="container-fluid py-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div>
            <h1 class="h2 mb-1"><i class="fas fa-flag text-primary me-2"></i>Défi des 12 problèmes du Sénégal</h1>
            <p class="text-muted mb-0">Publication des problématiques locales/nationales et validation des tests terrain avec preuve.</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="../defis-senegal.php" target="_blank" rel="noopener noreferrer" class="btn btn-outline-info">
                <i class="fas fa-external-link-alt me-1"></i> Page publique
            </a>
            <button type="button" class="btn btn-primary" onclick="ouvrirModalDefi(0)">
                <i class="fas fa-plus me-1"></i> Publier un défi
            </button>
            <a href="index.php" class="btn btn-outline-secondary"><i class="fas fa-arrow-left me-1"></i> Tableau de bord</a>
        </div>
    </div>

    <div class="card shadow-sm border-0">
        <div class="card-header bg-white">
            <ul class="nav nav-tabs card-header-tabs">
                <li class="nav-item"><a class="nav-link <?php echo $active_tab === 'defis' ? 'active' : ''; ?>" href="gestion-defis.php?tab=defis">Défis publiés (<?php echo count($defis_liste); ?>)</a></li>
                <li class="nav-item"><a class="nav-link <?php echo $active_tab === 'soumissions' ? 'active' : ''; ?>" href="gestion-defis.php?tab=soumissions">Équipes &amp; Soumissions (<?php echo count($soumissions_liste); ?>)</a></li>
            </ul>
        </div>
        <div class="card-body">
            <?php if ($active_tab === 'defis'): ?>
                <?php if (empty($defis_liste)): ?>
                    <div class="alert alert-info mb-0">Aucun défi enregistré pour le moment. Cliquez sur « Publier un défi ».</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>N° / Année</th>
                                    <th>Défi &amp; Acteur</th>
                                    <th>Domaine</th>
                                    <th>Statut</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($defis_liste as $d):
                                    $sm = $statuts_defi[$d['statut']] ?? $statuts_defi['ouvert'];
                                ?>
                                <tr>
                                    <td><span class="badge bg-dark">#<?php echo (int) $d['numero_defi']; ?></span> <?php echo (int) $d['annee']; ?></td>
                                    <td>
                                        <div class="fw-bold"><?php echo e($d['titre']); ?></div>
                                        <?php if (!empty($d['source_acteur'])): ?><small class="text-muted"><?php echo e($d['source_acteur']); ?></small><?php endif; ?>
                                    </td>
                                    <td><span class="badge bg-info text-dark"><?php echo e($d['domaine']); ?></span></td>
                                    <td>
                                        <span class="badge bg-<?php echo e($sm['badge']); ?>"><?php echo e($sm['label']); ?></span>
                                        <?php if (empty($d['publie'])): ?><span class="badge bg-secondary">Brouillon</span><?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="btn-group btn-group-sm">
                                            <button type="button" class="btn btn-outline-primary" onclick="ouvrirModalDefi(<?php echo (int) $d['id']; ?>)"><i class="fas fa-edit"></i></button>
                                            <form method="post" action="gestion-defis.php" class="d-inline" onsubmit="return confirm('Supprimer ce défi et ses soumissions ?');">
                                                <?php echo cslmdb_csrf_input(); ?>
                                                <input type="hidden" name="action" value="supprimer_defi">
                                                <input type="hidden" name="id" value="<?php echo (int) $d['id']; ?>">
                                                <button type="submit" class="btn btn-outline-danger"><i class="fas fa-trash"></i></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <?php if (empty($soumissions_liste)): ?>
                    <div class="alert alert-info mb-0">Aucune soumission d'équipe enregistrée pour le moment.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Défi</th>
                                    <th>Équipe &amp; Porteur</th>
                                    <th>Prototype / Preuve</th>
                                    <th>Statut &amp; Certification test</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($soumissions_liste as $s): ?>
                                <tr>
                                    <td><span class="badge bg-dark">#<?php echo (int) $s['numero_defi']; ?> (<?php echo (int) $s['annee']; ?>)</span></td>
                                    <td>
                                        <div class="fw-bold"><?php echo e($s['nom_equipe']); ?></div>
                                        <small class="text-muted"><?php echo e($s['porteur_prenom'] . ' ' . $s['porteur_nom']); ?></small>
                                    </td>
                                    <td class="small">
                                        <?php if (!empty($s['prototype_url'])): ?><div><a href="<?php echo e($s['prototype_url']); ?>" target="_blank" rel="noopener noreferrer">Prototype</a></div><?php endif; ?>
                                        <?php if (!empty($s['preuve_test_url'])): ?><div><a href="<?php echo e($s['preuve_test_url']); ?>" target="_blank" rel="noopener noreferrer">Preuve de test</a></div><?php endif; ?>
                                        <?php if (!empty($s['preuve_test_resume'])): ?><div class="text-muted"><?php echo e(tronquerTexte($s['preuve_test_resume'], 80)); ?></div><?php endif; ?>
                                    </td>
                                    <td>
                                        <form method="post" action="gestion-defis.php" class="d-flex flex-wrap gap-2 align-items-center">
                                            <?php echo cslmdb_csrf_input(); ?>
                                            <input type="hidden" name="action" value="maj_soumission">
                                            <input type="hidden" name="tab" value="soumissions">
                                            <input type="hidden" name="id" value="<?php echo (int) $s['id']; ?>">
                                            <select name="statut" class="form-select form-select-sm" style="width:auto;">
                                                <?php foreach ($statuts_soum as $kS => $vS): ?>
                                                    <option value="<?php echo e($kS); ?>" <?php echo ($s['statut'] === $kS) ? 'selected' : ''; ?>><?php echo e($vS['label']); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="test_verifie_admin" value="1" <?php echo !empty($s['test_verifie_admin']) ? 'checked' : ''; ?>>
                                                <label class="form-check-label small">Test vérifié</label>
                                            </div>
                                            <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-save"></i></button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Modale Défi -->
<div class="modal fade" id="modalDefi" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content text-dark">
            <form method="post" action="gestion-defis.php">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="modalDefiTitle">Publier un défi</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <?php echo cslmdb_csrf_input(); ?>
                    <input type="hidden" name="action" value="sauver_defi">
                    <input type="hidden" name="defi_id" id="d-id" value="0">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Année *</label>
                            <input type="number" name="annee" id="d-annee" class="form-control" value="<?php echo (int) date('Y'); ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Numéro (1 à 12) *</label>
                            <input type="number" name="numero_defi" id="d-num" class="form-control" min="1" max="12" value="1" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Domaine *</label>
                            <select name="domaine" id="d-domaine" class="form-select">
                                <?php foreach ($domaines_liste as $dom): ?>
                                    <option value="<?php echo e($dom); ?>"><?php echo e($dom); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-7">
                            <label class="form-label fw-bold">Titre du défi *</label>
                            <input type="text" name="titre" id="d-titre" class="form-control" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label fw-bold">Acteur demandeur (école, mairie, agriculteur...)</label>
                            <input type="text" name="source_acteur" id="d-source" class="form-control">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold">Contexte terrain *</label>
                            <textarea name="contexte" id="d-contexte" rows="2" class="form-control" required></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold">Description &amp; Cahier des charges *</label>
                            <textarea name="description" id="d-desc" rows="3" class="form-control" required></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Critères d'évaluation</label>
                            <textarea name="criteres" id="d-crit" rows="2" class="form-control"></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Bilan annuel vérifié</label>
                            <textarea name="bilan" id="d-bilan" rows="2" class="form-control"></textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Date limite</label>
                            <input type="date" name="date_limite" id="d-dl" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Statut</label>
                            <select name="statut" id="d-statut" class="form-select">
                                <?php foreach ($statuts_defi as $kS => $vS): ?>
                                    <option value="<?php echo e($kS); ?>"><?php echo e($vS['label']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Ressources (https://)</label>
                            <input type="url" name="ressources_url" id="d-ress" class="form-control">
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="publie" id="d-publie" value="1" checked>
                                <label class="form-check-label fw-bold" for="d-publie">Publier publiquement</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-primary">Enregistrer</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
const CSLMDB_DEFIS_DATA = <?php echo json_encode($defis_js_map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
function ouvrirModalDefi(id) {
    const d = id ? CSLMDB_DEFIS_DATA[id] : null;
    document.getElementById('modalDefiTitle').textContent = d ? 'Modifier le défi #' + d.numeroDefi : 'Publier un défi';
    document.getElementById('d-id').value = d ? d.id : 0;
    document.getElementById('d-annee').value = d ? d.annee : new Date().getFullYear();
    document.getElementById('d-num').value = d ? d.numeroDefi : 1;
    document.getElementById('d-domaine').value = d ? d.domaine : 'Programmation';
    document.getElementById('d-titre').value = d ? d.titre : '';
    document.getElementById('d-source').value = d ? d.sourceActeur : '';
    document.getElementById('d-contexte').value = d ? d.contexte : '';
    document.getElementById('d-desc').value = d ? d.description : '';
    document.getElementById('d-crit').value = d ? d.criteres : '';
    document.getElementById('d-bilan').value = d ? d.bilan : '';
    document.getElementById('d-dl').value = d ? d.dateLimite : '';
    document.getElementById('d-statut').value = d ? d.statut : 'ouvert';
    document.getElementById('d-ress').value = d ? d.ressourcesUrl : '';
    document.getElementById('d-publie').checked = d ? !!d.publie : true;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalDefi')).show();
}
</script>

<?php require_once '../includes/footer.php'; ?>
