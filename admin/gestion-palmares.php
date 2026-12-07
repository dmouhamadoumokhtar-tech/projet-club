<?php
/**
 * Administration — Palmarès & Distinctions vérifiées (Étape 5)
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/plateforme.php';
require_once __DIR__ . '/../includes/modules/etape5_presences_palmares.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape5($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
cslmdb_exiger_permission('distinctions');

$cats = cslmdb_distinction_categories();
$admin_id = (int)($_SESSION['admin_id'] ?? ($_SESSION['utilisateur_id'] ?? 0));
$msg_succes = '';
$msg_erreur = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'ajouter') {
        $titre = trim((string)($_POST['titre'] ?? ''));
        $cat = array_key_exists($_POST['categorie'] ?? '', $cats) ? $_POST['categorie'] : 'jdas';
        $evt = trim((string)($_POST['evenement_nom'] ?? ''));
        $annee = (int)($_POST['annee'] ?? date('Y'));
        $niveau = in_array($_POST['niveau'] ?? '', ['etablissement', 'departemental', 'regional', 'national', 'international'], true) ? $_POST['niveau'] : 'regional';
        $rang = trim((string)($_POST['rang_ou_prix'] ?? ''));
        $laureats = trim((string)($_POST['laureats_noms'] ?? ''));
        $mid = (int)($_POST['membre_id'] ?? 0) ?: null;
        $pid = (int)($_POST['projet_id'] ?? 0) ?: null;
        $desc = trim((string)($_POST['description'] ?? ''));
        $preuve = trim((string)($_POST['preuve_url'] ?? ''));
        $verifie = isset($_POST['est_verifie']) ? 1 : 0;
        if ($preuve !== '' && !preg_match('#^https?://#i', $preuve)) $preuve = '';

        if ($titre === '' || $evt === '' || $rang === '') {
            $msg_erreur = "Titre, événement et prix/rang sont obligatoires.";
        } else {
            $st = $mysqli->prepare("INSERT INTO distinctions (titre, categorie, evenement_nom, annee, niveau, rang_ou_prix, laureats_noms, membre_id, projet_id, description, preuve_url, est_verifie, cree_par) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $st->bind_param('sssisssiissii', $titre, $cat, $evt, $annee, $niveau, $rang, $laureats, $mid, $pid, $desc, $preuve, $verifie, $admin_id);
            $st->execute();
            $new_id = (int)$mysqli->insert_id;
            $st->close();
            cslmdb_log_audit($mysqli, 'distinction_ajoutee', 'distinctions', $new_id, "Distinction : $titre ($annee)");
            $msg_succes = "Distinction enregistrée dans le palmarès officiel.";
        }
    } elseif ($action === 'supprimer') {
        $did = (int)($_POST['distinction_id'] ?? 0);
        $st = $mysqli->prepare("DELETE FROM distinctions WHERE id = ?");
        $st->bind_param('i', $did);
        $st->execute();
        $st->close();
        cslmdb_log_audit($mysqli, 'distinction_supprimee', 'distinctions', $did, "Suppression distinction #$did");
        $msg_succes = "Distinction supprimée.";
    }
}

$distinctions = [];
$rd = $mysqli->query("SELECT * FROM distinctions ORDER BY annee DESC, id DESC");
if ($rd) while ($r = $rd->fetch_assoc()) $distinctions[] = $r;

$membres_liste = [];
$rm = $mysqli->query("SELECT id, prenom, nom, classe FROM membres WHERE statut = 'valide' ORDER BY nom ASC, prenom ASC");
if ($rm) while ($r = $rm->fetch_assoc()) $membres_liste[] = $r;

$projets_liste = [];
$rp = $mysqli->query("SELECT id, titre FROM projets ORDER BY id DESC");
if ($rp) while ($r = $rp->fetch_assoc()) $projets_liste[] = $r;

$titre_page = "Gestion Palmarès & Distinctions — Admin CSLMDB";
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h1 class="h3 fw-bold text-white mb-1"><i class="fas fa-medal text-warning me-2"></i>Gestion du Palmarès &amp; Distinctions</h1>
            <p class="text-secondary small mb-0">N'enregistrez que des prix et distinctions réellement vérifiés (JDAS, AASTIC, olympiades, hackathons).</p>
        </div>
        <a href="index.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-left me-1"></i>Tableau de bord</a>
    </div>

    <?php if ($msg_succes): ?><div class="alert alert-success border-0 mb-4"><?= e($msg_succes) ?></div><?php endif; ?>
    <?php if ($msg_erreur): ?><div class="alert alert-danger border-0 mb-4"><?= e($msg_erreur) ?></div><?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-5">
            <div class="card card-glass">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3">Enregistrer une distinction vérifiée</h2>
                    <form method="POST">
                        <?= cslmdb_csrf_input() ?>
                        <input type="hidden" name="action" value="ajouter">
                        <div class="mb-2"><label class="form-label text-light small">Titre du prix / projet primé *</label><input type="text" name="titre" required class="form-control bg-dark text-white border-secondary"></div>
                        <div class="row g-2 mb-2">
                            <div class="col-7">
                                <label class="form-label text-light small">Catégorie</label>
                                <select name="categorie" class="form-select bg-dark text-white border-secondary">
                                    <?php foreach ($cats as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-5"><label class="form-label text-light small">Année *</label><input type="number" name="annee" value="<?= date('Y') ?>" min="2000" max="2035" class="form-control bg-dark text-white border-secondary"></div>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6"><label class="form-label text-light small">Événement / Organisme *</label><input type="text" name="evenement_nom" required class="form-control bg-dark text-white border-secondary" placeholder="Ex: JDAS Kaolack"></div>
                            <div class="col-6">
                                <label class="form-label text-light small">Niveau</label>
                                <select name="niveau" class="form-select bg-dark text-white border-secondary">
                                    <option value="etablissement">Établissement</option>
                                    <option value="departemental">Départemental</option>
                                    <option value="regional">Régional</option>
                                    <option value="national">National</option>
                                    <option value="international">International</option>
                                </select>
                            </div>
                        </div>
                        <div class="mb-2"><label class="form-label text-light small">Rang / Prix obtenu *</label><input type="text" name="rang_ou_prix" required class="form-control bg-dark text-white border-secondary" placeholder="Ex: 1er Prix Innovation"></div>
                        <div class="mb-2"><label class="form-label text-light small">Lauréat(s) (noms affichés)</label><input type="text" name="laureats_noms" class="form-control bg-dark text-white border-secondary"></div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label text-light small">Lier un membre (Passeport)</label>
                                <select name="membre_id" class="form-select bg-dark text-white border-secondary">
                                    <option value="">— Optionnel —</option>
                                    <?php foreach ($membres_liste as $m): ?><option value="<?= (int)$m['id'] ?>"><?= e($m['nom'] . ' ' . $m['prenom']) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label text-light small">Lier un projet</label>
                                <select name="projet_id" class="form-select bg-dark text-white border-secondary">
                                    <option value="">— Optionnel —</option>
                                    <?php foreach ($projets_liste as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['titre']) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="mb-2"><label class="form-label text-light small">Description / Contexte</label><textarea name="description" rows="2" class="form-control bg-dark text-white border-secondary"></textarea></div>
                        <div class="mb-2"><label class="form-label text-light small">URL attestation / PV (optionnel)</label><input type="url" name="preuve_url" class="form-control bg-dark text-white border-secondary" placeholder="https://..."></div>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="est_verifie" id="distVerifie" checked>
                            <label class="form-check-label text-light small" for="distVerifie">Preuve vérifiée — publier sur le palmarès officiel</label>
                        </div>
                        <button type="submit" class="btn btn-warning text-dark fw-bold w-100">Enregistrer</button>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="card card-glass">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3">Distinctions enregistrées (<?= count($distinctions) ?>)</h2>
                    <?php if (empty($distinctions)): ?>
                        <p class="text-secondary mb-0">Aucune distinction enregistrée.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-dark table-sm align-middle mb-0">
                                <thead><tr class="text-warning small"><th>Prix</th><th>Événement</th><th>Année</th><th class="text-end">Action</th></tr></thead>
                                <tbody>
                                    <?php foreach ($distinctions as $d): ?>
                                        <tr>
                                            <td><strong class="text-white"><?= e($d['rang_ou_prix']) ?></strong><small class="d-block text-secondary"><?= e($d['titre']) ?></small></td>
                                            <td class="small"><?= e($d['evenement_nom']) ?></td>
                                            <td><span class="badge bg-info text-dark"><?= (int)$d['annee'] ?></span></td>
                                            <td class="text-end">
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Supprimer cette distinction ?');">
                                                    <?= cslmdb_csrf_input() ?>
                                                    <input type="hidden" name="action" value="supprimer">
                                                    <input type="hidden" name="distinction_id" value="<?= (int)$d['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
