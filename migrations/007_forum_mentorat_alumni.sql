-- Migration 007 : Étape 4 — Forum Q&A, Mentorat bilatéral & Alumni enrichi
-- Non destructive (CREATE TABLE IF NOT EXISTS ; colonnes alumni ajoutées prudemment par etape4_communaute_mentorat.php)

CREATE TABLE IF NOT EXISTS forum_sujets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    membre_id INT NOT NULL,
    categorie VARCHAR(60) NOT NULL DEFAULT 'entraide',
    titre VARCHAR(220) NOT NULL,
    contenu TEXT NOT NULL,
    statut VARCHAR(30) NOT NULL DEFAULT 'ouvert',
    meilleure_reponse_id INT NULL,
    vues INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_forum_cat_statut (categorie, statut)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS forum_reponses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sujet_id INT NOT NULL,
    membre_id INT NOT NULL,
    contenu TEXT NOT NULL,
    est_meilleure TINYINT(1) NOT NULL DEFAULT 0,
    statut VARCHAR(30) NOT NULL DEFAULT 'publie',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rep_sujet (sujet_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS signalements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    signale_par_membre_id INT NOT NULL,
    cible_type VARCHAR(40) NOT NULL,
    cible_id INT NOT NULL,
    motif VARCHAR(120) NOT NULL,
    details TEXT NULL,
    statut VARCHAR(30) NOT NULL DEFAULT 'ouvert',
    traite_par INT NULL,
    decision_admin TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_sig_statut (statut)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mentorat_demandes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    mentore_membre_id INT NOT NULL,
    domaine VARCHAR(80) NOT NULL,
    titre VARCHAR(200) NOT NULL,
    objectif TEXT NOT NULL,
    disponibilites VARCHAR(180) NULL,
    mode_souhaite VARCHAR(40) NOT NULL DEFAULT 'club_lycee',
    statut VARCHAR(30) NOT NULL DEFAULT 'ouverte',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_md_statut (statut)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mentorat_propositions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    demande_id INT NOT NULL,
    mentor_membre_id INT NOT NULL,
    message TEXT NOT NULL,
    statut VARCHAR(30) NOT NULL DEFAULT 'proposee',
    accord_mentore_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_demande_mentor (demande_id, mentor_membre_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mentorat_seances (
    id INT AUTO_INCREMENT PRIMARY KEY,
    proposition_id INT NOT NULL,
    date_seance DATETIME NOT NULL,
    lieu_autorise VARCHAR(180) NOT NULL DEFAULT 'Salle scientifique Lycée Maba Diakhou Ba',
    resume_progression TEXT NOT NULL,
    prochaine_etape TEXT NULL,
    avis_mentore TINYINT NULL,
    commentaire_mentore TEXT NULL,
    cree_par INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ms_prop (proposition_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
