-- ============================================================================
-- Migration 003 : Phase 1 Plateforme CSLMDB
-- (RBAC admins, journal d'audit, annuaire intelligent, alumni, historique, commissions & bureaux)
-- Compatible MySQL 8 et TiDB Cloud — 100% non destructif
-- ============================================================================

-- 1. Colonnes RBAC sur `admins`
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'role_admin');
SET @s := IF(@c = 0, "ALTER TABLE admins ADD COLUMN role_admin ENUM('super_admin','president','secretaire_general','tresorier','responsable_commission','responsable_seance') NOT NULL DEFAULT 'super_admin' AFTER mot_de_passe", 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'commission_id');
SET @s := IF(@c = 0, 'ALTER TABLE admins ADD COLUMN commission_id INT DEFAULT NULL AFTER role_admin', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'actif');
SET @s := IF(@c = 0, 'ALTER TABLE admins ADD COLUMN actif TINYINT(1) NOT NULL DEFAULT 1 AFTER commission_id', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 2. Colonnes Annuaire & Organisation sur `membres`
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'est_alumni');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN est_alumni TINYINT(1) NOT NULL DEFAULT 0 AFTER statut', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'commission_id');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN commission_id INT DEFAULT NULL AFTER est_alumni', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'fonction_club');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN fonction_club VARCHAR(100) DEFAULT NULL AFTER commission_id', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'promotion');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN promotion VARCHAR(20) DEFAULT NULL AFTER fonction_club', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'annee_adhesion');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN annee_adhesion INT DEFAULT NULL AFTER promotion', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'afficher_dans_annuaire');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN afficher_dans_annuaire TINYINT(1) NOT NULL DEFAULT 1 AFTER annee_adhesion', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'afficher_photo_annuaire');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN afficher_photo_annuaire TINYINT(1) NOT NULL DEFAULT 1 AFTER afficher_dans_annuaire', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'afficher_classe_annuaire');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN afficher_classe_annuaire TINYINT(1) NOT NULL DEFAULT 1 AFTER afficher_photo_annuaire', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membres' AND COLUMN_NAME = 'afficher_commission_annuaire');
SET @s := IF(@c = 0, 'ALTER TABLE membres ADD COLUMN afficher_commission_annuaire TINYINT(1) NOT NULL DEFAULT 1 AFTER afficher_classe_annuaire', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 3. Table `audit_logs`
CREATE TABLE IF NOT EXISTS audit_logs (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 4. Table `site_settings`
CREATE TABLE IF NOT EXISTS site_settings (
    cle VARCHAR(80) NOT NULL PRIMARY KEY,
    valeur VARCHAR(255) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO site_settings (cle, valeur) VALUES
('annuaire_afficher_photo', '1'),
('annuaire_afficher_numero', '1'),
('annuaire_afficher_classe', '1'),
('annuaire_afficher_commission', '1'),
('annuaire_afficher_fonction', '1'),
('annuaire_afficher_annee', '1');

-- 5. Table `commissions`
CREATE TABLE IF NOT EXISTS commissions (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 6. Table `bureaux_mandats` (conservation historique complète des mandats annuels)
CREATE TABLE IF NOT EXISTS bureaux_mandats (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 7. Table `alumni_profiles`
CREATE TABLE IF NOT EXISTS alumni_profiles (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 8. Table `club_historique` (Frise chronologique officielle du CSLMDB)
CREATE TABLE IF NOT EXISTS club_historique (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
