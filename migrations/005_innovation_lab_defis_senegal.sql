-- ============================================================================
-- Migration 005 : Étape 2 CSLMDB — Innovation Lab, Équipes & 12 Problèmes du Sénégal
-- Compatible MySQL 8 et TiDB Cloud — 100 % non destructif
-- ============================================================================

-- 1. Colonnes Innovation Lab sur `projets` (préserve tous les projets existants)
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'domaine');
SET @s := IF(@c = 0, "ALTER TABLE projets ADD COLUMN domaine VARCHAR(80) NOT NULL DEFAULT 'Programmation' AFTER titre", 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'problematique');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN problematique TEXT DEFAULT NULL AFTER domaine', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'objectifs');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN objectifs TEXT DEFAULT NULL AFTER description', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'statut_workflow');
SET @s := IF(@c = 0, "ALTER TABLE projets ADD COLUMN statut_workflow VARCHAR(30) NOT NULL DEFAULT 'developpement' AFTER objectifs", 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'statut_validation');
SET @s := IF(@c = 0, "ALTER TABLE projets ADD COLUMN statut_validation VARCHAR(20) NOT NULL DEFAULT 'valide' AFTER statut_workflow", 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'porteur_membre_id');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN porteur_membre_id INT DEFAULT NULL AFTER statut_validation', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'encadreur_nom');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN encadreur_nom VARCHAR(120) DEFAULT NULL AFTER porteur_membre_id', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'mentors_texte');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN mentors_texte VARCHAR(255) DEFAULT NULL AFTER encadreur_nom', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'technologies');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN technologies VARCHAR(255) DEFAULT NULL AFTER mentors_texte', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'competences_recherchees');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN competences_recherchees VARCHAR(255) DEFAULT NULL AFTER technologies', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'recrute_collaborateurs');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN recrute_collaborateurs TINYINT(1) NOT NULL DEFAULT 1 AFTER competences_recherchees', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'image_couverture');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN image_couverture VARCHAR(500) DEFAULT NULL AFTER recrute_collaborateurs', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'document_url');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN document_url VARCHAR(500) DEFAULT NULL AFTER image_couverture', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'demo_url');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN demo_url VARCHAR(500) DEFAULT NULL AFTER document_url', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'resultats');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN resultats TEXT DEFAULT NULL AFTER demo_url', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'difficultes');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN difficultes TEXT DEFAULT NULL AFTER resultats', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'perspectives');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN perspectives TEXT DEFAULT NULL AFTER difficultes', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'calendrier_prevu');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN calendrier_prevu VARCHAR(160) DEFAULT NULL AFTER perspectives', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'defi_senegal_id');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN defi_senegal_id INT DEFAULT NULL AFTER calendrier_prevu', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'mis_en_avant');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN mis_en_avant TINYINT(1) NOT NULL DEFAULT 0 AFTER defi_senegal_id', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projets' AND COLUMN_NAME = 'preuve_test_verifiee');
SET @s := IF(@c = 0, 'ALTER TABLE projets ADD COLUMN preuve_test_verifiee TINYINT(1) NOT NULL DEFAULT 0 AFTER mis_en_avant', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 2. Table `projet_membres` (équipes et candidatures)
CREATE TABLE IF NOT EXISTS projet_membres (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    projet_id INT NOT NULL,
    membre_id INT NOT NULL,
    role_equipe VARCHAR(80) NOT NULL DEFAULT 'Contributeur',
    motivation TEXT DEFAULT NULL,
    competences_apportees VARCHAR(255) DEFAULT NULL,
    statut ENUM('candidat','accepte','refuse') NOT NULL DEFAULT 'candidat',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_pm (projet_id, membre_id),
    KEY idx_pm_membre (membre_id, statut)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 3. Table `projet_etapes` (journal d'avancement, prototypes, tests et démos)
CREATE TABLE IF NOT EXISTS projet_etapes (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    projet_id INT NOT NULL,
    auteur_membre_id INT DEFAULT NULL,
    titre VARCHAR(160) NOT NULL,
    type_etape ENUM('etude','prototype','test','document','demonstration','bilan') NOT NULL DEFAULT 'etude',
    contenu TEXT NOT NULL,
    date_etape DATE NOT NULL,
    media_url VARCHAR(500) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pe_projet (projet_id, date_etape)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 4. Table `defis_senegal` (Défi des 12 problèmes du Sénégal)
CREATE TABLE IF NOT EXISTS defis_senegal (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    annee INT NOT NULL,
    numero_defi TINYINT NOT NULL DEFAULT 1,
    titre VARCHAR(180) NOT NULL,
    source_acteur VARCHAR(160) DEFAULT NULL,
    domaine VARCHAR(80) NOT NULL,
    contexte TEXT NOT NULL,
    description TEXT NOT NULL,
    criteres TEXT DEFAULT NULL,
    ressources_url VARCHAR(500) DEFAULT NULL,
    date_limite DATE DEFAULT NULL,
    statut ENUM('ouvert','en_cours','evaluation','cloture','archive') NOT NULL DEFAULT 'ouvert',
    bilan TEXT DEFAULT NULL,
    publie TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_defis_annee (annee, numero_defi)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 5. Table `defi_soumissions` (équipes, propositions, prototypes & preuves de test)
CREATE TABLE IF NOT EXISTS defi_soumissions (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    defi_id INT NOT NULL,
    projet_id INT DEFAULT NULL,
    nom_equipe VARCHAR(120) NOT NULL,
    porteur_membre_id INT NOT NULL,
    membres_equipe TEXT DEFAULT NULL,
    proposition TEXT NOT NULL,
    prototype_url VARCHAR(500) DEFAULT NULL,
    preuve_test_url VARCHAR(500) DEFAULT NULL,
    preuve_test_resume TEXT DEFAULT NULL,
    test_verifie_admin TINYINT(1) NOT NULL DEFAULT 0,
    statut ENUM('soumis','retenu','prototype','teste_verifie','finaliste','refuse') NOT NULL DEFAULT 'soumis',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ds_defi (defi_id, statut),
    KEY idx_ds_porteur (porteur_membre_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
