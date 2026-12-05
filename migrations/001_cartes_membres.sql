-- ============================================================================
-- Migration 001 : Système automatique de cartes de membres CSLMDB
-- Compatible MySQL 8 (Railway / local) et TiDB Cloud (Vercel)
-- Non destructif : réutilise la table `membres` existante sans perte de données
-- ============================================================================

-- 1. Ajout de la colonne `photo` sur la table `membres` si elle n'existe pas encore
-- (Exécuter manuellement si votre SGBD ne supporte pas ADD COLUMN IF NOT EXISTS :
--  ALTER TABLE membres ADD COLUMN photo VARCHAR(500) DEFAULT NULL AFTER serie;)
SET @col_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'membres'
      AND COLUMN_NAME = 'photo'
);
SET @sql_add_photo := IF(
    @col_exists = 0,
    'ALTER TABLE membres ADD COLUMN photo VARCHAR(500) COLLATE utf8mb4_general_ci DEFAULT NULL AFTER serie',
    'SELECT 1'
);
PREPARE stmt_add_photo FROM @sql_add_photo;
EXECUTE stmt_add_photo;
DEALLOCATE PREPARE stmt_add_photo;

-- 2. Table de séquence atomique par année (garantit zéro doublon même en concurrence)
CREATE TABLE IF NOT EXISTS compteurs_cartes (
    annee INT NOT NULL PRIMARY KEY,
    dernier_numero INT NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 3. Table officielle des cartes de membres (relation 1-à-1 avec `membres`)
CREATE TABLE IF NOT EXISTS cartes_membres (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    membre_id INT NOT NULL,
    numero_membre VARCHAR(32) COLLATE utf8mb4_general_ci NOT NULL,
    token_verification VARCHAR(64) COLLATE utf8mb4_general_ci NOT NULL,
    statut_carte ENUM('ACTIF', 'EN_ATTENTE', 'SUSPENDU', 'EXPIRE') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'ACTIF',
    annee_academique VARCHAR(20) COLLATE utf8mb4_general_ci NOT NULL,
    date_emission DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    date_expiration DATE DEFAULT NULL,
    date_reedition DATETIME DEFAULT NULL,
    nb_reeditions INT NOT NULL DEFAULT 0,
    motif_suspension VARCHAR(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
    afficher_photo_publique TINYINT(1) NOT NULL DEFAULT 1,
    valide_par_admin_id INT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_cartes_membre_id (membre_id),
    UNIQUE KEY uniq_cartes_numero_membre (numero_membre),
    UNIQUE KEY uniq_cartes_token_verification (token_verification),
    KEY idx_cartes_statut (statut_carte),
    KEY idx_cartes_annee (annee_academique),
    CONSTRAINT fk_cartes_membres_membre
        FOREIGN KEY (membre_id) REFERENCES membres(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
