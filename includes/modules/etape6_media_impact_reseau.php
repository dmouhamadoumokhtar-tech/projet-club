<?php
/**
 * Module Étape 6 : CSLMDB Media, Bibliothèque scientifique, Impact & Réseau National
 */

function cslmdb_assurer_schema_etape6($mysqli)
{
    static $deja_fait = false;
    if ($deja_fait || !($mysqli instanceof mysqli)) {
        return;
    }
    $deja_fait = true;

    $queries = [
        "CREATE TABLE IF NOT EXISTS media_contenus (
            id INT AUTO_INCREMENT PRIMARY KEY,
            titre VARCHAR(220) NOT NULL,
            type_media VARCHAR(40) NOT NULL DEFAULT 'article',
            langue VARCHAR(20) NOT NULL DEFAULT 'fr',
            domaine VARCHAR(80) NOT NULL DEFAULT 'general',
            resume TEXT NULL,
            contenu LONGTEXT NULL,
            media_url VARCHAR(500) NULL,
            couverture VARCHAR(500) NULL,
            auteur_nom VARCHAR(160) NULL,
            est_publie TINYINT(1) NOT NULL DEFAULT 1,
            vues INT NOT NULL DEFAULT 0,
            cree_par INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_media_pub (est_publie, langue)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS bibliotheque_ressources (
            id INT AUTO_INCREMENT PRIMARY KEY,
            titre VARCHAR(220) NOT NULL,
            categorie VARCHAR(60) NOT NULL DEFAULT 'cours',
            domaine VARCHAR(80) NOT NULL DEFAULT 'sciences',
            niveau VARCHAR(40) NOT NULL DEFAULT 'tous',
            description TEXT NULL,
            fichier VARCHAR(500) NULL,
            lien_externe VARCHAR(500) NULL,
            droits_diffusion VARCHAR(120) NOT NULL DEFAULT 'Usage éducatif autorisé (CSLMDB)',
            diffusion_autorisee TINYINT(1) NOT NULL DEFAULT 1,
            nb_telechargements INT NOT NULL DEFAULT 0,
            est_publie TINYINT(1) NOT NULL DEFAULT 1,
            cree_par INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_biblio_pub (est_publie, categorie)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS clubs_partenaires (
            id INT AUTO_INCREMENT PRIMARY KEY,
            nom_club VARCHAR(200) NOT NULL,
            etablissement VARCHAR(200) NOT NULL,
            region VARCHAR(100) NOT NULL,
            commune VARCHAR(120) NULL,
            type_structure VARCHAR(60) NOT NULL DEFAULT 'club_lycee',
            domaine_principal VARCHAR(120) NULL,
            description TEXT NULL,
            referent_nom VARCHAR(160) NULL,
            contact_email VARCHAR(190) NULL,
            site_web VARCHAR(500) NULL,
            logo VARCHAR(500) NULL,
            statut_validation VARCHAR(30) NOT NULL DEFAULT 'en_attente',
            est_reseau_jeunes TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_clubs_val (statut_validation, region)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS partenariats_demandes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            organisation VARCHAR(200) NOT NULL,
            type_partenaire VARCHAR(60) NOT NULL DEFAULT 'institution',
            nom_contact VARCHAR(160) NOT NULL,
            email_contact VARCHAR(190) NOT NULL,
            telephone_contact VARCHAR(40) NULL,
            objet VARCHAR(220) NOT NULL,
            message TEXT NOT NULL,
            statut VARCHAR(30) NOT NULL DEFAULT 'nouvelle',
            traite_par INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_part_statut (statut)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    ];

    foreach ($queries as $sql) {
        try {
            $mysqli->query($sql);
        } catch (Throwable $e) {
            error_log('CSLMDB schema etape6: ' . $e->getMessage());
        }
    }
}

function cslmdb_regions_senegal()
{
    return [
        'Kaolack', 'Dakar', 'Thiès', 'Diourbel', 'Fatick', 'Kaffrine',
        'Louga', 'Saint-Louis', 'Matam', 'Tambacounda', 'Kédougou',
        'Kolda', 'Sédhiou', 'Ziguinchor'
    ];
}

function cslmdb_media_types()
{
    return [
        'article' => 'Article de vulgarisation',
        'video' => 'Vidéo / Démonstration',
        'podcast' => 'Audio / Podcast scientifique',
        'interview' => 'Portrait / Interview',
        'fiche_science' => 'Science expliquée simplement'
    ];
}

function cslmdb_biblio_categories()
{
    return [
        'cours' => 'Support de cours & Tutoriel',
        'fiche_tp' => 'Fiche TP / Expérience',
        'guide_methodo' => 'Guide méthodologique scientifique',
        'rapport_annuel' => 'Rapport annuel du CSLMDB',
        'document_jdas' => 'Actes & Dossier JDAS',
        'ebook_libre' => 'Ouvrage / Manuel libre'
    ];
}
