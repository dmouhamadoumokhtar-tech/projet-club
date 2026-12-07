<?php
/**
 * Module Étape 5 : Présences QR sécurisées & Palmarès vérifié
 */

function cslmdb_assurer_schema_etape5($mysqli)
{
    static $deja_fait = false;
    if ($deja_fait || !($mysqli instanceof mysqli)) {
        return;
    }
    $deja_fait = true;

    $queries = [
        "CREATE TABLE IF NOT EXISTS seances_presence (
            id INT AUTO_INCREMENT PRIMARY KEY,
            titre VARCHAR(220) NOT NULL,
            type_activite VARCHAR(40) NOT NULL DEFAULT 'reunion',
            date_seance DATETIME NOT NULL,
            heure_fin DATETIME NULL,
            tolerance_retard_min INT NOT NULL DEFAULT 15,
            lieu VARCHAR(200) NOT NULL DEFAULT 'Lycée Maba Diakhou Ba',
            pointage_actif TINYINT(1) NOT NULL DEFAULT 1,
            cree_par INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_seance_date (date_seance, pointage_actif)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS presences (
            id INT AUTO_INCREMENT PRIMARY KEY,
            seance_id INT NOT NULL,
            membre_id INT NOT NULL,
            statut_presence VARCHAR(30) NOT NULL DEFAULT 'present',
            heure_pointage DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            methode VARCHAR(30) NOT NULL DEFAULT 'qr',
            justification TEXT NULL,
            pointe_par INT NULL,
            UNIQUE KEY uniq_seance_membre (seance_id, membre_id),
            KEY idx_presences_membre (membre_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS distinctions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            titre VARCHAR(220) NOT NULL,
            categorie VARCHAR(60) NOT NULL DEFAULT 'jdas',
            evenement_nom VARCHAR(200) NOT NULL,
            annee INT NOT NULL,
            niveau VARCHAR(60) NOT NULL DEFAULT 'etablissement',
            rang_ou_prix VARCHAR(120) NOT NULL,
            laureats_noms TEXT NULL,
            membre_id INT NULL,
            projet_id INT NULL,
            description TEXT NULL,
            preuve_url VARCHAR(500) NULL,
            est_verifie TINYINT(1) NOT NULL DEFAULT 1,
            cree_par INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_dist_annee (annee, categorie)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    ];

    foreach ($queries as $sql) {
        try {
            $mysqli->query($sql);
        } catch (Throwable $e) {
            error_log('CSLMDB schema etape5: ' . $e->getMessage());
        }
    }
}

function cslmdb_distinction_categories()
{
    return [
        'jdas' => 'JDAS (Journées des Activités Scientifiques)',
        'aastic' => 'AASTIC & Prix Scientifiques Régionaux',
        'concours_national' => 'Concours Nationaux (Olympiades, Miss Maths/Sciences...)',
        'hackathon' => 'Hackathons & Innovation',
        'olympiade' => 'Olympiades Inter-Établissements',
        'distinction_interne' => 'Distinction Interne CSLMDB'
    ];
}

function cslmdb_activite_types_presence()
{
    return [
        'reunion' => 'Réunion hebdomadaire',
        'formation' => 'Session Academy / Formation',
        'atelier' => 'Atelier Innovation Lab',
        'competition' => 'Compétition / Challenge',
        'jdas' => 'Événement JDAS',
        'autre' => 'Autre séance officielle'
    ];
}
