<?php
/**
 * En-tête officiel du Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB).
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!function_exists('estConnecte')) {
    require_once __DIR__ . '/fonctions.php';
}

$page_active = basename($_SERVER['PHP_SELF'] ?? 'index.php', '.php');

if (!function_exists('getClasseActive')) {
    function getClasseActive($nom_page, $page_actuelle) {
        return ($nom_page === $page_actuelle) ? 'active' : '';
    }
}

$isAdmin = estAdmin();
$dansAdmin = (strpos((string) ($_SERVER['PHP_SELF'] ?? ''), 'admin/') !== false);
$prefixe_chemin = $dansAdmin ? '../' : '';
$css_version = '20261220a';
$nb_notifs_header = 0;
$nb_agent_reunions_header = 0;
if (!$isAdmin && estConnecte() && !empty($_SESSION['utilisateur_id']) && isset($mysqli)) {
    if (!function_exists('cslmdb_compter_notifications_non_lues') && file_exists(__DIR__ . '/modules/notifications.php')) {
        require_once __DIR__ . '/modules/notifications.php';
    }
    if (function_exists('cslmdb_compter_notifications_non_lues')) {
        $nb_notifs_header = cslmdb_compter_notifications_non_lues($mysqli, 'membre', (int) $_SESSION['utilisateur_id']);
    }
    if (!function_exists('cslmdb_attendance_compter_reunions_actives_agent') && file_exists(__DIR__ . '/modules/attendance_manager.php')) {
        require_once __DIR__ . '/modules/attendance_manager.php';
    }
    if (function_exists('cslmdb_attendance_compter_reunions_actives_agent')) {
        $nb_agent_reunions_header = cslmdb_attendance_compter_reunions_actives_agent($mysqli, (int) $_SESSION['utilisateur_id']);
    }
}
?>
<?php
$seo_descriptions = [
    'index'            => "Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB) à Nioro du Rip, Sénégal — Écosystème d'innovation scientifique et technologique, projets, Academy, challenges et réseau Alumni.",
    'a-propos'         => "Découvrez l'histoire, la mission, les valeurs et la Vision 2030 du Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB) à Nioro du Rip.",
    'projets'          => "Innovation Lab du CSLMDB : projets scientifiques, prototypes technologiques, recherche et équipes d'élèves innovateurs à Nioro du Rip.",
    'academy'          => "CSLMDB Academy : formations et ateliers en programmation, intelligence artificielle, robotique, sciences expérimentales et SIG.",
    'challenges'       => "Challenges scientifiques, quiz, olympiades internes et compétitions du Club Scientifique du Lycée Maba Diakhou Ba.",
    'agenda'           => "Agenda des réunions, journées scientifiques, formations et événements du CSLMDB.",
    'alumni'           => "Réseau des Alumni du CSLMDB : anciens membres, parcours académiques, témoignages et frise historique du club.",
    'organisation'     => "Organisation du CSLMDB : bureau exécutif, professeurs encadreurs et commissions scientifiques.",
    'palmares'         => "Palmarès, distinctions et réussites du Club Scientifique du Lycée Maba Diakhou Ba.",
    'media'            => "CSLMDB Media : actualités scientifiques, vulgarisation, reportages et contenus pédagogiques en français et wolof.",
    'bibliotheque'     => "Bibliothèque scientifique du CSLMDB : cours, tutoriels, fiches pratiques et supports de formation.",
    'partenaires'      => "Réseau national des clubs partenaires et partenariats du CSLMDB au Sénégal.",
    'informations'     => "Actualités, annonces et vie du Club Scientifique du Lycée Maba Diakhou Ba.",
    'galerie'          => "Galerie photos et vidéos des activités scientifiques du CSLMDB.",
    'forum'            => "Forum d'entraide scientifique et technologique de la communauté CSLMDB.",
    'devenir-membre'   => "Rejoignez le Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB) et obtenez votre carte de membre numérique.",
    'contact'          => "Contactez le Club Scientifique du Lycée Maba Diakhou Ba à Nioro du Rip, Sénégal.",
];
$seo_titre_complet = 'Club Scientifique CSLMDB' . (isset($titre_page) && $titre_page !== '' ? ' - ' . $titre_page : ' — Science & Innovation Ecosystem');
$seo_desc = isset($meta_description) && trim((string) $meta_description) !== ''
    ? trim((string) $meta_description)
    : ($seo_descriptions[$page_active] ?? $seo_descriptions['index']);
$seo_pages_privees = ['mon-espace', 'passeport-scientifique', 'pointage-agent', 'diplome', 'alumni-diplomes', 'connexion', 'mot-de-passe-oublie', 'reinitialisation-mot-de-passe', 'verification-membre', 'annuaire', 'equipes', 'mentorat'];
$seo_noindex = $dansAdmin || in_array($page_active, $seo_pages_privees, true);
$seo_base = 'https://cslmdb.vercel.app';
$seo_req_path = strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?') ?: '/';
if ($seo_req_path === '/index.php') {
    $seo_req_path = '/';
}
$seo_canonical = $seo_base . $seo_req_path;
$seo_google_verif = trim((string) (getenv('GOOGLE_SITE_VERIFICATION') ?: ''));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($seo_titre_complet); ?></title>
    <meta name="description" content="<?php echo e($seo_desc); ?>">
    <meta name="robots" content="<?php echo $seo_noindex ? 'noindex, nofollow' : 'index, follow, max-image-preview:large'; ?>">
    <?php if (!$seo_noindex): ?>
    <link rel="canonical" href="<?php echo e($seo_canonical); ?>">
    <meta property="og:site_name" content="Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB)">
    <meta property="og:type" content="website">
    <meta property="og:locale" content="fr_SN">
    <meta property="og:title" content="<?php echo e($seo_titre_complet); ?>">
    <meta property="og:description" content="<?php echo e($seo_desc); ?>">
    <meta property="og:url" content="<?php echo e($seo_canonical); ?>">
    <meta property="og:image" content="https://cslmdb.vercel.app/assets/logo-cslmdb.png">
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="<?php echo e($seo_titre_complet); ?>">
    <meta name="twitter:description" content="<?php echo e($seo_desc); ?>">
    <meta name="twitter:image" content="https://cslmdb.vercel.app/assets/logo-cslmdb.png">
    <?php endif; ?>
    <?php if ($seo_google_verif !== ''): ?>
    <meta name="google-site-verification" content="<?php echo e($seo_google_verif); ?>">
    <?php endif; ?>
    <?php if ($page_active === 'index' && !$dansAdmin): ?>
    <script type="application/ld+json">
    {
      "@context": "https://schema.org",
      "@type": "EducationalOrganization",
      "name": "Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB)",
      "alternateName": "CSLMDB",
      "url": "https://cslmdb.vercel.app/",
      "logo": "https://cslmdb.vercel.app/assets/logo-cslmdb.png",
      "description": "Écosystème d'innovation scientifique et technologique des jeunes du Lycée Maba Diakhou Ba à Nioro du Rip, Sénégal.",
      "address": {
        "@type": "PostalAddress",
        "addressLocality": "Nioro du Rip",
        "addressRegion": "Kaolack",
        "addressCountry": "SN"
      },
      "email": "clubscientifiquelyceemabadiakh@gmail.com",
      "telephone": "+221775889711",
      "sameAs": [
        "https://www.facebook.com/profile.php?id=61564559681243"
      ]
    }
    </script>
    <?php endif; ?>
    <link rel="icon" type="image/png" href="/assets/logo-cslmdb.png?v=20261213">
    <link rel="shortcut icon" type="image/png" href="/assets/logo-cslmdb.png?v=20261213">
    <link rel="apple-touch-icon" href="/assets/logo-cslmdb.png?v=20261213">

    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <!-- Google Fonts: Outfit & Space Mono -->
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;600;800&family=Space+Mono:ital,wght@0,400;0,700;1,400&display=swap" rel="stylesheet">

    <!-- Styles personnalisés (version statique pour permettre la mise en cache) -->
    <link rel="stylesheet" href="<?php echo $prefixe_chemin; ?>css/style.css?v=<?php echo $css_version; ?>">
    <link rel="stylesheet" href="<?php echo $prefixe_chemin; ?>css/carte-membre.css?v=<?php echo $css_version; ?>">
    <?php if ($isAdmin && $dansAdmin): ?>
    <!-- Tailwind CSS (scopé tw- sans preflight pour cohabiter avec Bootstrap 5 en admin) -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        if (typeof tailwind !== 'undefined') {
            tailwind.config = {
                prefix: 'tw-',
                corePlugins: { preflight: false },
                theme: {
                    extend: {
                        colors: {
                            navy: { 950: '#020c1b', 900: '#0a192f', 800: '#112240' },
                            accent: '#64ffda'
                        },
                        fontFamily: {
                            sans: ['Outfit', 'sans-serif'],
                            mono: ['Space Mono', 'monospace']
                        }
                    }
                }
            };
        }
    </script>
    <link rel="stylesheet" href="<?php echo $prefixe_chemin; ?>css/admin-tailwind.css?v=20261222b">
    <?php endif; ?>

    <style>
        img { max-width: 100%; height: auto; }
        .logo-container img { max-height: 46px; width: 46px; border-radius: 50%; background: #fff; padding: 1px; object-fit: contain; }
        body { background-color: #020c1b; color: #ccd6f6; }
    </style>
</head>
<body class="d-flex flex-column min-vh-100<?php echo ($isAdmin && $dansAdmin) ? ' admin-tw' : ''; ?>">

    <?php if ($isAdmin && $dansAdmin): ?>
    <!-- Navbar Admin (Tailwind CSS + Bootstrap Collapse) -->
    <nav class="navbar navbar-expand-xl navbar-dark tw-sticky tw-top-0 tw-z-40 tw-bg-[#061224]/90 tw-backdrop-blur-md tw-border-b tw-border-slate-700/50 tw-py-2.5">
        <div class="tw-w-full tw-max-w-[1320px] tw-mx-auto tw-px-4 tw-flex tw-flex-wrap tw-items-center tw-justify-between">
            <a class="navbar-brand fw-bold tw-flex tw-items-center tw-gap-2.5 tw-text-white" href="<?php echo $prefixe_chemin; ?>admin/index.php">
                <img src="<?php echo $prefixe_chemin; ?>assets/logo-cslmdb.png" alt="Logo CSLMDB" class="tw-h-9 tw-w-9 tw-rounded-full tw-bg-white tw-p-0.5 tw-object-contain tw-ring-2 tw-ring-cyan-400/40">
                <div class="tw-leading-tight">
                    <span class="tw-font-mono tw-text-sm tw-tracking-wider tw-text-white">ADMIN <span class="tw-text-[#64ffda]">CSLMDB</span></span>
                </div>
            </a>
            <button class="navbar-toggler tw-border-slate-600/60" type="button" data-bs-toggle="collapse" data-bs-target="#navbarAdmin">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarAdmin">
                <ul class="navbar-nav ms-auto mb-2 mb-xl-0 tw-items-xl-center tw-gap-1">
                    <li class="nav-item"><a class="nav-link admin-tw-nav-link <?php echo getClasseActive('index', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>admin/index.php">Dashboard</a></li>
                    <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('membres') || cslmdb_a_permission('membres_lecture')): ?>
                        <li class="nav-item"><a class="nav-link admin-tw-nav-link <?php echo getClasseActive('gestion-membres', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>admin/gestion-membres.php">Membres</a></li>
                    <?php endif; ?>
                    <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('cartes')): ?>
                        <li class="nav-item"><a class="nav-link admin-tw-nav-link <?php echo getClasseActive('gestion-cartes', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>admin/gestion-cartes.php">Cartes</a></li>
                    <?php endif; ?>
                    <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('alumni')): ?>
                        <li class="nav-item"><a class="nav-link admin-tw-nav-link <?php echo getClasseActive('gestion-alumni', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>admin/gestion-alumni.php">Alumni</a></li>
                    <?php endif; ?>
                    <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('organisation') || cslmdb_a_permission('organisation_commission')): ?>
                        <li class="nav-item"><a class="nav-link admin-tw-nav-link <?php echo getClasseActive('gestion-organisation', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>admin/gestion-organisation.php">Organisation</a></li>
                    <?php endif; ?>
                    <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('projets')): ?>
                        <li class="nav-item"><a class="nav-link admin-tw-nav-link <?php echo getClasseActive('gestion-projets', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>admin/gestion-projets.php">Projets</a></li>
                    <?php endif; ?>
                    <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('defis')): ?>
                        <li class="nav-item"><a class="nav-link admin-tw-nav-link <?php echo getClasseActive('gestion-defis', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>admin/gestion-defis.php">12 Défis</a></li>
                    <?php endif; ?>
                    <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('galerie')): ?>
                        <li class="nav-item"><a class="nav-link admin-tw-nav-link <?php echo getClasseActive('gestion-galerie', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>admin/gestion-galerie.php">Galerie</a></li>
                    <?php endif; ?>
                    <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('infos')): ?>
                        <li class="nav-item"><a class="nav-link admin-tw-nav-link <?php echo getClasseActive('gestion-informations', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>admin/gestion-informations.php">Infos</a></li>
                    <?php endif; ?>
                    <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('messages')): ?>
                        <li class="nav-item"><a class="nav-link admin-tw-nav-link <?php echo getClasseActive('gestion-messages', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>admin/gestion-messages.php">Messages</a></li>
                    <?php endif; ?>
                    <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('roles') || cslmdb_a_permission('audit') || cslmdb_a_permission('membres')): ?>
                        <li class="nav-item"><a class="nav-link admin-tw-nav-link <?php echo getClasseActive('gestion-roles', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>admin/gestion-roles.php">Rôles &amp; Audit</a></li>
                    <?php endif; ?>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="adminEcoDropdown" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                            Modules +
                        </a>
                        <ul class="dropdown-menu dropdown-menu-dark dropdown-menu-end" aria-labelledby="adminEcoDropdown">
                            <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('academy') || cslmdb_a_permission('challenges')): ?>
                                <li><a class="dropdown-item" href="<?php echo $prefixe_chemin; ?>admin/gestion-academy.php"><i class="fas fa-graduation-cap me-2 text-info"></i>Academy &amp; Challenges</a></li>
                            <?php endif; ?>
                            <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('events')): ?>
                                <li><a class="dropdown-item" href="<?php echo $prefixe_chemin; ?>admin/gestion-agenda.php"><i class="fas fa-calendar-check me-2 text-info"></i>Agenda &amp; Événements</a></li>
                            <?php endif; ?>
                            <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('presences')): ?>
                                <li><a class="dropdown-item" href="<?php echo $prefixe_chemin; ?>admin/gestion-presences.php"><i class="fas fa-qrcode me-2 text-info"></i>Présences QR</a></li>
                            <?php endif; ?>
                            <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('alumni')): ?>
                                <li><a class="dropdown-item" href="<?php echo $prefixe_chemin; ?>admin/gestion-diplomes.php"><i class="fas fa-award me-2 text-warning"></i>Distinctions Alumni</a></li>
                            <?php endif; ?>
                            <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('distinctions')): ?>
                                <li><a class="dropdown-item" href="<?php echo $prefixe_chemin; ?>admin/gestion-palmares.php"><i class="fas fa-medal me-2 text-warning"></i>Palmarès &amp; Distinctions</a></li>
                            <?php endif; ?>
                            <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('moderation')): ?>
                                <li><a class="dropdown-item" href="<?php echo $prefixe_chemin; ?>admin/gestion-communaute.php"><i class="fas fa-shield-alt me-2 text-danger"></i>Modération &amp; Mentors</a></li>
                            <?php endif; ?>
                            <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('media') || cslmdb_a_permission('bibliotheque')): ?>
                                <li><a class="dropdown-item" href="<?php echo $prefixe_chemin; ?>admin/gestion-media-biblio.php"><i class="fas fa-book-open me-2 text-info"></i>Media &amp; Bibliothèque</a></li>
                            <?php endif; ?>
                            <?php if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('partenaires')): ?>
                                <li><a class="dropdown-item" href="<?php echo $prefixe_chemin; ?>admin/gestion-partenaires.php"><i class="fas fa-network-wired me-2 text-info"></i>Réseau &amp; Partenaires</a></li>
                            <?php endif; ?>
                        </ul>
                    </li>
                    <li class="nav-item"><a class="nav-link text-info" href="<?php echo $prefixe_chemin; ?>index.php" title="Voir le site public"><i class="fas fa-globe"></i></a></li>
                    <li class="nav-item"><a class="nav-link text-danger" href="<?php echo $prefixe_chemin; ?>admin/deconnexion.php" title="Déconnexion"><i class="fas fa-power-off"></i></a></li>
                </ul>
            </div>
        </div>
    </nav>
    <main class="container my-4 flex-grow-1">
    <?php else: ?>

    <!-- Navbar Publique -->
    <header class="fixed-top header-glass">
        <nav class="navbar navbar-expand-lg navbar-dark">
            <div class="container">
                <a class="navbar-brand d-flex align-items-center gap-2 logotype" href="<?php echo $prefixe_chemin; ?>index.php">
                    <div class="logo-container">
                        <img src="<?php echo $prefixe_chemin; ?>assets/logo-cslmdb.png" alt="Logo officiel CSLMDB">
                    </div>
                    <span class="brand-text">CLUB<span class="text-accent">SCIENTIFIQUE</span></span>
                </a>

                <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#navbarMain">
                    <span class="navbar-toggler-icon"></span>
                </button>

                <div class="collapse navbar-collapse" id="navbarMain">
                    <?php
                    $leClubActif    = in_array($page_active, ['a-propos', 'annuaire', 'alumni', 'organisation', 'commission', 'galerie', 'informations'], true);
                    $innovActif     = in_array($page_active, ['projets', 'equipes', 'palmares'], true);
                    $apprendreActif = in_array($page_active, ['academy', 'challenges', 'agenda', 'bibliotheque'], true);
                    $commActif      = in_array($page_active, ['forum', 'mentorat', 'media', 'partenaires', 'contact'], true);
                    ?>
                    <ul class="navbar-nav mx-auto mb-2 mb-lg-0 nav-pills-glass">
                        <li class="nav-item">
                            <a class="nav-link <?php echo getClasseActive('index', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>index.php">Accueil</a>
                        </li>
                        <li class="nav-item dropdown">
                            <a class="nav-link dropdown-toggle <?php echo $leClubActif ? 'active' : ''; ?>" href="#" id="navClubDropdown" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                                Le Club
                            </a>
                            <ul class="dropdown-menu dropdown-menu-glass" aria-labelledby="navClubDropdown">
                                <li><a class="dropdown-item <?php echo getClasseActive('a-propos', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>a-propos.php"><i class="fas fa-compass me-2 text-accent"></i>À propos &amp; Vision 2030</a></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('annuaire', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>annuaire.php"><i class="fas fa-address-book me-2 text-accent"></i>Annuaire des membres<?php if (!estConnecte()): ?> <i class="fas fa-lock ms-1 small opacity-75"></i><?php endif; ?></a></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('alumni', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>alumni.php"><i class="fas fa-user-graduate me-2 text-accent"></i>Nos Alumni &amp; Histoire</a></li>
                                <li><a class="dropdown-item <?php echo ($page_active === 'organisation' || $page_active === 'commission') ? 'active' : ''; ?>" href="<?php echo $prefixe_chemin; ?>organisation.php"><i class="fas fa-sitemap me-2 text-accent"></i>Organisation &amp; Commissions</a></li>
                                <li><hr class="dropdown-divider border-secondary opacity-25"></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('galerie', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>galerie.php"><i class="fas fa-images me-2 text-accent"></i>Galerie</a></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('informations', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>informations.php"><i class="fas fa-newspaper me-2 text-accent"></i>Actualités &amp; Infos</a></li>
                            </ul>
                        </li>
                        <li class="nav-item dropdown">
                            <a class="nav-link dropdown-toggle <?php echo $innovActif ? 'active' : ''; ?>" href="#" id="navInnovDropdown" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                                Innovation
                            </a>
                            <ul class="dropdown-menu dropdown-menu-glass" aria-labelledby="navInnovDropdown">
                                <li><a class="dropdown-item <?php echo getClasseActive('projets', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>projets.php"><i class="fas fa-flask me-2 text-accent"></i>Innovation Lab (Projets)</a></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('equipes', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>equipes.php"><i class="fas fa-users me-2 text-accent"></i>Binômes &amp; Équipes<?php if (!estConnecte()): ?> <i class="fas fa-lock ms-1 small opacity-75"></i><?php endif; ?></a></li>
                                <li><hr class="dropdown-divider border-secondary opacity-25"></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('palmares', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>palmares.php"><i class="fas fa-medal me-2 text-warning"></i>Palmarès &amp; Distinctions</a></li>
                            </ul>
                        </li>
                        <li class="nav-item dropdown">
                            <a class="nav-link dropdown-toggle <?php echo $apprendreActif ? 'active' : ''; ?>" href="#" id="navApprendreDropdown" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                                Apprendre
                            </a>
                            <ul class="dropdown-menu dropdown-menu-glass" aria-labelledby="navApprendreDropdown">
                                <li><a class="dropdown-item <?php echo getClasseActive('academy', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>academy.php"><i class="fas fa-graduation-cap me-2 text-accent"></i>CSLMDB Academy</a></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('challenges', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>challenges.php"><i class="fas fa-trophy me-2 text-warning"></i>Challenges &amp; Quiz</a></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('agenda', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>agenda.php"><i class="fas fa-calendar-alt me-2 text-accent"></i>Agenda &amp; Événements</a></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('bibliotheque', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>bibliotheque.php"><i class="fas fa-book-reader me-2 text-accent"></i>Bibliothèque scientifique</a></li>
                            </ul>
                        </li>
                        <li class="nav-item dropdown">
                            <a class="nav-link dropdown-toggle <?php echo $commActif ? 'active' : ''; ?>" href="#" id="navCommDropdown" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                                Communauté
                            </a>
                            <ul class="dropdown-menu dropdown-menu-glass" aria-labelledby="navCommDropdown">
                                <li><a class="dropdown-item <?php echo getClasseActive('forum', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>forum.php"><i class="fas fa-comments me-2 text-accent"></i>Forum d'entraide</a></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('mentorat', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>mentorat.php"><i class="fas fa-hands-helping me-2 text-accent"></i>Mentorat<?php if (!estConnecte()): ?> <i class="fas fa-lock ms-1 small opacity-75"></i><?php endif; ?></a></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('media', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>media.php"><i class="fas fa-broadcast-tower me-2 text-accent"></i>CSLMDB Media (FR/Wolof)</a></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('partenaires', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>partenaires.php"><i class="fas fa-network-wired me-2 text-accent"></i>Réseau National &amp; Partenaires</a></li>
                                <li><hr class="dropdown-divider border-secondary opacity-25"></li>
                                <li><a class="dropdown-item <?php echo getClasseActive('contact', $page_active); ?>" href="<?php echo $prefixe_chemin; ?>contact.php"><i class="fas fa-envelope me-2 text-accent"></i>Contact</a></li>
                            </ul>
                        </li>
                    </ul>

                    <div class="d-flex align-items-center gap-2">
                        <?php if (estConnecte()): ?>
                            <?php if ($isAdmin): ?>
                                <a href="<?php echo $prefixe_chemin; ?>admin/index.php" class="btn btn-sm btn-glass">
                                    <i class="fas fa-cog me-1"></i>Admin
                                </a>
                                <a href="<?php echo $prefixe_chemin; ?>admin/deconnexion.php" class="btn btn-sm btn-outline-danger border-0" title="Déconnexion">
                                    <i class="fas fa-sign-out-alt"></i>
                                </a>
                            <?php else: ?>
                                <a href="<?php echo $prefixe_chemin; ?>mon-espace.php?tab=notifications" class="btn btn-sm btn-glass position-relative" title="Notifications">
                                    <i class="fas fa-bell"></i>
                                    <?php if ($nb_notifs_header > 0): ?>
                                        <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger notif-badge-dot"><?php echo (int) $nb_notifs_header; ?></span>
                                    <?php endif; ?>
                                </a>
                                <a href="<?php echo $prefixe_chemin; ?>passeport-scientifique.php" class="btn btn-sm btn-glass d-none d-xl-inline-flex align-items-center" title="Mon passeport scientifique">
                                    <i class="fas fa-passport me-1 text-accent"></i>Passeport
                                </a>
                                <?php if ($nb_agent_reunions_header > 0): ?>
                                    <a href="<?php echo $prefixe_chemin; ?>pointage-agent.php" class="btn btn-sm btn-info text-dark fw-bold" title="Espace Agent de Pointage QR">
                                        <i class="fas fa-qrcode me-1"></i>Pointage (<?php echo (int) $nb_agent_reunions_header; ?>)
                                    </a>
                                <?php endif; ?>
                                <a href="<?php echo $prefixe_chemin; ?>mon-espace.php" class="btn btn-sm btn-glass">
                                    <i class="fas fa-user-astronaut me-1"></i>Espace
                                </a>
                                <a href="<?php echo $prefixe_chemin; ?>deconnexion.php" class="btn btn-sm btn-outline-danger border-0" title="Déconnexion">
                                    <i class="fas fa-sign-out-alt"></i>
                                </a>
                            <?php endif; ?>
                        <?php else: ?>
                            <a href="<?php echo $prefixe_chemin; ?>connexion.php" class="btn btn-sm btn-glass-primary">
                                <i class="fas fa-fingerprint me-2"></i>Connexion
                            </a>
                            <a href="<?php echo $prefixe_chemin; ?>devenir-membre.php" class="btn btn-sm btn-accent">
                                Rejoindre
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </nav>
    </header>
    <div style="height: 80px;"></div>

    <main class="main-content flex-grow-1">
    <?php endif; ?>

        <?php if (isset($_SESSION['message']) && isset($_SESSION['type_message'])): ?>
            <div class="container mt-4">
                <div class="alert <?php echo htmlspecialchars(getClasseAlerte($_SESSION['type_message']), ENT_QUOTES, 'UTF-8'); ?> alert-dismissible fade show glass-alert" role="alert">
                    <div class="d-flex align-items-center">
                        <i class="fas fa-info-circle me-2 fs-4"></i>
                        <div><?php echo $_SESSION['message']; ?></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fermer"></button>
                </div>
            </div>
            <?php unset($_SESSION['message'], $_SESSION['type_message']); ?>
        <?php endif; ?>
