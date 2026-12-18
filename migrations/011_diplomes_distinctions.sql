-- Migration 011 : Système de distinctions et d'attestations des Alumni du CSLMDB

CREATE TABLE IF NOT EXISTS alumni_distinctions (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    alumni_id INT NOT NULL,
    type_diplome ENUM('participation','merite','honneur','haute_distinction','membre_honneur') NOT NULL,
    reference_numero VARCHAR(40) NOT NULL,
    jeton_acces VARCHAR(64) NOT NULL,
    genere TINYINT(1) NOT NULL DEFAULT 0,
    date_attribution DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    date_generation DATETIME DEFAULT NULL,
    date_delivrance DATE NOT NULL,
    periode_ou_promo VARCHAR(120) NOT NULL,
    motif_personnalise TEXT DEFAULT NULL,
    signataire_nom VARCHAR(140) NOT NULL DEFAULT 'Le Président du CSLMDB',
    signataire_fonction VARCHAR(140) NOT NULL DEFAULT 'Club Scientifique du Lycée Maba Diakhou Ba',
    admin_id INT DEFAULT NULL,
    admin_nom VARCHAR(140) DEFAULT NULL,
    mail_envoye_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_alumni_type (alumni_id, type_diplome),
    UNIQUE KEY uniq_ref_numero (reference_numero),
    UNIQUE KEY uniq_jeton_acces (jeton_acces),
    KEY idx_dist_alumni (alumni_id),
    KEY idx_dist_type (type_diplome),
    KEY idx_dist_genere (genere)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS alumni_distinctions_historique (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    alumni_id INT NOT NULL,
    type_diplome VARCHAR(32) NOT NULL,
    action VARCHAR(50) NOT NULL,
    admin_id INT DEFAULT NULL,
    admin_nom VARCHAR(140) DEFAULT NULL,
    details TEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_hist_alumni (alumni_id),
    KEY idx_hist_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
