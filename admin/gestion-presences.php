<?php
/**
 * Administration — CSLMDB Attendance Manager (Gestion déléguée des présences QR)
 * - Création de réunions avec désignation d'agents de pointage (>= 3 recommandés, sans limite)
 * - Gestion des statuts d'agents avant et pendant la réunion (en attente, actif, suspendu, révoqué)
 * - Suivi temps réel (5s), scanner responsable, clôture consolidée & calcul auto des absents
 * - Corrections exceptionnelles justifiées & journalisées dans audit_logs
 * - Exports Excel (CSV UTF-8 BOM) & PDF imprimable
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/cartes_membres.php';
require_once __DIR__ . '/../includes/plateforme.php';
require_once __DIR__ . '/../includes/modules/etape5_presences_palmares.php';
require_once __DIR__ . '/../includes/modules/attendance_manager.php';

cslmdb_assurer_schema_cartes($mysqli);
cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_attendance_manager($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
cslmdb_exiger_permission('presences');

$admin_id = (int)($_SESSION['admin_id'] ?? ($_SESSION['utilisateur_id'] ?? 0));
$types_act = cslmdb_activite_types_presence();
$statuts_agents = cslmdb_attendance_statuts_agent_labels();

// 1. Endpoint AJAX Scan Admin
if (isset($_GET['ajax_scan']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $raw = file_get_contents('php://input');
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        $data = $_POST;
    }

    if (!cslmdb_verifier_csrf($data['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Jeton CSRF invalide.']);
        exit;
    }

    $res = cslmdb_attendance_traiter_scan(
        $mysqli,
        (int)($data['seance_id'] ?? 0),
        (string)($data['code'] ?? ''),
        'admin',
        $admin_id,
        ['prefixe_photo' => '../', 'source_scan' => 'admin_web']
    );
    http_response_code((int)($res['http_code'] ?? 200));
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

// 2. Endpoint AJAX Suivi Live (actualisation temps réel)
if (isset($_GET['ajax_live'])) {
    header('Content-Type: application/json; charset=utf-8');
    $sid_live = (int)$_GET['ajax_live'];
    $suivi_live = cslmdb_attendance_donnees_suivi($mysqli, $sid_live, '../');
    if (!$suivi_live) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'Réunion introuvable.']);
        exit;
    }
    echo json_encode([
        'ok' => true,
        'est_cloturee' => $suivi_live['est_cloturee'],
        'total_attendus' => $suivi_live['total_attendus'],
        'counts' => $suivi_live['counts'],
        'nb_presents_total' => $suivi_live['nb_presents_total'],
        'nb_scans' => $suivi_live['nb_scans'],
        'dernier_scan_at' => $suivi_live['dernier_scan_at'] ? date('H:i:s', strtotime($suivi_live['dernier_scan_at'])) : '—',
        'agents' => array_map(static function ($a) {
            return [
                'id' => (int)$a['id'],
                'nom_complet' => trim($a['prenom'] . ' ' . $a['nom']),
                'numero_membre' => $a['numero_membre'] ?: '-',
                'statut' => $a['statut'],
                'nb_pointages' => (int)$a['nb_pointages']
            ];
        }, $suivi_live['agents']),
        'presences' => array_map(static function ($p) {
            return [
                'id' => (int)$p['id'],
                'photo_url' => $p['photo_url'],
                'nom_complet' => trim($p['prenom'] . ' ' . $p['nom']),
                'numero_membre' => $p['numero_membre'] ?: '-',
                'classe_serie' => trim((string)($p['classe'] ?: ucfirst($p['profile_type'])) . (!empty($p['serie']) ? ' ' . $p['serie'] : '')),
                'heure' => $p['statut_presence'] === 'absent' ? '—' : date('H:i:s', strtotime($p['heure_pointage'])),
                'agent_nom' => $p['agent_nom_complet'],
                'statut_presence' => $p['statut_presence'],
                'methode' => $p['methode'],
                'justification' => $p['justification'] ?: '',
                'corrige_par' => $p['corrige_par_nom'] ?: ''
            ];
        }, $suivi_live['presences']),
        'scans_log' => array_map(static function ($l) {
            return [
                'heure' => date('H:i:s', strtotime($l['created_at'])),
                'membre' => !empty($l['nom']) ? trim($l['prenom'] . ' ' . $l['nom']) : ($l['numero_membre'] ?: 'Inconnu'),
                'agent' => !empty($l['ag_nom']) ? trim($l['ag_prenom'] . ' ' . $l['ag_nom']) : ($l['admin_id'] ? 'Admin' : '—'),
                'resultat' => $l['resultat'],
                'message' => $l['message'],
                'source' => $l['source_scan']
            ];
        }, array_slice($suivi_live['scans_log'], 0, 40))
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 3. Export CSV Excel UTF-8 BOM (présents, absents, retards, agents, corrections — sans email/téléphone)
if (isset($_GET['export_csv'])) {
    $sid_exp = (int)$_GET['export_csv'];
    $suivi_exp = cslmdb_attendance_donnees_suivi($mysqli, $sid_exp, '../');
    if ($suivi_exp) {
        $ev = $suivi_exp['seance'];
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rapport-presences-reunion-' . $sid_exp . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");

        fputcsv($out, ['CSLMDB ATTENDANCE MANAGER — RAPPORT DE RÉUNION'], ';');
        fputcsv($out, ['Titre', $ev['titre'], 'Date', $ev['date_seance'], 'Lieu', $ev['lieu'], 'Statut', $suivi_exp['est_cloturee'] ? 'Clôturée' : 'Ouverte'], ';');
        fputcsv($out, ['Attendus', $suivi_exp['total_attendus'], 'Présents à l\'heure', $suivi_exp['counts']['present'], 'Retards', $suivi_exp['counts']['retard'], 'Absents', $suivi_exp['counts']['absent'], 'Scans effectués', $suivi_exp['nb_scans']], ';');
        fputcsv($out, [], ';');

        fputcsv($out, ['SYNTHÈSE AGENTS DE POINTAGE', 'Statut', 'Nb pointages réalisés', 'Désigné le'], ';');
        foreach ($suivi_exp['agents'] as $ag) {
            fputcsv($out, [
                trim($ag['prenom'] . ' ' . $ag['nom']) . ' (' . ($ag['numero_membre'] ?: '-') . ')',
                $ag['statut'],
                (int)$ag['nb_pointages'],
                $ag['date_designation']
            ], ';');
        }
        fputcsv($out, [], ';');

        fputcsv($out, ['Numéro Carte', 'Prénom', 'Nom', 'Profil', 'Classe & Série', 'Statut Présence', 'Heure d\'arrivée', 'Agent pointeur', 'Méthode', 'Auteur correction', 'Justification'], ';');
        foreach ($suivi_exp['presences'] as $r) {
            fputcsv($out, [
                $r['numero_membre'] ?: '-',
                $r['prenom'],
                $r['nom'],
                $r['profile_type'],
                trim((string)($r['classe'] ?: '-') . (!empty($r['serie']) ? ' ' . $r['serie'] : '')),
                $r['statut_presence'],
                $r['statut_presence'] === 'absent' ? '-' : $r['heure_pointage'],
                $r['agent_nom_complet'],
                $r['methode'],
                $r['corrige_par_nom'] ?: '',
                $r['justification'] ?: ''
            ], ';');
        }
        fclose($out);
        exit;
    }
}

$msg_succes = '';
$msg_erreur = '';

// 4. Actions POST Admin
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $msg_erreur = "Jeton de sécurité CSRF invalide.";
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'creer_seance') {
            $titre = trim((string)($_POST['titre'] ?? ''));
            $type_a = array_key_exists($_POST['type_activite'] ?? '', $types_act) ? $_POST['type_activite'] : 'reunion';
            $desc = trim((string)($_POST['description'] ?? ''));
            $date_jour = trim((string)($_POST['date_jour'] ?? date('Y-m-d')));
            $h_deb = trim((string)($_POST['heure_debut'] ?? '15:00'));
            $h_fin = trim((string)($_POST['heure_fin'] ?? '17:00'));
            $h_pdeb = trim((string)($_POST['heure_pointage_debut'] ?? ''));
            $h_pfin = trim((string)($_POST['heure_pointage_fin'] ?? ''));
            $h_lim = trim((string)($_POST['heure_limite_retard'] ?? ''));
            $tol = max(0, min(180, (int)($_POST['tolerance_retard_min'] ?? 15)));
            $lieu = trim((string)($_POST['lieu'] ?? 'Lycée Maba Diakhou Ba — Nioro du Rip'));
            $nb_souh = max(3, (int)($_POST['nb_agents_souhaite'] ?? 3));
            $agents_ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['agents_ids'] ?? [])), static fn($v) => $v > 0)));

            if ($titre === '' || $date_jour === '' || $h_deb === '') {
                $msg_erreur = "Titre, date et heure de début sont obligatoires.";
            } else {
                $ds_sql = date('Y-m-d H:i:s', strtotime("$date_jour $h_deb"));
                $hf_sql = $h_fin !== '' ? date('Y-m-d H:i:s', strtotime("$date_jour $h_fin")) : null;
                $pd_sql = $h_pdeb !== '' ? date('Y-m-d H:i:s', strtotime("$date_jour $h_pdeb")) : null;
                $pf_sql = $h_pfin !== '' ? date('Y-m-d H:i:s', strtotime("$date_jour $h_pfin")) : null;
                $hl_sql = $h_lim !== '' ? date('Y-m-d H:i:s', strtotime("$date_jour $h_lim")) : null;

                $st = $mysqli->prepare("INSERT INTO seances_presence (titre, description, type_activite, date_seance, heure_fin, pointage_debut, pointage_fin, heure_limite_retard, tolerance_retard_min, lieu, pointage_actif, nb_agents_souhaite, statut_reunion, cree_par) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, 'ouverte', ?)");
                $st->bind_param('ssssssssisii', $titre, $desc, $type_a, $ds_sql, $hf_sql, $pd_sql, $pf_sql, $hl_sql, $tol, $lieu, $nb_souh, $admin_id);
                $st->execute();
                $new_sid = (int)$mysqli->insert_id;
                $st->close();

                if (!empty($agents_ids)) {
                    $st_ag = $mysqli->prepare("INSERT INTO reunion_agents (seance_id, membre_id, statut, designe_par_admin_id, date_designation) VALUES (?, ?, 'actif', ?, NOW()) ON DUPLICATE KEY UPDATE statut='actif', revoque_at=NULL");
                    foreach ($agents_ids as $ag_id) {
                        $st_ag->bind_param('iii', $new_sid, $ag_id, $admin_id);
                        $st_ag->execute();
                        cslmdb_notifier($mysqli, 'membre', $ag_id, 'presences', 'Mission Agent de Pointage', "Vous êtes désigné agent de pointage pour « $titre » ($date_jour à $h_deb).", "pointage-agent.php?seance=$new_sid");
                    }
                    $st_ag->close();
                }

                cslmdb_log_audit($mysqli, 'reunion_creee', 'seances_presence', $new_sid, "Création réunion : $titre (" . count($agents_ids) . " agent(s))", 'admin', $admin_id);
                rediriger("gestion-presences.php?seance=$new_sid&ok=cree");
            }
        } elseif ($action === 'ajouter_agents') {
            $sid = (int)($_POST['seance_id'] ?? 0);
            $agents_ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['agents_ids'] ?? [])), static fn($v) => $v > 0)));
            if ($sid > 0 && !empty($agents_ids)) {
                $st_ag = $mysqli->prepare("INSERT INTO reunion_agents (seance_id, membre_id, statut, designe_par_admin_id, date_designation) VALUES (?, ?, 'actif', ?, NOW()) ON DUPLICATE KEY UPDATE statut='actif', revoque_at=NULL, designe_par_admin_id=VALUES(designe_par_admin_id)");
                foreach ($agents_ids as $ag_id) {
                    $st_ag->bind_param('iii', $sid, $ag_id, $admin_id);
                    $st_ag->execute();
                    cslmdb_notifier($mysqli, 'membre', $ag_id, 'presences', 'Désignation Agent de Pointage', "Votre accès au pointage QR a été activé pour la réunion #$sid.", "pointage-agent.php?seance=$sid");
                }
                $st_ag->close();
                cslmdb_log_audit($mysqli, 'agents_ajoutes', 'reunion_agents', $sid, count($agents_ids) . " agent(s) ajouté(s)/activé(s)", 'admin', $admin_id);
                $msg_succes = count($agents_ids) . " agent(s) ajouté(s) ou réactivé(s) pour cette réunion.";
            }
        } elseif ($action === 'statut_agent') {
            $ra_id = (int)($_POST['reunion_agent_id'] ?? 0);
            $sid = (int)($_POST['seance_id'] ?? 0);
            $nouv = array_key_exists($_POST['statut'] ?? '', $statuts_agents) ? $_POST['statut'] : 'revoque';
            $st = $mysqli->prepare("UPDATE reunion_agents SET statut = ?, revoque_at = IF(? = 'revoque', NOW(), NULL) WHERE id = ? AND seance_id = ?");
            $st->bind_param('ssii', $nouv, $nouv, $ra_id, $sid);
            $st->execute();
            $st->close();
            cslmdb_log_audit($mysqli, 'agent_statut_modifie', 'reunion_agents', $ra_id, "Réunion #$sid : agent -> $nouv", 'admin', $admin_id);
            $msg_succes = "Autorisation de l'agent mise à jour ($nouv). Effet immédiat.";
        } elseif ($action === 'toggle_pointage') {
            $sid = (int)($_POST['seance_id'] ?? 0);
            $actif = (int)($_POST['pointage_actif'] ?? 0);
            $statut_r = $actif ? 'ouverte' : 'suspendue';
            if ($actif) {
                $st = $mysqli->prepare("UPDATE seances_presence SET pointage_actif = 1, statut_reunion = IF(statut_reunion = 'cloturee', 'cloturee', 'ouverte'), pointage_debut = IF(pointage_debut IS NOT NULL AND pointage_debut > NOW(), NOW(), pointage_debut), pointage_fin = IF(pointage_fin IS NOT NULL AND pointage_fin < NOW(), NULL, pointage_fin) WHERE id = ?");
                $st->bind_param('i', $sid);
            } else {
                $st = $mysqli->prepare("UPDATE seances_presence SET pointage_actif = 0, statut_reunion = IF(statut_reunion = 'cloturee', 'cloturee', 'suspendue') WHERE id = ?");
                $st->bind_param('i', $sid);
            }
            $st->execute();
            $st->close();
            cslmdb_log_audit($mysqli, 'seance_pointage_toggle', 'seances_presence', $sid, "Pointage actif=$actif", 'admin', $admin_id);
            $msg_succes = $actif ? "Pointage ouvert immédiatement." : "Pointage mis en pause.";
        } elseif ($action === 'cloturer_reunion') {
            $sid = (int)($_POST['seance_id'] ?? 0);
            $res_c = cslmdb_attendance_cloturer_reunion($mysqli, $sid, $admin_id);
            $msg_succes = "Réunion clôturée et consolidée : {$res_c['nb_absents_inseres']} absence(s) calculée(s) sur {$res_c['total_attendus']} membre(s) attendu(s).";
        } elseif ($action === 'corriger_presence') {
            $pid = (int)($_POST['presence_id'] ?? 0);
            $st_p = in_array($_POST['statut_presence'] ?? '', ['present', 'retard', 'absent', 'excuse'], true) ? $_POST['statut_presence'] : 'present';
            $justif = trim((string)($_POST['justification'] ?? ''));
            if ($justif === '') {
                $msg_erreur = "Une justification est obligatoire pour toute correction manuelle exceptionnelle.";
            } else {
                $st = $mysqli->prepare("UPDATE presences SET statut_presence = ?, justification = ?, methode = 'correction_admin', corrige_par_admin_id = ?, corrige_at = NOW() WHERE id = ?");
                $st->bind_param('ssii', $st_p, $justif, $admin_id, $pid);
                $st->execute();
                $st->close();
                cslmdb_log_audit($mysqli, 'presence_corrigee', 'presences', $pid, "Correction exceptionnelle -> $st_p | Motif : $justif", 'admin', $admin_id);
                $msg_succes = "Correction exceptionnelle enregistrée et journalisée dans l'audit.";
            }
        } elseif ($action === 'importer_lot_offline') {
            $sid = (int)($_POST['seance_id'] ?? 0);
            if ($sid <= 0 || empty($_FILES['fichier_json']['tmp_name']) || !is_uploaded_file($_FILES['fichier_json']['tmp_name'])) {
                $msg_erreur = "Veuillez sélectionner un fichier JSON exporté par un agent.";
            } else {
                $raw_json = file_get_contents($_FILES['fichier_json']['tmp_name']);
                $pkg = json_decode((string)$raw_json, true);
                if (!is_array($pkg) || empty($pkg['scans']) || !is_array($pkg['scans'])) {
                    $msg_erreur = "Format de fichier hors-ligne invalide.";
                } else {
                    $agent_id_pkg = (int)($pkg['agent_membre_id'] ?? 0);
                    $acteur_type_imp = ($agent_id_pkg > 0 && cslmdb_attendance_verifier_agent($mysqli, $sid, $agent_id_pkg)) ? 'agent' : 'admin';
                    $acteur_id_imp = ($acteur_type_imp === 'agent') ? $agent_id_pkg : $admin_id;
                    $cnt_ok = 0; $cnt_dup = 0; $cnt_err = 0;
                    foreach ($pkg['scans'] as $sc) {
                        if (!is_array($sc) || empty($sc['code'])) continue;
                        $r_imp = cslmdb_attendance_traiter_scan($mysqli, $sid, (string)$sc['code'], $acteur_type_imp, $acteur_id_imp, [
                            'client_scan_uuid' => (string)($sc['uuid'] ?? ''),
                            'captured_at' => (string)($sc['captured_at'] ?? ''),
                            'source_scan' => 'offline_import',
                            'prefixe_photo' => '../'
                        ]);
                        if (!empty($r_imp['ok'])) $cnt_ok++;
                        elseif (!empty($r_imp['duplicate'])) $cnt_dup++;
                        else $cnt_err++;
                    }
                    cslmdb_log_audit($mysqli, 'offline_lot_importe', 'presences', $sid, "Import lot hors-ligne : $cnt_ok validé(s), $cnt_dup doublon(s), $cnt_err refusé(s)", 'admin', $admin_id);
                    $msg_succes = "Lot hors-ligne importé : $cnt_ok présence(s) validée(s), $cnt_dup doublon(s), $cnt_err refusé(s).";
                }
            }
        }
    }
}

if (isset($_GET['ok']) && $_GET['ok'] === 'cree') {
    $msg_succes = "Réunion créée et agents notifiés. Le pointage délégué est prêt.";
}

// Charger liste des membres actifs pour sélection agents
$membres_actifs = [];
$rm = $mysqli->query("SELECT m.id, m.prenom, m.nom, m.classe, m.serie, m.profile_type, cm.numero_membre
                      FROM membres m
                      LEFT JOIN cartes_membres cm ON cm.membre_id = m.id
                      WHERE m.statut = 'valide'
                      ORDER BY m.nom ASC, m.prenom ASC");
if ($rm) {
    while ($r = $rm->fetch_assoc()) {
        $membres_actifs[] = $r;
    }
}

$seances = [];
$rs = $mysqli->query("SELECT s.*,
                             (SELECT COUNT(*) FROM presences p WHERE p.seance_id = s.id AND p.statut_presence IN ('present','retard')) AS nb_presents,
                             (SELECT COUNT(*) FROM reunion_agents ra WHERE ra.seance_id = s.id AND ra.statut = 'actif') AS nb_agents_actifs
                      FROM seances_presence s
                      ORDER BY s.date_seance DESC");
if ($rs) {
    while ($r = $rs->fetch_assoc()) {
        $seances[] = $r;
    }
}

$seance_id_active = (int)($_GET['seance'] ?? ($seances[0]['id'] ?? 0));
$suivi = $seance_id_active > 0 ? cslmdb_attendance_donnees_suivi($mysqli, $seance_id_active, '../') : null;
$seance_active = $suivi ? $suivi['seance'] : null;

$titre_page = "CSLMDB Attendance Manager — Présences & Agents";
include __DIR__ . '/../includes/header.php';
?>

<style>
@media print {
    header, nav, footer, .no-print { display: none !important; }
    body { background: #fff !important; color: #000 !important; }
    .card-glass { background: #fff !important; border: 1px solid #bbb !important; color: #000 !important; box-shadow: none !important; }
    .text-white, .text-light, .text-info, .text-warning, .text-success, .text-danger, .text-secondary { color: #000 !important; }
    .print-only { display: block !important; }
}
.print-only { display: none; }
</style>

<div class="container py-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3 no-print">
        <div>
            <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-3 py-1 mb-1">CSLMDB ATTENDANCE MANAGER</span>
            <h1 class="h3 fw-bold text-white mb-1"><i class="fas fa-qrcode text-info me-2"></i>Gestion Déléguée des Présences QR</h1>
            <p class="text-secondary small mb-0">Désignez des agents de pointage, suivez les entrées en temps réel et consolidez les rapports.</p>
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-info text-dark fw-bold btn-sm" data-bs-toggle="collapse" data-bs-target="#collapseCreerReunion">
                <i class="fas fa-plus-circle me-1"></i>Créer une réunion
            </button>
            <a href="index.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-left me-1"></i>Tableau de bord</a>
        </div>
    </div>

    <?php if ($msg_succes): ?><div class="alert alert-success border-0 mb-4 no-print"><?= e($msg_succes) ?></div><?php endif; ?>
    <?php if ($msg_erreur): ?><div class="alert alert-danger border-0 mb-4 no-print"><?= e($msg_erreur) ?></div><?php endif; ?>

    <!-- Formulaire Créer une réunion -->
    <div class="collapse <?= empty($seances) ? 'show' : '' ?> mb-4 no-print" id="collapseCreerReunion">
        <div class="card card-glass border-info border-opacity-25">
            <div class="card-body p-4">
                <h2 class="h5 text-white fw-bold mb-3"><i class="fas fa-calendar-plus text-info me-2"></i>Créer une réunion &amp; désigner les agents de pointage</h2>
                <form method="POST">
                    <?= cslmdb_csrf_input() ?>
                    <input type="hidden" name="action" value="creer_seance">
                    <div class="row g-3">
                        <div class="col-md-5">
                            <label class="form-label text-light small">Titre de la réunion *</label>
                            <input type="text" name="titre" required class="form-control bg-dark text-white border-secondary" placeholder="Ex: Assemblée Générale / Atelier Robotique">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-light small">Type d'activité</label>
                            <select name="type_activite" class="form-select bg-dark text-white border-secondary">
                                <?php foreach ($types_act as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label text-light small">Lieu *</label>
                            <input type="text" name="lieu" required value="Lycée Maba Diakhou Ba — Nioro du Rip" class="form-control bg-dark text-white border-secondary">
                        </div>

                        <div class="col-md-3">
                            <label class="form-label text-light small">Date *</label>
                            <input type="date" name="date_jour" required value="<?= date('Y-m-d') ?>" class="form-control bg-dark text-white border-secondary">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label text-light small">Début réunion *</label>
                            <input type="time" name="heure_debut" required value="15:00" class="form-control bg-dark text-white border-secondary">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label text-light small">Fin réunion</label>
                            <input type="time" name="heure_fin" value="17:00" class="form-control bg-dark text-white border-secondary">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label text-light small">Début pointage</label>
                            <input type="time" name="heure_pointage_debut" class="form-control bg-dark text-white border-secondary">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-light small">Clôture pointage (auto)</label>
                            <input type="time" name="heure_pointage_fin" class="form-control bg-dark text-white border-secondary">
                        </div>

                        <div class="col-md-3">
                            <label class="form-label text-light small">Heure limite retard (optionnel)</label>
                            <input type="time" name="heure_limite_retard" class="form-control bg-dark text-white border-secondary">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-light small">Tolérance retard (min)</label>
                            <input type="number" name="tolerance_retard_min" value="15" min="0" max="180" class="form-control bg-dark text-white border-secondary">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-light small">Nombre d'agents souhaité (min 3)</label>
                            <input type="number" name="nb_agents_souhaite" value="3" min="3" class="form-control bg-dark text-white border-secondary">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-light small">Description</label>
                            <input type="text" name="description" class="form-control bg-dark text-white border-secondary" placeholder="Ordre du jour...">
                        </div>

                        <div class="col-12">
                            <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
                                <label class="form-label text-info small fw-bold mb-0">
                                    Désigner les agents de pointage (au moins 3 personnes recommandées pour accélérer le contrôle, sans limite max)
                                </label>
                                <span id="badgeAgentsCount" class="badge bg-warning text-dark">0 agent(s) sélectionné(s)</span>
                            </div>
                            <input type="text" id="filterAgentsCreate" class="form-control form-control-sm bg-dark text-white border-secondary mb-2" placeholder="Rechercher un membre actif par nom, classe ou N° carte...">
                            <div class="row g-2 p-2 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25" style="max-height:220px; overflow-y:auto;" id="listeAgentsCreate">
                                <?php foreach ($membres_actifs as $ma):
                                    $lbl = trim($ma['prenom'] . ' ' . $ma['nom']) . ($ma['classe'] ? ' (' . $ma['classe'] . ')' : '') . ($ma['numero_membre'] ? ' · ' . $ma['numero_membre'] : '');
                                ?>
                                    <div class="col-md-4 agent-choice-item" data-search="<?= e(strtolower($lbl)) ?>">
                                        <div class="form-check">
                                            <input class="form-check-input chk-agent-create" type="checkbox" name="agents_ids[]" value="<?= (int)$ma['id'] ?>" id="ag_new_<?= (int)$ma['id'] ?>">
                                            <label class="form-check-label small text-light" for="ag_new_<?= (int)$ma['id'] ?>"><?= e($lbl) ?></label>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="col-12 text-end">
                            <button type="submit" class="btn btn-info text-dark fw-bold px-4"><i class="fas fa-check-circle me-2"></i>Créer la réunion et activer les agents</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <!-- Liste des réunions -->
        <div class="col-lg-3 no-print">
            <div class="card card-glass">
                <div class="card-body p-3">
                    <h2 class="h6 text-white fw-bold mb-3">Réunions (<?= count($seances) ?>)</h2>
                    <div class="list-group list-group-flush">
                        <?php foreach ($seances as $sc):
                            $clot = (($sc['statut_reunion'] ?? '') === 'cloturee' || !empty($sc['cloturee_at']));
                        ?>
                            <a href="gestion-presences.php?seance=<?= (int)$sc['id'] ?>" class="list-group-item list-group-item-action bg-transparent text-light border-secondary border-opacity-25 px-2 <?= (int)$sc['id'] === $seance_id_active ? 'border-start border-info border-3' : '' ?>">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="fw-semibold small"><?= e($sc['titre']) ?></span>
                                    <span class="badge <?= $clot ? 'bg-secondary' : 'bg-info text-dark' ?>"><?= (int)$sc['nb_presents'] ?></span>
                                </div>
                                <small class="text-secondary d-block"><?= e(date('d/m/Y H:i', strtotime($sc['date_seance']))) ?> · <?= (int)$sc['nb_agents_actifs'] ?> agent(s)</small>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tableau de bord de suivi de la réunion sélectionnée -->
        <div class="col-lg-9">
            <?php if (!$seance_active): ?>
                <div class="card card-glass text-center p-5">
                    <i class="fas fa-qrcode fa-3x text-info opacity-50 mb-3"></i>
                    <h2 class="h5 text-white">Aucune réunion sélectionnée</h2>
                    <p class="text-secondary mb-0">Cliquez sur « Créer une réunion » pour démarrer le suivi et désigner vos agents de pointage.</p>
                </div>
            <?php else:
                $est_cloturee = $suivi['est_cloturee'];
                $est_ouvert_maintenant = cslmdb_attendance_est_pointage_ouvert($seance_active);
            ?>
                <div class="print-only mb-3">
                    <h2>Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB) — Rapport de Présences</h2>
                    <p>Réunion : <strong><?= e($seance_active['titre']) ?></strong> | Date : <?= e($seance_active['date_seance']) ?> | Lieu : <?= e($seance_active['lieu']) ?></p>
                </div>

                <div class="card card-glass border-info border-opacity-25 mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
                            <div>
                                <div class="d-flex flex-wrap gap-2 mb-1">
                                    <span class="badge <?= $est_cloturee ? 'bg-secondary' : ($est_ouvert_maintenant ? 'bg-success' : 'bg-warning text-dark') ?>">
                                        <?= $est_cloturee ? 'Clôturée & Consolidée' : ($est_ouvert_maintenant ? 'Pointage Ouvert (En direct)' : 'Pointage En pause / Hors créneau') ?>
                                    </span>
                                    <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25">
                                        Objectif agents : <?= (int)($seance_active['nb_agents_souhaite'] ?? 3) ?>+
                                    </span>
                                </div>
                                <h2 class="h4 text-white fw-bold mb-1"><?= e($seance_active['titre']) ?></h2>
                                <div class="small text-secondary">
                                    <i class="fas fa-clock text-info me-1"></i><?= e(date('d/m/Y H:i', strtotime($seance_active['date_seance']))) ?>
                                    <?php if (!empty($seance_active['heure_fin'])): ?> — <?= e(date('H:i', strtotime($seance_active['heure_fin']))) ?><?php endif; ?>
                                    · <i class="fas fa-map-marker-alt text-info me-1"></i><?= e($seance_active['lieu']) ?>
                                </div>
                                <?php if (!empty($seance_active['description'])): ?>
                                    <div class="small text-light opacity-75 mt-1"><?= e($seance_active['description']) ?></div>
                                <?php endif; ?>
                            </div>

                            <div class="d-flex flex-wrap gap-2 no-print">
                                <a href="gestion-presences.php?export_csv=<?= $seance_id_active ?>" class="btn btn-sm btn-outline-success"><i class="fas fa-file-excel me-1"></i>Export Excel CSV</a>
                                <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-light"><i class="fas fa-file-pdf me-1"></i>Rapport PDF</button>
                                <?php if (!$est_cloturee): ?>
                                    <button type="button" class="btn btn-sm btn-outline-info" data-bs-toggle="collapse" data-bs-target="#collapseImportOffline"><i class="fas fa-file-import me-1"></i>Importer lot (.json)</button>
                                    <form method="POST" class="d-inline">
                                        <?= cslmdb_csrf_input() ?>
                                        <input type="hidden" name="action" value="toggle_pointage">
                                        <input type="hidden" name="seance_id" value="<?= $seance_id_active ?>">
                                        <input type="hidden" name="pointage_actif" value="<?= (int)$seance_active['pointage_actif'] ? 0 : 1 ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-warning"><?= (int)$seance_active['pointage_actif'] ? 'Mettre en pause' : 'Rouvrir scan' ?></button>
                                    </form>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Clôturer définitivement le pointage et calculer automatiquement les absents ?');">
                                        <?= cslmdb_csrf_input() ?>
                                        <input type="hidden" name="action" value="cloturer_reunion">
                                        <input type="hidden" name="seance_id" value="<?= $seance_id_active ?>">
                                        <button type="submit" class="btn btn-sm btn-danger fw-semibold"><i class="fas fa-lock me-1"></i>Clôturer &amp; Calculer absents</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if (!$est_cloturee): ?>
                            <div class="collapse mb-3 no-print" id="collapseImportOffline">
                                <form method="POST" enctype="multipart/form-data" class="p-3 rounded bg-dark bg-opacity-75 border border-info border-opacity-25 d-flex flex-wrap align-items-center gap-2">
                                    <?= cslmdb_csrf_input() ?>
                                    <input type="hidden" name="action" value="importer_lot_offline">
                                    <input type="hidden" name="seance_id" value="<?= $seance_id_active ?>">
                                    <span class="small text-info fw-semibold"><i class="fas fa-file-upload me-1"></i>Importer le fichier .json d'un pointeur sans connexion :</span>
                                    <input type="file" name="fichier_json" accept=".json,application/json" required class="form-control form-control-sm bg-dark text-white border-secondary" style="max-width:300px;">
                                    <button type="submit" class="btn btn-sm btn-info text-dark fw-bold">Valider l'import</button>
                                </form>
                            </div>
                        <?php endif; ?>

                        <!-- KPI Live Grid -->
                        <div class="row g-2 mb-4 text-center">
                            <div class="col-6 col-md-2"><div class="p-2 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25"><div class="h4 text-white mb-0" id="kpiAttendus"><?= $suivi['total_attendus'] ?></div><small class="text-secondary">Attendus</small></div></div>
                            <div class="col-6 col-md-2"><div class="p-2 rounded bg-success bg-opacity-10 border border-success border-opacity-25"><div class="h4 text-success mb-0" id="kpiPresent"><?= $suivi['counts']['present'] ?></div><small class="text-light">À l'heure</small></div></div>
                            <div class="col-6 col-md-2"><div class="p-2 rounded bg-warning bg-opacity-10 border border-warning border-opacity-25"><div class="h4 text-warning mb-0" id="kpiRetard"><?= $suivi['counts']['retard'] ?></div><small class="text-light">Retards</small></div></div>
                            <div class="col-6 col-md-2"><div class="p-2 rounded bg-danger bg-opacity-10 border border-danger border-opacity-25"><div class="h4 text-danger mb-0" id="kpiAbsent"><?= $est_cloturee ? $suivi['counts']['absent'] : '—' ?></div><small class="text-light"><?= $est_cloturee ? 'Absents' : 'Clôture req.' ?></small></div></div>
                            <div class="col-6 col-md-2"><div class="p-2 rounded bg-info bg-opacity-10 border border-info border-opacity-25"><div class="h4 text-info mb-0" id="kpiScans"><?= $suivi['nb_scans'] ?></div><small class="text-light">Scans log</small></div></div>
                            <div class="col-6 col-md-2"><div class="p-2 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25"><div class="h6 text-info mb-1 mt-1" id="kpiDernierScan"><?= $suivi['dernier_scan_at'] ? e(date('H:i:s', strtotime($suivi['dernier_scan_at']))) : '—' ?></div><small class="text-secondary">Dernier scan</small></div></div>
                        </div>

                        <!-- Scanner Admin (si ouvert) -->
                        <?php if ($est_ouvert_maintenant): ?>
                            <div class="row g-3 align-items-start mb-4 no-print">
                                <div class="col-md-6">
                                    <div class="p-3 rounded bg-dark bg-opacity-50 border border-info border-opacity-25">
                                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                            <span class="small fw-bold text-info"><i class="fas fa-camera me-1"></i>Scanner Responsable</span>
                                            <div class="d-flex gap-1">
                                                <button type="button" id="btnStartScan" class="btn btn-sm btn-info text-dark fw-semibold">Démarrer caméra</button>
                                                <label for="adminQrFileInput" class="btn btn-sm btn-outline-info mb-0" title="Prendre ou importer une photo du badge">
                                                    <i class="fas fa-image me-1"></i>Photo badge
                                                </label>
                                                <input type="file" id="adminQrFileInput" accept="image/*" capture="environment" class="d-none">
                                            </div>
                                        </div>
                                        <div id="qr-reader" style="width:100%;"></div>
                                        <div class="input-group input-group-sm mt-2">
                                            <input type="text" id="manualCodeInput" class="form-control bg-dark text-white border-secondary" placeholder="N° membre (CSLMDB-...) ou URL/jeton QR">
                                            <button type="button" id="btnManualScan" class="btn btn-success">Valider</button>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div id="scanResultBox" class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25 h-100">
                                        <div class="text-secondary small text-center py-4">En attente d'un scan responsable ou agent...<br><span class="text-info">Astuce : vous pouvez aussi scanner le QR du badge directement avec l'appareil photo du téléphone (connecté admin ou agent).</span></div>
                                    </div>
                                </div>
                            </div>
                        <?php elseif (!$est_cloturee): ?>
                            <div class="alert alert-warning border-0 d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 no-print">
                                <div class="small">
                                    <i class="fas fa-clock me-2"></i>
                                    Le pointage est actuellement en pause ou hors créneau horaire.
                                </div>
                                <form method="POST" class="d-inline">
                                    <?= cslmdb_csrf_input() ?>
                                    <input type="hidden" name="action" value="toggle_pointage">
                                    <input type="hidden" name="seance_id" value="<?= $seance_id_active ?>">
                                    <input type="hidden" name="pointage_actif" value="1">
                                    <button type="submit" class="btn btn-sm btn-dark fw-semibold">Ouvrir le pointage maintenant</button>
                                </form>
                            </div>
                        <?php endif; ?>

                        <!-- Gestion des Agents de pointage -->
                        <div class="card bg-dark bg-opacity-50 border border-secondary border-opacity-25 mb-4">
                            <div class="card-body p-3">
                                <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
                                    <h3 class="h6 text-info fw-bold mb-0"><i class="fas fa-user-shield me-2"></i>Agents de pointage désignés (<span id="nbAgentsDisplay"><?= count($suivi['agents']) ?></span>)</h3>
                                    <?php if (!$est_cloturee): ?>
                                        <button type="button" class="btn btn-sm btn-outline-info no-print" data-bs-toggle="collapse" data-bs-target="#collapseAddAgents">
                                            <i class="fas fa-user-plus me-1"></i>Ajouter / Modifier agents
                                        </button>
                                    <?php endif; ?>
                                </div>

                                <?php if (!$est_cloturee): ?>
                                    <div class="collapse mb-3 no-print" id="collapseAddAgents">
                                        <form method="POST" class="p-3 rounded bg-black bg-opacity-25 border border-info border-opacity-25">
                                            <?= cslmdb_csrf_input() ?>
                                            <input type="hidden" name="action" value="ajouter_agents">
                                            <input type="hidden" name="seance_id" value="<?= $seance_id_active ?>">
                                            <div class="row g-2" style="max-height:160px; overflow-y:auto;">
                                                <?php foreach ($membres_actifs as $ma): ?>
                                                    <div class="col-md-4">
                                                        <div class="form-check">
                                                            <input class="form-check-input" type="checkbox" name="agents_ids[]" value="<?= (int)$ma['id'] ?>" id="add_ag_<?= (int)$ma['id'] ?>">
                                                            <label class="form-check-label small text-light" for="add_ag_<?= (int)$ma['id'] ?>"><?= e($ma['prenom'] . ' ' . $ma['nom']) ?></label>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                            <button type="submit" class="btn btn-sm btn-info text-dark fw-bold mt-2">Ajouter / Activer la sélection</button>
                                        </form>
                                    </div>
                                <?php endif; ?>

                                <div class="table-responsive">
                                    <table class="table table-dark table-sm align-middle mb-0" id="tableAgentsLive">
                                        <thead><tr class="text-info small"><th>Agent</th><th>N° Carte</th><th>Statut</th><th>Pointages</th><th class="text-end no-print">Contrôle d'accès</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($suivi['agents'] as $ag):
                                                $st_i = $statuts_agents[$ag['statut']] ?? ['label' => $ag['statut'], 'badge' => 'bg-secondary'];
                                            ?>
                                                <tr>
                                                    <td class="small fw-semibold"><?= e($ag['prenom'] . ' ' . $ag['nom']) ?></td>
                                                    <td class="small font-monospace text-info"><?= e($ag['numero_membre'] ?: '-') ?></td>
                                                    <td><span class="badge <?= e($st_i['badge']) ?>"><?= e($st_i['label']) ?></span></td>
                                                    <td class="small fw-bold"><?= (int)$ag['nb_pointages'] ?></td>
                                                    <td class="text-end no-print">
                                                        <form method="POST" class="d-inline">
                                                            <?= cslmdb_csrf_input() ?>
                                                            <input type="hidden" name="action" value="statut_agent">
                                                            <input type="hidden" name="seance_id" value="<?= $seance_id_active ?>">
                                                            <input type="hidden" name="reunion_agent_id" value="<?= (int)$ag['id'] ?>">
                                                            <?php if ($ag['statut'] !== 'actif'): ?>
                                                                <button type="submit" name="statut" value="actif" class="btn btn-xs btn-sm btn-outline-success">Activer</button>
                                                            <?php endif; ?>
                                                            <?php if ($ag['statut'] === 'actif'): ?>
                                                                <button type="submit" name="statut" value="suspendu" class="btn btn-sm btn-outline-warning">Suspendre</button>
                                                            <?php endif; ?>
                                                            <?php if ($ag['statut'] !== 'revoque'): ?>
                                                                <button type="submit" name="statut" value="revoque" class="btn btn-sm btn-outline-danger" onclick="return confirm('Révoquer immédiatement cet agent ?');">Révoquer</button>
                                                            <?php endif; ?>
                                                        </form>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <!-- Liste des présences & Journal des scans -->
                        <ul class="nav nav-tabs border-secondary border-opacity-25 mb-3 no-print" role="tablist">
                            <li class="nav-item"><button class="nav-link active bg-transparent text-info border-secondary" data-bs-toggle="tab" data-bs-target="#tabPresences">Présences (<span id="cntTabPres"><?= count($suivi['presences']) ?></span>)</button></li>
                            <li class="nav-item"><button class="nav-link bg-transparent text-light border-secondary" data-bs-toggle="tab" data-bs-target="#tabScansLog">Historique des scans (<span id="cntTabScans"><?= count($suivi['scans_log']) ?></span>)</button></li>
                        </ul>

                        <div class="tab-content">
                            <div class="tab-pane fade show active" id="tabPresences">
                                <div class="table-responsive">
                                    <table class="table table-dark table-sm align-middle mb-0">
                                        <thead><tr class="text-info small"><th>Membre</th><th>N° Carte</th><th>Classe / Profil</th><th>Arrivée</th><th>Agent</th><th>Statut</th><th class="no-print">Correction exceptionnelle</th></tr></thead>
                                        <tbody id="tbodyPresencesLive">
                                            <?php foreach ($suivi['presences'] as $lp): ?>
                                                <tr>
                                                    <td>
                                                        <div class="d-flex align-items-center gap-2">
                                                            <img src="<?= e($lp['photo_url']) ?>" onerror="this.src='../assets/default-avatar.svg'" class="rounded-circle" style="width:30px;height:30px;object-fit:cover;">
                                                            <strong class="small"><?= e($lp['prenom'] . ' ' . $lp['nom']) ?></strong>
                                                        </div>
                                                    </td>
                                                    <td class="font-monospace small text-info"><?= e($lp['numero_membre'] ?: '-') ?></td>
                                                    <td class="small text-secondary"><?= e(trim((string)($lp['classe'] ?: ucfirst($lp['profile_type'])) . (!empty($lp['serie']) ? ' ' . $lp['serie'] : ''))) ?></td>
                                                    <td class="small"><?= $lp['statut_presence'] === 'absent' ? '—' : e(date('H:i:s', strtotime($lp['heure_pointage']))) ?></td>
                                                    <td class="small text-light"><?= e($lp['agent_nom_complet']) ?></td>
                                                    <td>
                                                        <span class="badge <?= $lp['statut_presence'] === 'present' ? 'bg-success' : ($lp['statut_presence'] === 'retard' ? 'bg-warning text-dark' : ($lp['statut_presence'] === 'excuse' ? 'bg-info text-dark' : 'bg-danger')) ?>"><?= e($lp['statut_presence']) ?></span>
                                                        <?php if ($lp['methode'] === 'correction_admin'): ?><small class="d-block text-warning">Corrigé<?= $lp['corrige_par_nom'] ? ' (' . e($lp['corrige_par_nom']) . ')' : '' ?></small><?php endif; ?>
                                                    </td>
                                                    <td class="no-print">
                                                        <form method="POST" class="d-flex gap-1">
                                                            <?= cslmdb_csrf_input() ?>
                                                            <input type="hidden" name="action" value="corriger_presence">
                                                            <input type="hidden" name="presence_id" value="<?= (int)$lp['id'] ?>">
                                                            <select name="statut_presence" class="form-select form-select-sm bg-dark text-white border-secondary" style="width:auto;">
                                                                <?php foreach (['present', 'retard', 'absent', 'excuse'] as $sp): ?><option value="<?= $sp ?>" <?= $lp['statut_presence'] === $sp ? 'selected' : '' ?>><?= $sp ?></option><?php endforeach; ?>
                                                            </select>
                                                            <input type="text" name="justification" required value="<?= e($lp['justification'] ?? '') ?>" placeholder="Justification *" class="form-control form-control-sm bg-dark text-white border-secondary" style="width:120px;">
                                                            <button type="submit" class="btn btn-sm btn-outline-info">Valider</button>
                                                        </form>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div class="tab-pane fade" id="tabScansLog">
                                <div class="table-responsive">
                                    <table class="table table-dark table-sm align-middle mb-0">
                                        <thead><tr class="text-info small"><th>Heure</th><th>Carte / Membre</th><th>Opérateur</th><th>Résultat</th><th>Source</th></tr></thead>
                                        <tbody id="tbodyScansLogLive">
                                            <?php foreach ($suivi['scans_log'] as $sl): ?>
                                                <tr>
                                                    <td class="small"><?= e(date('H:i:s', strtotime($sl['created_at']))) ?></td>
                                                    <td class="small"><?= !empty($sl['nom']) ? e($sl['prenom'] . ' ' . $sl['nom']) : e($sl['numero_membre'] ?: 'Non reconnue') ?></td>
                                                    <td class="small"><?= !empty($sl['ag_nom']) ? e($sl['ag_prenom'] . ' ' . $sl['ag_nom']) : ($sl['admin_id'] ? 'Admin' : '—') ?></td>
                                                    <td class="small"><span class="badge bg-secondary me-1"><?= e($sl['resultat']) ?></span><?= e($sl['message']) ?></td>
                                                    <td class="small text-secondary"><?= e($sl['source_scan']) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
// Filtre rapide sélection agents à la création
(function () {
    const fInput = document.getElementById('filterAgentsCreate');
    const chks = document.querySelectorAll('.chk-agent-create');
    const badge = document.getElementById('badgeAgentsCount');
    function updateCount() {
        if (!badge) return;
        let n = 0;
        chks.forEach(c => { if (c.checked) n++; });
        badge.textContent = n + ' agent(s) sélectionné(s)' + (n < 3 ? ' (min 3 recommandé)' : ' ✓');
        badge.className = 'badge ' + (n >= 3 ? 'bg-success' : 'bg-warning text-dark');
    }
    chks.forEach(c => c.addEventListener('change', updateCount));
    if (fInput) {
        fInput.addEventListener('input', () => {
            const q = fInput.value.trim().toLowerCase();
            document.querySelectorAll('.agent-choice-item').forEach(el => {
                el.style.display = (!q || el.dataset.search.includes(q)) ? '' : 'none';
            });
        });
    }
})();
</script>

<?php if ($seance_active): ?>
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
(function () {
    const seanceId = <?= (int)$seance_id_active ?>;
    const csrfToken = <?= json_encode(cslmdb_csrf_token()) ?>;
    const resultBox = document.getElementById('scanResultBox');
    let lastCode = '', lastAt = 0;

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = String(s || '');
        return d.innerHTML;
    }

    async function rafraichirSuivi() {
        try {
            const r = await fetch('gestion-presences.php?ajax_live=' + seanceId, { cache: 'no-store' });
            if (!r.ok) return;
            const d = await r.json();
            if (!d.ok) return;
            const el = id => document.getElementById(id);
            if (el('kpiAttendus')) el('kpiAttendus').textContent = d.total_attendus;
            if (el('kpiPresent')) el('kpiPresent').textContent = d.counts.present;
            if (el('kpiRetard')) el('kpiRetard').textContent = d.counts.retard;
            if (el('kpiAbsent')) el('kpiAbsent').textContent = d.est_cloturee ? d.counts.absent : '—';
            if (el('kpiScans')) el('kpiScans').textContent = d.nb_scans;
            if (el('kpiDernierScan')) el('kpiDernierScan').textContent = d.dernier_scan_at;
            if (el('cntTabPres')) el('cntTabPres').textContent = d.presences.length;
            if (el('cntTabScans')) el('cntTabScans').textContent = d.scans_log.length;

            const tbLog = el('tbodyScansLogLive');
            if (tbLog && Array.isArray(d.scans_log)) {
                tbLog.innerHTML = d.scans_log.map(l =>
                    '<tr><td class="small">' + esc(l.heure) + '</td><td class="small">' + esc(l.membre) + '</td><td class="small">' + esc(l.agent) + '</td><td class="small"><span class="badge bg-secondary me-1">' + esc(l.resultat) + '</span>' + esc(l.message) + '</td><td class="small text-secondary">' + esc(l.source) + '</td></tr>'
                ).join('');
            }
        } catch (e) {}
    }
    setInterval(rafraichirSuivi, 5000);

    async function envoyerPointage(code) {
        code = String(code || '').trim();
        if (!code || !resultBox) return;
        const now = Date.now();
        if (code === lastCode && (now - lastAt) < 2500) return;
        lastCode = code; lastAt = now;

        resultBox.innerHTML = '<div class="text-info small"><i class="fas fa-spinner fa-spin me-2"></i>Vérification serveur...</div>';
        try {
            const resp = await fetch('gestion-presences.php?ajax_scan=1', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ seance_id: seanceId, code: code, csrf_token: csrfToken })
            });
            const data = await resp.json();
            const m = data.membre || null;
            const cls = data.ok ? 'border-success bg-success bg-opacity-10' : (data.duplicate ? 'border-warning bg-warning bg-opacity-10' : 'border-danger bg-danger bg-opacity-10');
            let html = '<div class="p-3 rounded border ' + cls + '"><div class="fw-bold mb-2 ' + (data.ok ? 'text-success' : (data.duplicate ? 'text-warning' : 'text-danger')) + '">' + esc(data.message) + '</div>';
            if (m) {
                html += '<div class="d-flex align-items-center gap-3">';
                if (m.photo_url) html += '<img src="' + esc(m.photo_url) + '" class="rounded-circle border border-info" style="width:52px;height:52px;object-fit:cover;">';
                html += '<div class="small"><div class="text-white fw-bold">' + esc(m.nom_complet) + '</div><div class="text-info font-monospace">' + esc(m.numero_membre) + '</div><div class="text-secondary">' + esc(m.classe_serie || m.type_membre || '') + ' · ' + esc(m.statut_presence || m.statut_carte || '') + (m.heure ? ' · ' + esc(m.heure) : '') + '</div></div></div>';
            }
            html += '</div>';
            resultBox.innerHTML = html;
            rafraichirSuivi();
        } catch (err) {
            resultBox.innerHTML = '<div class="alert alert-danger small mb-0">Connexion interrompue — pointage non enregistré.</div>';
        }
    }

    const btnManual = document.getElementById('btnManualScan');
    const inputManual = document.getElementById('manualCodeInput');
    if (btnManual && inputManual) {
        btnManual.addEventListener('click', () => { envoyerPointage(inputManual.value); inputManual.value = ''; });
        inputManual.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); envoyerPointage(inputManual.value); inputManual.value = ''; } });
    }
    const btnStart = document.getElementById('btnStartScan');
    let qrScanner = null;
    const scanCfg = {
        fps: 10,
        qrbox: (w, h) => {
            const s = Math.max(160, Math.floor(Math.min(w, h) * 0.72));
            return { width: s, height: s };
        }
    };
    if (btnStart && window.Html5Qrcode) {
        btnStart.addEventListener('click', async () => {
            if (qrScanner) return;
            qrScanner = new Html5Qrcode('qr-reader');
            try {
                await qrScanner.start({ facingMode: 'environment' }, scanCfg, (decoded) => envoyerPointage(decoded));
                btnStart.textContent = 'Caméra active';
                btnStart.disabled = true;
            } catch (e) {
                try {
                    const cams = await Html5Qrcode.getCameras();
                    if (cams && cams.length) {
                        const back = cams.find(c => /back|rear|environment|arrière/i.test(c.label || '')) || cams[0];
                        await qrScanner.start(back.id, scanCfg, (decoded) => envoyerPointage(decoded));
                        btnStart.textContent = 'Caméra active';
                        btnStart.disabled = true;
                        return;
                    }
                } catch (e2) {}
                if (resultBox) resultBox.innerHTML = '<div class="alert alert-warning small mb-0">Caméra bloquée ou absente : utilisez « Photo badge » ou la saisie manuelle ci-contre.</div>';
                qrScanner = null;
            }
        });
    }
    const fileInput = document.getElementById('adminQrFileInput');
    if (fileInput && window.Html5Qrcode) {
        fileInput.addEventListener('change', async (ev) => {
            const f = ev.target.files && ev.target.files[0];
            if (!f) return;
            const fileScanner = new Html5Qrcode('qr-reader');
            try {
                const decoded = await fileScanner.scanFile(f, false);
                envoyerPointage(decoded);
            } catch (err) {
                if (resultBox) resultBox.innerHTML = '<div class="alert alert-danger small mb-0">QR code non détecté sur cette photo. Cadrez bien le QR du badge et réessayez.</div>';
            } finally {
                fileInput.value = '';
            }
        });
    }
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
