<?php
/**
 * Module central de la plateforme CSLMDB (Phase 1+) :
 * - Migration automatique non destructive (RBAC, audit, réglages annuaire, commissions, bureaux, alumni, historique)
 * - Contrôle d'accès basé sur les rôles administratifs (RBAC)
 * - Journalisation d'audit des actions sensibles
 * - Gestion sécurisée des médias de la plateforme (local ou Vercel Blob)
 */

require_once __DIR__ . '/stockage.php';
require_once __DIR__ . '/cartes_membres.php';
require_once __DIR__ . '/modules/rate_limit.php';
require_once __DIR__ . '/modules/notifications.php';
require_once __DIR__ . '/modules/innovation_lab.php';
require_once __DIR__ . '/modules/etape3_formation_agenda.php';
require_once __DIR__ . '/modules/etape4_communaute_mentorat.php';
require_once __DIR__ . '/modules/etape5_presences_palmares.php';
require_once __DIR__ . '/modules/etape6_media_impact_reseau.php';
require_once __DIR__ . '/modules/attendance_manager.php';
require_once __DIR__ . '/modules/info_lmdb.php';

if (!function_exists('cslmdb_assurer_schema_phase1')) {

    /**
     * Vérifie et crée de façon non destructive les colonnes/tables Phase 1.
     * Compatible MySQL 8 et TiDB Cloud (sans perte de données existantes).
     */
    function cslmdb_assurer_schema_phase1($mysqli) {
        static $verifie = false;
        if ($verifie || !$mysqli) {
            return;
        }
        $verifie = true;

        cslmdb_assurer_schema_cartes($mysqli);

        // 1. Colonnes RBAC sur `admins`
        try {
            $colsAdmin = [];
            if ($resA = $mysqli->query("SHOW COLUMNS FROM admins")) {
                while ($r = $resA->fetch_assoc()) {
                    $colsAdmin[strtolower($r['Field'])] = true;
                }
            }
            if (!isset($colsAdmin['role_admin'])) {
                try {
                    $mysqli->query("ALTER TABLE admins ADD COLUMN role_admin ENUM('super_admin','president','secretaire_general','tresorier','responsable_commission','responsable_seance') NOT NULL DEFAULT 'super_admin' AFTER mot_de_passe");
                } catch (Throwable $e) {
                    error_log('CSLMDB phase1 admins.role_admin: ' . $e->getMessage());
                }
            }
            if (!isset($colsAdmin['commission_id'])) {
                try {
                    $mysqli->query("ALTER TABLE admins ADD COLUMN commission_id INT DEFAULT NULL AFTER role_admin");
                } catch (Throwable $e) {
                    error_log('CSLMDB phase1 admins.commission_id: ' . $e->getMessage());
                }
            }
            if (!isset($colsAdmin['actif'])) {
                try {
                    $mysqli->query("ALTER TABLE admins ADD COLUMN actif TINYINT(1) NOT NULL DEFAULT 1 AFTER commission_id");
                } catch (Throwable $e) {
                    error_log('CSLMDB phase1 admins.actif: ' . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB phase1 admins check error: ' . $e->getMessage());
        }

        // 2. Colonnes Annuaire & Organisation sur `membres`
        try {
            $colsMembres = [];
            if ($resM = $mysqli->query("SHOW COLUMNS FROM membres")) {
                while ($r = $resM->fetch_assoc()) {
                    $colsMembres[strtolower($r['Field'])] = true;
                }
            }
            $alterMembres = [
                'est_alumni'                   => "ALTER TABLE membres ADD COLUMN est_alumni TINYINT(1) NOT NULL DEFAULT 0 AFTER statut",
                'commission_id'                => "ALTER TABLE membres ADD COLUMN commission_id INT DEFAULT NULL AFTER est_alumni",
                'fonction_club'                => "ALTER TABLE membres ADD COLUMN fonction_club VARCHAR(100) DEFAULT NULL AFTER commission_id",
                'promotion'                    => "ALTER TABLE membres ADD COLUMN promotion VARCHAR(20) DEFAULT NULL AFTER fonction_club",
                'annee_adhesion'               => "ALTER TABLE membres ADD COLUMN annee_adhesion INT DEFAULT NULL AFTER promotion",
                'afficher_dans_annuaire'       => "ALTER TABLE membres ADD COLUMN afficher_dans_annuaire TINYINT(1) NOT NULL DEFAULT 1 AFTER annee_adhesion",
                'afficher_photo_annuaire'      => "ALTER TABLE membres ADD COLUMN afficher_photo_annuaire TINYINT(1) NOT NULL DEFAULT 1 AFTER afficher_dans_annuaire",
                'afficher_classe_annuaire'     => "ALTER TABLE membres ADD COLUMN afficher_classe_annuaire TINYINT(1) NOT NULL DEFAULT 1 AFTER afficher_photo_annuaire",
                'afficher_commission_annuaire' => "ALTER TABLE membres ADD COLUMN afficher_commission_annuaire TINYINT(1) NOT NULL DEFAULT 1 AFTER afficher_classe_annuaire",
            ];
            foreach ($alterMembres as $col => $sqlAlter) {
                if (!isset($colsMembres[$col])) {
                    try {
                        $mysqli->query($sqlAlter);
                    } catch (Throwable $e) {
                        error_log("CSLMDB phase1 membres.$col: " . $e->getMessage());
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB phase1 membres check error: ' . $e->getMessage());
        }

        // 3. Création des tables Phase 1 (chacune dans son try/catch)
        $ddls = [
            "CREATE TABLE IF NOT EXISTS audit_logs (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                actor_type VARCHAR(30) NOT NULL DEFAULT 'admin',
                actor_id INT DEFAULT NULL,
                action VARCHAR(100) NOT NULL,
                entity_type VARCHAR(60) NOT NULL,
                entity_id INT DEFAULT NULL,
                details TEXT DEFAULT NULL,
                ip_address VARCHAR(64) DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_audit_created (created_at),
                KEY idx_audit_entity (entity_type, entity_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS site_settings (
                cle VARCHAR(80) NOT NULL PRIMARY KEY,
                valeur VARCHAR(255) NOT NULL DEFAULT '',
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS commissions (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                nom VARCHAR(120) NOT NULL,
                slug VARCHAR(120) NOT NULL,
                icone VARCHAR(60) NOT NULL DEFAULT 'fa-atom',
                couleur VARCHAR(30) NOT NULL DEFAULT '#64ffda',
                description TEXT DEFAULT NULL,
                missions TEXT DEFAULT NULL,
                responsable_membre_id INT DEFAULT NULL,
                responsable_nom VARCHAR(120) DEFAULT NULL,
                activites TEXT DEFAULT NULL,
                ordre_affichage INT NOT NULL DEFAULT 0,
                actif TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_commissions_slug (slug)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS bureaux_mandats (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                annee_academique VARCHAR(20) NOT NULL,
                est_actuel TINYINT(1) NOT NULL DEFAULT 0,
                poste VARCHAR(120) NOT NULL,
                categorie_poste ENUM('bureau_executif','responsable_commission','professeur_encadreur') NOT NULL DEFAULT 'bureau_executif',
                membre_id INT DEFAULT NULL,
                nom_complet VARCHAR(120) NOT NULL,
                classe_ou_profession VARCHAR(120) DEFAULT NULL,
                commission_id INT DEFAULT NULL,
                photo VARCHAR(500) DEFAULT NULL,
                ordre_affichage INT NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_bureaux_annee (annee_academique),
                KEY idx_bureaux_actuel (est_actuel)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS alumni_profiles (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                membre_id INT DEFAULT NULL,
                prenom VARCHAR(80) NOT NULL,
                nom VARCHAR(80) NOT NULL,
                email VARCHAR(120) DEFAULT NULL,
                telephone VARCHAR(30) DEFAULT NULL,
                photo VARCHAR(500) DEFAULT NULL,
                promotion VARCHAR(30) NOT NULL,
                annee_adhesion INT DEFAULT NULL,
                ancienne_fonction VARCHAR(120) DEFAULT NULL,
                parcours_academique TEXT DEFAULT NULL,
                etablissement_actuel VARCHAR(160) DEFAULT NULL,
                profession VARCHAR(160) DEFAULT NULL,
                realisations TEXT DEFAULT NULL,
                temoignage TEXT DEFAULT NULL,
                afficher_etablissement TINYINT(1) NOT NULL DEFAULT 1,
                afficher_profession TINYINT(1) NOT NULL DEFAULT 1,
                afficher_parcours TINYINT(1) NOT NULL DEFAULT 1,
                afficher_photo TINYINT(1) NOT NULL DEFAULT 1,
                statut ENUM('en_attente','valide','refuse') NOT NULL DEFAULT 'en_attente',
                mis_en_avant TINYINT(1) NOT NULL DEFAULT 0,
                edit_token VARCHAR(64) DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_alumni_statut (statut),
                KEY idx_alumni_promo (promotion),
                KEY idx_alumni_membre (membre_id),
                KEY idx_alumni_token (edit_token)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS club_historique (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                annee INT NOT NULL,
                titre VARCHAR(150) NOT NULL,
                categorie ENUM('fondation','generation','evenement','realisation','partenariat') NOT NULL DEFAULT 'evenement',
                description TEXT NOT NULL,
                photo VARCHAR(500) DEFAULT NULL,
                ordre_affichage INT NOT NULL DEFAULT 0,
                publie TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_historique_annee (annee, ordre_affichage)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        ];

        foreach ($ddls as $sql) {
            try {
                $mysqli->query($sql);
            } catch (Throwable $e) {
                error_log('CSLMDB phase1 DDL error: ' . $e->getMessage());
            }
        }

        try {
            $mysqli->query("
                INSERT IGNORE INTO site_settings (cle, valeur) VALUES
                ('annuaire_afficher_photo', '1'),
                ('annuaire_afficher_numero', '1'),
                ('annuaire_afficher_classe', '1'),
                ('annuaire_afficher_commission', '1'),
                ('annuaire_afficher_fonction', '1'),
                ('annuaire_afficher_annee', '1')
            ");
        } catch (Throwable $e) {
            error_log('CSLMDB phase1 settings seed error: ' . $e->getMessage());
        }

        cslmdb_assurer_schema_etape1($mysqli);
    }

    /**
     * Migration incrémentale non destructive Étape 1 Écosystème (10 rôles, profil étendu, rate-limit, notifications, compétences, rapports).
     */
    function cslmdb_assurer_schema_etape1($mysqli) {
        static $verifie_e1 = false;
        if ($verifie_e1 || !$mysqli) {
            return;
        }
        $verifie_e1 = true;

        // 1. Étendre `admins` (role_admin VARCHAR(40) + membre_id)
        try {
            if ($resCol = $mysqli->query("SHOW COLUMNS FROM admins LIKE 'role_admin'")) {
                $colR = $resCol->fetch_assoc();
                if ($colR && stripos((string) ($colR['Type'] ?? ''), 'varchar') === false) {
                    try {
                        $mysqli->query("ALTER TABLE admins MODIFY COLUMN role_admin VARCHAR(40) NOT NULL DEFAULT 'super_admin'");
                    } catch (Throwable $e) {
                        error_log('CSLMDB etape1 admins.role_admin widen: ' . $e->getMessage());
                    }
                }
            }
            $colsA = [];
            if ($resCA = $mysqli->query("SHOW COLUMNS FROM admins")) {
                while ($r = $resCA->fetch_assoc()) {
                    $colsA[strtolower($r['Field'])] = true;
                }
            }
            if (!isset($colsA['membre_id'])) {
                try {
                    $mysqli->query("ALTER TABLE admins ADD COLUMN membre_id INT DEFAULT NULL AFTER commission_id");
                } catch (Throwable $e) {
                    error_log('CSLMDB etape1 admins.membre_id: ' . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB etape1 admins check: ' . $e->getMessage());
        }

        // 2. Colonnes profil scientifique & notifications sur `membres`
        try {
            $colsM = [];
            if ($resCM = $mysqli->query("SHOW COLUMNS FROM membres")) {
                while ($r = $resCM->fetch_assoc()) {
                    $colsM[strtolower($r['Field'])] = true;
                }
            }
            $altersM = [
                'bio'              => "ALTER TABLE membres ADD COLUMN bio TEXT DEFAULT NULL AFTER annee_adhesion",
                'domaines_interet' => "ALTER TABLE membres ADD COLUMN domaines_interet VARCHAR(255) DEFAULT NULL AFTER bio",
                'disponibilite'    => "ALTER TABLE membres ADD COLUMN disponibilite VARCHAR(120) DEFAULT NULL AFTER domaines_interet",
                'lien_portfolio'   => "ALTER TABLE membres ADD COLUMN lien_portfolio VARCHAR(255) DEFAULT NULL AFTER disponibilite",
                'notif_internes'   => "ALTER TABLE membres ADD COLUMN notif_internes TINYINT(1) NOT NULL DEFAULT 1 AFTER lien_portfolio",
                'notif_email'      => "ALTER TABLE membres ADD COLUMN notif_email TINYINT(1) NOT NULL DEFAULT 0 AFTER notif_internes",
                'notif_push'       => "ALTER TABLE membres ADD COLUMN notif_push TINYINT(1) NOT NULL DEFAULT 0 AFTER notif_email",
            ];
            foreach ($altersM as $col => $sqlA) {
                if (!isset($colsM[$col])) {
                    try {
                        $mysqli->query($sqlA);
                    } catch (Throwable $e) {
                        error_log("CSLMDB etape1 membres.$col: " . $e->getMessage());
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB etape1 membres check: ' . $e->getMessage());
        }

        // 3. Nouvelles tables Étape 1
        $ddls = [
            "CREATE TABLE IF NOT EXISTS rate_limits (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                cle_hash VARCHAR(64) NOT NULL,
                action VARCHAR(50) NOT NULL,
                hits INT NOT NULL DEFAULT 1,
                window_start DATETIME NOT NULL,
                blocked_until DATETIME DEFAULT NULL,
                UNIQUE KEY uniq_rl (cle_hash, action),
                KEY idx_rl_window (window_start)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
            "CREATE TABLE IF NOT EXISTS notifications (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                destinataire_type ENUM('membre','admin') NOT NULL DEFAULT 'membre',
                destinataire_id INT NOT NULL,
                categorie VARCHAR(40) NOT NULL DEFAULT 'general',
                titre VARCHAR(160) NOT NULL,
                message TEXT NOT NULL,
                lien VARCHAR(255) DEFAULT NULL,
                lu TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_notif_dest (destinataire_type, destinataire_id, lu, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
            "CREATE TABLE IF NOT EXISTS membre_competences (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                membre_id INT NOT NULL,
                domaine VARCHAR(80) NOT NULL,
                competence VARCHAR(120) NOT NULL,
                niveau ENUM('debutant','intermediaire','avance','expert') NOT NULL DEFAULT 'intermediaire',
                peut_mentorer TINYINT(1) NOT NULL DEFAULT 0,
                statut_validation ENUM('en_attente','valide','refuse') NOT NULL DEFAULT 'en_attente',
                valide_par_admin_id INT DEFAULT NULL,
                validated_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_mc_membre (membre_id, statut_validation),
                KEY idx_mc_domaine (domaine, statut_validation)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
            "CREATE TABLE IF NOT EXISTS rapports_annuels (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                annee_academique VARCHAR(20) NOT NULL,
                titre VARCHAR(160) NOT NULL,
                resume TEXT DEFAULT NULL,
                fichier_url VARCHAR(500) DEFAULT NULL,
                publie TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_rapports_annee (annee_academique, publie)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        ];
        foreach ($ddls as $sql) {
            try {
                $mysqli->query($sql);
            } catch (Throwable $e) {
                error_log('CSLMDB etape1 DDL error: ' . $e->getMessage());
            }
        }

        cslmdb_assurer_schema_etape2($mysqli);
        cslmdb_assurer_schema_etape3($mysqli);
        cslmdb_assurer_schema_etape4($mysqli);
        cslmdb_assurer_schema_etape5($mysqli);
        cslmdb_assurer_schema_etape6($mysqli);
        cslmdb_assurer_schema_attendance_manager($mysqli);
        cslmdb_assurer_schema_info_lmdb($mysqli);
    }

    /**
     * Libellés lisibles des rôles administratifs CSLMDB (10 rôles + alias rétrocompatible).
     */
    function cslmdb_roles_admin_labels() {
        return [
            'super_admin'            => 'Super Administrateur',
            'administrateur'         => 'Administrateur',
            'coordination'           => 'Coordination',
            'president'              => 'Président',
            'secretaire_general'     => 'Secrétaire Général',
            'tresorier'              => 'Trésorier',
            'responsable_pole'       => 'Responsable de Pôle',
            'responsable_commission' => 'Responsable de Commission',
            'moderateur'             => 'Modérateur',
            'formateur'              => 'Formateur',
            'responsable_seance'     => 'Responsable de Séance',
        ];
    }

    /**
     * Rôle de l'administrateur connecté (compatible avec les anciennes sessions sans admin_role).
     */
    function cslmdb_role_admin() {
        if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
            return '';
        }
        $role = (string) ($_SESSION['admin_role'] ?? 'super_admin');
        $labels = cslmdb_roles_admin_labels();
        return isset($labels[$role]) ? $role : 'super_admin';
    }

    /**
     * Matrice de permissions RBAC par rôle.
     */
    function cslmdb_role_a_permission($role, $permission) {
        if ($role === 'super_admin') {
            return true;
        }
        $matrice = [
            'administrateur' => [
                'dashboard', 'membres', 'membres_lecture', 'cartes', 'alumni',
                'organisation', 'organisation_commission', 'projets', 'defis', 'academy',
                'challenges', 'events', 'distinctions', 'presences', 'galerie', 'infos',
                'media', 'bibliotheque', 'partenaires', 'messages', 'moderation', 'roles', 'audit', 'info_lmdb',
            ],
            'coordination' => [
                'dashboard', 'membres', 'membres_lecture', 'cartes', 'alumni',
                'organisation', 'organisation_commission', 'projets', 'defis', 'academy',
                'challenges', 'events', 'distinctions', 'presences', 'galerie', 'infos',
                'media', 'bibliotheque', 'partenaires', 'messages', 'audit', 'info_lmdb',
            ],
            'president' => [
                'dashboard', 'membres', 'membres_lecture', 'cartes', 'alumni',
                'organisation', 'organisation_commission', 'projets', 'defis', 'academy',
                'challenges', 'events', 'distinctions', 'presences', 'galerie', 'infos',
                'media', 'bibliotheque', 'partenaires', 'messages', 'audit', 'info_lmdb',
            ],
            'secretaire_general' => [
                'dashboard', 'membres', 'membres_lecture', 'cartes', 'alumni',
                'organisation', 'organisation_commission', 'events', 'presences',
                'infos', 'media', 'bibliotheque', 'messages', 'galerie', 'info_lmdb',
            ],
            'tresorier' => [
                'dashboard', 'membres', 'membres_lecture', 'cartes', 'partenaires',
            ],
            'responsable_pole' => [
                'dashboard', 'organisation_commission', 'projets', 'defis', 'membres_lecture', 'info_lmdb',
            ],
            'responsable_commission' => [
                'dashboard', 'organisation_commission', 'projets', 'membres_lecture', 'info_lmdb',
            ],
            'moderateur' => [
                'dashboard', 'moderation', 'messages', 'galerie', 'membres_lecture', 'info_lmdb',
            ],
            'formateur' => [
                'dashboard', 'academy', 'challenges', 'bibliotheque', 'projets',
            ],
            'responsable_seance' => [
                'dashboard', 'presences', 'events',
            ],
        ];
        return in_array($permission, $matrice[$role] ?? [], true);
    }

    /**
     * Vérifie si l'administrateur courant possède la permission demandée.
     */
    function cslmdb_a_permission($permission) {
        if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin' || empty($_SESSION['admin_id'])) {
            return false;
        }
        return cslmdb_role_a_permission(cslmdb_role_admin(), $permission);
    }

    /**
     * Protège une page d'administration selon une permission RBAC.
     */
    function cslmdb_exiger_permission($permission) {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin' || empty($_SESSION['admin_id'])) {
            $_SESSION['message'] = "Vous devez être connecté en tant qu'administrateur pour accéder à cette page.";
            $_SESSION['type_message'] = "error";
            rediriger('connexion.php');
        }
        if (!cslmdb_a_permission($permission)) {
            $_SESSION['message'] = "Accès refusé : votre rôle (" . (cslmdb_roles_admin_labels()[cslmdb_role_admin()] ?? 'Admin') . ") ne dispose pas des droits requis pour cette section.";
            $_SESSION['type_message'] = "error";
            rediriger('index.php');
        }
    }

    /**
     * Journalise une action sensible dans `audit_logs` sans jamais faire échouer l'opération métier.
     */
    function cslmdb_log_audit($mysqli, $action, $entity_type, $entity_id = null, $details = '', $actor_type = 'admin', $actor_id = null) {
        if (!$mysqli) {
            return;
        }
        try {
            if ($actor_id === null) {
                if ($actor_type === 'admin' && isset($_SESSION['admin_id'])) {
                    $actor_id = (int) $_SESSION['admin_id'];
                } elseif ($actor_type === 'membre' && isset($_SESSION['utilisateur_id'])) {
                    $actor_id = (int) $_SESSION['utilisateur_id'];
                }
            }
            $ip = substr((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
            if (strpos($ip, ',') !== false) {
                $ip = trim(explode(',', $ip)[0]);
            }
            $action = substr((string) $action, 0, 100);
            $entity_type = substr((string) $entity_type, 0, 60);
            $details = (string) $details;

            $stmt = $mysqli->prepare("
                INSERT INTO audit_logs (actor_type, actor_id, action, entity_type, entity_id, details, ip_address, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $entity_id_val = ($entity_id !== null) ? (int) $entity_id : null;
            $stmt->bind_param("sississ", $actor_type, $actor_id, $action, $entity_type, $entity_id_val, $details, $ip);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $e) {
            error_log('CSLMDB audit log warning: ' . $e->getMessage());
        }
    }

    /**
     * Récupère les paramètres globaux `site_settings`.
     */
    function cslmdb_get_settings($mysqli) {
        $defaults = [
            'annuaire_afficher_photo'      => '1',
            'annuaire_afficher_numero'     => '1',
            'annuaire_afficher_classe'     => '1',
            'annuaire_afficher_commission' => '1',
            'annuaire_afficher_fonction'   => '1',
            'annuaire_afficher_annee'      => '1',
        ];
        if (!$mysqli) {
            return $defaults;
        }
        try {
            $res = $mysqli->query("SELECT cle, valeur FROM site_settings");
            if ($res) {
                while ($r = $res->fetch_assoc()) {
                    $defaults[$r['cle']] = (string) $r['valeur'];
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB get_settings warning: ' . $e->getMessage());
        }
        return $defaults;
    }

    /**
     * Enregistre ou met à jour un paramètre global `site_settings`.
     */
    function cslmdb_set_setting($mysqli, $cle, $valeur) {
        if (!$mysqli) {
            return false;
        }
        try {
            $stmt = $mysqli->prepare("
                INSERT INTO site_settings (cle, valeur) VALUES (?, ?)
                ON DUPLICATE KEY UPDATE valeur = VALUES(valeur), updated_at = NOW()
            ");
            $cleStr = substr((string) $cle, 0, 80);
            $valStr = substr((string) $valeur, 0, 255);
            $stmt->bind_param("ss", $cleStr, $valStr);
            $ok = $stmt->execute();
            $stmt->close();
            return $ok;
        } catch (Throwable $e) {
            error_log('CSLMDB set_setting error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Enregistre de manière sécurisée une image (JPG, PNG, WEBP <= 4 Mo) dans un sous-dossier uploads/<dossier>/ ou Vercel Blob.
     *
     * @return array ['ok' => bool, 'fichier' => ?string, 'erreur' => ?string]
     */
    function cslmdb_enregistrer_image_plateforme($file, $dossier, $prefixe_nom = 'img', $ancien_fichier = null) {
        if (empty($file) || !isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            return ['ok' => true, 'fichier' => $ancien_fichier, 'erreur' => null];
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'fichier' => null, 'erreur' => "Erreur lors du téléversement de l'image (code " . (int) $file['error'] . ")."];
        }
        $taille_max = 4 * 1024 * 1024;
        if ((int) $file['size'] > $taille_max) {
            return ['ok' => false, 'fichier' => null, 'erreur' => "L'image ne doit pas dépasser 4 Mo."];
        }
        $tmp = $file['tmp_name'];
        $info_img = @getimagesize($tmp);
        if ($info_img === false) {
            return ['ok' => false, 'fichier' => null, 'erreur' => "Le fichier envoyé n'est pas une image valide."];
        }
        $mime = $info_img['mime'] ?? '';
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ];
        if (!isset($extensions[$mime])) {
            return ['ok' => false, 'fichier' => null, 'erreur' => "Formats acceptés : JPG, PNG ou WEBP uniquement."];
        }

        $dossier_clean = preg_replace('/[^a-z0-9_-]/i', '', (string) $dossier);
        if ($dossier_clean === '') {
            $dossier_clean = 'divers';
        }
        $ext = $extensions[$mime];
        $nom = preg_replace('/[^a-z0-9_-]/i', '', (string) $prefixe_nom) . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $dossier_local = realpath(__DIR__ . '/..') . '/uploads/' . $dossier_clean;
        if (!blob_actif() && !is_dir($dossier_local)) {
            @mkdir($dossier_local, 0755, true);
        }
        $destination = $dossier_local . '/' . $nom;

        if (!stocker_upload($tmp, $destination, $nom, ['image/jpeg', 'image/png', 'image/webp'])) {
            return ['ok' => false, 'fichier' => null, 'erreur' => "Impossible d'enregistrer l'image sur le serveur."];
        }

        if (!empty($ancien_fichier) && $ancien_fichier !== $nom) {
            supprimer_media($dossier_local . '/' . basename($ancien_fichier), $ancien_fichier);
        }

        return ['ok' => true, 'fichier' => $nom, 'erreur' => null];
    }

    /**
     * Retourne l'URL affichable d'une image de plateforme (ou null si absente).
     */
    function cslmdb_url_image_plateforme($dossier, $fichier, $prefixe = '') {
        if (empty($fichier)) {
            return null;
        }
        if (preg_match('#^https?://#i', (string) $fichier)) {
            return $fichier;
        }
        $racine = realpath(__DIR__ . '/..');
        if (media_existe($dossier, $fichier, $racine)) {
            return media_url($dossier, $fichier, $prefixe);
        }
        return null;
    }

    /**
     * Résout de manière fiable l'URL d'une photo de profil (Alumni, Bureau, Commission, Membre)
     * en gérant Vercel Blob, le stockage local, l'héritage membre et le fallback par défaut.
     */
    function cslmdb_resoudre_photo_profil($dossier_principal, $photo_propre, $photo_membre = null, $prefixe = '') {
        if (!empty($photo_propre)) {
            $photo_str = (string) $photo_propre;
            if (preg_match('#^https?://#i', $photo_str)) {
                return $photo_str;
            }
            if (strpos($photo_str, 'membre_') === 0) {
                $u = cslmdb_url_photo_membre($photo_str, $prefixe);
                if ($u) {
                    return $u;
                }
            }
            $est_vercel = (bool) (getenv('VERCEL') || getenv('VERCEL_ENV'));
            $racine = realpath(__DIR__ . '/..');
            $dossiers_a_tester = array_values(array_unique([$dossier_principal, 'bureau', 'organisation', 'alumni', 'membres']));
            foreach ($dossiers_a_tester as $dos) {
                if ($est_vercel) {
                    if ($dos === $dossier_principal) {
                        return media_url($dos, $photo_str, $prefixe);
                    }
                    continue;
                }
                if ($racine && file_exists($racine . '/uploads/' . $dos . '/' . ltrim($photo_str, '/'))) {
                    return media_url($dos, $photo_str, $prefixe);
                }
            }
            $uFallback = cslmdb_url_image_plateforme($dossier_principal, $photo_str, $prefixe);
            if ($uFallback) {
                return $uFallback;
            }
        }

        if (!empty($photo_membre)) {
            $uMembre = cslmdb_url_photo_membre($photo_membre, $prefixe);
            if ($uMembre) {
                return $uMembre;
            }
        }

        return $prefixe . 'assets/default-avatar.svg';
    }

    /**
     * Libellés français des catégories de la frise chronologique.
     */
    function cslmdb_categories_historique() {
        return [
            'fondation'   => ['label' => 'Fondation',   'badge' => 'warning text-dark', 'icon' => 'fa-flag'],
            'generation'  => ['label' => 'Génération',  'badge' => 'info text-dark',    'icon' => 'fa-users'],
            'evenement'   => ['label' => 'Événement',   'badge' => 'primary',           'icon' => 'fa-calendar-star'],
            'realisation' => ['label' => 'Réalisation', 'badge' => 'success',           'icon' => 'fa-trophy'],
            'partenariat' => ['label' => 'Partenariat', 'badge' => 'secondary',         'icon' => 'fa-handshake'],
        ];
    }

    /**
     * Les 13 domaines scientifiques & technologiques officiels de l'écosystème CSLMDB.
     */
    function cslmdb_domaines_scientifiques() {
        return [
            'Intelligence artificielle',
            'Programmation',
            'Robotique',
            'Électronique',
            'Mathématiques',
            'Physique',
            'Chimie',
            'SVT',
            'Agriculture',
            'Environnement',
            'SIG',
            'Énergie',
            'Entrepreneuriat',
        ];
    }

    function cslmdb_niveaux_competence() {
        return [
            'debutant'      => 'Débutant',
            'intermediaire' => 'Intermédiaire',
            'avance'        => 'Avancé',
            'expert'        => 'Expert',
        ];
    }
}
