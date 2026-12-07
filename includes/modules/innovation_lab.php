<?php
/**
 * Module métier Étape 2 : Innovation Lab, Équipes & Défi des 12 problèmes du Sénégal.
 */

if (!function_exists('cslmdb_assurer_schema_etape2')) {
    function cslmdb_assurer_schema_etape2($mysqli) {
        static $verifie_e2 = false;
        if ($verifie_e2 || !$mysqli) {
            return;
        }
        $verifie_e2 = true;

        try {
            $colsP = [];
            if ($resP = $mysqli->query("SHOW COLUMNS FROM projets")) {
                while ($r = $resP->fetch_assoc()) {
                    $colsP[strtolower($r['Field'])] = true;
                }
            }
            $altersP = [
                'domaine'                 => "ALTER TABLE projets ADD COLUMN domaine VARCHAR(80) NOT NULL DEFAULT 'Programmation' AFTER titre",
                'problematique'           => "ALTER TABLE projets ADD COLUMN problematique TEXT DEFAULT NULL AFTER domaine",
                'objectifs'               => "ALTER TABLE projets ADD COLUMN objectifs TEXT DEFAULT NULL AFTER description",
                'statut_workflow'         => "ALTER TABLE projets ADD COLUMN statut_workflow VARCHAR(30) NOT NULL DEFAULT 'developpement' AFTER objectifs",
                'statut_validation'       => "ALTER TABLE projets ADD COLUMN statut_validation VARCHAR(20) NOT NULL DEFAULT 'valide' AFTER statut_workflow",
                'porteur_membre_id'       => "ALTER TABLE projets ADD COLUMN porteur_membre_id INT DEFAULT NULL AFTER statut_validation",
                'encadreur_nom'           => "ALTER TABLE projets ADD COLUMN encadreur_nom VARCHAR(120) DEFAULT NULL AFTER porteur_membre_id",
                'mentors_texte'           => "ALTER TABLE projets ADD COLUMN mentors_texte VARCHAR(255) DEFAULT NULL AFTER encadreur_nom",
                'technologies'            => "ALTER TABLE projets ADD COLUMN technologies VARCHAR(255) DEFAULT NULL AFTER mentors_texte",
                'competences_recherchees' => "ALTER TABLE projets ADD COLUMN competences_recherchees VARCHAR(255) DEFAULT NULL AFTER technologies",
                'recrute_collaborateurs'  => "ALTER TABLE projets ADD COLUMN recrute_collaborateurs TINYINT(1) NOT NULL DEFAULT 1 AFTER competences_recherchees",
                'image_couverture'        => "ALTER TABLE projets ADD COLUMN image_couverture VARCHAR(500) DEFAULT NULL AFTER recrute_collaborateurs",
                'document_url'            => "ALTER TABLE projets ADD COLUMN document_url VARCHAR(500) DEFAULT NULL AFTER image_couverture",
                'demo_url'                => "ALTER TABLE projets ADD COLUMN demo_url VARCHAR(500) DEFAULT NULL AFTER document_url",
                'resultats'               => "ALTER TABLE projets ADD COLUMN resultats TEXT DEFAULT NULL AFTER demo_url",
                'difficultes'             => "ALTER TABLE projets ADD COLUMN difficultes TEXT DEFAULT NULL AFTER resultats",
                'perspectives'            => "ALTER TABLE projets ADD COLUMN perspectives TEXT DEFAULT NULL AFTER difficultes",
                'calendrier_prevu'        => "ALTER TABLE projets ADD COLUMN calendrier_prevu VARCHAR(160) DEFAULT NULL AFTER perspectives",
                'defi_senegal_id'         => "ALTER TABLE projets ADD COLUMN defi_senegal_id INT DEFAULT NULL AFTER calendrier_prevu",
                'mis_en_avant'            => "ALTER TABLE projets ADD COLUMN mis_en_avant TINYINT(1) NOT NULL DEFAULT 0 AFTER defi_senegal_id",
                'preuve_test_verifiee'    => "ALTER TABLE projets ADD COLUMN preuve_test_verifiee TINYINT(1) NOT NULL DEFAULT 0 AFTER mis_en_avant",
            ];
            foreach ($altersP as $col => $sqlA) {
                if (!isset($colsP[$col])) {
                    try {
                        $mysqli->query($sqlA);
                    } catch (Throwable $e) {
                        error_log("CSLMDB etape2 projets.$col: " . $e->getMessage());
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB etape2 projets check: ' . $e->getMessage());
        }

        $ddls = [
            "CREATE TABLE IF NOT EXISTS projet_membres (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
            "CREATE TABLE IF NOT EXISTS projet_etapes (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
            "CREATE TABLE IF NOT EXISTS defis_senegal (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
            "CREATE TABLE IF NOT EXISTS defi_soumissions (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        ];

        foreach ($ddls as $sql) {
            try {
                $mysqli->query($sql);
            } catch (Throwable $e) {
                error_log('CSLMDB etape2 DDL error: ' . $e->getMessage());
            }
        }
    }
}

if (!function_exists('cslmdb_workflow_projet_labels')) {
    function cslmdb_workflow_projet_labels() {
        return [
            'idee_soumise'      => ['label' => 'Idée soumise',      'badge' => 'secondary',         'pct' => 12],
            'etude'             => ['label' => 'Étude',             'badge' => 'info text-dark',    'pct' => 24],
            'selection'         => ['label' => 'Sélection',         'badge' => 'primary',           'pct' => 36],
            'equipe_constituee' => ['label' => 'Équipe constituée', 'badge' => 'info text-dark',    'pct' => 48],
            'developpement'     => ['label' => 'Développement',     'badge' => 'warning text-dark', 'pct' => 62],
            'prototype'         => ['label' => 'Prototype',         'badge' => 'warning text-dark', 'pct' => 76],
            'test'              => ['label' => 'Test terrain',      'badge' => 'primary',           'pct' => 88],
            'termine'           => ['label' => 'Terminé',           'badge' => 'success',           'pct' => 100],
            'abandonne'         => ['label' => 'Abandonné',         'badge' => 'danger',            'pct' => 0],
        ];
    }
}

if (!function_exists('cslmdb_types_etape_projet')) {
    function cslmdb_types_etape_projet() {
        return [
            'etude'         => ['label' => 'Étude & Conception', 'icon' => 'fa-compass',   'badge' => 'info text-dark'],
            'prototype'     => ['label' => 'Prototype',          'icon' => 'fa-cogs',      'badge' => 'warning text-dark'],
            'test'          => ['label' => 'Test & Mesures',     'icon' => 'fa-vial',      'badge' => 'primary'],
            'document'      => ['label' => 'Document technique', 'icon' => 'fa-file-alt',  'badge' => 'secondary'],
            'demonstration' => ['label' => 'Démonstration',      'icon' => 'fa-play-circle','badge' => 'success'],
            'bilan'         => ['label' => 'Bilan & Résultats',  'icon' => 'fa-flag-checkered', 'badge' => 'success'],
        ];
    }
}

if (!function_exists('cslmdb_statuts_defi_labels')) {
    function cslmdb_statuts_defi_labels() {
        return [
            'ouvert'     => ['label' => 'Ouvert aux équipes', 'badge' => 'success'],
            'en_cours'   => ['label' => 'Prototypage en cours', 'badge' => 'warning text-dark'],
            'evaluation' => ['label' => 'En évaluation',      'badge' => 'info text-dark'],
            'cloture'    => ['label' => 'Clôturé',            'badge' => 'secondary'],
            'archive'    => ['label' => 'Archivé',            'badge' => 'dark'],
        ];
    }
}

if (!function_exists('cslmdb_statuts_soumission_defi_labels')) {
    function cslmdb_statuts_soumission_defi_labels() {
        return [
            'soumis'        => ['label' => 'Proposition soumise', 'badge' => 'secondary'],
            'retenu'        => ['label' => 'Retenu',              'badge' => 'info text-dark'],
            'prototype'     => ['label' => 'Prototype déposé',    'badge' => 'warning text-dark'],
            'teste_verifie' => ['label' => 'Test vérifié',        'badge' => 'success'],
            'finaliste'     => ['label' => 'Finaliste',           'badge' => 'primary'],
            'refuse'        => ['label' => 'Non retenu',          'badge' => 'danger'],
        ];
    }
}
