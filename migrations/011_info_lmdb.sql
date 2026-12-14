-- Migration 011 : Module Info-LMDB (Portail d'information du Lycée Maba Diakhou Ba)
-- Réversible via migrations/rollback/011_down.sql

CREATE TABLE IF NOT EXISTS info_lmdb_classes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nom VARCHAR(60) NOT NULL,
    niveau VARCHAR(40) NOT NULL DEFAULT 'Général',
    ordre_affichage INT NOT NULL DEFAULT 0,
    actif TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_ilmdb_classe_nom (nom),
    KEY idx_ilmdb_classe_niveau (niveau, actif)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS info_lmdb_clubs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nom VARCHAR(140) NOT NULL,
    slug VARCHAR(140) NOT NULL,
    description TEXT NULL,
    referent_nom VARCHAR(140) NULL,
    actif TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_ilmdb_club_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS info_lmdb_annonces (
    id INT AUTO_INCREMENT PRIMARY KEY,
    titre VARCHAR(220) NOT NULL,
    contenu TEXT NOT NULL,
    categorie ENUM('alerte','note_service','examen','emploi_temps','activite_club','orientation','autre') NOT NULL DEFAULT 'note_service',
    portee ENUM('lycee','niveau','classes') NOT NULL DEFAULT 'lycee',
    niveau_cible VARCHAR(40) NULL,
    classes_cibles TEXT NULL,
    club_id INT NULL,
    est_urgent TINYINT(1) NOT NULL DEFAULT 0,
    expire_at DATETIME NULL,
    piece_jointe VARCHAR(500) NULL,
    piece_jointe_nom VARCHAR(220) NULL,
    piece_jointe_taille INT NOT NULL DEFAULT 0,
    auteur_admin_id INT NULL,
    auteur_nom VARCHAR(160) NOT NULL DEFAULT 'Administration LMDB',
    auteur_role VARCHAR(80) NOT NULL DEFAULT 'Administration',
    statut ENUM('active','archivee') NOT NULL DEFAULT 'active',
    email_envoye_at DATETIME NULL,
    email_nb_destinataires INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_ilmdb_ann_statut (statut, est_urgent, expire_at),
    KEY idx_ilmdb_ann_cat (categorie, created_at),
    KEY idx_ilmdb_ann_club (club_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS info_lmdb_emplois (
    id INT AUTO_INCREMENT PRIMARY KEY,
    classe_id INT NULL,
    classe_nom VARCHAR(60) NOT NULL,
    titre VARCHAR(180) NOT NULL,
    fichier VARCHAR(500) NOT NULL,
    fichier_taille INT NOT NULL DEFAULT 0,
    publie_par_admin_id INT NULL,
    auteur_nom VARCHAR(160) NULL,
    actif TINYINT(1) NOT NULL DEFAULT 1,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_ilmdb_emp_classe (classe_nom, actif)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS info_lmdb_abonnes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(190) NOT NULL,
    classe_nom VARCHAR(60) NOT NULL,
    categories_pref VARCHAR(255) NOT NULL DEFAULT 'toutes',
    mode_envoi ENUM('admin_classe','auto_resume') NOT NULL DEFAULT 'admin_classe',
    statut ENUM('en_attente','confirme','desinscrit') NOT NULL DEFAULT 'en_attente',
    confirm_token VARCHAR(64) NOT NULL,
    unsub_token VARCHAR(64) NOT NULL,
    confirmed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_ilmdb_sub_email (email),
    KEY idx_ilmdb_sub_classe (classe_nom, statut),
    KEY idx_ilmdb_sub_tokens (confirm_token, unsub_token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
