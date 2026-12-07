<?php
/**
 * Administration — CSLMDB Media & Bibliothèque Scientifique (Étape 6)
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/plateforme.php';
require_once __DIR__ . '/../includes/modules/etape6_media_impact_reseau.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape6($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!cslmdb_a_permission('media') && !cslmdb_a_permission('bibliotheque')) {
    cslmdb_exiger_permission('media');
}

$types_media = cslmdb_media_types();
$cats_biblio = cslmdb_biblio_categories();
$admin_id = (int)($_SESSION['admin_id'] ?? ($_SESSION['utilisateur_id'] ?? 0));
$tab = ($_GET['tab'] ?? '') === 'biblio' || !cslmdb_a_permission('media') ? 'biblio' : 'media';

$msg_succes = '';
$msg_erreur = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
    $action = (string)($_POST['action'] ?? '');

    if (in_array($action, ['publier_media', 'supprimer_media'], true)) {
        cslmdb_exiger_permission('media');
        $tab = 'media';
        if ($action === 'publier_media') {
            $titre = trim((string)($_POST['titre'] ?? ''));
            $tm = array_key_exists($_POST['type_media'] ?? '', $types_media) ? $_POST['type_media'] : 'article';
            $lang = in_array($_POST['langue'] ?? '', ['fr', 'wolof', 'bilingue'], true) ? $_POST['langue'] : 'fr';
            $auteur = trim((string)($_POST['auteur_nom'] ?? ''));
            $resume = trim((string)($_POST['resume'] ?? ''));
            $contenu = trim((string)($_POST['contenu'] ?? ''));
            $murl = trim((string)($_POST['media_url'] ?? ''));
            if ($murl !== '' && !preg_match('#^https?://#i', $murl)) $murl = '';

            $couv = '';
            if (!empty($_FILES['couverture']['tmp_name']) && is_uploaded_file($_FILES['couverture']['tmp_name'])) {
                $up = cslmdb_enregistrer_image_plateforme($_FILES['couverture'], 'media', 'media');
                if ($up['ok']) $couv = $up['fichier'];
            }

            if ($titre === '') {
                $msg_erreur = "Le titre du contenu media est obligatoire.";
            } else {
                $st = $mysqli->prepare("INSERT INTO media_contenus (titre, type_media, langue, resume, contenu, media_url, couverture, auteur_nom, cree_par) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $st->bind_param('ssssssssi', $titre, $tm, $lang, $resume, $contenu, $murl, $couv, $auteur, $admin_id);
                $st->execute();
                $new_id = (int)$mysqli->insert_id;
                $st->close();
                cslmdb_log_audit($mysqli, 'media_publie', 'media_contenus', $new_id, "Media : $titre");
                $msg_succes = "Contenu « $titre » publié sur CSLMDB Media.";
            }
        } else {
            $mid = (int)($_POST['media_id'] ?? 0);
            $st = $mysqli->prepare("DELETE FROM media_contenus WHERE id = ?");
            $st->bind_param('i', $mid);
            $st->execute();
            $st->close();
            cslmdb_log_audit($mysqli, 'media_supprime', 'media_contenus', $mid, "Suppression media #$mid");
            $msg_succes = "Contenu supprimé.";
        }
    } elseif (in_array($action, ['publier_biblio', 'supprimer_biblio'], true)) {
        cslmdb_exiger_permission('bibliotheque');
        $tab = 'biblio';
        if ($action === 'publier_biblio') {
            $titre = trim((string)($_POST['titre'] ?? ''));
            $cat = array_key_exists($_POST['categorie'] ?? '', $cats_biblio) ? $_POST['categorie'] : 'cours';
            $niveau = trim((string)($_POST['niveau'] ?? 'tous'));
            $desc = trim((string)($_POST['description'] ?? ''));
            $lien = trim((string)($_POST['lien_externe'] ?? ''));
            $droits = trim((string)($_POST['droits_diffusion'] ?? 'Usage éducatif autorisé (CSLMDB)'));
            $diff_ok = isset($_POST['diffusion_autorisee']) ? 1 : 0;
            if ($lien !== '' && !preg_match('#^https?://#i', $lien)) $lien = '';

            $fichier = '';
            if (!empty($_FILES['fichier']['tmp_name']) && is_uploaded_file($_FILES['fichier']['tmp_name'])) {
                $ext = strtolower(pathinfo($_FILES['fichier']['name'], PATHINFO_EXTENSION));
                $nom_f = 'doc_' . time() . '_' . mt_rand(100, 999) . '.' . ($ext ?: 'pdf');
                $dest = __DIR__ . '/../uploads/bibliotheque/' . $nom_f;
                $mimes = [
                    'application/pdf', 'text/plain', 'application/zip',
                    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
                ];
                if (stocker_upload($_FILES['fichier']['tmp_name'], $dest, $nom_f, $mimes)) {
                    $fichier = $nom_f;
                } else {
                    $msg_erreur = "Format non autorisé (PDF, DOCX, PPTX, TXT, ZIP).";
                }
            }

            if ($msg_erreur === '') {
                if ($titre === '') {
                    $msg_erreur = "Le titre du document est obligatoire.";
                } else {
                    $st = $mysqli->prepare("INSERT INTO bibliotheque_ressources (titre, categorie, niveau, description, fichier, lien_externe, droits_diffusion, diffusion_autorisee, cree_par) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $st->bind_param('sssssssii', $titre, $cat, $niveau, $desc, $fichier, $lien, $droits, $diff_ok, $admin_id);
                    $st->execute();
                    $new_id = (int)$mysqli->insert_id;
                    $st->close();
                    cslmdb_log_audit($mysqli, 'biblio_publiee', 'bibliotheque_ressources', $new_id, "Document : $titre");
                    $msg_succes = "Ressource « $titre » ajoutée à la bibliothèque.";
                }
            }
        } else {
            $bid = (int)($_POST['biblio_id'] ?? 0);
            $st = $mysqli->prepare("DELETE FROM bibliotheque_ressources WHERE id = ?");
            $st->bind_param('i', $bid);
            $st->execute();
            $st->close();
            cslmdb_log_audit($mysqli, 'biblio_supprimee', 'bibliotheque_ressources', $bid, "Suppression document #$bid");
            $msg_succes = "Ressource supprimée.";
        }
    }
}

$medias = [];
$rm = $mysqli->query("SELECT * FROM media_contenus ORDER BY id DESC");
if ($rm) while ($r = $rm->fetch_assoc()) $medias[] = $r;

$biblio = [];
$rb = $mysqli->query("SELECT * FROM bibliotheque_ressources ORDER BY id DESC");
if ($rb) while ($r = $rb->fetch_assoc()) $biblio[] = $r;

$titre_page = "Gestion Media & Bibliothèque — Admin CSLMDB";
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h1 class="h3 fw-bold text-white mb-1"><i class="fas fa-book-open text-info me-2"></i>Gestion Media &amp; Bibliothèque Scientifique</h1>
            <p class="text-secondary small mb-0">Publiez les articles/vidéos FR-Wolof et les documents pédagogiques avec contrôle des droits de diffusion.</p>
        </div>
        <a href="index.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-left me-1"></i>Tableau de bord</a>
    </div>

    <?php if ($msg_succes): ?><div class="alert alert-success border-0 mb-4"><?= e($msg_succes) ?></div><?php endif; ?>
    <?php if ($msg_erreur): ?><div class="alert alert-danger border-0 mb-4"><?= e($msg_erreur) ?></div><?php endif; ?>

    <ul class="nav nav-pills mb-4 gap-2">
        <?php if (cslmdb_a_permission('media')): ?>
            <li class="nav-item"><a class="nav-link <?= $tab === 'media' ? 'active bg-info text-dark fw-bold' : 'text-light border border-secondary' ?>" href="gestion-media-biblio.php?tab=media">CSLMDB Media (<?= count($medias) ?>)</a></li>
        <?php endif; ?>
        <?php if (cslmdb_a_permission('bibliotheque')): ?>
            <li class="nav-item"><a class="nav-link <?= $tab === 'biblio' ? 'active bg-info text-dark fw-bold' : 'text-light border border-secondary' ?>" href="gestion-media-biblio.php?tab=biblio">Bibliothèque (<?= count($biblio) ?>)</a></li>
        <?php endif; ?>
    </ul>

    <?php if ($tab === 'media' && cslmdb_a_permission('media')): ?>
        <div class="row g-4">
            <div class="col-lg-5">
                <div class="card card-glass"><div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3">Publier sur CSLMDB Media</h2>
                    <form method="POST" enctype="multipart/form-data">
                        <?= cslmdb_csrf_input() ?>
                        <input type="hidden" name="action" value="publier_media">
                        <div class="mb-2"><input type="text" name="titre" required class="form-control bg-dark text-white border-secondary" placeholder="Titre *"></div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <select name="type_media" class="form-select bg-dark text-white border-secondary">
                                    <?php foreach ($types_media as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6">
                                <select name="langue" class="form-select bg-dark text-white border-secondary">
                                    <option value="fr">Français</option>
                                    <option value="wolof">Wolof</option>
                                    <option value="bilingue">Bilingue (FR / Wolof)</option>
                                </select>
                            </div>
                        </div>
                        <div class="mb-2"><input type="text" name="auteur_nom" class="form-control bg-dark text-white border-secondary" placeholder="Auteur / Intervenant"></div>
                        <div class="mb-2"><input type="url" name="media_url" class="form-control bg-dark text-white border-secondary" placeholder="URL YouTube / Audio / Vidéo (optionnel)"></div>
                        <div class="mb-2"><label class="form-label small text-secondary mb-1">Image de couverture (optionnel)</label><input type="file" name="couverture" accept="image/*" class="form-control form-control-sm bg-dark text-white border-secondary"></div>
                        <div class="mb-2"><textarea name="resume" rows="2" class="form-control bg-dark text-white border-secondary" placeholder="Résumé court"></textarea></div>
                        <div class="mb-3"><textarea name="contenu" rows="4" class="form-control bg-dark text-white border-secondary" placeholder="Texte complet de l'article / transcription wolof-français"></textarea></div>
                        <button type="submit" class="btn btn-info text-dark fw-bold w-100">Publier le contenu</button>
                    </form>
                </div></div>
            </div>
            <div class="col-lg-7">
                <div class="card card-glass"><div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3">Contenus publiés</h2>
                    <?php foreach ($medias as $m): ?>
                        <div class="d-flex justify-content-between align-items-center p-2 border-bottom border-secondary border-opacity-25">
                            <div>
                                <div class="text-white fw-semibold small"><?= e($m['titre']) ?></div>
                                <small class="text-info"><?= e($m['type_media']) ?> · <?= e($m['langue']) ?> · <?= (int)$m['vues'] ?> vue(s)</small>
                            </div>
                            <form method="POST" onsubmit="return confirm('Supprimer ce contenu ?');">
                                <?= cslmdb_csrf_input() ?>
                                <input type="hidden" name="action" value="supprimer_media">
                                <input type="hidden" name="media_id" value="<?= (int)$m['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div></div>
            </div>
        </div>
    <?php elseif (cslmdb_a_permission('bibliotheque')): ?>
        <div class="row g-4">
            <div class="col-lg-5">
                <div class="card card-glass"><div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3">Ajouter un document</h2>
                    <form method="POST" enctype="multipart/form-data">
                        <?= cslmdb_csrf_input() ?>
                        <input type="hidden" name="action" value="publier_biblio">
                        <div class="mb-2"><input type="text" name="titre" required class="form-control bg-dark text-white border-secondary" placeholder="Titre du document *"></div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <select name="categorie" class="form-select bg-dark text-white border-secondary">
                                    <?php foreach ($cats_biblio as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6"><input type="text" name="niveau" value="Lycée" class="form-control bg-dark text-white border-secondary" placeholder="Niveau"></div>
                        </div>
                        <div class="mb-2"><label class="form-label small text-secondary mb-1">Fichier (PDF, DOCX, PPTX, ZIP)</label><input type="file" name="fichier" class="form-control form-control-sm bg-dark text-white border-secondary"></div>
                        <div class="mb-2"><input type="url" name="lien_externe" class="form-control bg-dark text-white border-secondary" placeholder="Ou lien externe autorisé (https://...)"></div>
                        <div class="mb-2"><input type="text" name="droits_diffusion" value="Usage éducatif autorisé (CSLMDB)" class="form-control bg-dark text-white border-secondary" placeholder="Mention droits de diffusion"></div>
                        <div class="mb-2"><textarea name="description" rows="2" class="form-control bg-dark text-white border-secondary" placeholder="Description"></textarea></div>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="diffusion_autorisee" id="diffOk" checked>
                            <label class="form-check-label small text-light" for="diffOk">Droits de diffusion vérifiés — autoriser le téléchargement</label>
                        </div>
                        <button type="submit" class="btn btn-info text-dark fw-bold w-100">Ajouter à la bibliothèque</button>
                    </form>
                </div></div>
            </div>
            <div class="col-lg-7">
                <div class="card card-glass"><div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3">Ressources en bibliothèque</h2>
                    <?php foreach ($biblio as $b): ?>
                        <div class="d-flex justify-content-between align-items-center p-2 border-bottom border-secondary border-opacity-25">
                            <div>
                                <div class="text-white fw-semibold small"><?= e($b['titre']) ?></div>
                                <small class="text-info"><?= e($b['categorie']) ?> · <?= (int)$b['nb_telechargements'] ?> téléch.</small>
                            </div>
                            <form method="POST" onsubmit="return confirm('Supprimer ce document ?');">
                                <?= cslmdb_csrf_input() ?>
                                <input type="hidden" name="action" value="supprimer_biblio">
                                <input type="hidden" name="biblio_id" value="<?= (int)$b['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div></div>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
