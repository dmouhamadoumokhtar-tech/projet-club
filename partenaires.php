<?php
/**
 * Réseau National & Partenariats — CSLMDB Horizon 2030
 * - Liste publique des clubs partenaires & institutions validés (sans données sensibles)
 * - Formulaires structurés : Proposition de partenariat & Inscription d'un club scientifique
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/fonctions.php';
require_once __DIR__ . '/includes/plateforme.php';
require_once __DIR__ . '/includes/modules/etape6_media_impact_reseau.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape6($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$regions = cslmdb_regions_senegal();
$msg_succes = '';
$msg_erreur = '';
$active_tab = (($_GET['tab'] ?? '') === 'club') ? 'club' : 'partenariat';

$form_club = [
    'nom_club' => '', 'etablissement' => '', 'region' => 'Kaolack', 'commune' => '',
    'type_structure' => 'club_lycee', 'domaine_principal' => '', 'description' => '',
    'referent_nom' => '', 'contact_email' => '', 'site_web' => ''
];

$form_part = [
    'organisation' => '', 'type_partenaire' => 'institution', 'nom_contact' => '',
    'email_contact' => '', 'telephone_contact' => '', 'objet' => '', 'message' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'inscrire_club') {
        $active_tab = 'club';
    }

    if (!empty($_POST['website'])) {
        $msg_succes = "Votre demande a bien été enregistrée.";
    } elseif (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $msg_erreur = "Requête invalide (jeton de sécurité expiré). Veuillez recharger la page.";
    } elseif (!($rl = cslmdb_rate_limit_check($mysqli, 'partenaire_form', '', 5, 1800))['ok']) {
        $msg_erreur = "Trop de demandes soumises récemment. Merci de réessayer dans quelques minutes.";
    } else {
        if ($action === 'inscrire_club') {
            $form_club['nom_club']          = trim((string)($_POST['nom_club'] ?? ''));
            $form_club['etablissement']     = trim((string)($_POST['etablissement'] ?? ''));
            $form_club['region']            = in_array($_POST['region'] ?? '', $regions, true) ? $_POST['region'] : 'Kaolack';
            $form_club['commune']           = trim((string)($_POST['commune'] ?? ''));
            $form_club['type_structure']    = in_array($_POST['type_structure'] ?? '', ['club_lycee', 'club_cem', 'association', 'universite'], true) ? $_POST['type_structure'] : 'club_lycee';
            $form_club['domaine_principal'] = trim((string)($_POST['domaine_principal'] ?? ''));
            $form_club['description']       = trim((string)($_POST['description'] ?? ''));
            $form_club['referent_nom']      = trim((string)($_POST['referent_nom'] ?? ''));
            $form_club['contact_email']     = trim((string)($_POST['contact_email'] ?? ''));
            $form_club['site_web']          = trim((string)($_POST['site_web'] ?? ''));

            if ($form_club['site_web'] !== '' && !preg_match('#^https?://#i', $form_club['site_web'])) {
                $form_club['site_web'] = '';
            }

            if ($form_club['nom_club'] === '' || $form_club['etablissement'] === '' || !filter_var($form_club['contact_email'], FILTER_VALIDATE_EMAIL)) {
                $msg_erreur = "Veuillez remplir le nom du club, l'établissement et une adresse e-mail officielle valide.";
            } else {
                $st = $mysqli->prepare("INSERT INTO clubs_partenaires (nom_club, etablissement, region, commune, type_structure, domaine_principal, description, referent_nom, contact_email, site_web, statut_validation, est_reseau_jeunes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'en_attente', 1)");
                $st->bind_param(
                    'ssssssssss',
                    $form_club['nom_club'], $form_club['etablissement'], $form_club['region'], $form_club['commune'],
                    $form_club['type_structure'], $form_club['domaine_principal'], $form_club['description'],
                    $form_club['referent_nom'], $form_club['contact_email'], $form_club['site_web']
                );
                $st->execute();
                $st->close();
                cslmdb_notifier_admins_par_permission($mysqli, 'partenaires', 'partenaires', 'Nouveau club candidat', "Le club « {$form_club['nom_club']} » ({$form_club['region']}) demande à rejoindre le réseau.", 'admin/gestion-partenaires.php');
                $msg_succes = "Votre demande d'adhésion au réseau a été enregistrée. Elle sera affichée après validation par l'administration du CSLMDB.";
                foreach ($form_club as $k => $v) {
                    $form_club[$k] = ($k === 'region') ? 'Kaolack' : (($k === 'type_structure') ? 'club_lycee' : '');
                }
            }
        } elseif ($action === 'demande_partenariat') {
            $active_tab = 'partenariat';
            $form_part['organisation']      = trim((string)($_POST['organisation'] ?? ''));
            $form_part['type_partenaire']   = in_array($_POST['type_partenaire'] ?? '', ['institution', 'universite', 'ong', 'entreprise', 'collectivite'], true) ? $_POST['type_partenaire'] : 'institution';
            $form_part['nom_contact']       = trim((string)($_POST['nom_contact'] ?? ''));
            $form_part['email_contact']     = trim((string)($_POST['email_contact'] ?? ''));
            $form_part['telephone_contact'] = trim((string)($_POST['telephone_contact'] ?? ''));
            $form_part['objet']             = trim((string)($_POST['objet'] ?? ''));
            $form_part['message']           = trim((string)($_POST['message'] ?? ''));

            if ($form_part['organisation'] === '' || $form_part['nom_contact'] === '' || !filter_var($form_part['email_contact'], FILTER_VALIDATE_EMAIL) || $form_part['objet'] === '' || mb_strlen($form_part['message']) < 15) {
                $msg_erreur = "Veuillez compléter tous les champs obligatoires (*) avec un e-mail valide et une description détaillée (15 caractères minimum).";
            } else {
                $st = $mysqli->prepare("INSERT INTO partenariats_demandes (organisation, type_partenaire, nom_contact, email_contact, telephone_contact, objet, message) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $st->bind_param(
                    'sssssss',
                    $form_part['organisation'], $form_part['type_partenaire'], $form_part['nom_contact'],
                    $form_part['email_contact'], $form_part['telephone_contact'], $form_part['objet'], $form_part['message']
                );
                $st->execute();
                $st->close();
                cslmdb_notifier_admins_par_permission($mysqli, 'partenaires', 'partenaires', 'Demande de partenariat', "Nouvelle proposition de partenariat de « {$form_part['organisation']} » : {$form_part['objet']}.", 'admin/gestion-partenaires.php');
                $msg_succes = "Votre demande de partenariat a bien été transmise à la coordination du CSLMDB. Nous vous répondrons dans les meilleurs délais.";
                foreach ($form_part as $k => $v) {
                    $form_part[$k] = ($k === 'type_partenaire') ? 'institution' : '';
                }
            }
        }
    }
}

$filtre_reg = trim((string)($_GET['region'] ?? ''));
$where = ["statut_validation = 'valide'"];
$params = [];
$types = '';
if ($filtre_reg !== '' && in_array($filtre_reg, $regions, true)) {
    $where[] = "region = ?";
    $params[] = $filtre_reg;
    $types .= 's';
}

// Projection publique stricte : JAMAIS contact_email !
$clubs_valides = [];
$st = $mysqli->prepare("SELECT id, nom_club, etablissement, region, commune, type_structure, domaine_principal, description, referent_nom, site_web, logo, est_reseau_jeunes
                        FROM clubs_partenaires
                        WHERE " . implode(' AND ', $where) . "
                        ORDER BY region ASC, nom_club ASC");
if ($st) {
    if ($types !== '') $st->bind_param($types, ...$params);
    $st->execute();
    $res = $st->get_result();
    while ($r = $res->fetch_assoc()) $clubs_valides[] = $r;
    $st->close();
}

$titre_page = "Réseau National & Partenaires — CSLMDB";
include __DIR__ . '/includes/header.php';
?>

<div class="container py-5" style="margin-top: 80px;">
    <div class="row align-items-center mb-4 g-3">
        <div class="col-lg-9">
            <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-3 py-2 mb-2">
                <i class="fas fa-network-wired me-2"></i>Réseau National Horizon 2030
            </span>
            <h1 class="page-title-glass mb-2">Clubs Scientifiques &amp; <span class="text-accent">Partenariats</span></h1>
            <p class="text-secondary mb-0">
                Depuis Nioro du Rip, fédérer les clubs scientifiques scolaires du Sénégal et bâtir des collaborations durables avec les établissements, collectivités et acteurs de l'innovation.
            </p>
        </div>
    </div>

    <?php if ($msg_succes): ?>
        <div class="alert alert-success glass-alert border-0 mb-4"><i class="fas fa-check-circle me-2"></i><?= e($msg_succes) ?></div>
    <?php endif; ?>
    <?php if ($msg_erreur): ?>
        <div class="alert alert-danger glass-alert border-0 mb-4"><i class="fas fa-exclamation-triangle me-2"></i><?= e($msg_erreur) ?></div>
    <?php endif; ?>

    <!-- Onglets formulaires principaux -->
    <ul class="nav nav-pills mb-4 gap-2" id="partenairesTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link rounded-pill px-4 <?= $active_tab === 'partenariat' ? 'active bg-info text-dark fw-bold' : 'btn-glass text-light' ?>" id="btn-tab-partenariat" data-bs-toggle="pill" data-bs-target="#pane-partenariat" type="button" role="tab">
                <i class="fas fa-handshake me-2"></i>Proposer un partenariat
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link rounded-pill px-4 <?= $active_tab === 'club' ? 'active bg-info text-dark fw-bold' : 'btn-glass text-light' ?>" id="btn-tab-club" data-bs-toggle="pill" data-bs-target="#pane-club" type="button" role="tab">
                <i class="fas fa-school me-2"></i>Inscrire un club scientifique
            </button>
        </li>
    </ul>

    <div class="tab-content mb-5">
        <!-- 1. Formulaire Proposer un Partenariat -->
        <div class="tab-pane fade <?= $active_tab === 'partenariat' ? 'show active' : '' ?>" id="pane-partenariat" role="tabpanel">
            <div class="row g-4">
                <div class="col-lg-4">
                    <div class="card-glass p-4 h-100 d-flex flex-column">
                        <div class="mb-3 text-accent"><i class="fas fa-handshake fa-2x"></i></div>
                        <h2 class="h4 text-white fw-bold mb-3">Pourquoi collaborer avec le CSLMDB ?</h2>
                        <p class="text-secondary small mb-4">
                            Le Club Scientifique du Lycée Maba Diakhou Ba accompagne des élèves passionnés par les sciences expérimentales, l'informatique et l'ingénierie à Nioro du Rip.
                        </p>
                        <ul class="list-unstyled small text-light d-flex flex-column gap-3 mb-0">
                            <li class="d-flex align-items-start gap-2">
                                <i class="fas fa-microscope text-accent mt-1"></i>
                                <span><strong>Équipement &amp; Laboratoires :</strong> dotation en kits Arduino, matériel de physique-chimie, robotique ou ouvrages scientifiques.</span>
                            </li>
                            <li class="d-flex align-items-start gap-2">
                                <i class="fas fa-chalkboard-teacher text-accent mt-1"></i>
                                <span><strong>Ateliers &amp; Mentorat :</strong> interventions de professionnels, conférences d'orientation et encadrement technique.</span>
                            </li>
                            <li class="d-flex align-items-start gap-2">
                                <i class="fas fa-award text-accent mt-1"></i>
                                <span><strong>Soutien aux JDAS &amp; Projets :</strong> parrainage des journées scientifiques, bourses d'innovation et visites d'entreprises.</span>
                            </li>
                        </ul>
                    </div>
                </div>

                <div class="col-lg-8">
                    <div class="card-glass p-4 p-md-5 h-100">
                        <h2 class="h4 text-white fw-bold mb-1"><i class="fas fa-paper-plane text-accent me-2"></i>Formulaire de demande de partenariat</h2>
                        <p class="text-secondary small mb-4">Tous les champs marqués d'un astérisque (*) sont obligatoires.</p>

                        <form method="POST" action="partenaires.php">
                            <?= cslmdb_csrf_input() ?>
                            <input type="hidden" name="action" value="demande_partenariat">
                            <div style="position:absolute;left:-9999px;" aria-hidden="true">
                                <input type="text" name="website" tabindex="-1" autocomplete="off">
                            </div>

                            <div class="row g-3">
                                <div class="col-md-7">
                                    <label for="part_org" class="form-label text-accent small text-uppercase fw-bold">Organisation / Structure *</label>
                                    <input type="text" id="part_org" name="organisation" required class="form-control form-control-glass" value="<?= e($form_part['organisation']) ?>" placeholder="Ex: Université, Entreprise, Commune, ONG...">
                                </div>
                                <div class="col-md-5">
                                    <label for="part_type" class="form-label text-accent small text-uppercase fw-bold">Type d'acteur *</label>
                                    <select id="part_type" name="type_partenaire" class="form-select form-control-glass">
                                        <option value="institution" <?= $form_part['type_partenaire'] === 'institution' ? 'selected' : '' ?>>Institution / Service de l'État</option>
                                        <option value="universite" <?= $form_part['type_partenaire'] === 'universite' ? 'selected' : '' ?>>Université / École d'ingénieurs</option>
                                        <option value="collectivite" <?= $form_part['type_partenaire'] === 'collectivite' ? 'selected' : '' ?>>Collectivité territoriale</option>
                                        <option value="ong" <?= $form_part['type_partenaire'] === 'ong' ? 'selected' : '' ?>>ONG / Association</option>
                                        <option value="entreprise" <?= $form_part['type_partenaire'] === 'entreprise' ? 'selected' : '' ?>>Entreprise / Partenaire Tech</option>
                                    </select>
                                </div>

                                <div class="col-md-6">
                                    <label for="part_nom" class="form-label text-accent small text-uppercase fw-bold">Nom &amp; fonction du référent *</label>
                                    <input type="text" id="part_nom" name="nom_contact" required class="form-control form-control-glass" value="<?= e($form_part['nom_contact']) ?>" placeholder="Ex: Prénom Nom — Directeur RSE">
                                </div>
                                <div class="col-md-6">
                                    <label for="part_email" class="form-label text-accent small text-uppercase fw-bold">Adresse e-mail professionnelle *</label>
                                    <input type="email" id="part_email" name="email_contact" required class="form-control form-control-glass" value="<?= e($form_part['email_contact']) ?>" placeholder="contact@organisation.sn">
                                </div>

                                <div class="col-md-5">
                                    <label for="part_tel" class="form-label text-accent small text-uppercase fw-bold">Téléphone / WhatsApp</label>
                                    <input type="text" id="part_tel" name="telephone_contact" class="form-control form-control-glass" value="<?= e($form_part['telephone_contact']) ?>" placeholder="+221 7X XXX XX XX">
                                </div>
                                <div class="col-md-7">
                                    <label for="part_objet" class="form-label text-accent small text-uppercase fw-bold">Objet du partenariat *</label>
                                    <input type="text" id="part_objet" name="objet" required class="form-control form-control-glass" value="<?= e($form_part['objet']) ?>" placeholder="Ex: Don de matériel, atelier IA, parrainage JDAS...">
                                </div>

                                <div class="col-12">
                                    <label for="part_msg" class="form-label text-accent small text-uppercase fw-bold">Description de la collaboration envisagée *</label>
                                    <textarea id="part_msg" name="message" rows="4" required minlength="15" class="form-control form-control-glass" placeholder="Présentez votre structure, les objectifs de la collaboration, la période souhaitée et les modalités d'accompagnement..."><?= e($form_part['message']) ?></textarea>
                                </div>

                                <div class="col-12 pt-2 d-flex flex-wrap justify-content-between align-items-center gap-3">
                                    <small class="text-secondary"><i class="fas fa-shield-alt text-accent me-1"></i>Vos coordonnées restent strictement confidentielles pour la coordination.</small>
                                    <button type="submit" class="btn btn-accent rounded-pill px-4 py-2 fw-bold">
                                        <i class="fas fa-paper-plane me-2"></i>Envoyer la proposition
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <!-- 2. Formulaire Inscrire un club scientifique -->
        <div class="tab-pane fade <?= $active_tab === 'club' ? 'show active' : '' ?>" id="pane-club" role="tabpanel">
            <div class="card-glass p-4 p-md-5">
                <div class="mb-4">
                    <h2 class="h4 text-white fw-bold mb-1"><i class="fas fa-school text-info me-2"></i>Rejoindre le Réseau des Clubs Scientifiques du Sénégal</h2>
                    <p class="text-secondary small mb-0">Les clubs scolaires, associations et clubs universitaires sont publiés après validation par l'administration.</p>
                </div>

                <form method="POST" action="partenaires.php?tab=club">
                    <?= cslmdb_csrf_input() ?>
                    <input type="hidden" name="action" value="inscrire_club">
                    <div style="position:absolute;left:-9999px;" aria-hidden="true">
                        <input type="text" name="website" tabindex="-1" autocomplete="off">
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="club_nom" class="form-label text-accent small text-uppercase fw-bold">Nom du club scientifique *</label>
                            <input type="text" id="club_nom" name="nom_club" required class="form-control form-control-glass" value="<?= e($form_club['nom_club']) ?>" placeholder="Ex: Club Scientifique du Lycée...">
                        </div>
                        <div class="col-md-6">
                            <label for="club_etab" class="form-label text-accent small text-uppercase fw-bold">Établissement / Structure *</label>
                            <input type="text" id="club_etab" name="etablissement" required class="form-control form-control-glass" value="<?= e($form_club['etablissement']) ?>" placeholder="Lycée, CEM ou Université">
                        </div>

                        <div class="col-md-4">
                            <label for="club_region" class="form-label text-accent small text-uppercase fw-bold">Région *</label>
                            <select id="club_region" name="region" class="form-select form-control-glass">
                                <?php foreach ($regions as $reg): ?>
                                    <option value="<?= e($reg) ?>" <?= $form_club['region'] === $reg ? 'selected' : '' ?>><?= e($reg) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="club_commune" class="form-label text-accent small text-uppercase fw-bold">Commune / Ville</label>
                            <input type="text" id="club_commune" name="commune" class="form-control form-control-glass" value="<?= e($form_club['commune']) ?>" placeholder="Ex: Nioro du Rip, Kaolack...">
                        </div>
                        <div class="col-md-4">
                            <label for="club_type" class="form-label text-accent small text-uppercase fw-bold">Type de structure</label>
                            <select id="club_type" name="type_structure" class="form-select form-control-glass">
                                <option value="club_lycee" <?= $form_club['type_structure'] === 'club_lycee' ? 'selected' : '' ?>>Club de Lycée</option>
                                <option value="club_cem" <?= $form_club['type_structure'] === 'club_cem' ? 'selected' : '' ?>>Club de CEM</option>
                                <option value="universite" <?= $form_club['type_structure'] === 'universite' ? 'selected' : '' ?>>Club Universitaire</option>
                                <option value="association" <?= $form_club['type_structure'] === 'association' ? 'selected' : '' ?>>Association de jeunes</option>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label for="club_ref" class="form-label text-accent small text-uppercase fw-bold">Nom du référent</label>
                            <input type="text" id="club_ref" name="referent_nom" class="form-control form-control-glass" value="<?= e($form_club['referent_nom']) ?>" placeholder="Président ou encadreur">
                        </div>
                        <div class="col-md-4">
                            <label for="club_email" class="form-label text-accent small text-uppercase fw-bold">E-mail officiel *</label>
                            <input type="email" id="club_email" name="contact_email" required class="form-control form-control-glass" value="<?= e($form_club['contact_email']) ?>" placeholder="club@exemple.sn">
                        </div>
                        <div class="col-md-4">
                            <label for="club_web" class="form-label text-accent small text-uppercase fw-bold">Site / Page web (optionnel)</label>
                            <input type="url" id="club_web" name="site_web" class="form-control form-control-glass" value="<?= e($form_club['site_web']) ?>" placeholder="https://...">
                        </div>

                        <div class="col-12">
                            <label for="club_dom" class="form-label text-accent small text-uppercase fw-bold">Axes scientifiques principaux</label>
                            <input type="text" id="club_dom" name="domaine_principal" class="form-control form-control-glass" value="<?= e($form_club['domaine_principal']) ?>" placeholder="Ex: Mathématiques, Robotique, Physique-Chimie, SVT, IA...">
                        </div>
                        <div class="col-12">
                            <label for="club_desc" class="form-label text-accent small text-uppercase fw-bold">Présentation du club et de ses activités</label>
                            <textarea id="club_desc" name="description" rows="3" class="form-control form-control-glass" placeholder="Décrivez brièvement vos projets, effectifs et souhaits de collaboration inter-clubs..."><?= e($form_club['description']) ?></textarea>
                        </div>

                        <div class="col-12 text-end pt-2">
                            <button type="submit" class="btn btn-info text-dark rounded-pill px-4 py-2 fw-bold">
                                <i class="fas fa-check-circle me-2"></i>Soumettre le club pour validation
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Annuaire public des partenaires & clubs validés -->
    <div class="mb-3">
        <h2 class="h4 text-white fw-bold mb-3"><i class="fas fa-globe-africa text-accent me-2"></i>Clubs &amp; Partenaires validés du réseau</h2>
        <div class="d-flex flex-wrap gap-2 mb-4">
            <a href="partenaires.php" class="btn btn-sm <?= $filtre_reg === '' ? 'btn-info text-dark fw-semibold' : 'btn-outline-light' ?>">Toutes les régions</a>
            <?php foreach ($regions as $reg): ?>
                <a href="partenaires.php?region=<?= rawurlencode($reg) ?>" class="btn btn-sm <?= $filtre_reg === $reg ? 'btn-info text-dark fw-semibold' : 'btn-outline-light' ?>"><?= e($reg) ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if (empty($clubs_valides)): ?>
        <div class="card-glass text-center p-5">
            <i class="fas fa-handshake fa-3x text-info opacity-50 mb-3"></i>
            <h3 class="h5 text-white">Aucun partenaire validé affiché pour cette sélection</h3>
            <p class="text-secondary mb-0">Par transparence, seuls les partenaires et clubs officiellement validés par le CSLMDB apparaissent ici.</p>
        </div>
    <?php else: ?>
        <div class="row g-4">
            <?php foreach ($clubs_valides as $cl): ?>
                <div class="col-md-6 col-lg-4">
                    <div class="card card-glass h-100">
                        <div class="card-body p-4 d-flex flex-column">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="badge bg-info bg-opacity-10 text-info"><?= e($cl['region']) ?><?= $cl['commune'] ? ' · ' . e($cl['commune']) : '' ?></span>
                                <span class="badge bg-secondary"><?= e(str_replace('_', ' ', ucfirst($cl['type_structure']))) ?></span>
                            </div>
                            <h3 class="h5 text-white fw-bold mb-1"><?= e($cl['nom_club']) ?></h3>
                            <div class="small text-info mb-2"><?= e($cl['etablissement']) ?></div>
                            <?php if (!empty($cl['description'])): ?>
                                <p class="small text-secondary flex-grow-1"><?= nl2br(e($cl['description'])) ?></p>
                            <?php endif; ?>
                            <div class="small text-light opacity-75 mt-2">
                                <?php if (!empty($cl['domaine_principal'])): ?><div>Domaine : <?= e($cl['domaine_principal']) ?></div><?php endif; ?>
                                <?php if (!empty($cl['referent_nom'])): ?><div>Référent : <?= e($cl['referent_nom']) ?></div><?php endif; ?>
                            </div>
                            <?php if (!empty($cl['site_web'])): ?>
                                <a href="<?= e($cl['site_web']) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info mt-3">Site / Page officielle</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
