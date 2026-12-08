<?php
/**
 * CSLMDB Attendance Manager — Gestion déléguée des présences par agents de pointage
 *
 * - Contrôle d'autorisation par réunion limité aux agents désignés actifs (sans droits admin généraux)
 * - Validation serveur des cartes & QR codes (sans données personnelles dans les QR)
 * - Unicité stricte (seance_id, membre_id) via INSERT IGNORE atomique (anti-doublon multi-agents)
 * - Calcul des retards, clôture consolidée, calcul des absents, journal des scans et corrections auditées
 */

function cslmdb_assurer_schema_attendance_manager($mysqli)
{
    static $deja_fait = false;
    if ($deja_fait || !($mysqli instanceof mysqli)) {
        return;
    }
    $deja_fait = true;

    if (function_exists('cslmdb_assurer_schema_etape5')) {
        cslmdb_assurer_schema_etape5($mysqli);
    }

    $creates = [
        "CREATE TABLE IF NOT EXISTS reunion_agents (
            id INT AUTO_INCREMENT PRIMARY KEY,
            seance_id INT NOT NULL,
            membre_id INT NOT NULL,
            statut VARCHAR(20) NOT NULL DEFAULT 'actif',
            designe_par_admin_id INT NULL,
            date_designation DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            revoque_at DATETIME NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_reunion_agent (seance_id, membre_id),
            KEY idx_agent_membre_statut (membre_id, statut),
            KEY idx_agent_seance_statut (seance_id, statut)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS presences_scans_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            seance_id INT NOT NULL,
            membre_id INT NULL,
            agent_membre_id INT NULL,
            admin_id INT NULL,
            code_hash VARCHAR(64) NULL,
            resultat VARCHAR(40) NOT NULL,
            message VARCHAR(255) NOT NULL,
            client_scan_uuid VARCHAR(64) NULL,
            source_scan VARCHAR(30) NOT NULL DEFAULT 'online',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_psl_seance_date (seance_id, created_at),
            KEY idx_psl_agent (seance_id, agent_membre_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    ];

    foreach ($creates as $sql) {
        try {
            $mysqli->query($sql);
        } catch (Throwable $e) {
            error_log('CSLMDB attendance schema create: ' . $e->getMessage());
        }
    }

    // Enrichissement non destructif de seances_presence
    try {
        $cols_s = [];
        $rs = $mysqli->query("SHOW COLUMNS FROM seances_presence");
        if ($rs) {
            while ($c = $rs->fetch_assoc()) {
                $cols_s[$c['Field']] = true;
            }
        }
        $alters_s = [
            'description'         => "ALTER TABLE seances_presence ADD COLUMN description TEXT NULL AFTER titre",
            'pointage_debut'      => "ALTER TABLE seances_presence ADD COLUMN pointage_debut DATETIME NULL AFTER heure_fin",
            'pointage_fin'        => "ALTER TABLE seances_presence ADD COLUMN pointage_fin DATETIME NULL AFTER pointage_debut",
            'heure_limite_retard' => "ALTER TABLE seances_presence ADD COLUMN heure_limite_retard DATETIME NULL AFTER pointage_fin",
            'nb_agents_souhaite'  => "ALTER TABLE seances_presence ADD COLUMN nb_agents_souhaite INT NOT NULL DEFAULT 3 AFTER pointage_actif",
            'statut_reunion'      => "ALTER TABLE seances_presence ADD COLUMN statut_reunion VARCHAR(30) NOT NULL DEFAULT 'ouverte' AFTER nb_agents_souhaite",
            'cloturee_at'         => "ALTER TABLE seances_presence ADD COLUMN cloturee_at DATETIME NULL AFTER statut_reunion",
            'cloturee_par'        => "ALTER TABLE seances_presence ADD COLUMN cloturee_par INT NULL AFTER cloturee_at",
            'total_attendus'      => "ALTER TABLE seances_presence ADD COLUMN total_attendus INT NULL AFTER cloturee_par"
        ];
        foreach ($alters_s as $col => $sql) {
            if (!isset($cols_s[$col])) {
                try {
                    $mysqli->query($sql);
                } catch (Throwable $e) {
                    error_log("CSLMDB alter seances_presence.$col: " . $e->getMessage());
                }
            }
        }
    } catch (Throwable $e) {
        error_log('CSLMDB show columns seances_presence: ' . $e->getMessage());
    }

    // Enrichissement non destructif de presences
    try {
        $cols_p = [];
        $rp = $mysqli->query("SHOW COLUMNS FROM presences");
        if ($rp) {
            while ($c = $rp->fetch_assoc()) {
                $cols_p[$c['Field']] = true;
            }
        }
        $alters_p = [
            'agent_membre_id'      => "ALTER TABLE presences ADD COLUMN agent_membre_id INT NULL AFTER pointe_par",
            'corrige_par_admin_id' => "ALTER TABLE presences ADD COLUMN corrige_par_admin_id INT NULL AFTER justification",
            'corrige_at'           => "ALTER TABLE presences ADD COLUMN corrige_at DATETIME NULL AFTER corrige_par_admin_id",
            'client_scan_uuid'     => "ALTER TABLE presences ADD COLUMN client_scan_uuid VARCHAR(64) NULL AFTER corrige_at"
        ];
        foreach ($alters_p as $col => $sql) {
            if (!isset($cols_p[$col])) {
                try {
                    $mysqli->query($sql);
                } catch (Throwable $e) {
                    error_log("CSLMDB alter presences.$col: " . $e->getMessage());
                }
            }
        }
    } catch (Throwable $e) {
        error_log('CSLMDB show columns presences: ' . $e->getMessage());
    }
}

function cslmdb_attendance_statuts_agent_labels()
{
    return [
        'actif'      => ['label' => 'Actif',      'badge' => 'bg-success'],
        'en_attente' => ['label' => 'En attente', 'badge' => 'bg-warning text-dark'],
        'suspendu'   => ['label' => 'Suspendu',   'badge' => 'bg-secondary'],
        'revoque'    => ['label' => 'Révoqué',    'badge' => 'bg-danger']
    ];
}

function cslmdb_attendance_resoudre_carte($mysqli, $scan_input)
{
    $scan_input = trim((string)$scan_input);
    if ($scan_input === '') {
        return null;
    }

    $token = '';
    if (preg_match('/[?&]token=([a-f0-9]{16,64})(?:&|$)/i', $scan_input, $m)) {
        $token = $m[1];
    } elseif (preg_match('#/verification-membre/([a-f0-9]{16,64})/?(?:\?.*)?$#i', $scan_input, $m)) {
        $token = $m[1];
    } elseif (preg_match('/^([a-f0-9]{16,64})$/i', $scan_input, $m)) {
        $token = $m[1];
    }

    if ($token !== '') {
        $st = $mysqli->prepare("SELECT cm.*, m.id AS membre_id, m.prenom, m.nom, m.profile_type, m.classe, m.serie, m.profession, m.photo, m.statut, m.statut AS membre_statut
                                FROM cartes_membres cm
                                JOIN membres m ON m.id = cm.membre_id
                                WHERE cm.token_verification = ? LIMIT 1");
        if ($st) {
            $st->bind_param('s', $token);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
            $st->close();
            if ($row) {
                return $row;
            }
        }
    }

    $num = strtoupper($scan_input);
    $st2 = $mysqli->prepare("SELECT cm.*, m.id AS membre_id, m.prenom, m.nom, m.profile_type, m.classe, m.serie, m.profession, m.photo, m.statut, m.statut AS membre_statut
                             FROM cartes_membres cm
                             JOIN membres m ON m.id = cm.membre_id
                             WHERE UPPER(cm.numero_membre) = ? LIMIT 1");
    if ($st2) {
        $st2->bind_param('s', $num);
        $st2->execute();
        $row = $st2->get_result()->fetch_assoc();
        $st2->close();
        if ($row) {
            return $row;
        }
    }

    return null;
}

function cslmdb_attendance_verifier_agent($mysqli, $seance_id, $membre_id)
{
    if ($seance_id <= 0 || $membre_id <= 0) {
        return false;
    }
    try {
        $st = $mysqli->prepare("SELECT ra.id
                                FROM reunion_agents ra
                                INNER JOIN membres m ON m.id = ra.membre_id
                                WHERE ra.seance_id = ? AND ra.membre_id = ? AND ra.statut = 'actif' AND m.statut = 'valide'
                                LIMIT 1");
        if ($st) {
            $st->bind_param('ii', $seance_id, $membre_id);
            $st->execute();
            $ok = $st->get_result()->num_rows > 0;
            $st->close();
            return $ok;
        }
    } catch (Throwable $e) {
        error_log('CSLMDB verify agent: ' . $e->getMessage());
    }
    return false;
}

/**
 * Prépare un pack hors-ligne sécurisé (aucun e-mail, téléphone ni token brut)
 * contenant les empreintes SHA-256 des jetons pour reconnaissance locale sur le téléphone de l'agent.
 */
function cslmdb_attendance_pack_hors_ligne($mysqli)
{
    $pack = [];
    try {
        $res = $mysqli->query("SELECT cm.numero_membre, cm.token_verification, cm.statut_carte, cm.date_expiration,
                                      m.prenom, m.nom, m.profile_type, m.classe, m.serie, m.statut
                               FROM cartes_membres cm
                               INNER JOIN membres m ON m.id = cm.membre_id
                               WHERE m.statut = 'valide'");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $eff = cslmdb_calculer_statut_effectif($r);
                $pack[] = [
                    't' => hash('sha256', strtolower((string)$r['token_verification'])),
                    'n' => strtoupper((string)$r['numero_membre']),
                    'nom' => trim($r['prenom'] . ' ' . $r['nom']),
                    'cs' => trim((string)($r['classe'] ?: cslmdb_label_profile_type($r['profile_type'] ?? 'eleve')) . (!empty($r['serie']) ? ' ' . $r['serie'] : '')),
                    'ok' => (bool)$eff['valide']
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('CSLMDB offline pack error: ' . $e->getMessage());
    }
    return $pack;
}

function cslmdb_attendance_reunions_ouvertes_pour_acteur($mysqli, $acteur_type, $acteur_id)
{
    cslmdb_assurer_schema_attendance_manager($mysqli);
    $acteur_id = (int)$acteur_id;
    $liste = [];
    try {
        if ($acteur_type === 'admin') {
            $res = $mysqli->query("SELECT * FROM seances_presence WHERE pointage_actif = 1 AND COALESCE(statut_reunion, 'ouverte') != 'cloturee' AND cloturee_at IS NULL ORDER BY date_seance DESC");
            if ($res) {
                while ($r = $res->fetch_assoc()) {
                    if (cslmdb_attendance_est_pointage_ouvert($r)) {
                        $liste[] = $r;
                    }
                }
            }
        } elseif ($acteur_type === 'agent' && $acteur_id > 0) {
            $st = $mysqli->prepare("SELECT s.* FROM reunion_agents ra
                                    INNER JOIN seances_presence s ON s.id = ra.seance_id
                                    INNER JOIN membres m ON m.id = ra.membre_id
                                    WHERE ra.membre_id = ? AND ra.statut = 'actif' AND m.statut = 'valide'
                                      AND s.pointage_actif = 1 AND COALESCE(s.statut_reunion, 'ouverte') != 'cloturee' AND s.cloturee_at IS NULL
                                    ORDER BY s.date_seance DESC");
            if ($st) {
                $st->bind_param('i', $acteur_id);
                $st->execute();
                $res = $st->get_result();
                while ($r = $res->fetch_assoc()) {
                    if (cslmdb_attendance_est_pointage_ouvert($r)) {
                        $liste[] = $r;
                    }
                }
                $st->close();
            }
        }
    } catch (Throwable $e) {
        error_log('CSLMDB open meetings error: ' . $e->getMessage());
    }
    return $liste;
}

function cslmdb_attendance_existe_reunion_ouverte($mysqli)
{
    try {
        cslmdb_assurer_schema_attendance_manager($mysqli);
        $res = $mysqli->query("SELECT * FROM seances_presence WHERE pointage_actif = 1 AND COALESCE(statut_reunion, 'ouverte') != 'cloturee' AND cloturee_at IS NULL ORDER BY date_seance DESC LIMIT 10");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                if (cslmdb_attendance_est_pointage_ouvert($r)) {
                    return true;
                }
            }
        }
    } catch (Throwable $e) {
        return false;
    }
    return false;
}

/**
 * Prépare un pack hors-ligne sécurisé (aucun e-mail, téléphone ni token brut)
 * contenant les empreintes SHA-256 des jetons pour reconnaissance locale sur le téléphone de l'agent.
 */
function cslmdb_attendance_pack_hors_ligne($mysqli)
{
    $pack = [];
    try {
        $res = $mysqli->query("SELECT cm.numero_membre, cm.token_verification, cm.statut_carte, cm.date_expiration,
                                      m.prenom, m.nom, m.profile_type, m.classe, m.serie, m.statut
                               FROM cartes_membres cm
                               INNER JOIN membres m ON m.id = cm.membre_id
                               WHERE m.statut = 'valide'");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $eff = cslmdb_calculer_statut_effectif($r);
                $pack[] = [
                    't' => hash('sha256', strtolower((string)$r['token_verification'])),
                    'n' => strtoupper((string)$r['numero_membre']),
                    'nom' => trim($r['prenom'] . ' ' . $r['nom']),
                    'cs' => trim((string)($r['classe'] ?: cslmdb_label_profile_type($r['profile_type'] ?? 'eleve')) . (!empty($r['serie']) ? ' ' . $r['serie'] : '')),
                    'ok' => (bool)$eff['valide']
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('CSLMDB offline pack error: ' . $e->getMessage());
    }
    return $pack;
}

function cslmdb_attendance_compter_reunions_actives_agent($mysqli, $membre_id)
{
    if ($membre_id <= 0) {
        return 0;
    }
    try {
        cslmdb_assurer_schema_attendance_manager($mysqli);
        $st = $mysqli->prepare("SELECT COUNT(*) FROM reunion_agents ra
                                INNER JOIN seances_presence s ON s.id = ra.seance_id
                                WHERE ra.membre_id = ? AND ra.statut = 'actif'");
        if ($st) {
            $st->bind_param('i', $membre_id);
            $st->execute();
            $cnt = (int)($st->get_result()->fetch_row()[0] ?? 0);
            $st->close();
            return $cnt;
        }
    } catch (Throwable $e) {
        return 0;
    }
    return 0;
}

function cslmdb_attendance_est_pointage_ouvert($seance, &$raison = '')
{
    if (!$seance) {
        $raison = 'Réunion introuvable';
        return false;
    }
    $statut_r = (string)($seance['statut_reunion'] ?? 'ouverte');
    if ($statut_r === 'cloturee' || !empty($seance['cloturee_at']) || !(int)$seance['pointage_actif']) {
        $raison = 'cloturee';
        return false;
    }
    $now = time();
    if (!empty($seance['pointage_debut'])) {
        $ts_deb = strtotime($seance['pointage_debut']);
        if ($ts_deb && $now < $ts_deb) {
            $raison = 'pas_encore_ouvert';
            return false;
        }
    }
    if (!empty($seance['pointage_fin'])) {
        $ts_fin = strtotime($seance['pointage_fin']);
        if ($ts_fin && $now > $ts_fin) {
            $raison = 'horaire_depasse';
            return false;
        }
    }
    return true;
}

function cslmdb_attendance_journaliser_scan($mysqli, $seance_id, $membre_id, $agent_membre_id, $admin_id, $code_raw, $resultat, $message, $uuid = '', $source = 'online')
{
    try {
        $code_hash = hash('sha256', (string)$code_raw);
        $uuid_val = $uuid !== '' ? substr((string)$uuid, 0, 64) : null;
        $src_val = substr((string)$source, 0, 30);
        $msg_val = mb_substr((string)$message, 0, 250);
        $st = $mysqli->prepare("INSERT INTO presences_scans_log (seance_id, membre_id, agent_membre_id, admin_id, code_hash, resultat, message, client_scan_uuid, source_scan) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if ($st) {
            $st->bind_param('iiiisssss', $seance_id, $membre_id, $agent_membre_id, $admin_id, $code_hash, $resultat, $msg_val, $uuid_val, $src_val);
            $st->execute();
            $st->close();
        }
    } catch (Throwable $e) {
        error_log('CSLMDB scan log error: ' . $e->getMessage());
    }
}

/**
 * Traite un scan QR / numéro de carte côté serveur pour un agent désigné ou un admin.
 * Garantit l'absence totale de doublons via INSERT IGNORE + contrainte UNIQUE (seance_id, membre_id).
 */
function cslmdb_attendance_traiter_scan($mysqli, $seance_id, $code, $acteur_type, $acteur_id, $options = [])
{
    cslmdb_assurer_schema_attendance_manager($mysqli);

    $seance_id = (int)$seance_id;
    $code = trim((string)$code);
    $acteur_id = (int)$acteur_id;
    $agent_id = ($acteur_type === 'agent') ? $acteur_id : null;
    $admin_id = ($acteur_type === 'admin') ? $acteur_id : null;
    $uuid = trim((string)($options['client_scan_uuid'] ?? ''));
    $source = trim((string)($options['source_scan'] ?? 'online'));
    $captured_at = trim((string)($options['captured_at'] ?? ''));
    $is_offline = in_array($source, ['offline_sync', 'offline_import'], true);
    $prefixe_photo = (string)($options['prefixe_photo'] ?? '');

    if ($acteur_type === 'agent' && !cslmdb_attendance_verifier_agent($mysqli, $seance_id, $acteur_id)) {
        $msg = "Vous n'êtes pas autorisé à pointer cette réunion";
        cslmdb_attendance_journaliser_scan($mysqli, $seance_id, null, $agent_id, $admin_id, $code, 'agent_non_autorise', $msg, $uuid, $source);
        return ['ok' => false, 'http_code' => 403, 'code_erreur' => 'agent_non_autorise', 'message' => $msg];
    }

    $st_s = $mysqli->prepare("SELECT * FROM seances_presence WHERE id = ? LIMIT 1");
    $st_s->bind_param('i', $seance_id);
    $st_s->execute();
    $seance = $st_s->get_result()->fetch_assoc();
    $st_s->close();

    $raison_fermeture = '';
    $ouvert = cslmdb_attendance_est_pointage_ouvert($seance, $raison_fermeture);
    // Une synchronisation/import hors-ligne reste acceptée tant que la réunion n'est pas définitivement clôturée
    if (!$ouvert && $is_offline && $seance && ($seance['statut_reunion'] ?? 'ouverte') !== 'cloturee' && empty($seance['cloturee_at']) && $raison_fermeture === 'horaire_depasse') {
        $ouvert = true;
    }
    if (!$ouvert) {
        $msg = "Le pointage de cette réunion est fermé";
        cslmdb_attendance_journaliser_scan($mysqli, $seance_id, null, $agent_id, $admin_id, $code, 'pointage_ferme', $msg . " ($raison_fermeture)", $uuid, $source);
        return ['ok' => false, 'http_code' => 409, 'code_erreur' => 'pointage_ferme', 'message' => $msg];
    }

    $carte = cslmdb_attendance_resoudre_carte($mysqli, $code);
    if (!$carte) {
        $msg = "Carte non reconnue";
        cslmdb_attendance_journaliser_scan($mysqli, $seance_id, null, $agent_id, $admin_id, $code, 'carte_inconnue', $msg, $uuid, $source);
        return ['ok' => false, 'http_code' => 404, 'code_erreur' => 'carte_inconnue', 'message' => $msg];
    }

    $mid = (int)$carte['membre_id'];
    $photo_url = cslmdb_url_photo_membre($carte['photo'] ?? null, $prefixe_photo) ?: ($prefixe_photo . 'assets/default-avatar.svg');
    $type_lbl = cslmdb_label_profile_type(cslmdb_normaliser_profile_type($carte['profile_type'] ?? 'eleve'));
    $classe_serie = trim((string)($carte['classe'] ?? '') . (!empty($carte['serie']) ? ' ' . $carte['serie'] : ''));

    $eff = cslmdb_calculer_statut_effectif($carte);
    if (($carte['membre_statut'] ?? '') !== 'valide' || !$eff['valide']) {
        $msg = "Ce membre n'est pas autorisé";
        cslmdb_attendance_journaliser_scan($mysqli, $seance_id, $mid, $agent_id, $admin_id, $code, 'membre_non_autorise', $msg . " ({$eff['label']})", $uuid, $source);
        return [
            'ok' => false,
            'http_code' => 403,
            'code_erreur' => 'membre_non_autorise',
            'message' => $msg,
            'membre' => [
                'nom_complet' => $carte['prenom'] . ' ' . $carte['nom'],
                'numero_membre' => $carte['numero_membre'],
                'type_membre' => $type_lbl,
                'classe_serie' => $classe_serie,
                'statut_carte' => $eff['label'],
                'photo_url' => $photo_url
            ]
        ];
    }

    // Horodatage serveur strict pour présent vs retard (ou capture locale valide en mode hors-ligne pour le calcul de retard)
    $now_ts = time();
    $eval_ts = $now_ts;
    $cap_info = '';
    if ($is_offline && $captured_at !== '' && ($cap_ts = strtotime($captured_at)) !== false) {
        if ($cap_ts <= $now_ts + 300 && $cap_ts >= $now_ts - (7 * 86400)) {
            $eval_ts = $cap_ts;
            $cap_info = ' | hors-ligne ' . date('H:i:s', $cap_ts);
        }
    }
    if (!empty($seance['heure_limite_retard'])) {
        $limite_ts = strtotime($seance['heure_limite_retard']);
    } else {
        $limite_ts = strtotime($seance['date_seance']) + ((int)($seance['tolerance_retard_min'] ?? 15) * 60);
    }
    $statut_p = ($eval_ts > $limite_ts) ? 'retard' : 'present';
    $methode = $is_offline ? 'qr_offline_sync' : ((strpos($code, 'http') !== false || preg_match('/^[a-f0-9]{16,64}$/i', $code)) ? 'qr' : 'manuel_numero');
    $uuid_sql = $uuid !== '' ? substr($uuid, 0, 64) : null;
    $pointe_par_sql = ($admin_id !== null) ? $admin_id : $agent_id;

    // Insertion atomique protégée par UNIQUE (seance_id, membre_id)
    $st_in = $mysqli->prepare("INSERT IGNORE INTO presences (seance_id, membre_id, statut_presence, heure_pointage, methode, pointe_par, agent_membre_id, client_scan_uuid) VALUES (?, ?, ?, NOW(), ?, ?, ?, ?)");
    $st_in->bind_param('iissiis', $seance_id, $mid, $statut_p, $methode, $pointe_par_sql, $agent_id, $uuid_sql);
    $st_in->execute();
    $inserted = ($st_in->affected_rows === 1);
    $st_in->close();

    if (!$inserted) {
        // Récupérer le premier pointage validé pour informer l'agent/responsable
        $st_ex = $mysqli->prepare("SELECT p.statut_presence, p.heure_pointage, ag.prenom AS ag_prenom, ag.nom AS ag_nom
                                   FROM presences p
                                   LEFT JOIN membres ag ON ag.id = p.agent_membre_id
                                   WHERE p.seance_id = ? AND p.membre_id = ? LIMIT 1");
        $st_ex->bind_param('ii', $seance_id, $mid);
        $st_ex->execute();
        $ex = $st_ex->get_result()->fetch_assoc();
        $st_ex->close();

        $msg = "Ce membre a déjà été pointé";
        $heure_ex = $ex ? date('H:i:s', strtotime($ex['heure_pointage'])) : '';
        $par_ex = ($ex && !empty($ex['ag_nom'])) ? trim($ex['ag_prenom'] . ' ' . $ex['ag_nom']) : 'Administration';
        cslmdb_attendance_journaliser_scan($mysqli, $seance_id, $mid, $agent_id, $admin_id, $code, 'doublon', "$msg (à $heure_ex par $par_ex)", $uuid, $source);

        return [
            'ok' => false,
            'http_code' => 200,
            'duplicate' => true,
            'code_erreur' => 'doublon',
            'message' => $msg,
            'detail' => "Premier pointage à $heure_ex par $par_ex",
            'membre' => [
                'nom_complet' => $carte['prenom'] . ' ' . $carte['nom'],
                'numero_membre' => $carte['numero_membre'],
                'type_membre' => $type_lbl,
                'classe_serie' => $classe_serie,
                'statut_carte' => $eff['label'],
                'statut_presence' => $ex['statut_presence'] ?? 'present',
                'heure' => $heure_ex,
                'pointe_par' => $par_ex,
                'photo_url' => $photo_url
            ]
        ];
    }

    $msg = "Présence enregistrée avec succès";
    $res_code = ($statut_p === 'retard') ? 'ok_retard' : 'ok_present';
    cslmdb_attendance_journaliser_scan($mysqli, $seance_id, $mid, $agent_id, $admin_id, $code, $res_code, "$msg ($statut_p$cap_info)", $uuid, $source);

    if (function_exists('cslmdb_log_audit')) {
        cslmdb_log_audit(
            $mysqli,
            'presence_pointee',
            'presences',
            $seance_id,
            "Membre #{$mid} ({$carte['numero_membre']}) : $statut_p ($methode, $source)",
            $acteur_type === 'agent' ? 'membre' : 'admin',
            $acteur_id
        );
    }

    return [
        'ok' => true,
        'http_code' => 200,
        'message' => $msg,
        'membre' => [
            'nom_complet' => $carte['prenom'] . ' ' . $carte['nom'],
            'numero_membre' => $carte['numero_membre'],
            'type_membre' => $type_lbl,
            'classe_serie' => $classe_serie,
            'statut_carte' => $eff['label'],
            'statut_presence' => $statut_p,
            'heure' => date('H:i:s', $now_ts),
            'photo_url' => $photo_url
        ]
    ];
}

function cslmdb_attendance_cloturer_reunion($mysqli, $seance_id, $admin_id)
{
    cslmdb_assurer_schema_attendance_manager($mysqli);
    $seance_id = (int)$seance_id;
    $admin_id = (int)$admin_id;

    $total_attendus = 0;
    $rc = $mysqli->query("SELECT COUNT(*) FROM membres WHERE statut = 'valide'");
    if ($rc && ($row = $rc->fetch_row())) {
        $total_attendus = (int)$row[0];
    }

    $st_abs = $mysqli->prepare("INSERT IGNORE INTO presences (seance_id, membre_id, statut_presence, heure_pointage, methode, pointe_par)
                                SELECT ?, m.id, 'absent', NOW(), 'cloture_auto', ?
                                FROM membres m WHERE m.statut = 'valide'");
    $st_abs->bind_param('ii', $seance_id, $admin_id);
    $st_abs->execute();
    $nb_absents = (int)$st_abs->affected_rows;
    $st_abs->close();

    $st_u = $mysqli->prepare("UPDATE seances_presence SET pointage_actif = 0, statut_reunion = 'cloturee', cloturee_at = NOW(), cloturee_par = ?, total_attendus = ? WHERE id = ?");
    $st_u->bind_param('iii', $admin_id, $total_attendus, $seance_id);
    $st_u->execute();
    $st_u->close();

    if (function_exists('cslmdb_log_audit')) {
        cslmdb_log_audit($mysqli, 'reunion_cloturee', 'seances_presence', $seance_id, "Clôture réunion #$seance_id — $nb_absents absent(s) calculé(s) sur $total_attendus attendus", 'admin', $admin_id);
    }

    return ['total_attendus' => $total_attendus, 'nb_absents_inseres' => $nb_absents];
}

function cslmdb_attendance_donnees_suivi($mysqli, $seance_id, $prefixe_photo = '')
{
    cslmdb_assurer_schema_attendance_manager($mysqli);
    $seance_id = (int)$seance_id;

    $st_s = $mysqli->prepare("SELECT * FROM seances_presence WHERE id = ? LIMIT 1");
    $st_s->bind_param('i', $seance_id);
    $st_s->execute();
    $seance = $st_s->get_result()->fetch_assoc();
    $st_s->close();

    if (!$seance) {
        return null;
    }

    $est_cloturee = (($seance['statut_reunion'] ?? 'ouverte') === 'cloturee' || !empty($seance['cloturee_at']));
    $total_attendus = !empty($seance['total_attendus']) ? (int)$seance['total_attendus'] : 0;
    if ($total_attendus === 0) {
        $rc = $mysqli->query("SELECT COUNT(*) FROM membres WHERE statut = 'valide'");
        if ($rc && ($rw = $rc->fetch_row())) {
            $total_attendus = (int)$rw[0];
        }
    }

    $presences = [];
    $counts = ['present' => 0, 'retard' => 0, 'absent' => 0, 'excuse' => 0, 'corrigees' => 0];
    $dernier_scan_at = null;

    $st_p = $mysqli->prepare("SELECT p.*, m.prenom, m.nom, m.profile_type, m.classe, m.serie, m.photo, cm.numero_membre,
                                     ag.prenom AS agent_prenom, ag.nom AS agent_nom,
                                     TRIM(CONCAT(COALESCE(adm.prenom, ''), ' ', COALESCE(adm.nom, ''))) AS corrige_par_nom
                              FROM presences p
                              JOIN membres m ON m.id = p.membre_id
                              LEFT JOIN cartes_membres cm ON cm.membre_id = m.id
                              LEFT JOIN membres ag ON ag.id = p.agent_membre_id
                              LEFT JOIN admins adm ON adm.id = p.corrige_par_admin_id
                              WHERE p.seance_id = ?
                              ORDER BY p.heure_pointage DESC");
    if ($st_p) {
        $st_p->bind_param('i', $seance_id);
        $st_p->execute();
        $rp = $st_p->get_result();
        while ($r = $rp->fetch_assoc()) {
            $st_key = $r['statut_presence'];
            if (isset($counts[$st_key])) {
                $counts[$st_key]++;
            }
            if ($r['methode'] === 'correction_admin' || !empty($r['corrige_par_admin_id'])) {
                $counts['corrigees']++;
            }
            if ($dernier_scan_at === null && $r['statut_presence'] !== 'absent') {
                $dernier_scan_at = $r['heure_pointage'];
            }
            $r['photo_url'] = cslmdb_url_photo_membre($r['photo'] ?? null, $prefixe_photo) ?: ($prefixe_photo . 'assets/default-avatar.svg');
            $r['agent_nom_complet'] = !empty($r['agent_nom']) ? trim($r['agent_prenom'] . ' ' . $r['agent_nom']) : ($r['methode'] === 'cloture_auto' ? 'Système (clôture)' : 'Administration');
            $presences[] = $r;
        }
        $st_p->close();
    }

    $agents = [];
    $st_ag = $mysqli->prepare("SELECT ra.*, m.prenom, m.nom, m.classe, m.profile_type, cm.numero_membre,
                                      TRIM(CONCAT(COALESCE(adm.prenom, ''), ' ', COALESCE(adm.nom, ''))) AS designe_par_nom,
                                      (SELECT COUNT(*) FROM presences p WHERE p.seance_id = ra.seance_id AND p.agent_membre_id = ra.membre_id) AS nb_pointages
                               FROM reunion_agents ra
                               JOIN membres m ON m.id = ra.membre_id
                               LEFT JOIN cartes_membres cm ON cm.membre_id = m.id
                               LEFT JOIN admins adm ON adm.id = ra.designe_par_admin_id
                               WHERE ra.seance_id = ?
                               ORDER BY FIELD(ra.statut, 'actif', 'en_attente', 'suspendu', 'revoque'), m.nom ASC");
    if ($st_ag) {
        $st_ag->bind_param('i', $seance_id);
        $st_ag->execute();
        $ra = $st_ag->get_result();
        while ($r = $ra->fetch_assoc()) {
            $agents[] = $r;
        }
        $st_ag->close();
    }

    $scans_log = [];
    $nb_scans = 0;
    $st_log = $mysqli->prepare("SELECT l.*, m.prenom, m.nom, cm.numero_membre, ag.prenom AS ag_prenom, ag.nom AS ag_nom
                                FROM presences_scans_log l
                                LEFT JOIN membres m ON m.id = l.membre_id
                                LEFT JOIN cartes_membres cm ON cm.membre_id = m.id
                                LEFT JOIN membres ag ON ag.id = l.agent_membre_id
                                WHERE l.seance_id = ?
                                ORDER BY l.created_at DESC LIMIT 80");
    if ($st_log) {
        $st_log->bind_param('i', $seance_id);
        $st_log->execute();
        $rl = $st_log->get_result();
        while ($r = $rl->fetch_assoc()) {
            $scans_log[] = $r;
        }
        $st_log->close();
    }
    $st_cnt_log = $mysqli->prepare("SELECT COUNT(*), MAX(created_at) FROM presences_scans_log WHERE seance_id = ?");
    if ($st_cnt_log) {
        $st_cnt_log->bind_param('i', $seance_id);
        $st_cnt_log->execute();
        if ($rowc = $st_cnt_log->get_result()->fetch_row()) {
            $nb_scans = (int)$rowc[0];
            if (!empty($rowc[1])) {
                $dernier_scan_at = $rowc[1];
            }
        }
        $st_cnt_log->close();
    }

    return [
        'seance' => $seance,
        'est_cloturee' => $est_cloturee,
        'total_attendus' => $total_attendus,
        'counts' => $counts,
        'nb_presents_total' => $counts['present'] + $counts['retard'],
        'nb_scans' => $nb_scans,
        'dernier_scan_at' => $dernier_scan_at,
        'presences' => $presences,
        'agents' => $agents,
        'scans_log' => $scans_log
    ];
}
