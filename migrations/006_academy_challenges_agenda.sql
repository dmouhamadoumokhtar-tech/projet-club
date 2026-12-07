-- Migration 006 : Étape 3 — CSLMDB Academy, Challenges & Agenda
-- Non destructive (CREATE TABLE IF NOT EXISTS uniquement)

CREATE TABLE IF NOT EXISTS formations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    titre VARCHAR(220) NOT NULL,
    slug VARCHAR(190) NOT NULL UNIQUE,
    domaine VARCHAR(80) NOT NULL DEFAULT 'programmation',
    niveau VARCHAR(30) NOT NULL DEFAULT 'debutant',
    description TEXT NULL,
    objectifs TEXT NULL,
    programme TEXT NULL,
    formateur_nom VARCHAR(160) NULL,
    duree VARCHAR(80) NULL,
    lieu VARCHAR(160) NULL,
    date_debut DATETIME NULL,
    date_fin DATETIME NULL,
    ressource_url VARCHAR(500) NULL,
    ressource_fichier VARCHAR(255) NULL,
    quiz_json LONGTEXT NULL,
    places_max INT NOT NULL DEFAULT 0,
    statut VARCHAR(30) NOT NULL DEFAULT 'ouverte',
    cree_par INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_formations_statut (statut),
    KEY idx_formations_domaine (domaine)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS academy_inscriptions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    formation_id INT NOT NULL,
    membre_id INT NOT NULL,
    statut VARCHAR(30) NOT NULL DEFAULT 'inscrit',
    progression_pct TINYINT UNSIGNED NOT NULL DEFAULT 0,
    quiz_score INT NULL,
    quiz_total INT NULL,
    attestation_code VARCHAR(80) NULL,
    date_inscription TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    date_completion DATETIME NULL,
    UNIQUE KEY uniq_formation_membre (formation_id, membre_id),
    KEY idx_academy_membre (membre_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS challenges (
    id INT AUTO_INCREMENT PRIMARY KEY,
    titre VARCHAR(220) NOT NULL,
    slug VARCHAR(190) NOT NULL UNIQUE,
    type_challenge VARCHAR(40) NOT NULL DEFAULT 'quiz',
    domaine VARCHAR(80) NOT NULL DEFAULT 'sciences',
    description TEXT NULL,
    reglement TEXT NULL,
    questions_json LONGTEXT NULL,
    points_max INT NOT NULL DEFAULT 10,
    badge_recompense VARCHAR(120) NULL,
    date_debut DATETIME NULL,
    date_fin DATETIME NULL,
    statut VARCHAR(30) NOT NULL DEFAULT 'ouvert',
    cree_par INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_challenges_statut (statut)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS challenge_soumissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    challenge_id INT NOT NULL,
    membre_id INT NOT NULL,
    reponses_json LONGTEXT NULL,
    reponse_texte TEXT NULL,
    lien_prototype VARCHAR(500) NULL,
    score_obtenu INT NULL,
    score_max INT NOT NULL DEFAULT 0,
    statut VARCHAR(30) NOT NULL DEFAULT 'soumis',
    commentaire_jury TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_challenge_membre (challenge_id, membre_id),
    KEY idx_challenge_score (challenge_id, score_obtenu)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS evenements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    titre VARCHAR(220) NOT NULL,
    slug VARCHAR(190) NOT NULL UNIQUE,
    type_evenement VARCHAR(40) NOT NULL DEFAULT 'reunion',
    description TEXT NULL,
    date_debut DATETIME NOT NULL,
    date_fin DATETIME NULL,
    lieu VARCHAR(200) NOT NULL DEFAULT 'Lycée Maba Diakhou Ba — Nioro du Rip',
    est_en_ligne TINYINT(1) NOT NULL DEFAULT 0,
    lien_visio VARCHAR(500) NULL,
    capacite_max INT NOT NULL DEFAULT 0,
    ouvert_public TINYINT(1) NOT NULL DEFAULT 1,
    statut VARCHAR(30) NOT NULL DEFAULT 'planifie',
    cree_par INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_evt_dates (date_debut, statut)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS evenement_inscriptions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    evenement_id INT NOT NULL,
    membre_id INT NULL,
    nom_visiteur VARCHAR(160) NULL,
    email_visiteur VARCHAR(190) NULL,
    statut VARCHAR(30) NOT NULL DEFAULT 'inscrit',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_evt_membre (evenement_id, membre_id),
    KEY idx_evt_id (evenement_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
