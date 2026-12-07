<?php
/**
 * Module Étape 4 : Communauté (Forum Q&A), Mentorat bilatéral & Alumni enrichi
 */

function cslmdb_assurer_schema_etape4($mysqli)
{
    static $deja_fait = false;
    if ($deja_fait || !($mysqli instanceof mysqli)) {
        return;
    }
    $deja_fait = true;

    $queries = [
        "CREATE TABLE IF NOT EXISTS forum_sujets (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS forum_reponses (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sujet_id INT NOT NULL,
            membre_id INT NOT NULL,
            contenu TEXT NOT NULL,
            est_meilleure TINYINT(1) NOT NULL DEFAULT 0,
            statut VARCHAR(30) NOT NULL DEFAULT 'publie',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_rep_sujet (sujet_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS signalements (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS mentorat_demandes (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS mentorat_propositions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            demande_id INT NOT NULL,
            mentor_membre_id INT NOT NULL,
            message TEXT NOT NULL,
            statut VARCHAR(30) NOT NULL DEFAULT 'proposee',
            accord_mentore_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_demande_mentor (demande_id, mentor_membre_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS mentorat_seances (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    ];

    foreach ($queries as $sql) {
        try {
            $mysqli->query($sql);
        } catch (Throwable $e) {
            error_log('CSLMDB schema etape4: ' . $e->getMessage());
        }
    }

    // Ajout prudent des colonnes sur alumni_profiles (compatible MySQL 8 & TiDB Cloud)
    $cols = [];
    try {
        $rc = $mysqli->query("SHOW COLUMNS FROM alumni_profiles");
        if ($rc) {
            while ($c = $rc->fetch_assoc()) {
                $cols[$c['Field']] = true;
            }
        }
        $alters = [
            'competences' => "ALTER TABLE alumni_profiles ADD COLUMN competences TEXT NULL",
            'disponible_mentorat' => "ALTER TABLE alumni_profiles ADD COLUMN disponible_mentorat TINYINT(1) NOT NULL DEFAULT 0",
            'disponible_interventions' => "ALTER TABLE alumni_profiles ADD COLUMN disponible_interventions TINYINT(1) NOT NULL DEFAULT 0"
        ];
        foreach ($alters as $col => $sql) {
            if (!isset($cols[$col])) {
                $mysqli->query($sql);
            }
        }
    } catch (Throwable $e) {
        error_log('CSLMDB alumni alter etape4: ' . $e->getMessage());
    }
}

function cslmdb_forum_categories()
{
    return [
        'entraide' => 'Entraide scientifique générale',
        'ia_dev' => 'Programmation, IA & Algorithmes',
        'sciences_exp' => 'Mathématiques, Physique, Chimie & SVT',
        'robotique_sig' => 'Robotique, Électronique & SIG',
        'projets' => 'Projets Innovation Lab & Défis Sénégal',
        'orientation' => 'Orientation & Études scientifiques'
    ];
}

function cslmdb_mentorat_lieux_autorises()
{
    return [
        'Salle scientifique Lycée Maba Diakhou Ba',
        'CDI / Bibliothèque du Lycée Maba Diakhou Ba',
        'Atelier CSLMDB supervisé (avec encadreur)',
        'Visio officielle encadrée CSLMDB'
    ];
}

/**
 * Un membre peut proposer du mentorat s'il possède au moins une compétence validée avec peut_mentorer=1
 * OU s'il est professeur / alumni validé.
 */
function cslmdb_membre_est_mentor_verifie($mysqli, $membre_id)
{
    if ($membre_id <= 0) return false;
    try {
        $st = $mysqli->prepare("SELECT 1 FROM membre_competences WHERE membre_id = ? AND statut_validation = 'valide' AND peut_mentorer = 1 LIMIT 1");
        if ($st) {
            $st->bind_param('i', $membre_id);
            $st->execute();
            $ok = $st->get_result()->num_rows > 0;
            $st->close();
            if ($ok) return true;
        }
        $st2 = $mysqli->prepare("SELECT profile_type, est_alumni FROM membres WHERE id = ? AND statut = 'valide' LIMIT 1");
        if ($st2) {
            $st2->bind_param('i', $membre_id);
            $st2->execute();
            $r = $st2->get_result()->fetch_assoc();
            $st2->close();
            if ($r && (strtolower((string)($r['profile_type'] ?? '')) === 'professeur' || !empty($r['est_alumni']))) {
                return true;
            }
        }
        $st3 = $mysqli->prepare("SELECT 1 FROM alumni_profiles WHERE membre_id = ? AND statut = 'valide' AND disponible_mentorat = 1 LIMIT 1");
        if ($st3) {
            $st3->bind_param('i', $membre_id);
            $st3->execute();
            $ok3 = $st3->get_result()->num_rows > 0;
            $st3->close();
            if ($ok3) return true;
        }
    } catch (Throwable $e) {
        return false;
    }
    return false;
}
