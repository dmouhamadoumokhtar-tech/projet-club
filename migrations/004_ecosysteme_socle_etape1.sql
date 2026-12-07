-- ============================================================================
-- Migration 004 : Étape 1 CSLMDB — Science & Innovation Ecosystem
-- - Extension RBAC à 10 rôles administratifs + liaison optionnelle membre_id
-- - Colonnes profil scientifique & préférences de notifications sur `membres`
-- - Tables : `rate_limits`, `notifications`, `membre_competences`, `rapports_annuels`
-- Compatible MySQL 8 et TiDB Cloud — 100 % non destructif
-- ============================================================================

-- 1. Élargir `admins.role_admin` pour supporter les 10 rôles sans toucher aux lignes existantes
ALTER TABLE admins MODIFY COLUMN role_admin VARCHAR(40) NOT NULL DEFAULT 'super_admin';

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'membre_id');
SET @s := IF(@c = 0, 'ALTER TABLE admins ADD COLUMN membre_id INT DEFAULT NULL AFTER commission_id', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 2. Colonnes profil scientifique & notifications sur `membres`
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'bio');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN bio TEXT DEFAULT NULL AFTER annee_adhesion', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'domaines_interet');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN domaines_interet VARCHAR(255) DEFAULT NULL AFTER bio', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'disponibilite');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN disponibilite VARCHAR(120) DEFAULT NULL AFTER domaines_interet', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'lien_portfolio');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN lien_portfolio VARCHAR(255) DEFAULT NULL AFTER disponibilite', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'notif_internes');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN notif_internes TINYINT(1) NOT NULL DEFAULT 1 AFTER lien_portfolio', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'notif_email');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN notif_email TINYINT(1) NOT NULL DEFAULT 0 AFTER notif_internes', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'notif_push');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN notif_push TINYINT(1) NOT NULL DEFAULT 0 AFTER notif_email', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 3. Table `rate_limits` (limitation de fréquence serveur)
CREATE TABLE IF NOT EXISTS rate_limits (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    cle_hash VARCHAR(64) NOT NULL,
    action VARCHAR(50) NOT NULL,
    hits INT NOT NULL DEFAULT 1,
    window_start DATETIME NOT NULL,
    blocked_until DATETIME DEFAULT NULL,
    UNIQUE KEY uniq_rl (cle_hash, action),
    KEY idx_rl_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 4. Table `notifications` (centre de notifications internes)
CREATE TABLE IF NOT EXISTS notifications (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 5. Table `membre_competences` (compétences vérifiées pour Passeport scientifique & futur Mentorat)
CREATE TABLE IF NOT EXISTS membre_competences (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 6. Table `rapports_annuels` (rapports d'activité vérifiés affichés dans À propos)
CREATE TABLE IF NOT EXISTS rapports_annuels (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    annee_academique VARCHAR(20) NOT NULL,
    titre VARCHAR(160) NOT NULL,
    resume TEXT DEFAULT NULL,
    fichier_url VARCHAR(500) DEFAULT NULL,
    publie TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rapports_annee (annee_academique, publie)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
