<?php
/**
 * Page publique de vérification officielle d'une carte de membre CSLMDB
 *
 * Accessible via :
 *   https://<domaine>/verification-membre/<IDENTIFIANT-SECURISE>
 *   ou /verification-membre.php?token=<IDENTIFIANT-SECURISE>
 *
 * Sécurité & confidentialité :
 * - N'expose jamais l'adresse e-mail, le téléphone ni aucune donnée privée.
 * - N'expose aucune clé secrète.
 * - Signale immédiatement toute carte SUSPENDUE, EXPIRÉE, EN ATTENTE ou inconnue comme NON VALIDE.
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/fonctions.php';
require_once __DIR__ . '/includes/cartes_membres.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

cslmdb_assurer_schema_cartes($mysqli);

// Extraire le jeton depuis ?token=... ou depuis le chemin /verification-membre/<token>
$token = trim((string) ($_GET['token'] ?? ''));
if ($token === '') {
    $uriPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (preg_match('#/verification-membre/([a-f0-9]{16,64})/?$#i', $uriPath, $m)) {
        $token = $m[1];
    }
}

$carte = ($token !== '') ? cslmdb_verifier_carte_par_token($mysqli, $token) : null;

// Statut HTTP propre (200 pour carte trouvée, 404 si identifiant introuvable)
if (!$carte) {
    http_response_code(404);
}

// Résoudre les chemins d'assets de façon absolue à la racine (indispensable sous /verification-membre/<token>)
$logo_src = '/assets/logo-cslmdb.png';
$avatar_neutre = '/assets/default-avatar.svg';
$photo_src = $avatar_neutre;
if ($carte && $carte['photo_autorisee'] && !empty($carte['photo_url'])) {
    $photo_src = preg_match('#^https?://#i', $carte['photo_url'])
        ? $carte['photo_url']
        : '/' . ltrim($carte['photo_url'], '/');
}

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Vérification Officielle — Club Scientifique LMDB (CSLMDB)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;600;800&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/css/style.css?v=20261206">
    <link rel="stylesheet" href="/css/carte-membre.css?v=20261206">
    <style>
        body {
            background: radial-gradient(circle at top, #0a244d 0%, #020c1b 65%);
            min-height: 100vh;
            color: #e2e8f0;
            font-family: 'Outfit', sans-serif;
        }
        .verify-header-brand {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        .verify-header-brand img {
            width: 68px;
            height: 68px;
            border-radius: 50%;
            background: #ffffff;
            padding: 2px;
            box-shadow: 0 0 22px rgba(56, 189, 248, 0.45);
        }
        .verify-photo-box {
            width: 118px;
            height: 140px;
            border-radius: 14px;
            padding: 3px;
            background: linear-gradient(145deg, #38bdf8, #64ffda, #1d4ed8);
            flex-shrink: 0;
            box-shadow: 0 10px 24px rgba(0, 0, 0, 0.45);
        }
        .verify-photo-box img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            object-position: center top;
            border-radius: 11px;
            background: #0b2545;
            display: block;
        }
        .verify-field-box {
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(125, 211, 252, 0.16);
            border-radius: 12px;
            padding: 0.85rem 1rem;
        }
        .verify-field-label {
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: #7dd3fc;
            font-weight: 700;
            margin-bottom: 0.2rem;
        }
        .verify-field-value {
            font-size: 1rem;
            font-weight: 600;
            color: #ffffff;
        }
    </style>
</head>
<body class="d-flex flex-column min-vh-100">
    <main class="flex-grow-1 py-4 py-md-5">
        <div class="cslmdb-verify-shell">

            <!-- En-tête institutionnel avec logo officiel CSLMDB -->
            <div class="verify-header-brand text-center text-sm-start">
                <img src="<?php echo htmlspecialchars($logo_src); ?>" alt="Logo officiel CSLMDB">
                <div>
                    <div class="fw-bold text-white fs-5" style="letter-spacing:0.04em;">CLUB SCIENTIFIQUE</div>
                    <div class="text-info small fw-semibold" style="letter-spacing:0.07em;">LYCÉE MABA DIAKHOU BA — CSLMDB</div>
                    <div class="text-muted small">Portail officiel de vérification de carte de membre</div>
                </div>
            </div>

            <?php if ($carte):
                $est_valide = (bool) $carte['est_valide'];
                $banner_cls = $est_valide ? 'is-valid' : ($carte['statut_code'] === 'EN_ATTENTE' ? 'is-pending' : 'is-invalid');
            ?>
                <div class="cslmdb-verify-card">
                    <!-- Bandeau clair de validité / invalidité -->
                    <div class="cslmdb-verify-banner <?php echo $banner_cls; ?>">
                        <div class="d-flex align-items-center gap-3">
                            <?php if ($est_valide): ?>
                                <div class="rounded-circle bg-success bg-opacity-25 border border-success d-flex align-items-center justify-content-center" style="width:52px;height:52px;">
                                    <i class="fas fa-check-circle text-success fs-3"></i>
                                </div>
                                <div>
                                    <div class="fw-bold text-white fs-5">CARTE OFFICIELLE VALIDE</div>
                                    <div class="small text-success-emphasis" style="color:#a7f3d0 !important;">Adhésion vérifiée et active dans le registre CSLMDB</div>
                                </div>
                            <?php else: ?>
                                <div class="rounded-circle bg-danger bg-opacity-25 border border-danger d-flex align-items-center justify-content-center" style="width:52px;height:52px;">
                                    <i class="fas fa-times-circle text-danger fs-3"></i>
                                </div>
                                <div>
                                    <div class="fw-bold text-white fs-5">CARTE NON VALIDE (<?php echo htmlspecialchars($carte['statut_label']); ?>)</div>
                                    <div class="small" style="color:#fecaca;"><?php echo htmlspecialchars($carte['description']); ?></div>
                                </div>
                            <?php endif; ?>
                        </div>
                        <span class="cslmdb-status-pill <?php echo htmlspecialchars($carte['badge_class']); ?>" style="font-size:0.85rem;padding:0.4em 0.9em;">
                            <?php echo htmlspecialchars($carte['statut_label']); ?>
                        </span>
                    </div>

                    <!-- Corps des informations publiques autorisées -->
                    <div class="p-4 p-md-5">
                        <div class="d-flex flex-column flex-sm-row align-items-center align-items-sm-start gap-4 mb-4">
                            <div class="verify-photo-box">
                                <img src="<?php echo htmlspecialchars($photo_src); ?>" onerror="this.src='<?php echo htmlspecialchars($avatar_neutre); ?>'" alt="Photo du membre">
                            </div>
                            <div class="text-center text-sm-start flex-grow-1">
                                <div class="small text-info text-uppercase fw-bold" style="letter-spacing:0.08em;">Titulaire de la carte</div>
                                <?php if (($carte['profile_type'] ?? 'eleve') === 'professeur'): ?>
                                    <div class="mt-1 mb-1">
                                        <span class="cslmdb-role-pill role-professeur" style="font-size:0.78rem;padding:0.28em 0.8em;">
                                            <i class="fas fa-chalkboard-teacher"></i> PROFESSEUR
                                        </span>
                                    </div>
                                <?php endif; ?>
                                <h1 class="h3 fw-bold text-white mb-1">
                                    <?php echo htmlspecialchars($carte['prenom']); ?>
                                    <span class="text-uppercase"><?php echo htmlspecialchars($carte['nom']); ?></span>
                                </h1>
                                <div class="mt-2">
                                    <span class="cslmdb-member-number" style="font-size:1rem;">
                                        <?php echo htmlspecialchars($carte['numero_membre']); ?>
                                    </span>
                                </div>
                                <?php if (!$carte['photo_autorisee']): ?>
                                    <div class="small text-muted mt-2">
                                        <i class="fas fa-user-shield me-1"></i>Photo masquée selon les préférences de confidentialité du membre.
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="row g-3">
                            <div class="col-sm-6">
                                <div class="verify-field-box h-100">
                                    <?php $v_type = $carte['profile_type'] ?? 'eleve'; ?>
                                    <?php if ($v_type === 'professeur'): ?>
                                        <div class="verify-field-label">Profil &amp; Profession</div>
                                        <div class="verify-field-value">
                                            PROFESSEUR — <?php echo htmlspecialchars($carte['profession'] !== '' ? $carte['profession'] : 'Enseignant'); ?>
                                        </div>
                                    <?php elseif ($v_type === 'autre'): ?>
                                        <div class="verify-field-label">Fonction / Profession</div>
                                        <div class="verify-field-value">
                                            <?php echo htmlspecialchars($carte['profession'] !== '' ? $carte['profession'] : 'Membre'); ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="verify-field-label">Classe &amp; Série</div>
                                        <div class="verify-field-value">
                                            <?php echo htmlspecialchars($carte['classe'] . ' — Série ' . $carte['serie']); ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="verify-field-box h-100">
                                    <div class="verify-field-label">Année académique</div>
                                    <div class="verify-field-value">
                                        <?php echo htmlspecialchars($carte['annee_academique']); ?>
                                    </div>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="verify-field-box h-100">
                                    <div class="verify-field-label">Statut actuel</div>
                                    <div class="verify-field-value">
                                        <span class="badge bg-<?php echo htmlspecialchars($carte['bs_class']); ?> px-3 py-2">
                                            <?php echo htmlspecialchars($carte['statut_label']); ?>
                                        </span>
                                    </div>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="verify-field-box h-100">
                                    <div class="verify-field-label">Date d'émission</div>
                                    <div class="verify-field-value">
                                        <?php echo !empty($carte['date_emission']) ? date('d/m/Y', strtotime($carte['date_emission'])) : '—'; ?>
                                        <?php if (!empty($carte['date_expiration'])): ?>
                                            <span class="small text-muted d-block">Valide jusqu'au <?php echo date('d/m/Y', strtotime($carte['date_expiration'])); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="mt-4 pt-3 border-top border-secondary border-opacity-25 d-flex flex-wrap justify-content-between align-items-center gap-2 small text-muted">
                            <span><i class="fas fa-lock text-info me-1"></i>Vérification sécurisée CSLMDB • Données personnelles protégées</span>
                            <span class="font-monospace text-info">SCIENCE – INNOVATION – EXCELLENCE</span>
                        </div>
                    </div>
                </div>
            <?php else: ?>
                <div class="cslmdb-verify-card">
                    <div class="cslmdb-verify-banner is-invalid">
                        <div class="d-flex align-items-center gap-3">
                            <div class="rounded-circle bg-danger bg-opacity-25 border border-danger d-flex align-items-center justify-content-center" style="width:52px;height:52px;">
                                <i class="fas fa-exclamation-triangle text-danger fs-3"></i>
                            </div>
                            <div>
                                <div class="fw-bold text-white fs-5">CARTE INTROUVABLE OU NON VALIDE</div>
                                <div class="small" style="color:#fecaca;">Cet identifiant de vérification ne correspond à aucune carte officielle enregistrée au CSLMDB.</div>
                            </div>
                        </div>
                    </div>
                    <div class="p-4 p-md-5 text-center">
                        <p class="text-muted mb-4">
                            Si vous pensez qu'il s'agit d'une erreur, veuillez vérifier le QR code scanné ou contacter l'administration du Club Scientifique du Lycée Maba Diakhou Ba.
                        </p>
                        <a href="/index.php" class="btn btn-accent rounded-pill px-4">
                            <i class="fas fa-home me-2"></i>Retour au site du CSLMDB
                        </a>
                    </div>
                </div>
            <?php endif; ?>

            <div class="text-center mt-4">
                <a href="/index.php" class="text-info small text-decoration-none">
                    <i class="fas fa-arrow-left me-1"></i> Accéder au site officiel du Club Scientifique LMDB
                </a>
            </div>
        </div>
    </main>
</body>
</html>
