<?php
/**
 * Module Étape 3 : CSLMDB Academy, Challenges & Agenda
 */

function cslmdb_assurer_schema_etape3($mysqli)
{
    static $deja_fait = false;
    if ($deja_fait || !($mysqli instanceof mysqli)) {
        return;
    }
    $deja_fait = true;

    $queries = [
        "CREATE TABLE IF NOT EXISTS formations (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS academy_inscriptions (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS challenges (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS challenge_soumissions (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS evenements (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS evenement_inscriptions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            evenement_id INT NOT NULL,
            membre_id INT NULL,
            nom_visiteur VARCHAR(160) NULL,
            email_visiteur VARCHAR(190) NULL,
            statut VARCHAR(30) NOT NULL DEFAULT 'inscrit',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_evt_membre (evenement_id, membre_id),
            KEY idx_evt_id (evenement_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    ];

    foreach ($queries as $sql) {
        try {
            $mysqli->query($sql);
        } catch (Throwable $e) {
            error_log('CSLMDB schema etape3: ' . $e->getMessage());
        }
    }
}

function cslmdb_academy_domaines()
{
    return [
        'programmation' => 'Programmation & Web',
        'ia' => 'Intelligence Artificielle',
        'cybersecurite' => 'Cybersécurité',
        'robotique' => 'Robotique & Électronique',
        'sciences_exp' => 'Sciences expérimentales (PC / SVT)',
        'sig' => 'Cartographie & SIG',
        'communication' => 'Communication scientifique',
        'entrepreneuriat' => 'Entrepreneuriat & Gestion de projet'
    ];
}

function cslmdb_academy_niveaux()
{
    return [
        'debutant' => 'Débutant',
        'intermediaire' => 'Intermédiaire',
        'avance' => 'Avancé'
    ];
}

function cslmdb_challenge_types()
{
    return [
        'quiz' => 'Quiz scientifique (QCM auto-corrigé)',
        'hackathon' => 'Mini-Hackathon',
        'olympiade' => 'Olympiade interne',
        'defi_hebdo' => 'Défi technique'
    ];
}

function cslmdb_evenement_types()
{
    return [
        'reunion' => ['label' => 'Réunion / Atelier club', 'color' => '#64ffda'],
        'formation' => ['label' => 'Session Academy', 'color' => '#38bdf8'],
        'competition' => ['label' => 'Compétition / Challenge', 'color' => '#fbbf24'],
        'jdas' => ['label' => 'JDAS / Journée Scientifique', 'color' => '#a78bfa'],
        'conference' => ['label' => 'Conférence / Webinaire', 'color' => '#34d399'],
        'sortie' => ['label' => 'Visite / Terrain', 'color' => '#fb7185'],
        'autre' => ['label' => 'Autre événement', 'color' => '#94a3b8']
    ];
}

/**
 * Parse un quiz saisi au format texte simple (lignes ou JSON)
 * Format texte supporté :
 * Q: Question ?
 * A) Option 1
 * B) Option 2
 * C) Option 3
 * D) Option 4
 * R: B
 */
function cslmdb_parser_quiz_questions($raw)
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $clean = [];
        foreach ($decoded as $item) {
            if (!is_array($item) || empty($item['question']) || empty($item['options']) || !is_array($item['options'])) {
                continue;
            }
            $clean[] = [
                'question' => trim((string)$item['question']),
                'options' => $item['options'],
                'bonne_reponse' => strtoupper(trim((string)($item['bonne_reponse'] ?? 'A')))
            ];
        }
        return $clean;
    }

    $blocks = preg_split('/\R{2,}/', $raw);
    $questions = [];
    foreach ($blocks as $block) {
        $lines = preg_split('/\R/', trim($block));
        $q = '';
        $opts = [];
        $rep = 'A';
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (preg_match('/^Q\s*:\s*(.+)$/i', $line, $m)) {
                $q = trim($m[1]);
            } elseif (preg_match('/^([A-D])[\)\.\:]\s*(.+)$/i', $line, $m)) {
                $opts[strtoupper($m[1])] = trim($m[2]);
            } elseif (preg_match('/^R\s*:\s*([A-D])/i', $line, $m)) {
                $rep = strtoupper($m[1]);
            }
        }
        if ($q !== '' && count($opts) >= 2) {
            $questions[] = [
                'question' => $q,
                'options' => $opts,
                'bonne_reponse' => isset($opts[$rep]) ? $rep : array_key_first($opts)
            ];
        }
    }
    return $questions;
}

function cslmdb_slug_etape3($mysqli, $table, $titre)
{
    $base = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $titre) ?: $titre), '-'));
    if ($base === '') $base = 'item';
    $base = substr($base, 0, 140);
    $slug = $base;
    $i = 1;
    while ($i < 50) {
        $st = $mysqli->prepare("SELECT id FROM `$table` WHERE slug = ? LIMIT 1");
        if (!$st) break;
        $st->bind_param('s', $slug);
        $st->execute();
        if ($st->get_result()->num_rows === 0) {
            $st->close();
            return $slug;
        }
        $st->close();
        $i++;
        $slug = $base . '-' . $i;
    }
    return $base . '-' . time();
}
