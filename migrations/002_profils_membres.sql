-- ============================================================================
-- Migration 002 : Profils d'inscription (Élève / Professeur / Autre)
-- Compatible MySQL 8 (local / Railway) et TiDB Cloud (Vercel)
-- Non destructif : conserve 100% des anciens membres (par défaut profile_type = 'eleve')
-- ============================================================================

-- 1. Ajout de la colonne `profile_type` si absente
SET @col_profile_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'membres'
      AND COLUMN_NAME = 'profile_type'
);
SET @sql_add_profile := IF(
    @col_profile_exists = 0,
    "ALTER TABLE membres ADD COLUMN profile_type ENUM('eleve', 'professeur', 'autre') NOT NULL DEFAULT 'eleve' AFTER prenom",
    'SELECT 1'
);
PREPARE stmt_add_profile FROM @sql_add_profile;
EXECUTE stmt_add_profile;
DEALLOCATE PREPARE stmt_add_profile;

-- 2. Ajout de la colonne `profession` si absente
SET @col_prof_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'membres'
      AND COLUMN_NAME = 'profession'
);
SET @sql_add_prof := IF(
    @col_prof_exists = 0,
    'ALTER TABLE membres ADD COLUMN profession VARCHAR(120) DEFAULT NULL AFTER serie',
    'SELECT 1'
);
PREPARE stmt_add_prof FROM @sql_add_prof;
EXECUTE stmt_add_prof;
DEALLOCATE PREPARE stmt_add_prof;

-- 3. Autoriser NULL sur `classe` et `serie` pour les professeurs et autres membres
--    (les valeurs existantes des élèves restent strictement inchangées)
SET @classe_type := (
    SELECT COLUMN_TYPE
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'membres'
      AND COLUMN_NAME = 'classe'
    LIMIT 1
);
SET @sql_null_classe := CONCAT('ALTER TABLE membres MODIFY COLUMN classe ', @classe_type, ' DEFAULT NULL');
PREPARE stmt_null_classe FROM @sql_null_classe;
EXECUTE stmt_null_classe;
DEALLOCATE PREPARE stmt_null_classe;

SET @serie_type := (
    SELECT COLUMN_TYPE
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'membres'
      AND COLUMN_NAME = 'serie'
    LIMIT 1
);
SET @sql_null_serie := CONCAT('ALTER TABLE membres MODIFY COLUMN serie ', @serie_type, ' DEFAULT NULL');
PREPARE stmt_null_serie FROM @sql_null_serie;
EXECUTE stmt_null_serie;
DEALLOCATE PREPARE stmt_null_serie;

-- 4. Index sur `profile_type` pour accélérer les filtres administrateur
SET @idx_profile_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'membres'
      AND INDEX_NAME = 'idx_membres_profile_type'
);
SET @sql_add_idx := IF(
    @idx_profile_exists = 0,
    'ALTER TABLE membres ADD INDEX idx_membres_profile_type (profile_type)',
    'SELECT 1'
);
PREPARE stmt_add_idx FROM @sql_add_idx;
EXECUTE stmt_add_idx;
DEALLOCATE PREPARE stmt_add_idx;
