<?php
/**
 * Réseau National & Partenariats — CSLMDB Horizon 2030 (Étape 6)
 * - Liste publique des clubs partenaires & institutions validés (sans données sensibles)
 * - Inscription d'un club scientifique + demande de partenariat (validation admin requise)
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $msg_erreur = "Requête invalide (CSRF).";
    } elseif (!($rl = cslmdb_rate_limit_check($mysqli, 'partenaire_form', '', 5, 1800))['ok']) {
        $msg_erreur = "Trop de demandes soumises récemment. Merci de réessayer plus tard.";
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'inscrire_club') {
            $nom_club = trim((string)($_POST['nom_club'] ?? ''));
            $etab = trim((string)($_POST['etablissement'] ?? ''));
            $reg = in_array($_POST['region'] ?? '', $regions, true) ? $_POST['region'] : 'Kaolack';
            $comm = trim((string)($_POST['commune'] ?? ''));
            $type_s = in_array($_POST['type_structure'] ?? '', ['club_lycee', 'club_cem', 'association', 'universite'], true) ? $_POST['type_structure'] : 'club_lycee';
            $dom = trim((string)($_POST['domaine_principal'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            $ref = trim((string)($_POST['referent_nom'] ?? ''));
            $email = trim((string)($_POST['contact_email'] ?? ''));
            $web = trim((string)($_POST['site_web'] ?? ''));
            if ($web !== '' && !preg_match('#^https?://#i', $web)) $web = '';

            if ($nom_club === '' || $etab === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $msg_erreur = "Veuillez remplir le nom du club, l'établissement et un e-mail de contact valide.";
            } else {
                $st = $mysqli->prepare("INSERT INTO clubs_partenaires (nom_club, etablissement, region, commune, type_structure, domaine_principal, description, referent_nom, contact_email, site_web, statut_validation, est_reseau_jeunes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'en_attente', 1)");
                $st->bind_param('ssssssssss', $nom_club, $etab, $reg, $comm, $type_s, $dom, $desc, $ref, $email, $web);
                $st->execute();
                $st->close();
                cslmdb_notifier_admins_par_permission($mysqli, 'partenaires', 'partenaires', 'Nouveau club candidat', "Le club « $nom_club » ($reg) demande à rejoindre le réseau.", 'admin/gestion-partenaires.php');
                $msg_succes = "Votre club a été enregistré et sera publié après validation par l'administration du CSLMDB.";
            }
        } elseif ($action === 'demande_partenariat') {
            $org = trim((string)($_POST['organisation'] ?? ''));
            $type_p = in_array($_POST['type_partenaire'] ?? '', ['institution', 'universite', 'ong', 'entreprise', 'collectivite'], true) ? $_POST['type_partenaire'] : 'institution';
            $nom_c = trim((string)($_POST['nom_contact'] ?? ''));
            $email_c = trim((string)($_POST['email_contact'] ?? ''));
            $tel_c = trim((string)($_POST['telephone_contact'] ?? ''));
            $objet = trim((string)($_POST['objet'] ?? ''));
            $msg = trim((string)($_POST['message'] ?? ''));

            if ($org === '' || $nom_c === '' || !filter_var($email_c, FILTER_VALIDATE_EMAIL) || $objet === '' || $msg === '') {
                $msg_erreur = "Tous les champs obligatoires (dont un e-mail valide) doivent être complétés.";
            } else {
                $st = $mysqli->prepare("INSERT INTO partenariats_demandes (organisation, type_partenaire, nom_contact, email_contact, telephone_contact, objet, message) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $st->bind_param('sssssss', $org, $type_p, $nom_c, $email_c, $tel_c, $objet, $msg);
                $st->execute();
                $st->close();
                cslmdb_notifier_admins_par_permission($mysqli, 'partenaires', 'partenaires', 'Demande de partenariat', "Nouvelle proposition de partenariat de « $org » : $objet.", 'admin/gestion-partenaires.php');
                $msg_succes = "Votre proposition de partenariat a bien été transmise à la coordination du CSLMDB.";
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

<div class="container py-5">
    <div class="row align-items-center mb-4 g-3">
        <div class="col-lg-8">
            <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-3 py-2 mb-2">
                <i class="fas fa-network-wired me-2"></i>Réseau National Horizon 2030
            </span>
            <h1 class="display-6 fw-bold text-white mb-2">Clubs Scientifiques Partenaires &amp; Institutions</h1>
            <p class="text-secondary mb-0">
                Depuis Nioro du Rip, fédérer les clubs scientifiques scolaires du Sénégal et collaborer avec les établissements, collectivités et acteurs de l'innovation.
            </p>
        </div>
        <div class="col-lg-4 text-lg-end">
            <a href="impact.php" class="btn btn-outline-info"><i class="fas fa-chart-line me-2"></i>Observatoire Impact</a>
        </div>
    </div>

    <?php if ($msg_succes): ?><div class="alert alert-success border-0 mb-4"><?= e($msg_succes) ?></div><?php endif; ?>
    <?php if ($msg_erreur): ?><div class="alert alert-danger border-0 mb-4"><?= e($msg_erreur) ?></div><?php endif; ?>

    <!-- Filtre région -->
    <div class="d-flex flex-wrap gap-2 mb-4">
        <a href="partenaires.php" class="btn btn-sm <?= $filtre_reg === '' ? 'btn-info text-dark fw-semibold' : 'btn-outline-light' ?>">Toutes les régions</a>
        <?php foreach ($regions as $reg): ?>
            <a href="partenaires.php?region=<?= rawurlencode($reg) ?>" class="btn btn-sm <?= $filtre_reg === $reg ? 'btn-info text-dark fw-semibold' : 'btn-outline-light' ?>"><?= e($reg) ?></a>
        <?php endforeach; ?>
    </div>

    <?php if (empty($clubs_valides)): ?>
        <div class="card card-glass text-center p-5 mb-5">
            <i class="fas fa-handshake fa-3x text-info opacity-50 mb-3"></i>
            <h2 class="h5 text-white">Aucun partenaire validé affiché pour cette sélection</h2>
            <p class="text-secondary mb-0">Par transparence, seuls les partenaires et clubs officiellement validés par le CSLMDB apparaissent ici.</p>
        </div>
    <?php else: ?>
        <div class="row g-4 mb-5">
            <?php foreach ($clubs_valides as $cl): ?>
                <div class="col-md-6 col-lg-4">
                    <div class="card card-glass h-100">
                        <div class="card-body p-4 d-flex flex-column">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="badge bg-info bg-opacity-10 text-info"><?= e($cl['region']) ?><?= $cl['commune'] ? ' · ' . e($cl['commune']) : '' ?></span>
                                <span class="badge bg-secondary"><?= e(str_replace('_', ' ', ucfirst($cl['type_structure']))) ?></span>
                            </div>
                            <h2 class="h5 text-white fw-bold mb-1"><?= e($cl['nom_club']) ?></h2>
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

    <!-- Formulaires d'adhésion réseau / partenariat -->
    <div class="row g-4">
        <div class="col-lg-6">
            <div class="card card-glass h-100">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3"><i class="fas fa-school text-info me-2"></i>Rejoindre le Réseau des Clubs Scientifiques</h2>
                    <form method="POST">
                        <?= cslmdb_csrf_input() ?>
                        <input type="hidden" name="action" value="inscrire_club">
                        <div class="mb-2"><input type="text" name="nom_club" required class="form-control bg-dark text-white border-secondary" placeholder="Nom du club scientifique *"></div>
                        <div class="mb-2"><input type="text" name="etablissement" required class="form-control bg-dark text-white border-secondary" placeholder="Lycée / CEM / Université *"></div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <select name="region" class="form-select bg-dark text-white border-secondary">
                                    <?php foreach ($regions as $reg): ?><option value="<?= e($reg) ?>"><?= e($reg) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6"><input type="text" name="commune" class="form-control bg-dark text-white border-secondary" placeholder="Commune / Ville"></div>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6"><input type="text" name="referent_nom" class="form-control bg-dark text-white border-secondary" placeholder="Nom du référent"></div>
                            <div class="col-6"><input type="email" name="contact_email" required class="form-control bg-dark text-white border-secondary" placeholder="E-mail officiel *"></div>
                        </div>
                        <div class="mb-2"><input type="text" name="domaine_principal" class="form-control bg-dark text-white border-secondary" placeholder="Axes principaux (ex: Robotique, Maths, SVT)"></div>
                        <div class="mb-3"><textarea name="description" rows="2" class="form-control bg-dark text-white border-secondary" placeholder="Présentation rapide des activités..."></textarea></div>
                        <button type="submit" class="btn btn-info text-dark fw-bold w-100">Soumettre le club pour validation</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card card-glass h-100">
                <div class="card-body p-4">
                    <h2 class="h5 text-white fw-bold mb-3"><i class="fas fa-handshake text-warning me-2"></i>Proposer un Partenariat Institutionnel / Technique</h2>
                    <form method="POST">
                        <?= cslmdb_csrf_input() ?>
                        <input type="hidden" name="action" value="demande_partenariat">
                        <div class="row g-2 mb-2">
                            <div class="col-7"><input type="text" name="organisation" required class="form-control bg-dark text-white border-secondary" placeholder="Organisation / Entreprise / Collectivité *"></div>
                            <div class="col-5">
                                <select name="type_partenaire" class="form-select bg-dark text-white border-secondary">
                                    <option value="institution">Institution / État</option>
                                    <option value="universite">Université / École</option>
                                    <option value="collectivite">Collectivité locale</option>
                                    <option value="ong">ONG / Association</option>
                                    <option value="entreprise">Entreprise / Tech</option>
                                </select>
                            </div>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6"><input type="text" name="nom_contact" required class="form-control bg-dark text-white border-secondary" placeholder="Votre nom complet *"></div>
                            <div class="col-6"><input type="email" name="email_contact" required class="form-control bg-dark text-white border-secondary" placeholder="Votre e-mail *"></div>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-5"><input type="text" name="telephone_contact" class="form-control bg-dark text-white border-secondary" placeholder="Téléphone"></div>
                            <div class="col-7"><input type="text" name="objet" required class="form-control bg-dark text-white border-secondary" placeholder="Objet du partenariat *"></div>
                        </div>
                        <div class="mb-3"><textarea name="message" rows="3" required class="form-control bg-dark text-white border-secondary" placeholder="Détaillez la collaboration envisagée (équipement, formation, défi terrain, mécénat)..."></textarea></div>
                        <button type="submit" class="btn btn-warning text-dark fw-bold w-100">Envoyer la proposition</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
