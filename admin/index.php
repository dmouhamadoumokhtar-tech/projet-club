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

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <h1 class="h2 mb-0">Tableau de bord d'administration</h1>
    <span class="badge bg-dark border border-info text-info px-3 py-2">
        <i class="fas fa-user-shield me-1"></i> <?php echo htmlspecialchars($role_admin_label); ?>
    </span>
</div>

<div class="row row-cols-1 row-cols-md-2 row-cols-lg-4 g-4 mb-5">
    <div class="col">
        <div class="card h-100 border-0 shadow-sm">
            <div class="card-body text-center">
                <div class="display-4 text-primary mb-2"><?php echo $nombre_membres_valides; ?></div>
                <h2 class="h5">Membres actifs</h2>
                <i class="fas fa-users fa-2x text-primary mt-2"></i>
            </div>
        </div>
    </div>
    
    <div class="col">
        <div class="card h-100 border-0 shadow-sm">
            <div class="card-body text-center">
                <div class="display-4 text-warning mb-2"><?php echo $nombre_candidatures_attente; ?></div>
                <h2 class="h5">Candidatures en attente</h2>
                <i class="fas fa-user-clock fa-2x text-warning mt-2"></i>
            </div>
        </div>
    </div>
    
    <div class="col">
        <div class="card h-100 border-0 shadow-sm">
            <div class="card-body text-center">
                <div class="display-4 text-success mb-2"><?php echo $nombre_projets; ?></div>
                <h2 class="h5">Projets</h2>
                <i class="fas fa-flask fa-2x text-success mt-2"></i>
            </div>
        </div>
    </div>
    
    <div class="col">
        <div class="card h-100 border-0 shadow-sm">
            <div class="card-body text-center">
                <div class="display-4 text-info mb-2"><?php echo $nombre_informations; ?></div>
                <h2 class="h5">Articles d'information</h2>
                <i class="fas fa-newspaper fa-2x text-info mt-2"></i>
            </div>
        </div>
    </div>
</div>

<!-- Répartition des membres par profil -->
<div class="row row-cols-1 row-cols-md-3 g-3 mb-4">
    <div class="col">
        <a href="gestion-membres.php?tab=valides&amp;profil=eleve" class="text-decoration-none">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body d-flex align-items-center justify-content-between">
                    <div>
                        <div class="small text-muted text-uppercase fw-bold">Élèves inscrits</div>
                        <div class="h3 fw-bold text-primary mb-0"><?php echo $stats_profils['eleve']; ?></div>
                    </div>
                    <span class="badge bg-primary p-3 rounded-circle"><i class="fas fa-user-graduate fa-lg"></i></span>
                </div>
            </div>
        </a>
    </div>
    <div class="col">
        <a href="gestion-membres.php?tab=valides&amp;profil=professeur" class="text-decoration-none">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body d-flex align-items-center justify-content-between">
                    <div>
                        <div class="small text-muted text-uppercase fw-bold">Professeurs</div>
                        <div class="h3 fw-bold text-warning mb-0"><?php echo $stats_profils['professeur']; ?></div>
                    </div>
                    <span class="badge bg-warning text-dark p-3 rounded-circle"><i class="fas fa-chalkboard-teacher fa-lg"></i></span>
                </div>
            </div>
        </a>
    </div>
    <div class="col">
        <a href="gestion-membres.php?tab=valides&amp;profil=autre" class="text-decoration-none">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body d-flex align-items-center justify-content-between">
                    <div>
                        <div class="small text-muted text-uppercase fw-bold">Autres membres</div>
                        <div class="h3 fw-bold text-info mb-0"><?php echo $stats_profils['autre']; ?></div>
                    </div>
                    <span class="badge bg-info text-dark p-3 rounded-circle"><i class="fas fa-user-tie fa-lg"></i></span>
                </div>
            </div>
        </a>
    </div>
</div>

<!-- Statistiques Cartes de Membres -->
<div class="row row-cols-1 row-cols-md-3 g-4 mb-5">
    <div class="col">
        <div class="card h-100 border-0 shadow-sm" style="background:linear-gradient(135deg,#071f47,#0b336b);color:#fff;">
            <div class="card-body text-center">
                <div class="display-5 fw-bold text-info mb-1"><?php echo $stats_cartes['total_cartes']; ?></div>
                <h2 class="h6 text-uppercase text-white-50 mb-2">Cartes générées</h2>
                <a href="gestion-cartes.php" class="btn btn-sm btn-outline-info rounded-pill px-3">
                    <i class="fas fa-id-card me-1"></i> Voir les cartes
                </a>
            </div>
        </div>
    </div>
    <div class="col">
        <div class="card h-100 border-0 shadow-sm" style="background:linear-gradient(135deg,#062f26,#0b4d3e);color:#fff;">
            <div class="card-body text-center">
                <div class="display-5 fw-bold text-success mb-1"><?php echo $stats_cartes['actifs']; ?></div>
                <h2 class="h6 text-uppercase text-white-50 mb-2">Cartes actives</h2>
                <span class="small text-white-50">Membres actifs vérifiables par QR</span>
            </div>
        </div>
    </div>
    <div class="col">
        <div class="card h-100 border-0 shadow-sm" style="background:linear-gradient(135deg,#3b1219,#5c1a24);color:#fff;">
            <div class="card-body text-center">
                <div class="display-5 fw-bold text-danger mb-1"><?php echo $stats_cartes['suspendus']; ?></div>
                <h2 class="h6 text-uppercase text-white-50 mb-2">Cartes suspendues</h2>
                <span class="small text-white-50">Expirées : <?php echo $stats_cartes['expires']; ?></span>
            </div>
        </div>
    </div>
</div>

<div class="card shadow-sm border-0 mb-4">
    <div class="card-header bg-primary text-white">
        <h2 class="h5 mb-0">Actions rapides</h2>
    </div>
    <div class="card-body">
        <div class="row g-2">
            <div class="col-md-4 mb-2">
                <a href="gestion-membres.php" class="btn btn-outline-primary d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-users"></i> Gérer les membres
                </a>
            </div>
            <div class="col-md-4 mb-2">
                <a href="gestion-cartes.php" class="btn btn-primary d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-id-card"></i> Gérer les cartes (<?php echo $stats_cartes['total_cartes']; ?>)
                </a>
            </div>
            <div class="col-md-4 mb-2">
                <a href="gestion-projets.php" class="btn btn-outline-primary d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-flask"></i> Innovation Lab<?php echo $nb_projets_attente > 0 ? ' (' . $nb_projets_attente . ' idées)' : ''; ?>
                </a>
            </div>
            <?php if (cslmdb_a_permission('defis')): ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-defis.php" class="btn btn-outline-primary d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-flag"></i> 12 Défis du Sénégal (<?php echo $nb_defis_publies; ?>)
                </a>
            </div>
            <?php endif; ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-informations.php" class="btn btn-outline-primary d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-newspaper"></i> Gérer les informations
                </a>
            </div>
            <div class="col-md-4 mb-2">
                <a href="gestion-galerie.php" class="btn btn-outline-primary d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-images"></i> Gérer la galerie
                </a>
            </div>
            <?php if (cslmdb_a_permission('alumni')): ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-alumni.php" class="btn btn-outline-primary d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-graduation-cap"></i> Alumni &amp; Frise (<?php echo $nb_alumni_valides; ?><?php echo $nb_alumni_attente > 0 ? ' • ' . $nb_alumni_attente . ' en attente' : ''; ?>)
                </a>
            </div>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('organisation_commission')): ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-organisation.php" class="btn btn-outline-primary d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-sitemap"></i> Commissions &amp; Bureau (<?php echo $nb_commissions_actives; ?>)
                </a>
            </div>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('roles') || cslmdb_a_permission('audit') || cslmdb_a_permission('membres')): ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-roles.php" class="btn btn-outline-primary d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-user-shield"></i> Rôles, Compétences &amp; Audit<?php echo $nb_comp_attente > 0 ? ' (' . $nb_comp_attente . ' en attente)' : ''; ?>
                </a>
            </div>
            <?php endif; ?>
            <div class="col-md-4 mb-2">
                <a href="../annuaire.php" target="_blank" rel="noopener noreferrer" class="btn btn-outline-secondary d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-address-book"></i> Voir l'annuaire
                </a>
            </div>
            <?php if (cslmdb_a_permission('academy') || cslmdb_a_permission('challenges')): ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-academy.php" class="btn btn-outline-info d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-graduation-cap"></i> Academy &amp; Challenges
                </a>
            </div>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('events')): ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-agenda.php" class="btn btn-outline-info d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-calendar-check"></i> Agenda &amp; Événements
                </a>
            </div>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('presences')): ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-presences.php" class="btn btn-outline-success d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-qrcode"></i> Présences QR
                </a>
            </div>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('distinctions')): ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-palmares.php" class="btn btn-outline-warning d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-medal"></i> Palmarès &amp; Prix
                </a>
            </div>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('moderation')): ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-communaute.php" class="btn btn-outline-danger d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-shield-alt"></i> Modération Forum/Mentors
                </a>
            </div>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('media') || cslmdb_a_permission('bibliotheque')): ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-media-biblio.php" class="btn btn-outline-info d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-book-open"></i> Media &amp; Bibliothèque
                </a>
            </div>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('partenaires')): ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-partenaires.php" class="btn btn-outline-info d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-network-wired"></i> Réseau &amp; Partenaires
                </a>
            </div>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('info_lmdb')): ?>
            <div class="col-md-4 mb-2">
                <a href="gestion-info-lmdb.php" class="btn btn-outline-warning d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-bullhorn"></i> Info-LMDB (Lycée &amp; Hall)
                </a>
            </div>
            <?php endif; ?>
            <?php if (cslmdb_a_permission('dashboard')): ?>
            <div class="col-md-4 mb-2">
                <a href="../impact.php" class="btn btn-outline-info d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                    <i class="fas fa-chart-line"></i> Observatoire Impact (Admin)
                </a>
            </div>
            <?php endif; ?>
            <?php if ($nombre_candidatures_attente > 0): ?>
                <div class="col-md-6 mb-2">
                    <a href="gestion-membres.php?tab=attente" class="btn btn-success d-flex align-items-center justify-content-center gap-2 w-100 py-3">
                        <i class="fas fa-user-check"></i> Valider les candidatures (<?php echo $nombre_candidatures_attente; ?>)
                    </a>
                </div>
            <?php endif; ?>
            <div class="col-md-6 mb-2">
                <a href="gestion-messages.php" class="btn btn-info d-flex align-items-center justify-content-center gap-2 w-100 py-3 text-white">
                    <i class="fas fa-envelope"></i> Messages de contact<?php echo $nombre_messages_non_lus > 0 ? ' (' . $nombre_messages_non_lus . ' non lus)' : ''; ?>
                </a>
            </div>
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
