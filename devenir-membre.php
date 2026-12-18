<?php
/**
 * Page d'inscription pour devenir membre du club — CSLMDB
 * Supporte les profils Élève, Professeur et Autre sur la même table `membres`.
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/cartes_membres.php';
require_once 'includes/plateforme.php';
require_once 'includes/mail_inscription.php';
require_once 'includes/whatsapp.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_colonne_mail_inscription($mysqli);

session_start();

if (estConnecte()) {
    $_SESSION['message'] = "Vous êtes déjà connecté à votre compte.";
    $_SESSION['type_message'] = "info";
    rediriger(estAdmin() ? 'admin/index.php' : 'index.php');
}

$profile_type = 'eleve';
$nom = $prenom = $email = $telephone = $classe = $serie = $profession = '';
$erreurs = [];
$profils_autorises = ['eleve', 'professeur', 'autre'];
$series_autorisees = ['S', 'S1', 'S2', 'Autre'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $profile_type = strtolower(nettoyer($_POST['profile_type'] ?? 'eleve'));
    $nom = nettoyer($_POST['nom'] ?? '');
    $prenom = nettoyer($_POST['prenom'] ?? '');
    $email = nettoyer($_POST['email'] ?? '');
    $telephone = nettoyer($_POST['telephone'] ?? '');
    $classe = nettoyer($_POST['classe'] ?? '');
    $serie = nettoyer($_POST['serie'] ?? '');
    $profession = nettoyer($_POST['profession'] ?? '');
    $mot_de_passe = $_POST['mot_de_passe'] ?? '';
    $confirmation_mot_de_passe = $_POST['confirmation_mot_de_passe'] ?? '';

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $erreurs['general'] = "Jeton de sécurité expiré. Veuillez recharger la page et réessayer.";
    } elseif (!($rl = cslmdb_rate_limit_check($mysqli, 'inscription', '', 6, 1800))['ok']) {
        $erreurs['general'] = "Trop de tentatives d'inscription depuis cette connexion. Veuillez patienter " . (int) ceil($rl['retry_after'] / 60) . " minute(s).";
    }

    if (!in_array($profile_type, $profils_autorises, true)) {
        $erreurs['profile_type'] = "Veuillez sélectionner un type de profil valide.";
        $profile_type = 'eleve';
    }

    if ($nom === '') {
        $erreurs['nom'] = "Le nom est obligatoire.";
    } elseif (!preg_match("/^[\p{L}\-'\s]+$/u", $nom)) {
        $erreurs['nom'] = "Le nom contient des caractères non autorisés.";
    }

    if ($prenom === '') {
        $erreurs['prenom'] = "Le prénom est obligatoire.";
    } elseif (!preg_match("/^[\p{L}\-'\s]+$/u", $prenom)) {
        $erreurs['prenom'] = "Le prénom contient des caractères non autorisés.";
    }

    $telephone_normalise = normaliserTelephone($telephone);
    if ($telephone === '') {
        $erreurs['telephone'] = "Le numéro de téléphone est obligatoire.";
    } elseif (!estTelephoneValide($telephone_normalise)) {
        $erreurs['telephone'] = "Le numéro de téléphone n'est pas valide (ex: 77 123 45 67).";
    }

    $classe_bdd = null;
    $serie_bdd = null;
    $profession_bdd = null;

    if ($profile_type === 'eleve') {
        $classe_norm = cslmdb_normaliser_classe_pour_bdd($mysqli, $classe);
        if ($classe === '' || $classe_norm === '') {
            $erreurs['classe'] = "Veuillez sélectionner une classe valide.";
        } else {
            $classe_bdd = $classe_norm;
        }

        if ($serie === '' || !in_array($serie, $series_autorisees, true)) {
            $erreurs['serie'] = "Veuillez sélectionner une série valide.";
        } else {
            $serie_bdd = $serie;
        }
        $profession = '';
    } else {
        $classe = '';
        $serie = '';
        if ($profession === '') {
            $erreurs['profession'] = ($profile_type === 'professeur')
                ? "Veuillez renseigner votre profession ou discipline."
                : "Veuillez renseigner votre fonction ou profession.";
        } elseif (mb_strlen($profession, 'UTF-8') < 2 || mb_strlen($profession, 'UTF-8') > 120) {
            $erreurs['profession'] = "Ce champ doit contenir entre 2 et 120 caractères.";
        } else {
            $profession_bdd = $profession;
        }
    }

    if ($mot_de_passe === '') {
        $erreurs['mot_de_passe'] = "Le mot de passe est obligatoire.";
    } elseif (strlen($mot_de_passe) < 8) {
        $erreurs['mot_de_passe'] = "Le mot de passe doit contenir au moins 8 caractères.";
    }

    if ($mot_de_passe !== $confirmation_mot_de_passe) {
        $erreurs['confirmation_mot_de_passe'] = "Les mots de passe ne correspondent pas.";
    }

    if ($email !== '' && !estEmailValide($email)) {
        $erreurs['email'] = "L'adresse e-mail n'est pas valide.";
    }

    if (empty($erreurs)) {
        try {
            // Vérifier doublon d'e-mail (insensible à la casse)
            if ($email !== '') {
                $stmt = $mysqli->prepare("SELECT id FROM membres WHERE LOWER(email) = LOWER(?) LIMIT 1");
                $stmt->bind_param("s", $email);
                $stmt->execute();
                if ($stmt->get_result()->num_rows > 0) {
                    $erreurs['email'] = "Cette adresse e-mail est déjà utilisée.";
                }
            }

            // Vérifier doublon de téléphone (normalisé, avec ou sans espaces/+221)
            $stmt = $mysqli->prepare("
                SELECT id FROM membres
                WHERE REPLACE(REPLACE(REPLACE(REPLACE(telephone, ' ', ''), '-', ''), '+221', ''), '.', '') = ?
                LIMIT 1
            ");
            $stmt->bind_param("s", $telephone_normalise);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                $erreurs['telephone'] = "Ce numéro de téléphone est déjà utilisé.";
            }

            $photo_fichier = null;
            if (empty($erreurs) && isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
                $upload_res = cslmdb_enregistrer_photo_membre($_FILES['photo']);
                if (!$upload_res['ok']) {
                    $erreurs['photo'] = $upload_res['erreur'];
                } else {
                    $photo_fichier = $upload_res['fichier'];
                }
            }

            if (empty($erreurs)) {
                $mot_de_passe_hache = password_hash($mot_de_passe, PASSWORD_DEFAULT);
                // NULL si email non renseigné : évite toute collision sur la contrainte UNIQUE KEY email
                $email_bdd = ($email !== '') ? $email : null;

                try {
                    $stmt = $mysqli->prepare("
                        INSERT INTO membres
                            (nom, prenom, profile_type, email, telephone, classe, serie, profession, photo, mot_de_passe, statut, date_candidature)
                        VALUES
                            (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'en_attente', NOW())
                    ");
                    $stmt->bind_param(
                        "ssssssssss",
                        $nom,
                        $prenom,
                        $profile_type,
                        $email_bdd,
                        $telephone_normalise,
                        $classe_bdd,
                        $serie_bdd,
                        $profession_bdd,
                        $photo_fichier,
                        $mot_de_passe_hache
                    );
                    $stmt->execute();
                    $nouveau_membre_id = (int) $mysqli->insert_id;

                    $mail_recap_envoye = false;
                    if ($email_bdd !== null && $email_bdd !== '') {
                        try {
                            $resMail = cslmdb_envoyer_mail_inscription_recue([
                                'id'           => $nouveau_membre_id,
                                'prenom'       => $prenom,
                                'nom'          => $nom,
                                'email'        => $email_bdd,
                                'telephone'    => $telephone_normalise,
                                'profile_type' => $profile_type,
                            ], $mysqli);
                            $mail_recap_envoye = !empty($resMail['ok']);
                            if (!$mail_recap_envoye && !empty($resMail['error'])) {
                                error_log('CSLMDB mail inscription auto failed for #' . $nouveau_membre_id . ': ' . $resMail['error']);
                            }
                        } catch (Throwable $mailErr) {
                            error_log('CSLMDB mail inscription auto warning: ' . $mailErr->getMessage());
                        }
                    }

                    $fraisInfo = cslmdb_frais_inscription_par_profil($profile_type);
                    try {
                        $resWa = cslmdb_whatsapp_envoyer_inscription_enregistree(
                            $telephone_normalise,
                            trim($prenom . ' ' . $nom)
                        );
                        if (empty($resWa['ok']) && !empty($resWa['configured'])) {
                            error_log('CSLMDB WhatsApp inscription_enregistree failed for #' . $nouveau_membre_id . ': ' . ($resWa['error'] ?? ''));
                        }
                    } catch (Throwable $waErr) {
                        error_log('CSLMDB WhatsApp inscription_enregistree warning: ' . $waErr->getMessage());
                    }

                    $msgSucces = "Votre candidature a été enregistrée avec succès. Nous l'examinerons dans les plus brefs délais.<br><strong>Pour devenir membre à part entière (" . e($fraisInfo['profil']) . "), vous devez régler " . e($fraisInfo['libelle']) . " auprès du trésorier du club (75 642 91 13 / 78 244 01 70).</strong>";
                    if ($mail_recap_envoye) {
                        $msgSucces .= "<br>Un e-mail récapitulatif contenant les étapes de règlement et d'accès à votre carte après connexion vient d'être envoyé à <strong>" . e($email_bdd) . "</strong>.";
                    }
                    $_SESSION['message'] = $msgSucces;
                    $_SESSION['type_message'] = "success";
                    rediriger('index.php');
                } catch (Throwable $e) {
                    // Nettoyer la photo uploadée si l'insertion échoue
                    if (!empty($photo_fichier)) {
                        supprimer_media(realpath(__DIR__) . '/uploads/membres/' . basename($photo_fichier), $photo_fichier);
                    }
                    error_log('CSLMDB inscription insert error: ' . $e->getMessage());
                    $erreurs['general'] = "Une erreur est survenue lors de l'enregistrement de votre candidature. Veuillez réessayer.";
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB inscription lookup error: ' . $e->getMessage());
            $erreurs['general'] = "Une erreur technique est survenue. Veuillez réessayer.";
        }
    }
}

$classe_affichee = cslmdb_formater_classe($classe);
$est_eleve = ($profile_type === 'eleve');
$est_prof = ($profile_type === 'professeur');
$titre_page = "Devenir membre";
require_once 'includes/header.php';
?>

<style>
.profile-choice-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0.85rem;
}
@media (max-width: 575.98px) {
    .profile-choice-grid {
        grid-template-columns: 1fr;
    }
}
.profile-choice-input {
    position: absolute;
    opacity: 0;
    pointer-events: none;
}
.profile-choice-card {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    gap: 0.4rem;
    padding: 1rem 0.75rem;
    border-radius: 14px;
    border: 1.5px solid rgba(100, 255, 218, 0.2);
    background: rgba(10, 25, 47, 0.55);
    color: #cbd5e1;
    cursor: pointer;
    transition: all 0.22s ease;
    height: 100%;
}
.profile-choice-card:hover {
    border-color: rgba(100, 255, 218, 0.55);
    background: rgba(17, 34, 64, 0.85);
    color: #ffffff;
}
.profile-choice-card .profile-choice-icon {
    width: 44px;
    height: 44px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: rgba(100, 255, 218, 0.12);
    color: #64ffda;
    font-size: 1.15rem;
    transition: all 0.22s ease;
}
.profile-choice-card .profile-choice-title {
    font-weight: 700;
    font-size: 0.98rem;
    color: #ffffff;
}
.profile-choice-card .profile-choice-desc {
    font-size: 0.78rem;
    color: #94a3b8;
    line-height: 1.25;
}
.profile-choice-input:checked + .profile-choice-card {
    border-color: #64ffda;
    background: linear-gradient(145deg, rgba(14, 165, 233, 0.22), rgba(100, 255, 218, 0.12));
    box-shadow: 0 0 0 1px rgba(100, 255, 218, 0.45), 0 8px 22px rgba(2, 12, 27, 0.45);
    color: #ffffff;
}
.profile-choice-input:checked + .profile-choice-card .profile-choice-icon {
    background: #64ffda;
    color: #020c1b;
}
</style>

<div class="container">
    <div class="row justify-content-center mb-5 pb-5" style="margin-top: 50px;">
        <div class="col-lg-8">
            <div class="text-center mb-5">
                <h1 class="page-title-glass mb-3">Rejoindre le Club</h1>
                <p class="text-muted lead">Un espace d'exploration, de découverte et d'innovation</p>
            </div>

            <div class="card-glass shadow-lg border-0 overflow-hidden mb-5">
                <div class="card-body p-4 p-md-5">
                    <div class="mb-5 text-center">
                        <p class="text-white mb-4">Vous souhaitez participer à des projets scientifiques passionnants ? Complétez ce formulaire pour candidater !</p>

                        <div class="alert glass-alert text-start mb-3">
                            <div class="d-flex">
                                <i class="fas fa-info-circle fs-4 me-3 mt-1 text-accent"></i>
                                <div>
                                    <strong>Processus :</strong> Votre candidature sera examinée par l'administration. Une fois validée, votre carte officielle de membre avec QR code sera générée automatiquement selon votre profil.
                                </div>
                            </div>
                        </div>

                        <div class="alert glass-alert text-start" style="border-left: 4px solid #ffc107;">
                            <div class="d-flex">
                                <i class="fas fa-coins fs-4 me-3 mt-1 text-warning"></i>
                                <div>
                                    <strong>Cotisation :</strong> Pour finaliser votre adhésion, une cotisation est requise auprès du trésorier : <strong>500 F CFA</strong> pour les <strong>Élèves</strong> et <strong>5 000 F CFA</strong> pour les <strong>Professeurs et Autres</strong>.<br>
                                    <span class="small text-muted mt-1 d-block">Contacts Trésorerie : 75 642 91 13 / 78 244 01 70</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php if (isset($erreurs['general'])): ?>
                        <div class="alert alert-danger glass-alert mb-4">
                            <i class="fas fa-exclamation-triangle me-2"></i> <?php echo e($erreurs['general']); ?>
                        </div>
                    <?php endif; ?>

                    <form method="post" action="" id="formulaire-membre" enctype="multipart/form-data" novalidate>
                        <?php echo cslmdb_csrf_input(); ?>

                        <!-- Choix du profil -->
                        <div class="mb-4">
                            <label class="form-label text-accent text-uppercase fw-bold d-block mb-2">Type de profil *</label>
                            <div class="profile-choice-grid" role="radiogroup" aria-label="Type de profil">
                                <div class="position-relative">
                                    <input class="profile-choice-input" type="radio" name="profile_type" id="profil_eleve" value="eleve" <?php echo ($profile_type === 'eleve') ? 'checked' : ''; ?>>
                                    <label class="profile-choice-card" for="profil_eleve">
                                        <span class="profile-choice-icon"><i class="fas fa-user-graduate"></i></span>
                                        <span class="profile-choice-title">Élève</span>
                                        <span class="profile-choice-desc">Classe &amp; série scientifique</span>
                                    </label>
                                </div>
                                <div class="position-relative">
                                    <input class="profile-choice-input" type="radio" name="profile_type" id="profil_professeur" value="professeur" <?php echo ($profile_type === 'professeur') ? 'checked' : ''; ?>>
                                    <label class="profile-choice-card" for="profil_professeur">
                                        <span class="profile-choice-icon"><i class="fas fa-chalkboard-teacher"></i></span>
                                        <span class="profile-choice-title">Professeur</span>
                                        <span class="profile-choice-desc">Enseignant / encadreur</span>
                                    </label>
                                </div>
                                <div class="position-relative">
                                    <input class="profile-choice-input" type="radio" name="profile_type" id="profil_autre" value="autre" <?php echo ($profile_type === 'autre') ? 'checked' : ''; ?>>
                                    <label class="profile-choice-card" for="profil_autre">
                                        <span class="profile-choice-icon"><i class="fas fa-user-tie"></i></span>
                                        <span class="profile-choice-title">Autre</span>
                                        <span class="profile-choice-desc">Fonction ou profession</span>
                                    </label>
                                </div>
                            </div>
                            <?php if (isset($erreurs['profile_type'])): ?>
                                <div class="invalid-feedback d-block mt-2"><?php echo e($erreurs['profile_type']); ?></div>
                            <?php endif; ?>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-4">
                                <label for="prenom" class="form-label text-accent text-uppercase fw-bold">Prénom *</label>
                                <input type="text" class="form-control form-control-glass <?php echo isset($erreurs['prenom']) ? 'is-invalid' : ''; ?>" id="prenom" name="prenom" value="<?php echo e($prenom); ?>" required placeholder="Ex: Moussa">
                                <div class="invalid-feedback d-block">
                                    <?php echo isset($erreurs['prenom']) ? e($erreurs['prenom']) : ''; ?>
                                </div>
                            </div>

                            <div class="col-md-6 mb-4">
                                <label for="nom" class="form-label text-accent text-uppercase fw-bold">Nom *</label>
                                <input type="text" class="form-control form-control-glass <?php echo isset($erreurs['nom']) ? 'is-invalid' : ''; ?>" id="nom" name="nom" value="<?php echo e($nom); ?>" required placeholder="Ex: Diop">
                                <div class="invalid-feedback d-block">
                                    <?php echo isset($erreurs['nom']) ? e($erreurs['nom']) : ''; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Champs conditionnels : ÉLÈVE (masqués complètement pour Professeur et Autre) -->
                        <div class="row <?php echo $est_eleve ? '' : 'd-none'; ?>" id="bloc-profil-eleve">
                            <div class="col-md-6 mb-4">
                                <label for="classe" class="form-label text-accent text-uppercase fw-bold">Classe *</label>
                                <select class="form-select form-control-glass <?php echo isset($erreurs['classe']) ? 'is-invalid' : ''; ?>" id="classe" name="classe" <?php echo $est_eleve ? 'required' : 'disabled'; ?>>
                                    <option value="" <?php echo $classe_affichee === '' ? 'selected' : ''; ?> class="bg-dark">Sélectionnez votre classe</option>
                                    <option value="Seconde" <?php echo $classe_affichee === 'Seconde' ? 'selected' : ''; ?> class="bg-dark">Seconde</option>
                                    <option value="Première" <?php echo $classe_affichee === 'Première' ? 'selected' : ''; ?> class="bg-dark">Première</option>
                                    <option value="Terminale" <?php echo $classe_affichee === 'Terminale' ? 'selected' : ''; ?> class="bg-dark">Terminale</option>
                                    <option value="Supérieur" <?php echo $classe_affichee === 'Supérieur' ? 'selected' : ''; ?> class="bg-dark">Supérieur</option>
                                </select>
                                <div class="invalid-feedback d-block">
                                    <?php echo isset($erreurs['classe']) ? e($erreurs['classe']) : ''; ?>
                                </div>
                            </div>

                            <div class="col-md-6 mb-4">
                                <label for="serie" class="form-label text-accent text-uppercase fw-bold">Série *</label>
                                <select class="form-select form-control-glass <?php echo isset($erreurs['serie']) ? 'is-invalid' : ''; ?>" id="serie" name="serie" <?php echo $est_eleve ? 'required' : 'disabled'; ?>>
                                    <option value="" <?php echo $serie === '' ? 'selected' : ''; ?> class="bg-dark">Sélectionnez votre série</option>
                                    <option value="S" <?php echo $serie === 'S' ? 'selected' : ''; ?> class="bg-dark">S</option>
                                    <option value="S1" <?php echo $serie === 'S1' ? 'selected' : ''; ?> class="bg-dark">S1</option>
                                    <option value="S2" <?php echo $serie === 'S2' ? 'selected' : ''; ?> class="bg-dark">S2</option>
                                    <option value="Autre" <?php echo $serie === 'Autre' ? 'selected' : ''; ?> class="bg-dark">Autre</option>
                                </select>
                                <div class="invalid-feedback d-block">
                                    <?php echo isset($erreurs['serie']) ? e($erreurs['serie']) : ''; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Champ conditionnel : PROFESSEUR / AUTRE -->
                        <div class="mb-4 <?php echo $est_eleve ? 'd-none' : ''; ?>" id="bloc-profil-profession">
                            <label for="profession" id="label-profession" class="form-label text-accent text-uppercase fw-bold">
                                <?php echo $est_prof ? 'Profession *' : 'Fonction ou profession *'; ?>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);"><i class="fas fa-briefcase"></i></span>
                                <input type="text"
                                       class="form-control form-control-glass border-start-0 ps-0 <?php echo isset($erreurs['profession']) ? 'is-invalid' : ''; ?>"
                                       id="profession"
                                       name="profession"
                                       maxlength="120"
                                       value="<?php echo e($profession); ?>"
                                       <?php echo $est_eleve ? 'disabled' : 'required'; ?>
                                       placeholder="<?php echo $est_prof ? 'Ex: Professeur de Mathématiques, Physique-Chimie, SVT...' : 'Ex: Technicien de laboratoire, Étudiant, Parent d\'élève, Partenaire...'; ?>">
                            </div>
                            <div class="form-text text-muted small mt-1" id="aide-profession">
                                <?php echo $est_prof
                                    ? 'Cette profession apparaîtra sur votre carte officielle avec la mention PROFESSEUR.'
                                    : 'Cette fonction ou profession apparaîtra directement sur votre carte officielle.'; ?>
                            </div>
                            <div class="invalid-feedback d-block">
                                <?php echo isset($erreurs['profession']) ? e($erreurs['profession']) : ''; ?>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="email" class="form-label text-accent text-uppercase fw-bold">Adresse e-mail (recommandé)</label>
                            <div class="input-group">
                                <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);"><i class="fas fa-envelope"></i></span>
                                <input type="email" class="form-control form-control-glass border-start-0 ps-0 <?php echo isset($erreurs['email']) ? 'is-invalid' : ''; ?>" id="email" name="email" value="<?php echo e($email); ?>" placeholder="exemple@gmail.com">
                            </div>
                            <div class="form-text text-muted small mt-1">Renseignez votre e-mail pour recevoir la confirmation de votre inscription, les instructions de règlement des frais et l'avis d'activation de votre carte.</div>
                            <div class="invalid-feedback d-block">
                                <?php echo isset($erreurs['email']) ? e($erreurs['email']) : ''; ?>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="telephone" class="form-label text-accent text-uppercase fw-bold">Téléphone *</label>
                            <div class="input-group">
                                <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);"><i class="fas fa-phone"></i></span>
                                <input type="tel" class="form-control form-control-glass border-start-0 ps-0 <?php echo isset($erreurs['telephone']) ? 'is-invalid' : ''; ?>" id="telephone" name="telephone" value="<?php echo e($telephone); ?>" placeholder="77 123 45 67" required>
                            </div>
                            <div class="invalid-feedback d-block">
                                <?php echo isset($erreurs['telephone']) ? e($erreurs['telephone']) : ''; ?>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="photo" class="form-label text-accent text-uppercase fw-bold">Photo d'identité pour votre carte de membre (facultatif)</label>
                            <div class="d-flex align-items-center gap-3 flex-wrap">
                                <img id="preview-photo-inscription" src="assets/default-avatar.svg" alt="Aperçu photo" class="rounded-3 border border-info" style="width:72px;height:86px;object-fit:cover;background:#0b2545;">
                                <div class="flex-grow-1">
                                    <input type="file" class="form-control form-control-glass <?php echo isset($erreurs['photo']) ? 'is-invalid' : ''; ?>" id="photo" name="photo" accept="image/jpeg,image/png,image/webp">
                                    <div class="form-text text-muted small mt-1">Formats JPG, PNG ou WEBP (max 4 Mo). Cette photo apparaîtra sur votre carte officielle après validation.</div>
                                    <div class="invalid-feedback d-block">
                                        <?php echo isset($erreurs['photo']) ? e($erreurs['photo']) : ''; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-4">
                                <label for="mot_de_passe" class="form-label text-accent text-uppercase fw-bold">Mot de passe *</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);"><i class="fas fa-lock"></i></span>
                                    <input type="password" class="form-control form-control-glass border-start-0 ps-0 <?php echo isset($erreurs['mot_de_passe']) ? 'is-invalid' : ''; ?>" id="mot_de_passe" name="mot_de_passe" minlength="8" required placeholder="8 caractères min.">
                                </div>
                                <div class="invalid-feedback d-block">
                                    <?php echo isset($erreurs['mot_de_passe']) ? e($erreurs['mot_de_passe']) : ''; ?>
                                </div>
                            </div>

                            <div class="col-md-6 mb-4">
                                <label for="confirmation_mot_de_passe" class="form-label text-accent text-uppercase fw-bold">Confirmation *</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-transparent border-end-0 text-accent" style="border-color: rgba(255,255,255,0.1);"><i class="fas fa-check-double"></i></span>
                                    <input type="password" class="form-control form-control-glass border-start-0 ps-0 <?php echo isset($erreurs['confirmation_mot_de_passe']) ? 'is-invalid' : ''; ?>" id="confirmation_mot_de_passe" name="confirmation_mot_de_passe" minlength="8" required placeholder="Répétez le mot de passe">
                                </div>
                                <div class="invalid-feedback d-block">
                                    <?php echo isset($erreurs['confirmation_mot_de_passe']) ? e($erreurs['confirmation_mot_de_passe']) : ''; ?>
                                </div>
                            </div>
                        </div>

                        <div class="d-grid mt-4">
                            <button type="submit" class="btn btn-accent btn-lg rounded-pill py-3">
                                <i class="fas fa-paper-plane me-2"></i> Envoyer ma candidature
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<div style="height: 100px;"></div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const inputPhoto = document.getElementById('photo');
    const preview = document.getElementById('preview-photo-inscription');
    if (inputPhoto && preview) {
        inputPhoto.addEventListener('change', function() {
            const file = this.files && this.files[0];
            if (!file) {
                preview.src = 'assets/default-avatar.svg';
                return;
            }
            if (file.size > 4 * 1024 * 1024) {
                alert('La photo ne doit pas dépasser 4 Mo.');
                this.value = '';
                preview.src = 'assets/default-avatar.svg';
                return;
            }
            const reader = new FileReader();
            reader.onload = function(ev) {
                preview.src = ev.target.result;
            };
            reader.readAsDataURL(file);
        });
    }
});
</script>

<?php
$scripts_supplementaires = '<script src="js/validation.js?v=20261206"></script>';
require_once 'includes/footer.php';
?>
