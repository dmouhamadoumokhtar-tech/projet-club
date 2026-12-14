<?php
/**
 * Info-LMDB — Portail public d'information du Lycée Maba Diakhou Ba
 * Opéré par le Laboratoire Numérique du Club Scientifique (CSLMDB).
 * Accessible librement sans compte sur mobile et ordinateur, avec cache connexion faible.
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_info_lmdb($mysqli);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Endpoint JSON léger pour mise en cache locale sur téléphone (connexion faible)
if (isset($_GET['ajax_public_feed'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    $fluxJson = cslmdb_info_lmdb_charger_flux_public($mysqli, [
        'categorie' => $_GET['categorie'] ?? '',
        'niveau'    => $_GET['niveau'] ?? '',
        'classe'    => $_GET['classe'] ?? '',
        'club_id'   => $_GET['club_id'] ?? 0,
        'q'         => $_GET['q'] ?? '',
    ], 40);
    echo json_encode($fluxJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$classesListe = cslmdb_info_lmdb_classes_actives($mysqli);
$clubsListe   = cslmdb_info_lmdb_clubs_actifs($mysqli);
$categories   = cslmdb_info_lmdb_categories();
$niveaux      = cslmdb_info_lmdb_niveaux();

$msgFeedback = '';
$typeFeedback = 'info';

// 1. Confirmation d'abonnement e-mail via lien reçu
if (!empty($_GET['confirm_token'])) {
    $tok = trim((string) $_GET['confirm_token']);
    try {
        $st = $mysqli->prepare("SELECT id, classe_nom, statut FROM info_lmdb_abonnes WHERE confirm_token = ? LIMIT 1");
        if ($st) {
            $st->bind_param('s', $tok);
            $st->execute();
            $sub = $st->get_result()->fetch_assoc();
            $st->close();
            if ($sub) {
                $stU = $mysqli->prepare("UPDATE info_lmdb_abonnes SET statut = 'confirme', confirmed_at = COALESCE(confirmed_at, NOW()) WHERE id = ?");
                $sid = (int) $sub['id'];
                $stU->bind_param('i', $sid);
                $stU->execute();
                $stU->close();
                $msgFeedback = "Votre inscription aux alertes Info-LMDB pour la classe <strong>" . e($sub['classe_nom']) . "</strong> est confirmée !";
                $typeFeedback = 'success';
            } else {
                $msgFeedback = "Ce lien de confirmation est invalide ou a expiré.";
                $typeFeedback = 'warning';
            }
        }
    } catch (Throwable $e) {
        $msgFeedback = "Impossible de confirmer l'inscription pour le moment.";
        $typeFeedback = 'danger';
    }
}

// 2. Désinscription en un clic via lien présent dans les e-mails
if (!empty($_GET['unsub_token'])) {
    $utok = trim((string) $_GET['unsub_token']);
    try {
        $st = $mysqli->prepare("SELECT id, classe_nom FROM info_lmdb_abonnes WHERE unsub_token = ? LIMIT 1");
        if ($st) {
            $st->bind_param('s', $utok);
            $st->execute();
            $sub = $st->get_result()->fetch_assoc();
            $st->close();
            if ($sub) {
                $stU = $mysqli->prepare("UPDATE info_lmdb_abonnes SET statut = 'desinscrit' WHERE id = ?");
                $sid = (int) $sub['id'];
                $stU->bind_param('i', $sid);
                $stU->execute();
                $stU->close();
                $msgFeedback = "Vous êtes bien désinscrit(e) des notifications e-mail Info-LMDB (classe " . e($sub['classe_nom']) . "). Vous pouvez toujours consulter le portail librement.";
                $typeFeedback = 'info';
            } else {
                $msgFeedback = "Lien de désinscription introuvable.";
                $typeFeedback = 'warning';
            }
        }
    } catch (Throwable $e) {
        $msgFeedback = "Erreur lors de la désinscription.";
        $typeFeedback = 'danger';
    }
}

// 3. Inscription volontaire aux notifications e-mail
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_info_lmdb']) && $_POST['action_info_lmdb'] === 'subscribe_email') {
    $subEmail = strtolower(trim((string) ($_POST['email_abonne'] ?? '')));
    $subClasse = trim((string) ($_POST['classe_abonne'] ?? ''));
    $consentOk = isset($_POST['consentement_abonne']);

    $nomsClassesValides = array_column($classesListe, 'nom');

    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $msgFeedback = "Jeton de sécurité expiré. Veuillez recharger la page et réessayer.";
        $typeFeedback = 'danger';
    } elseif (!($rl = cslmdb_rate_limit_check($mysqli, 'info_lmdb_sub', '', 6, 1800))['ok']) {
        $msgFeedback = "Trop de demandes depuis cette connexion. Veuillez patienter " . (int) ceil($rl['retry_after'] / 60) . " minute(s).";
        $typeFeedback = 'warning';
    } elseif ($subEmail === '' || filter_var($subEmail, FILTER_VALIDATE_EMAIL) === false) {
        $msgFeedback = "Veuillez saisir une adresse e-mail valide.";
        $typeFeedback = 'danger';
    } elseif (!in_array($subClasse, $nomsClassesValides, true)) {
        $msgFeedback = "Veuillez sélectionner votre classe dans la liste officielle.";
        $typeFeedback = 'danger';
    } elseif (!$consentOk) {
        $msgFeedback = "Veuillez cocher la case d'accord pour recevoir les annonces Info-LMDB.";
        $typeFeedback = 'warning';
    } else {
        $catsChoisies = $_POST['categories_abonne'] ?? [];
        $catsValides = [];
        if (is_array($catsChoisies)) {
            foreach ($catsChoisies as $ck) {
                $ck = trim((string) $ck);
                if (isset($categories[$ck])) {
                    $catsValides[] = $ck;
                }
            }
        }
        $catPrefStr = empty($catsValides) ? 'toutes' : implode(',', $catsValides);
        $confirmToken = bin2hex(random_bytes(24));
        $unsubToken = bin2hex(random_bytes(24));

        try {
            $stEx = $mysqli->prepare("SELECT id, unsub_token FROM info_lmdb_abonnes WHERE email = ? LIMIT 1");
            $stEx->bind_param('s', $subEmail);
            $stEx->execute();
            $exRow = $stEx->get_result()->fetch_assoc();
            $stEx->close();

            if ($exRow) {
                $exId = (int) $exRow['id'];
                $stUp = $mysqli->prepare("UPDATE info_lmdb_abonnes SET classe_nom = ?, categories_pref = ?, statut = 'en_attente', confirm_token = ?, unsub_token = ?, confirmed_at = NULL WHERE id = ?");
                $stUp->bind_param('ssssi', $subClasse, $catPrefStr, $confirmToken, $unsubToken, $exId);
                $stUp->execute();
                $stUp->close();
            } else {
                $stIn = $mysqli->prepare("INSERT INTO info_lmdb_abonnes (email, classe_nom, categories_pref, statut, confirm_token, unsub_token) VALUES (?, ?, ?, 'en_attente', ?, ?)");
                $stIn->bind_param('sssss', $subEmail, $subClasse, $catPrefStr, $confirmToken, $unsubToken);
                $stIn->execute();
                $stIn->close();
            }

            $env = cslmdb_info_lmdb_envoyer_confirmation_abonne($subEmail, $subClasse, $confirmToken);
            if (!empty($env['ok'])) {
                $msgFeedback = "Un e-mail de confirmation vient d'être envoyé à <strong>" . e($subEmail) . "</strong>. Cliquez sur le lien reçu pour activer vos alertes pour la classe <strong>" . e($subClasse) . "</strong>.";
                $typeFeedback = 'success';
            } else {
                $msgFeedback = "Votre demande a été enregistrée, mais l'envoi de l'e-mail de confirmation n'a pas abouti (" . e($env['error']) . "). Le portail reste consultable librement à tout moment.";
                $typeFeedback = 'warning';
            }
        } catch (Throwable $e) {
            error_log('CSLMDB info_lmdb sub error: ' . $e->getMessage());
            $msgFeedback = "Erreur technique lors de l'enregistrement de votre inscription.";
            $typeFeedback = 'danger';
        }
    }
}

$filtres = [
    'categorie' => trim((string) ($_GET['categorie'] ?? '')),
    'niveau'    => trim((string) ($_GET['niveau'] ?? '')),
    'classe'    => trim((string) ($_GET['classe'] ?? '')),
    'club_id'   => (int) ($_GET['club_id'] ?? 0),
    'q'         => trim((string) ($_GET['q'] ?? '')),
];
$annonceFocusId = (int) ($_GET['annonce'] ?? 0);

$flux = cslmdb_info_lmdb_charger_flux_public($mysqli, $filtres, 50);
$alertesUrgentes = $flux['alertes'];
$annoncesActives = $flux['annonces'];
$emploisTemps    = $flux['emplois'];

if ($filtres['classe'] !== '') {
    $emploisFiltres = array_values(array_filter($emploisTemps, function ($emp) use ($filtres) {
        return strcasecmp((string) $emp['classe_nom'], $filtres['classe']) === 0;
    }));
} else {
    $emploisFiltres = $emploisTemps;
}

$baseUrl = cslmdb_base_url();
$titre_page = "Info-LMDB — Portail officiel du Lycée Maba Diakhou Ba";
require_once 'includes/header.php';
?>

<div class="container py-4">
    <!-- En-tête mobile-first Info-LMDB -->
    <div class="card-glass p-4 p-md-5 mb-4" style="border: 1px solid rgba(100, 255, 218, 0.25);">
        <div class="row align-items-center g-4">
            <div class="col-lg-8">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <span class="badge bg-info text-dark fw-bold"><i class="fas fa-school me-1"></i>LYCÉE MABA DIAKHOU BA</span>
                    <span class="badge bg-dark border border-info text-accent">Laboratoire Numérique du CSLMDB</span>
                    <span class="badge bg-success bg-opacity-25 text-success border border-success border-opacity-25" id="infoLmdbSyncStatus">
                        <i class="fas fa-wifi me-1"></i>En direct • Accès libre sans compte
                    </span>
                </div>
                <h1 class="h2 text-white fw-bold mb-2">Info-LMDB : Portail d'information scolaire</h1>
                <p class="text-secondary mb-0">
                    Alertes urgentes, notes de service, examens, emplois du temps par classe et activités de tous les clubs du lycée. Léger, optimisé pour smartphone et synchronisé avec l'écran du hall.
                </p>
            </div>
            <div class="col-lg-4 d-flex flex-wrap gap-2 justify-content-lg-end">
                <a href="#abonnement-email" class="btn btn-accent rounded-pill px-3">
                    <i class="fas fa-envelope-open-text me-1"></i>Recevoir par e-mail
                </a>
                <a href="info-lmdb-ecran.php" class="btn btn-glass rounded-pill px-3">
                    <i class="fas fa-tv me-1"></i>Écran du Hall
                </a>
                <a href="info-lmdb-projet.php" class="btn btn-outline-info rounded-pill px-3">
                    <i class="fas fa-file-alt me-1"></i>Dossier Direction
                </a>
                <?php if (estAdmin() && cslmdb_a_permission('info_lmdb')): ?>
                    <a href="admin/gestion-info-lmdb.php" class="btn btn-warning text-dark fw-semibold rounded-pill px-3">
                        <i class="fas fa-cog me-1"></i>Publier / Gérer
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($msgFeedback !== ''): ?>
        <div class="alert alert-<?php echo e($typeFeedback); ?> glass-alert alert-dismissible fade show mb-4" role="alert">
            <div><i class="fas fa-info-circle me-2"></i><?php echo $msgFeedback; ?></div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fermer"></button>
        </div>
    <?php endif; ?>

    <!-- Bandeau cache hors-ligne / connexion faible (piloté par JS) -->
    <div id="infoLmdbOfflineBanner" class="alert alert-warning glass-alert d-none mb-4">
        <i class="fas fa-signal me-2"></i>
        <strong>Mode connexion faible :</strong> affichage des dernières informations enregistrées sur votre téléphone (<span id="infoLmdbCacheTime">—</span>).
    </div>

    <!-- 1. Alertes urgentes actives -->
    <?php if (!empty($alertesUrgentes)): ?>
        <section class="mb-4" id="alertes-urgentes">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <h2 class="h5 text-danger fw-bold mb-0">
                    <i class="fas fa-exclamation-triangle me-2"></i>Alertes urgentes en cours (<?php echo count($alertesUrgentes); ?>)
                </h2>
            </div>
            <div class="row g-3">
                <?php foreach ($alertesUrgentes as $al):
                    $cibleLbl = ($al['portee'] === 'niveau' && !empty($al['niveau_cible']))
                        ? 'Niveau : ' . $al['niveau_cible']
                        : (($al['portee'] === 'classes' && !empty($al['classes_cibles']))
                            ? 'Classes : ' . trim(str_replace(',', ', ', trim((string) $al['classes_cibles'], ',')))
                            : 'Tout le lycée');
                    $waText = "⚠️ [Info-LMDB URGENT] " . $al['titre'] . "\n" . $cibleLbl . "\n" . tronquerTexte($al['contenu'], 180) . "\n" . $baseUrl . "/info-lmdb.php?annonce=" . (int) $al['id'];
                ?>
                    <div class="col-md-6">
                        <div class="card-glass p-4 h-100" style="border-left: 4px solid #ef4444; background: rgba(127, 29, 29, 0.22);">
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-2 flex-wrap">
                                <span class="badge bg-danger"><i class="fas fa-bolt me-1"></i>URGENT</span>
                                <span class="badge bg-dark border border-danger text-light"><?php echo e($cibleLbl); ?></span>
                                <?php if (!empty($al['expire_at'])): ?>
                                    <span class="small text-warning"><i class="fas fa-hourglass-half me-1"></i>Expire : <?php echo date('d/m à H\hi', strtotime($al['expire_at'])); ?></span>
                                <?php endif; ?>
                            </div>
                            <h3 class="h5 text-white fw-bold mb-2"><?php echo e($al['titre']); ?></h3>
                            <p class="text-light small mb-3"><?php echo nl2br(e($al['contenu'])); ?></p>
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-auto pt-2 border-top border-secondary border-opacity-25">
                                <span class="small text-muted">
                                    <i class="fas fa-user-shield me-1"></i><?php echo e($al['auteur_nom']); ?> (<?php echo e($al['auteur_role']); ?>)
                                </span>
                                <a href="https://wa.me/?text=<?php echo rawurlencode($waText); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-success rounded-pill">
                                    <i class="fab fa-whatsapp me-1"></i>Partager
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <!-- 2. Barre de filtres mobile-first -->
    <div class="card-glass p-3 p-md-4 mb-4">
        <form method="get" action="info-lmdb.php" class="row g-2 g-md-3 align-items-end">
            <div class="col-12 col-md-4">
                <label class="form-label text-accent small fw-bold mb-1">Rechercher</label>
                <input type="text" name="q" class="form-control form-control-glass" value="<?php echo e($filtres['q']); ?>" placeholder="Examen, devoir, note, club...">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label text-accent small fw-bold mb-1">Catégorie</label>
                <select name="categorie" class="form-select form-control-glass">
                    <option value="">Toutes</option>
                    <?php foreach ($categories as $ck => $cm): ?>
                        <option value="<?php echo e($ck); ?>" <?php echo $filtres['categorie'] === $ck ? 'selected' : ''; ?>><?php echo e($cm['label']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label text-accent small fw-bold mb-1">Niveau</label>
                <select name="niveau" class="form-select form-control-glass">
                    <option value="">Tous</option>
                    <?php foreach ($niveaux as $nv): ?>
                        <option value="<?php echo e($nv); ?>" <?php echo $filtres['niveau'] === $nv ? 'selected' : ''; ?>><?php echo e($nv); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label text-accent small fw-bold mb-1">Classe</label>
                <select name="classe" class="form-select form-control-glass">
                    <option value="">Toutes</option>
                    <?php foreach ($classesListe as $cl): ?>
                        <option value="<?php echo e($cl['nom']); ?>" <?php echo $filtres['classe'] === $cl['nom'] ? 'selected' : ''; ?>><?php echo e($cl['nom']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-accent flex-grow-1"><i class="fas fa-filter me-1"></i>Filtrer</button>
                <?php if ($filtres['q'] !== '' || $filtres['categorie'] !== '' || $filtres['niveau'] !== '' || $filtres['classe'] !== '' || $filtres['club_id'] > 0): ?>
                    <a href="info-lmdb.php" class="btn btn-glass" title="Réinitialiser"><i class="fas fa-times"></i></a>
                <?php endif; ?>
            </div>
        </form>
        <?php if (!empty($clubsListe)): ?>
            <div class="d-flex flex-wrap align-items-center gap-2 mt-3 pt-2 border-top border-secondary border-opacity-25">
                <span class="small text-muted"><i class="fas fa-users me-1"></i>Clubs :</span>
                <a href="info-lmdb.php" class="badge rounded-pill text-decoration-none <?php echo $filtres['club_id'] === 0 ? 'bg-info text-dark' : 'bg-dark border border-secondary text-secondary'; ?>">Tous</a>
                <?php foreach ($clubsListe as $clb): ?>
                    <a href="info-lmdb.php?club_id=<?php echo (int) $clb['id']; ?>" class="badge rounded-pill text-decoration-none <?php echo $filtres['club_id'] === (int) $clb['id'] ? 'bg-info text-dark' : 'bg-dark border border-secondary text-light'; ?>">
                        <?php echo e($clb['nom']); ?>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- 3. Navigation par onglets : Annonces / Emplois du temps -->
    <ul class="nav nav-pills gap-2 mb-4" id="infoLmdbTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="btn btn-glass active rounded-pill px-4" id="tab-annonces-btn" data-bs-toggle="pill" data-bs-target="#pane-annonces" type="button" role="tab">
                <i class="fas fa-bullhorn text-accent me-2"></i>Annonces actives <span class="badge bg-info text-dark ms-1"><?php echo count($annoncesActives); ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="btn btn-glass rounded-pill px-4" id="tab-emplois-btn" data-bs-toggle="pill" data-bs-target="#pane-emplois" type="button" role="tab">
                <i class="fas fa-calendar-week text-accent me-2"></i>Emplois du temps <span class="badge bg-secondary ms-1"><?php echo count($emploisFiltres); ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content mb-5">
        <!-- Onglet Annonces -->
        <div class="tab-pane fade show active" id="pane-annonces" role="tabpanel">
            <div id="infoLmdbAnnoncesContainer">
                <?php if (empty($annoncesActives)): ?>
                    <div class="card-glass p-5 text-center text-secondary">
                        <i class="fas fa-bullhorn fa-3x text-accent mb-3 opacity-75"></i>
                        <h3 class="h5 text-white mb-2">Aucune annonce active pour ces critères</h3>
                        <p class="small mb-3">Les alertes urgentes, notes de service, examens et activités des clubs publiés par l'administration ou les clubs apparaîtront ici en temps réel.</p>
                        <?php if (estAdmin() && cslmdb_a_permission('info_lmdb')): ?>
                            <a href="admin/gestion-info-lmdb.php" class="btn btn-accent rounded-pill px-4">Publier une première annonce</a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="row row-cols-1 row-cols-md-2 g-4">
                        <?php foreach ($annoncesActives as $ann):
                            $catMeta = $categories[$ann['categorie']] ?? $categories['autre'];
                            $cibleStr = ($ann['portee'] === 'niveau' && !empty($ann['niveau_cible']))
                                ? 'Niveau ' . $ann['niveau_cible']
                                : (($ann['portee'] === 'classes' && !empty($ann['classes_cibles']))
                                    ? 'Classes : ' . trim(str_replace(',', ', ', trim((string) $ann['classes_cibles'], ',')))
                                    : 'Tout le lycée');
                            $pjUrl = !empty($ann['piece_jointe']) ? media_url('info_lmdb', $ann['piece_jointe'], '') : '';
                            $pjTaille = cslmdb_info_lmdb_formater_taille((int) ($ann['piece_jointe_taille'] ?? 0));
                            $waMsg = "📢 [Info-LMDB] " . $ann['titre'] . " (" . $cibleStr . ")\n" . tronquerTexte($ann['contenu'], 200) . "\n" . $baseUrl . "/info-lmdb.php?annonce=" . (int) $ann['id'];
                            $isFocus = ($annonceFocusId > 0 && $annonceFocusId === (int) $ann['id']);
                        ?>
                            <div class="col">
                                <article class="card-glass p-4 h-100 d-flex flex-column <?php echo $isFocus ? 'border border-info shadow-lg' : ''; ?>">
                                    <div class="d-flex flex-wrap gap-1 mb-2 align-items-center">
                                        <span class="badge bg-<?php echo e($catMeta['badge']); ?>">
                                            <i class="fas <?php echo e($catMeta['icon']); ?> me-1"></i><?php echo e($catMeta['label']); ?>
                                        </span>
                                        <span class="badge bg-dark border border-info text-info"><?php echo e($cibleStr); ?></span>
                                        <?php if (!empty($ann['club_nom'])): ?>
                                            <span class="badge bg-success bg-opacity-25 text-success border border-success border-opacity-25">
                                                <i class="fas fa-users me-1"></i><?php echo e($ann['club_nom']); ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if (!empty($ann['est_urgent'])): ?>
                                            <span class="badge bg-danger"><i class="fas fa-bolt me-1"></i>Urgent</span>
                                        <?php endif; ?>
                                    </div>

                                    <h3 class="h5 text-white fw-bold mb-2"><?php echo e($ann['titre']); ?></h3>
                                    <div class="small text-secondary flex-grow-1 mb-3" style="line-height: 1.6;">
                                        <?php echo nl2br(e($ann['contenu'])); ?>
                                    </div>

                                    <?php if ($pjUrl !== ''): ?>
                                        <div class="p-2 px-3 rounded-3 mb-3 d-flex align-items-center justify-content-between gap-2" style="background: rgba(15, 23, 42, 0.75); border: 1px solid rgba(100,255,218,0.2);">
                                            <div class="small text-light text-truncate">
                                                <i class="fas fa-paperclip text-accent me-1"></i>
                                                <?php echo e($ann['piece_jointe_nom'] ?: 'Pièce jointe'); ?>
                                                <?php if ($pjTaille !== ''): ?>
                                                    <span class="badge bg-secondary ms-1"><?php echo e($pjTaille); ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <a href="<?php echo e($pjUrl); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-info rounded-pill flex-shrink-0">
                                                <i class="fas fa-download me-1"></i>Ouvrir
                                            </a>
                                        </div>
                                    <?php endif; ?>

                                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pt-3 border-top border-secondary border-opacity-25 mt-auto">
                                        <div class="small text-muted">
                                            <i class="fas fa-user-check text-accent me-1"></i><?php echo e($ann['auteur_nom']); ?> (<?php echo e($ann['auteur_role']); ?>)
                                            <span class="mx-1">•</span>
                                            <?php echo formaterDate($ann['created_at']); ?>
                                        </div>
                                        <a href="https://wa.me/?text=<?php echo rawurlencode($waMsg); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-success rounded-pill">
                                            <i class="fab fa-whatsapp me-1"></i>Partager
                                        </a>
                                    </div>
                                </article>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Onglet Emplois du temps -->
        <div class="tab-pane fade" id="pane-emplois" role="tabpanel">
            <?php if (empty($emploisFiltres)): ?>
                <div class="card-glass p-5 text-center text-secondary">
                    <i class="fas fa-calendar-week fa-3x text-accent mb-3 opacity-75"></i>
                    <h3 class="h5 text-white mb-2">Aucun emploi du temps disponible pour ce filtre</h3>
                    <p class="small mb-0">L'administration publiera ici les emplois du temps officiels (PDF ou image) par classe avec la date de dernière mise à jour.</p>
                </div>
            <?php else: ?>
                <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-3">
                    <?php foreach ($emploisFiltres as $emp):
                        $empUrl = media_url('info_lmdb_emplois', $emp['fichier'], '');
                        $empTaille = cslmdb_info_lmdb_formater_taille((int) ($emp['fichier_taille'] ?? 0));
                    ?>
                        <div class="col">
                            <div class="card-glass p-4 h-100 d-flex flex-column">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="badge bg-primary fs-6"><?php echo e($emp['classe_nom']); ?></span>
                                    <?php if ($empTaille !== ''): ?>
                                        <span class="badge bg-dark border border-secondary text-light"><?php echo e($empTaille); ?></span>
                                    <?php endif; ?>
                                </div>
                                <h3 class="h6 text-white fw-bold mb-2"><?php echo e($emp['titre']); ?></h3>
                                <div class="small text-muted mb-3">
                                    <i class="fas fa-clock text-accent me-1"></i>Mis à jour le <?php echo date('d/m/Y à H:i', strtotime($emp['updated_at'])); ?>
                                </div>
                                <a href="<?php echo e($empUrl); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-accent btn-sm rounded-pill mt-auto">
                                    <i class="fas fa-file-download me-1"></i>Télécharger l'emploi du temps<?php echo $empTaille !== '' ? ' (' . e($empTaille) . ')' : ''; ?>
                                </a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- 4. Abonnement volontaire par e-mail + Rayonnement CSLMDB -->
    <div class="row g-4 mb-5" id="abonnement-email">
        <div class="col-lg-7">
            <div class="card-glass p-4 h-100">
                <span class="text-mono text-accent small">ALERTES PAR E-MAIL (FACULTATIF)</span>
                <h2 class="h4 text-white mt-1 mb-2"><i class="fas fa-envelope-open-text text-accent me-2"></i>Recevoir les annonces par e-mail</h2>
                <p class="small text-secondary mb-3">
                    Tout élève du lycée peut s'inscrire pour recevoir les alertes de sa classe. Aucun compte n'est requis, votre adresse n'est jamais rendue publique et chaque e-mail contient un lien de désinscription immédiate.
                </p>

                <form method="post" action="info-lmdb.php#abonnement-email" class="row g-3">
                    <?php echo cslmdb_csrf_input(); ?>
                    <input type="hidden" name="action_info_lmdb" value="subscribe_email">
                    <div class="col-md-7">
                        <label class="form-label text-accent small fw-bold">Votre adresse e-mail *</label>
                        <input type="email" name="email_abonne" class="form-control form-control-glass" required placeholder="eleve@exemple.com">
                    </div>
                    <div class="col-md-5">
                        <label class="form-label text-accent small fw-bold">Votre classe *</label>
                        <select name="classe_abonne" class="form-select form-control-glass" required>
                            <option value="">Choisir...</option>
                            <?php foreach ($classesListe as $cl): ?>
                                <option value="<?php echo e($cl['nom']); ?>"><?php echo e($cl['nom']); ?> (<?php echo e($cl['niveau']); ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label text-accent small fw-bold d-block">Catégories souhaitées (optionnel — toutes si rien n'est coché)</label>
                        <div class="d-flex flex-wrap gap-2">
                            <?php foreach ($categories as $ck => $cm): ?>
                                <label class="badge bg-dark border border-secondary p-2 fw-normal text-light" style="cursor:pointer;">
                                    <input type="checkbox" name="categories_abonne[]" value="<?php echo e($ck); ?>" class="form-check-input me-1">
                                    <?php echo e($cm['label']); ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="consentement_abonne" id="consentAbonne" required>
                            <label class="form-check-label small text-secondary" for="consentAbonne">
                                J'accepte de recevoir les notifications Info-LMDB par e-mail (un lien de confirmation va être envoyé, et la désinscription est possible à tout moment).
                            </label>
                        </div>
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-accent rounded-pill px-4">
                            <i class="fas fa-paper-plane me-2"></i>M'inscrire aux notifications
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="card-glass p-4 h-100 d-flex flex-column justify-content-between" style="border: 1px solid rgba(100,255,218,0.22);">
                <div>
                    <span class="text-mono text-accent small">LABORATOIRE NUMÉRIQUE CSLMDB</span>
                    <h2 class="h4 text-white mt-1 mb-2">Porté par le Club Scientifique</h2>
                    <p class="small text-secondary mb-3">
                        Info-LMDB est un projet conçu et maintenu par les jeunes innovateurs du Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB) pour servir l'ensemble de l'établissement, en complément de la plateforme ministérielle PLANETE.
                    </p>
                    <ul class="small text-secondary ps-3 mb-4">
                        <li>Aucun nom d'élève n'apparaît dans les annonces publiques.</li>
                        <li>Pièces jointes limitées et poids affiché avant téléchargement.</li>
                        <li>Fonctionne même sous faible connexion grâce au cache téléphone.</li>
                    </ul>
                </div>
                <div class="d-grid gap-2">
                    <a href="devenir-membre.php" class="btn btn-accent rounded-pill">
                        <i class="fas fa-flask me-2"></i>Rejoindre le Club Scientifique (CSLMDB)
                    </a>
                    <a href="info-lmdb-projet.php" class="btn btn-outline-info rounded-pill">
                        <i class="fas fa-file-pdf me-2"></i>Voir le dossier complet pour la Direction
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const CACHE_KEY = 'cslmdb_info_lmdb_cache_v1';
    const syncEl = document.getElementById('infoLmdbSyncStatus');
    const bannerEl = document.getElementById('infoLmdbOfflineBanner');
    const timeEl = document.getElementById('infoLmdbCacheTime');

    try {
        localStorage.setItem(CACHE_KEY, JSON.stringify({
            savedAt: new Date().toLocaleString('fr-FR'),
            alertes: <?php echo json_encode(array_map(function ($a) {
                return ['id' => (int) $a['id'], 'titre' => $a['titre'], 'contenu' => $a['contenu']];
            }, $alertesUrgentes), JSON_UNESCAPED_UNICODE); ?>,
            annonces: <?php echo json_encode(array_map(function ($a) {
                return ['id' => (int) $a['id'], 'titre' => $a['titre'], 'contenu' => $a['contenu']];
            }, $annoncesActives), JSON_UNESCAPED_UNICODE); ?>
        }));
    } catch (_) {}

    function updateOnlineState() {
        if (!navigator.onLine) {
            if (syncEl) {
                syncEl.className = 'badge bg-warning text-dark';
                syncEl.innerHTML = '<i class="fas fa-signal me-1"></i>Hors-ligne (mémoire téléphone)';
            }
            try {
                const raw = localStorage.getItem(CACHE_KEY);
                if (raw && bannerEl && timeEl) {
                    const parsed = JSON.parse(raw);
                    timeEl.textContent = parsed.savedAt || 'dernière visite';
                    bannerEl.classList.remove('d-none');
                }
            } catch (_) {}
        } else {
            if (syncEl) {
                syncEl.className = 'badge bg-success bg-opacity-25 text-success border border-success border-opacity-25';
                syncEl.innerHTML = '<i class="fas fa-wifi me-1"></i>En direct • Accès libre sans compte';
            }
            if (bannerEl) bannerEl.classList.add('d-none');
        }
    }

    window.addEventListener('online', updateOnlineState);
    window.addEventListener('offline', updateOnlineState);
    updateOnlineState();
})();
</script>

<?php require_once 'includes/footer.php'; ?>
