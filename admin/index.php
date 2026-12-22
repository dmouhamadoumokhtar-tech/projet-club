<?php
/**
 * Page d'accueil de l'administration
 * 
 * Tableau de bord avec statistiques et liens rapides
 */

// Inclure les fichiers nécessaires
require_once '../includes/db.php';
require_once '../includes/fonctions.php';
require_once '../includes/cartes_membres.php';
require_once '../includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);

// Démarrer la session
session_start();

cslmdb_exiger_permission('dashboard');

// Récupérer les statistiques
$nombre_membres_valides = getNombreMembresParStatut($mysqli, 'valide');
$nombre_candidatures_attente = getNombreMembresParStatut($mysqli, 'en_attente');
$nombre_membres_refuses = getNombreMembresParStatut($mysqli, 'refuse');
$stats_cartes = cslmdb_statistiques_cartes($mysqli);
$stats_profils = cslmdb_statistiques_profils($mysqli);

// Compter le nombre de projets
$stmt = $mysqli->query("SELECT COUNT(*) FROM projets");
$nombre_projets = $stmt->fetch_row()[0];

// Compter le nombre d'articles d'information
$stmt = $mysqli->query("SELECT COUNT(*) FROM informations");
$nombre_informations = $stmt->fetch_row()[0];

// Compter le nombre de messages de contact non lus
$stmt = $mysqli->prepare("SELECT COUNT(*) FROM messages_contact WHERE lu = 0");
$stmt->execute();
$nombre_messages_non_lus = $stmt->get_result()->fetch_row()[0];

// Statistiques Phase 1 (Alumni, Commissions, Compétences, Journal d'audit)
$nb_alumni_valides = 0;
$nb_alumni_attente = 0;
$nb_commissions_actives = 0;
$nb_comp_attente = 0;
$nb_projets_attente = 0;
$nb_defis_publies = 0;
$derniers_audits = [];
try {
    $nb_alumni_valides = (int) $mysqli->query("SELECT COUNT(*) FROM alumni_profiles WHERE statut = 'valide'")->fetch_row()[0];
    $nb_alumni_attente = (int) $mysqli->query("SELECT COUNT(*) FROM alumni_profiles WHERE statut = 'en_attente'")->fetch_row()[0];
    $nb_commissions_actives = (int) $mysqli->query("SELECT COUNT(*) FROM commissions WHERE actif = 1")->fetch_row()[0];
    $nb_comp_attente = (int) $mysqli->query("SELECT COUNT(*) FROM membre_competences WHERE statut_validation = 'en_attente'")->fetch_row()[0];
    $nb_projets_attente = (int) $mysqli->query("SELECT COUNT(*) FROM projets WHERE statut_validation = 'en_attente'")->fetch_row()[0];
    $nb_defis_publies = (int) $mysqli->query("SELECT COUNT(*) FROM defis_senegal WHERE publie = 1")->fetch_row()[0];
    if ($resAud = $mysqli->query("SELECT action, entity_type, entity_id, details, created_at FROM audit_logs ORDER BY created_at DESC LIMIT 5")) {
        $derniers_audits = $resAud->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
    error_log('CSLMDB admin index phase1 stats warning: ' . $e->getMessage());
}

$role_admin_code = cslmdb_role_admin();
$role_admin_label = cslmdb_roles_admin_labels()[$role_admin_code] ?? 'Administrateur';

// Titre de la page pour l'affichage dans l'en-tête
$titre_page = "Administration";

// Inclure l'en-tête
require_once '../includes/header.php';
?>

<!-- En-tête Dashboard Tailwind -->
<div class="tw-relative tw-overflow-hidden tw-rounded-2xl tw-border tw-border-slate-700/60 tw-bg-gradient-to-br tw-from-slate-900/95 tw-via-[#0b1f3a]/90 tw-to-slate-900/95 tw-p-6 tw-mb-6 tw-shadow-xl">
    <div class="tw-flex tw-flex-wrap tw-items-center tw-justify-between tw-gap-4">
        <div>
            <span class="tw-inline-flex tw-items-center tw-gap-1.5 tw-text-xs tw-font-mono tw-uppercase tw-tracking-widest tw-text-[#64ffda] tw-mb-1">
                <i class="fas fa-terminal"></i> Console de Pilotage • CSLMDB
            </span>
            <h1 class="tw-text-2xl sm:tw-text-3xl tw-font-bold tw-text-white tw-m-0">Tableau de bord d'administration</h1>
            <p class="tw-text-sm tw-text-slate-400 tw-mt-1 tw-mb-0">Supervision en temps réel des membres, cartes QR, projets, Alumni et activités du club.</p>
        </div>
        <div class="tw-flex tw-items-center tw-gap-2.5 tw-flex-wrap">
            <span class="tw-inline-flex tw-items-center tw-gap-2 tw-rounded-full tw-border tw-border-cyan-400/30 tw-bg-cyan-950/60 tw-px-4 tw-py-2 tw-text-xs tw-font-semibold tw-text-cyan-300">
                <i class="fas fa-user-shield"></i> <?php echo htmlspecialchars($role_admin_label); ?>
            </span>
            <a href="../index.php" target="_blank" rel="noopener noreferrer" class="tw-inline-flex tw-items-center tw-gap-2 tw-rounded-full tw-border tw-border-slate-600/70 tw-bg-slate-800/70 hover:tw-bg-slate-700/80 tw-px-4 tw-py-2 tw-text-xs tw-font-semibold tw-text-slate-200 tw-no-underline tw-transition">
                <i class="fas fa-globe tw-text-[#64ffda]"></i> Site public
            </a>
        </div>
    </div>
</div>

<!-- Indicateurs principaux -->
<div class="tw-grid tw-grid-cols-1 sm:tw-grid-cols-2 lg:tw-grid-cols-4 tw-gap-4 tw-mb-6">
    <div class="tw-rounded-2xl tw-border tw-border-sky-500/25 tw-bg-slate-900/80 tw-p-5 tw-backdrop-blur hover:tw-border-sky-400/50 tw-transition">
        <div class="tw-flex tw-items-center tw-justify-between tw-mb-3">
            <span class="tw-text-xs tw-font-semibold tw-uppercase tw-tracking-wider tw-text-slate-400">Membres actifs</span>
            <span class="tw-w-10 tw-h-10 tw-rounded-xl tw-bg-sky-500/15 tw-text-sky-400 tw-flex tw-items-center tw-justify-center"><i class="fas fa-users"></i></span>
        </div>
        <div class="tw-text-3xl tw-font-extrabold tw-text-white"><?php echo $nombre_membres_valides; ?></div>
        <div class="tw-text-xs tw-text-sky-300/80 tw-mt-1">Validés dans l'écosystème</div>
    </div>

    <div class="tw-rounded-2xl tw-border tw-border-amber-500/25 tw-bg-slate-900/80 tw-p-5 tw-backdrop-blur hover:tw-border-amber-400/50 tw-transition">
        <div class="tw-flex tw-items-center tw-justify-between tw-mb-3">
            <span class="tw-text-xs tw-font-semibold tw-uppercase tw-tracking-wider tw-text-slate-400">En attente</span>
            <span class="tw-w-10 tw-h-10 tw-rounded-xl tw-bg-amber-500/15 tw-text-amber-400 tw-flex tw-items-center tw-justify-center"><i class="fas fa-user-clock"></i></span>
        </div>
        <div class="tw-text-3xl tw-font-extrabold tw-text-amber-300"><?php echo $nombre_candidatures_attente; ?></div>
        <div class="tw-text-xs tw-text-slate-400 tw-mt-1">Candidatures à examiner</div>
    </div>

    <div class="tw-rounded-2xl tw-border tw-border-emerald-500/25 tw-bg-slate-900/80 tw-p-5 tw-backdrop-blur hover:tw-border-emerald-400/50 tw-transition">
        <div class="tw-flex tw-items-center tw-justify-between tw-mb-3">
            <span class="tw-text-xs tw-font-semibold tw-uppercase tw-tracking-wider tw-text-slate-400">Projets</span>
            <span class="tw-w-10 tw-h-10 tw-rounded-xl tw-bg-emerald-500/15 tw-text-emerald-400 tw-flex tw-items-center tw-justify-center"><i class="fas fa-flask"></i></span>
        </div>
        <div class="tw-text-3xl tw-font-extrabold tw-text-emerald-300"><?php echo $nombre_projets; ?></div>
        <div class="tw-text-xs tw-text-slate-400 tw-mt-1">Innovation Lab</div>
    </div>

    <div class="tw-rounded-2xl tw-border tw-border-cyan-500/25 tw-bg-slate-900/80 tw-p-5 tw-backdrop-blur hover:tw-border-cyan-400/50 tw-transition">
        <div class="tw-flex tw-items-center tw-justify-between tw-mb-3">
            <span class="tw-text-xs tw-font-semibold tw-uppercase tw-tracking-wider tw-text-slate-400">Articles &amp; Infos</span>
            <span class="tw-w-10 tw-h-10 tw-rounded-xl tw-bg-cyan-500/15 tw-text-cyan-300 tw-flex tw-items-center tw-justify-center"><i class="fas fa-newspaper"></i></span>
        </div>
        <div class="tw-text-3xl tw-font-extrabold tw-text-cyan-300"><?php echo $nombre_informations; ?></div>
        <div class="tw-text-xs tw-text-slate-400 tw-mt-1">Publications du club</div>
    </div>
</div>

<!-- Répartition des membres par profil -->
<div class="tw-grid tw-grid-cols-1 md:tw-grid-cols-3 tw-gap-4 tw-mb-6">
    <a href="gestion-membres.php?tab=valides&amp;profil=eleve" class="tw-no-underline tw-group">
        <div class="tw-rounded-2xl tw-border tw-border-slate-700/60 tw-bg-slate-900/70 group-hover:tw-border-sky-400/60 tw-p-4 tw-flex tw-items-center tw-justify-between tw-transition">
            <div>
                <div class="tw-text-xs tw-uppercase tw-tracking-wider tw-font-bold tw-text-slate-400">Élèves inscrits</div>
                <div class="tw-text-2xl tw-font-bold tw-text-sky-400 tw-mt-1"><?php echo $stats_profils['eleve']; ?></div>
            </div>
            <span class="tw-w-12 tw-h-12 tw-rounded-full tw-bg-sky-500/15 tw-text-sky-400 tw-flex tw-items-center tw-justify-center tw-text-lg"><i class="fas fa-user-graduate"></i></span>
        </div>
    </a>
    <a href="gestion-membres.php?tab=valides&amp;profil=professeur" class="tw-no-underline tw-group">
        <div class="tw-rounded-2xl tw-border tw-border-slate-700/60 tw-bg-slate-900/70 group-hover:tw-border-amber-400/60 tw-p-4 tw-flex tw-items-center tw-justify-between tw-transition">
            <div>
                <div class="tw-text-xs tw-uppercase tw-tracking-wider tw-font-bold tw-text-slate-400">Professeurs</div>
                <div class="tw-text-2xl tw-font-bold tw-text-amber-300 tw-mt-1"><?php echo $stats_profils['professeur']; ?></div>
            </div>
            <span class="tw-w-12 tw-h-12 tw-rounded-full tw-bg-amber-500/15 tw-text-amber-300 tw-flex tw-items-center tw-justify-center tw-text-lg"><i class="fas fa-chalkboard-teacher"></i></span>
        </div>
    </a>
    <a href="gestion-membres.php?tab=valides&amp;profil=autre" class="tw-no-underline tw-group">
        <div class="tw-rounded-2xl tw-border tw-border-slate-700/60 tw-bg-slate-900/70 group-hover:tw-border-cyan-400/60 tw-p-4 tw-flex tw-items-center tw-justify-between tw-transition">
            <div>
                <div class="tw-text-xs tw-uppercase tw-tracking-wider tw-font-bold tw-text-slate-400">Autres membres</div>
                <div class="tw-text-2xl tw-font-bold tw-text-cyan-300 tw-mt-1"><?php echo $stats_profils['autre']; ?></div>
            </div>
            <span class="tw-w-12 tw-h-12 tw-rounded-full tw-bg-cyan-500/15 tw-text-cyan-300 tw-flex tw-items-center tw-justify-center tw-text-lg"><i class="fas fa-user-tie"></i></span>
        </div>
    </a>
</div>

<!-- Statistiques Cartes de Membres -->
<div class="tw-grid tw-grid-cols-1 md:tw-grid-cols-3 tw-gap-4 tw-mb-8">
    <div class="tw-rounded-2xl tw-border tw-border-blue-500/30 tw-bg-gradient-to-br tw-from-[#071f47] tw-to-[#0b336b] tw-p-5 tw-text-center tw-shadow-lg">
        <div class="tw-text-3xl tw-font-extrabold tw-text-cyan-300 tw-mb-1"><?php echo $stats_cartes['total_cartes']; ?></div>
        <h2 class="tw-text-xs tw-font-bold tw-uppercase tw-tracking-wider tw-text-slate-300 tw-mb-3">Cartes générées</h2>
        <a href="gestion-cartes.php" class="tw-inline-flex tw-items-center tw-gap-1.5 tw-rounded-full tw-border tw-border-cyan-300/50 tw-px-4 tw-py-1.5 tw-text-xs tw-font-semibold tw-text-cyan-200 hover:tw-bg-cyan-400/20 tw-no-underline tw-transition">
            <i class="fas fa-id-card"></i> Voir les cartes
        </a>
    </div>
    <div class="tw-rounded-2xl tw-border tw-border-emerald-500/30 tw-bg-gradient-to-br tw-from-[#062f26] tw-to-[#0b4d3e] tw-p-5 tw-text-center tw-shadow-lg">
        <div class="tw-text-3xl tw-font-extrabold tw-text-emerald-300 tw-mb-1"><?php echo $stats_cartes['actifs']; ?></div>
        <h2 class="tw-text-xs tw-font-bold tw-uppercase tw-tracking-wider tw-text-slate-300 tw-mb-2">Cartes actives</h2>
        <span class="tw-text-xs tw-text-emerald-200/80">Membres actifs vérifiables par QR</span>
    </div>
    <div class="tw-rounded-2xl tw-border tw-border-rose-500/30 tw-bg-gradient-to-br tw-from-[#3b1219] tw-to-[#5c1a24] tw-p-5 tw-text-center tw-shadow-lg">
        <div class="tw-text-3xl tw-font-extrabold tw-text-rose-300 tw-mb-1"><?php echo $stats_cartes['suspendus']; ?></div>
        <h2 class="tw-text-xs tw-font-bold tw-uppercase tw-tracking-wider tw-text-slate-300 tw-mb-2">Cartes suspendues</h2>
        <span class="tw-text-xs tw-text-rose-200/80">Expirées : <?php echo $stats_cartes['expires']; ?></span>
    </div>
</div>

<!-- Actions rapides Tailwind -->
<div class="tw-rounded-2xl tw-border tw-border-slate-700/60 tw-bg-slate-900/80 tw-backdrop-blur tw-mb-8 tw-overflow-hidden tw-shadow-xl">
    <div class="tw-px-5 tw-py-4 tw-border-b tw-border-slate-700/60 tw-bg-slate-950/60 tw-flex tw-items-center tw-justify-between">
        <h2 class="tw-text-base tw-font-bold tw-text-white tw-m-0 tw-flex tw-items-center tw-gap-2">
            <i class="fas fa-th-large tw-text-[#64ffda]"></i> Actions rapides &amp; Modules
        </h2>
        <span class="tw-text-xs tw-font-mono tw-text-slate-400">Accès selon vos permissions</span>
    </div>
    <div class="tw-p-5">
        <div class="tw-grid tw-grid-cols-1 sm:tw-grid-cols-2 lg:tw-grid-cols-3 tw-gap-3">
            <a href="gestion-membres.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-sky-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-users tw-text-sky-400"></i> <span>Gérer les membres</span>
            </a>
            <a href="gestion-cartes.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-sky-500/40 tw-bg-sky-600/20 hover:tw-bg-sky-600/30 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-white tw-no-underline tw-transition">
                <i class="fas fa-id-card tw-text-sky-300"></i> <span>Gérer les cartes (<?php echo $stats_cartes['total_cartes']; ?>)</span>
            </a>
            <a href="gestion-projets.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-emerald-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-flask tw-text-emerald-400"></i> <span>Innovation Lab<?php echo $nb_projets_attente > 0 ? ' (' . $nb_projets_attente . ' idées)' : ''; ?></span>
            </a>
            <?php if (cslmdb_a_permission('defis')): ?>
            <a href="gestion-defis.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-sky-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-flag tw-text-amber-400"></i> <span>12 Défis du Sénégal (<?php echo $nb_defis_publies; ?>)</span>
            </a>
            <?php endif; ?>
            <a href="gestion-informations.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-sky-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-newspaper tw-text-cyan-400"></i> <span>Gérer les informations</span>
            </a>
            <a href="gestion-galerie.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-sky-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-images tw-text-indigo-400"></i> <span>Gérer la galerie</span>
            </a>
            <?php if (cslmdb_a_permission('alumni')): ?>
            <a href="gestion-alumni.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-sky-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-graduation-cap tw-text-sky-400"></i> <span>Alumni &amp; Frise (<?php echo $nb_alumni_valides; ?><?php echo $nb_alumni_attente > 0 ? ' • ' . $nb_alumni_attente . ' en attente' : ''; ?>)</span>
            </a>
            <a href="gestion-diplomes.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-amber-500/35 tw-bg-amber-500/10 hover:tw-bg-amber-500/20 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-amber-200 tw-no-underline tw-transition">
                <i class="fas fa-award tw-text-amber-400"></i> <span>Distinctions des Alumni</span>
            </a>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('organisation_commission')): ?>
            <a href="gestion-organisation.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-sky-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-sitemap tw-text-cyan-400"></i> <span>Commissions &amp; Bureau (<?php echo $nb_commissions_actives; ?>)</span>
            </a>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('roles') || cslmdb_a_permission('audit') || cslmdb_a_permission('membres')): ?>
            <a href="gestion-roles.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-sky-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-user-shield tw-text-purple-400"></i> <span>Rôles, Compétences &amp; Audit<?php echo $nb_comp_attente > 0 ? ' (' . $nb_comp_attente . ' en attente)' : ''; ?></span>
            </a>
            <?php endif; ?>
            <a href="../annuaire.php" target="_blank" rel="noopener noreferrer" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-slate-500 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-200 tw-no-underline tw-transition">
                <i class="fas fa-address-book tw-text-slate-400"></i> <span>Voir l'annuaire</span>
            </a>
            <?php if (cslmdb_a_permission('academy') || cslmdb_a_permission('challenges')): ?>
            <a href="gestion-academy.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-cyan-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-graduation-cap tw-text-cyan-400"></i> <span>Academy &amp; Challenges</span>
            </a>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('events')): ?>
            <a href="gestion-agenda.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-cyan-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-calendar-check tw-text-cyan-400"></i> <span>Agenda &amp; Événements</span>
            </a>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('presences')): ?>
            <a href="gestion-presences.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-emerald-500/35 tw-bg-emerald-500/10 hover:tw-bg-emerald-500/20 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-emerald-200 tw-no-underline tw-transition">
                <i class="fas fa-qrcode tw-text-emerald-400"></i> <span>Présences QR</span>
            </a>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('distinctions')): ?>
            <a href="gestion-palmares.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-amber-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-medal tw-text-amber-400"></i> <span>Palmarès &amp; Prix</span>
            </a>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('moderation')): ?>
            <a href="gestion-communaute.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-rose-500/30 tw-bg-rose-500/10 hover:tw-bg-rose-500/20 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-rose-200 tw-no-underline tw-transition">
                <i class="fas fa-shield-alt tw-text-rose-400"></i> <span>Modération Forum/Mentors</span>
            </a>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('media') || cslmdb_a_permission('bibliotheque')): ?>
            <a href="gestion-media-biblio.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-cyan-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-book-open tw-text-cyan-400"></i> <span>Media &amp; Bibliothèque</span>
            </a>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('partenaires')): ?>
            <a href="gestion-partenaires.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-cyan-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-network-wired tw-text-cyan-400"></i> <span>Réseau &amp; Partenaires</span>
            </a>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('dashboard')): ?>
            <a href="../impact.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-slate-700/60 tw-bg-slate-800/50 hover:tw-bg-slate-800 hover:tw-border-cyan-400/50 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-slate-100 tw-no-underline tw-transition">
                <i class="fas fa-chart-line tw-text-cyan-400"></i> <span>Observatoire Impact (Admin)</span>
            </a>
            <?php endif; ?>
            <?php if ($nombre_candidatures_attente > 0): ?>
            <a href="gestion-membres.php?tab=attente" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-emerald-400/50 tw-bg-emerald-600/25 hover:tw-bg-emerald-600/35 tw-px-4 tw-py-3.5 tw-text-sm tw-font-bold tw-text-emerald-200 tw-no-underline tw-transition">
                <i class="fas fa-user-check tw-text-emerald-300"></i> <span>Valider les candidatures (<?php echo $nombre_candidatures_attente; ?>)</span>
            </a>
            <?php endif; ?>
            <a href="gestion-messages.php" class="tw-flex tw-items-center tw-gap-3 tw-rounded-xl tw-border tw-border-cyan-400/40 tw-bg-cyan-600/20 hover:tw-bg-cyan-600/30 tw-px-4 tw-py-3.5 tw-text-sm tw-font-semibold tw-text-cyan-100 tw-no-underline tw-transition">
                <i class="fas fa-envelope tw-text-cyan-300"></i> <span>Messages de contact<?php echo $nombre_messages_non_lus > 0 ? ' (' . $nombre_messages_non_lus . ' non lus)' : ''; ?></span>
            </a>
        </div>
    </div>
</div>

<?php if ($nombre_candidatures_attente > 0): ?>
<div class="card shadow-sm border-0 mb-4">
    <div class="card-header bg-warning text-dark">
        <h2 class="h5 mb-0">Candidatures récentes en attente</h2>
    </div>
    <div class="card-body px-0 pb-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Nom</th>
                        <th>Prénom</th>
                        <th>Type</th>
                        <th>Profil / Détails</th>
                        <th>Email</th>
                        <th>Date de candidature</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    // Récupérer les 5 dernières candidatures en attente
                    $stmt = $mysqli->prepare("
                        SELECT * FROM membres 
                        WHERE statut = 'en_attente' 
                        ORDER BY date_candidature DESC 
                        LIMIT 5
                    ");
                    $stmt->execute();
                    $candidatures = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                    
                    foreach ($candidatures as $candidature):
                        $badge_p = cslmdb_badge_profile_type($candidature['profile_type'] ?? 'eleve');
                    ?>
                    <tr>
                        <td><?php echo e($candidature['nom']); ?></td>
                        <td><?php echo e($candidature['prenom']); ?></td>
                        <td>
                            <span class="badge bg-<?php echo htmlspecialchars($badge_p['bs_class']); ?>">
                                <i class="fas <?php echo htmlspecialchars($badge_p['icon']); ?> me-1"></i><?php echo htmlspecialchars($badge_p['label']); ?>
                            </span>
                        </td>
                        <td><?php echo e(cslmdb_resumer_profil_membre($candidature)); ?></td>
                        <td><?php echo e($candidature['email'] ?: 'Non renseigné'); ?></td>
                        <td><?php echo formaterDate($candidature['date_candidature']); ?></td>
                        <td>
                            <div class="d-flex gap-1">
                                <form method="post" action="gestion-membres.php" class="d-inline" onsubmit="return confirm('Valider ce membre et générer sa carte officielle ?');">
                                    <?php echo cslmdb_csrf_input(); ?>
                                    <input type="hidden" name="action" value="valider">
                                    <input type="hidden" name="id" value="<?php echo (int) $candidature['id']; ?>">
                                    <input type="hidden" name="tab" value="attente">
                                    <button type="submit" class="btn btn-sm btn-success" title="Valider et générer la carte">
                                        <i class="fas fa-check"></i>
                                    </button>
                                </form>
                                <form method="post" action="gestion-membres.php" class="d-inline" onsubmit="return confirm('Refuser cette candidature ?');">
                                    <?php echo cslmdb_csrf_input(); ?>
                                    <input type="hidden" name="action" value="refuser">
                                    <input type="hidden" name="id" value="<?php echo (int) $candidature['id']; ?>">
                                    <input type="hidden" name="tab" value="attente">
                                    <button type="submit" class="btn btn-sm btn-danger" title="Refuser">
                                        <i class="fas fa-times"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        
        <?php if (count($candidatures) < $nombre_candidatures_attente): ?>
            <div class="text-center p-3">
                <a href="gestion-membres.php?tab=attente" class="btn btn-outline-primary">Voir toutes les candidatures</a>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="card shadow-sm border-0 mb-4">
    <div class="card-header bg-success text-white">
        <h2 class="h5 mb-0">Derniers projets ajoutés</h2>
    </div>
    <div class="card-body px-0 pb-0">
        <?php
        // Récupérer les 3 derniers projets
        $stmt = $mysqli->query("SELECT * FROM projets ORDER BY date_creation DESC LIMIT 3");
        $projets = $stmt->fetch_all(MYSQLI_ASSOC);
        
        if (count($projets) > 0):
        ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Titre</th>
                        <th>Date de création</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($projets as $projet): ?>
                    <tr>
                        <td><?php echo e($projet['titre']); ?></td>
                        <td><?php echo formaterDate($projet['date_creation']); ?></td>
                        <td>
                            <div class="d-flex gap-1">
                                <a href="../projets.php?id=<?php echo (int) $projet['id']; ?>" class="btn btn-sm btn-secondary" target="_blank" rel="noopener noreferrer">
                                    <i class="fas fa-eye"></i>
                                </a>
                                <a href="modifier-projet.php?id=<?php echo (int) $projet['id']; ?>" class="btn btn-sm btn-primary">
                                    <i class="fas fa-edit"></i>
                                </a>
                                <form method="post" action="gestion-projets.php" class="d-inline" onsubmit="return confirm('Supprimer définitivement ce projet ?');">
                                    <?php echo cslmdb_csrf_input(); ?>
                                    <input type="hidden" name="action" value="supprimer">
                                    <input type="hidden" name="id" value="<?php echo (int) $projet['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        
        <div class="text-center p-3">
            <a href="gestion-projets.php" class="btn btn-outline-primary">Voir tous les projets</a>
        </div>
        <?php else: ?>
        <div class="text-center p-4">
            <p>Aucun projet n'a été ajouté pour le moment.</p>
            <a href="ajouter-projet.php" class="btn btn-success">
                <i class="fas fa-plus me-2"></i> Ajouter un nouveau projet
            </a>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($derniers_audits)): ?>
<div class="card shadow-sm border-0 mb-4">
    <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0"><i class="fas fa-clipboard-list text-info me-2"></i>Journal d'audit récent</h2>
        <span class="badge bg-secondary">5 dernières actions</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Action</th>
                        <th>Cible</th>
                        <th>Détails</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($derniers_audits as $aud): ?>
                    <tr>
                        <td><span class="badge bg-dark font-monospace"><?php echo htmlspecialchars($aud['action']); ?></span></td>
                        <td><?php echo htmlspecialchars($aud['entity_type'] . (!empty($aud['entity_id']) ? ' #' . (int) $aud['entity_id'] : '')); ?></td>
                        <td class="text-muted small"><?php echo htmlspecialchars(mb_strimwidth((string) ($aud['details'] ?? ''), 0, 80, '...')); ?></td>
                        <td class="small text-muted"><?php echo htmlspecialchars((string) $aud['created_at']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<?php
// Inclure le pied de page
require_once '../includes/footer.php';
?>
