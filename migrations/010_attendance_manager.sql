-- Migration 010 : CSLMDB Attendance Manager (Gestion déléguée des présences par agents de pointage)
-- Non destructive : CREATE TABLE IF NOT EXISTS ; colonnes supplémentaires gérées de façon idempotente par attendance_manager.php

CREATE TABLE IF NOT EXISTS reunion_agents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    seance_id INT NOT NULL,
    membre_id INT NOT NULL,
    statut VARCHAR(20) NOT NULL DEFAULT 'actif',
    designe_par_admin_id INT NULL,
    date_designation DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoque_at DATETIME NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_reunion_agent (seance_id, membre_id),
    KEY idx_agent_membre_statut (membre_id, statut),
    KEY idx_agent_seance_statut (seance_id, statut)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS presences_scans_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    seance_id INT NOT NULL,
    membre_id INT NULL,
    agent_membre_id INT NULL,
    admin_id INT NULL,
    code_hash VARCHAR(64) NULL,
    resultat VARCHAR(40) NOT NULL,
    message VARCHAR(255) NOT NULL,
    client_scan_uuid VARCHAR(64) NULL,
    source_scan VARCHAR(30) NOT NULL DEFAULT 'online',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_psl_seance_date (seance_id, created_at),
    KEY idx_psl_agent (seance_id, agent_membre_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
