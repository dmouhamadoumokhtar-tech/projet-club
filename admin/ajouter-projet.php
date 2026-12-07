<?php
/**
 * Ajout d'un nouveau projet Innovation Lab (Admin, avec notification SMTP batch) — CSLMDB
 */

require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/plateforme.php';
require_once '../includes/config_mail.php';

cslmdb_assurer_schema_phase1($mysqli);
session_start();

cslmdb_exiger_permission('projets');

$domaines_liste  = cslmdb_domaines_scientifiques();
$workflows_liste = cslmdb_workflow_projet_labels();
$defis_liste     = [];
try {
    if ($resD = $mysqli->query("SELECT id, annee, numero_defi, titre FROM defis_senegal ORDER BY annee DESC, numero_defi ASC")) {
        $defis_liste = $resD->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
    error_log('CSLMDB ajouter-projet defis warning: ' . $e->getMessage());
}

$titre = $description = $problematique = $objectifs = $encadreur_nom = $mentors_texte = '';
$technologies = $competences_recherchees = $calendrier_prevu = $document_url = $demo_url = '';
$resultats = $difficultes = $perspectives = '';
$domaine = 'Programmation';
$statut_workflow = 'developpement';
$defi_senegal_id = '';
$recrute_collaborateurs = 1;
$mis_en_avant = 0;
$preuve_test_verifiee = 0;
$erreurs = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $titre           = nettoyer($_POST['titre'] ?? '');
    $domaine         = in_array($_POST['domaine'] ?? '', $domaines_liste, true) ? $_POST['domaine'] : 'Programmation';
    $problematique   = trim((string) ($_POST['problematique'] ?? ''));
    $description     = trim((string) ($_POST['description'] ?? ''));
    $objectifs       = trim((string) ($_POST['objectifs'] ?? ''));
    $statut_workflow = array_key_exists($_POST['statut_workflow'] ?? '', $workflows_liste) ? $_POST['statut_workflow'] : 'developpement';
    $encadreur_nom   = nettoyer($_POST['encadreur_nom'] ?? '');
    $mentors_texte   = nettoyer($_POST['mentors_texte'] ?? '');
    $technologies    = nettoyer($_POST['technologies'] ?? '');
    $competences_recherchees = nettoyer($_POST['competences_recherchees'] ?? '');
    $calendrier_prevu = nettoyer($_POST['calendrier_prevu'] ?? '');
    $document_url    = trim((string) ($_POST['document_url'] ?? ''));
    $demo_url        = trim((string) ($_POST['demo_url'] ?? ''));
    $resultats       = trim((string) ($_POST['resultats'] ?? ''));
    $difficultes     = trim((string) ($_POST['difficultes'] ?? ''));
    $perspectives    = trim((string) ($_POST['perspectives'] ?? ''));
    $defi_senegal_id = (isset($_POST['defi_senegal_id']) && ctype_digit((string) $_POST['defi_senegal_id']) && (int) $_POST['defi_senegal_id'] > 0)
        ? (int) $_POST['defi_senegal_id'] : null;
    $recrute_collaborateurs = isset($_POST['recrute_collaborateurs']) ? 1 : 0;
    $mis_en_avant           = isset($_POST['mis_en_avant']) ? 1 : 0;
    $preuve_test_verifiee   = isset($_POST['preuve_test_verifiee']) ? 1 : 0;

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $erreurs['general'] = "Jeton de sécurité expiré. Veuillez réessayer.";
    }
    if ($titre === '') {
        $erreurs['titre'] = "Le titre est obligatoire.";
    }
    if ($description === '') {
        $erreurs['description'] = "La description est obligatoire.";
    }
    if ($document_url !== '' && !preg_match('#^https?://#i', $document_url)) {
        $erreurs['general'] = "L'URL document doit commencer par http:// ou https://.";
    }
    if ($demo_url !== '' && !preg_match('#^https?://#i', $demo_url)) {
        $erreurs['general'] = "L'URL démonstration doit commencer par http:// ou https://.";
    }

    $image_couverture = null;
    if (empty($erreurs) && isset($_FILES['image_couverture']) && $_FILES['image_couverture']['error'] !== UPLOAD_ERR_NO_FILE) {
        $up = cslmdb_enregistrer_image_plateforme($_FILES['image_couverture'], 'projets', 'proj');
        if (!$up['ok']) {
            $erreurs['general'] = $up['erreur'];
        } else {
            $image_couverture = $up['fichier'];
        }
    }

    if (empty($erreurs)) {
        try {
            $docBdd  = ($document_url !== '') ? substr($document_url, 0, 500) : null;
            $demoBdd = ($demo_url !== '') ? substr($demo_url, 0, 500) : null;
            $stmt = $mysqli->prepare("
                INSERT INTO projets
                    (titre, domaine, problematique, description, objectifs, date_creation,
                     statut_workflow, statut_validation, encadreur_nom, mentors_texte,
                     technologies, competences_recherchees, recrute_collaborateurs,
                     image_couverture, document_url, demo_url, resultats, difficultes,
                     perspectives, calendrier_prevu, defi_senegal_id, mis_en_avant, preuve_test_verifiee)
                VALUES (?, ?, ?, ?, ?, CURDATE(), ?, 'valide', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param(
                "ssssssssssisssssssiii",
                $titre,
                $domaine,
                $problematique,
                $description,
                $objectifs,
                $statut_workflow,
                $encadreur_nom,
                $mentors_texte,
                $technologies,
                $competences_recherchees,
                $recrute_collaborateurs,
                $image_couverture,
                $docBdd,
                $demoBdd,
                $resultats,
                $difficultes,
                $perspectives,
                $calendrier_prevu,
                $defi_senegal_id,
                $mis_en_avant,
                $preuve_test_verifiee
            );
            $stmt->execute();
            $new_id = (int) $stmt->insert_id;
            $stmt->close();

            $mail_resume = '';
            if (isset($_POST['notifier_membres'])) {
                try {
                    require_once '../includes/SMTPMailer.php';
                    $res = $mysqli->query("SELECT email FROM membres WHERE statut = 'valide' AND email IS NOT NULL AND email != ''");
                    $emails = [];
                    if ($res) {
                        while ($row = $res->fetch_assoc()) {
                            $emails[] = $row['email'];
                        }
                    }

                    if (!empty($emails)) {
                        $mailer = new SMTPMailer(SMTP_USER, SMTP_PASS);
                        $sujet = "Nouveau Projet Innovation Lab : " . $titre;
                        $lien_projet = cslmdb_base_url() . "/projets.php?id=" . $new_id;
                        $apercu = nl2br(e(tronquerTexte($description, 180)));

                        $message_mail = '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><title>Nouveau Projet</title></head>'
                            . '<body style="margin:0;padding:20px;font-family:Arial,sans-serif;background:#0a192f;color:#e2e8f0;">'
                            . '<div style="max-width:600px;margin:0 auto;background:#112240;padding:30px;border-radius:8px;border:1px solid #233554;">'
                            . '<h2 style="color:#64ffda;margin-top:0;">Nouveau projet : ' . e($titre) . '</h2>'
                            . '<p style="color:#cbd5e1;">Domaine : <strong>' . e($domaine) . '</strong></p>'
                            . '<p style="color:#cbd5e1;">' . $apercu . '</p>'
                            . '<p><a href="' . htmlspecialchars($lien_projet, ENT_QUOTES, 'UTF-8') . '" style="background:#64ffda;color:#020c1b;padding:10px 20px;border-radius:20px;text-decoration:none;font-weight:bold;display:inline-block;">Voir dans l\'Innovation Lab</a></p>'
                            . '</div></body></html>';

                        $batch = $mailer->sendBatch($emails, $sujet, $message_mail, [
                            'From' => SMTP_FROM . ' <' . SMTP_USER . '>',
                        ]);
                        if ($batch['sent'] > 0 && $batch['failed'] === 0) {
                            $mail_resume = " (" . $batch['sent'] . " membre(s) notifié(s) par e-mail)";
                        } elseif ($batch['sent'] > 0) {
                            $mail_resume = " (" . $batch['sent'] . " e-mail(s) envoyé(s), " . $batch['failed'] . " en échec)";
                        }
                    }
                } catch (Throwable $mailErr) {
                    error_log('CSLMDB project notification mail error: ' . $mailErr->getMessage());
                }
            }

            cslmdb_log_audit($mysqli, 'projet_creer', 'projets', $new_id, $titre);
            $_SESSION['message'] = "Le projet a été ajouté à l'Innovation Lab." . $mail_resume;
            $_SESSION['type_message'] = "success";
            rediriger('gestion-projets.php');
        } catch (Throwable $e) {
            error_log('CSLMDB ajouter-projet error: ' . $e->getMessage());
            $erreurs['general'] = "Une erreur est survenue lors de l'ajout du projet.";
        }
    }
}

$titre_page = "Ajouter un projet";
require_once '../includes/header.php';
?>

<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
    <h1 class="h2 mb-0">Ajouter un projet Innovation Lab</h1>
    <a href="gestion-projets.php" class="btn btn-outline-secondary"><i class="fas fa-arrow-left me-1"></i> Retour à la liste</a>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body p-4">
        <?php if (isset($erreurs['general'])): ?>
            <div class="alert alert-danger"><?php echo e($erreurs['general']); ?></div>
        <?php endif; ?>

        <form method="post" action="" enctype="multipart/form-data">
            <?php echo cslmdb_csrf_input(); ?>
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="titre" class="form-label fw-bold">Titre du projet *</label>
                    <input type="text" id="titre" name="titre" value="<?php echo e($titre); ?>" class="form-control <?php echo isset($erreurs['titre']) ? 'is-invalid' : ''; ?>" required>
                    <?php if (isset($erreurs['titre'])): ?><div class="invalid-feedback"><?php echo e($erreurs['titre']); ?></div><?php endif; ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Domaine *</label>
                    <select name="domaine" class="form-select">
                        <?php foreach ($domaines_liste as $dom): ?>
                            <option value="<?php echo e($dom); ?>" <?php echo ($domaine === $dom) ? 'selected' : ''; ?>><?php echo e($dom); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Étape workflow</label>
                    <select name="statut_workflow" class="form-select">
                        <?php foreach ($workflows_liste as $kW => $vW): ?>
                            <option value="<?php echo e($kW); ?>" <?php echo ($statut_workflow === $kW) ? 'selected' : ''; ?>><?php echo e($vW['label']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12">
                    <label class="form-label fw-bold">Problématique</label>
                    <textarea name="problematique" rows="2" class="form-control"><?php echo e($problematique); ?></textarea>
                </div>
                <div class="col-12">
                    <label for="description" class="form-label fw-bold">Description complète *</label>
                    <textarea id="description" name="description" rows="5" class="form-control <?php echo isset($erreurs['description']) ? 'is-invalid' : ''; ?>" required><?php echo e($description); ?></textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold">Objectifs</label>
                    <textarea name="objectifs" rows="2" class="form-control"><?php echo e($objectifs); ?></textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold">Technologies &amp; Outils</label>
                    <input type="text" name="technologies" class="form-control" value="<?php echo e($technologies); ?>">
                    <label class="form-label fw-bold mt-2">Compétences recherchées</label>
                    <input type="text" name="competences_recherchees" class="form-control" value="<?php echo e($competences_recherchees); ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">Encadreur / Professeur</label>
                    <input type="text" name="encadreur_nom" class="form-control" value="<?php echo e($encadreur_nom); ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">Mentors</label>
                    <input type="text" name="mentors_texte" class="form-control" value="<?php echo e($mentors_texte); ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">Calendrier prévu</label>
                    <input type="text" name="calendrier_prevu" class="form-control" value="<?php echo e($calendrier_prevu); ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">Image de couverture</label>
                    <input type="file" name="image_couverture" class="form-control" accept="image/jpeg,image/png,image/webp">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">Lien document (https://)</label>
                    <input type="url" name="document_url" class="form-control" value="<?php echo e($document_url); ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">Lien démonstration (https://)</label>
                    <input type="url" name="demo_url" class="form-control" value="<?php echo e($demo_url); ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">Résultats obtenus</label>
                    <textarea name="resultats" rows="2" class="form-control"><?php echo e($resultats); ?></textarea>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">Difficultés rencontrées</label>
                    <textarea name="difficultes" rows="2" class="form-control"><?php echo e($difficultes); ?></textarea>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">Perspectives</label>
                    <textarea name="perspectives" rows="2" class="form-control"><?php echo e($perspectives); ?></textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold">Rattacher à un Défi des 12 problèmes</label>
                    <select name="defi_senegal_id" class="form-select">
                        <option value="">Aucun défi</option>
                        <?php foreach ($defis_liste as $df): ?>
                            <option value="<?php echo (int) $df['id']; ?>">#<?php echo (int) $df['numero_defi']; ?> (<?php echo (int) $df['annee']; ?>) — <?php echo e($df['titre']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6 d-flex flex-wrap align-items-end gap-3 pb-1">
                    <div class="form-check"><input class="form-check-input" type="checkbox" id="recrute" name="recrute_collaborateurs" value="1" <?php echo $recrute_collaborateurs ? 'checked' : ''; ?>><label class="form-check-label" for="recrute">Recrute collaborateurs</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" id="vedette" name="mis_en_avant" value="1" <?php echo $mis_en_avant ? 'checked' : ''; ?>><label class="form-check-label" for="vedette">Mettre en avant</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" id="preuve" name="preuve_test_verifiee" value="1" <?php echo $preuve_test_verifiee ? 'checked' : ''; ?>><label class="form-check-label" for="preuve">Test vérifié</label></div>
                </div>
                <div class="col-12">
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" id="notifier_membres" name="notifier_membres" checked>
                        <label class="form-check-label fw-bold" for="notifier_membres">Notifier tous les membres validés par e-mail</label>
                    </div>
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-success"><i class="fas fa-plus me-1"></i> Publier le projet</button>
                </div>
            </div>
        </form>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>
