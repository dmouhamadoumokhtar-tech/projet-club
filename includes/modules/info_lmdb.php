<?php
/**
 * Module Info-LMDB — Portail d'information scolaire du Lycée Maba Diakhou Ba
 * Porté par le Laboratoire Numérique du CSLMDB.
 */

if (!function_exists('cslmdb_assurer_schema_info_lmdb')) {
    /**
     * Crée de façon non destructive les tables et données initiales du module Info-LMDB.
     */
    function cslmdb_assurer_schema_info_lmdb($mysqli) {
        static $verifie = false;
        if ($verifie || !($mysqli instanceof mysqli)) {
            return;
        }
        $verifie = true;

        $ddls = [
            "CREATE TABLE IF NOT EXISTS info_lmdb_classes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                nom VARCHAR(60) NOT NULL,
                niveau VARCHAR(40) NOT NULL DEFAULT 'Général',
                ordre_affichage INT NOT NULL DEFAULT 0,
                actif TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_ilmdb_classe_nom (nom),
                KEY idx_ilmdb_classe_niveau (niveau, actif)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS info_lmdb_clubs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                nom VARCHAR(140) NOT NULL,
                slug VARCHAR(140) NOT NULL,
                description TEXT NULL,
                referent_nom VARCHAR(140) NULL,
                actif TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_ilmdb_club_slug (slug)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS info_lmdb_annonces (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS info_lmdb_emplois (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS info_lmdb_abonnes (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];

        foreach ($ddls as $sql) {
            try {
                $mysqli->query($sql);
            } catch (Throwable $e) {
                error_log('CSLMDB info_lmdb DDL error: ' . $e->getMessage());
            }
        }

        // Colonne facultative club_info_lmdb_id sur admins pour cloisonner un responsable de club
        try {
            $resCol = $mysqli->query("SHOW COLUMNS FROM admins LIKE 'club_info_lmdb_id'");
            if ($resCol && $resCol->num_rows === 0) {
                $mysqli->query("ALTER TABLE admins ADD COLUMN club_info_lmdb_id INT DEFAULT NULL AFTER membre_id");
            }
        } catch (Throwable $e) {
            error_log('CSLMDB info_lmdb admins.club_info_lmdb_id: ' . $e->getMessage());
        }

        // Seed des classes normalisées du LMDB (sans écraser l'existant)
        try {
            $cntC = (int) ($mysqli->query("SELECT COUNT(*) FROM info_lmdb_classes")->fetch_row()[0] ?? 0);
            if ($cntC === 0) {
                $classesSeed = [
                    ['2nde S', 'Seconde', 10],
                    ['2nde S1', 'Seconde', 11],
                    ['2nde S2', 'Seconde', 12],
                    ['2nde L', 'Seconde', 13],
                    ['2nde L1', 'Seconde', 14],
                    ['2nde L2', 'Seconde', 15],
                    ['1ère S1', 'Première', 20],
                    ['1ère S2', 'Première', 21],
                    ["1ère L'", 'Première', 22],
                    ['1ère L1', 'Première', 23],
                    ['1ère L2', 'Première', 24],
                    ['TS1', 'Terminale', 30],
                    ['TS2', 'Terminale', 31],
                    ["TL'", 'Terminale', 32],
                    ['TL1', 'Terminale', 33],
                    ['TL2', 'Terminale', 34],
                ];
                $st = $mysqli->prepare("INSERT IGNORE INTO info_lmdb_classes (nom, niveau, ordre_affichage, actif) VALUES (?, ?, ?, 1)");
                if ($st) {
                    foreach ($classesSeed as $cs) {
                        $st->bind_param('ssi', $cs[0], $cs[1], $cs[2]);
                        $st->execute();
                    }
                    $st->close();
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB info_lmdb seed classes: ' . $e->getMessage());
        }

        // Seed des clubs du lycée
        try {
            $cntCl = (int) ($mysqli->query("SELECT COUNT(*) FROM info_lmdb_clubs")->fetch_row()[0] ?? 0);
            if ($cntCl === 0) {
                $clubsSeed = [
                    ['Club Scientifique (CSLMDB)', 'club-scientifique-cslmdb', 'Club Scientifique et Laboratoire Numérique du Lycée Maba Diakhou Ba.'],
                    ['Gouvernement Scolaire', 'gouvernement-scolaire', 'Représentation et vie scolaire des élèves du LMDB.'],
                    ['Club Littéraire & Philosophie', 'club-litteraire', 'Débats, lecture, éloquence et culture générale.'],
                    ['Club Anglais (English Club)', 'club-anglais', 'Pratique de l\'anglais, théâtre et compétitions oratoires.'],
                    ['Club Environnement & Citoyenneté', 'club-environnement', 'Reboisement, cadre de vie et développement durable.'],
                ];
                $stCl = $mysqli->prepare("INSERT IGNORE INTO info_lmdb_clubs (nom, slug, description, actif) VALUES (?, ?, ?, 1)");
                if ($stCl) {
                    foreach ($clubsSeed as $cl) {
                        $stCl->bind_param('sss', $cl[0], $cl[1], $cl[2]);
                        $stCl->execute();
                    }
                    $stCl->close();
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB info_lmdb seed clubs: ' . $e->getMessage());
        }
    }
}

if (!function_exists('cslmdb_info_lmdb_categories')) {
    function cslmdb_info_lmdb_categories() {
        return [
            'alerte'        => ['label' => 'Alerte urgente',    'badge' => 'danger',           'icon' => 'fa-exclamation-triangle'],
            'note_service'  => ['label' => 'Note de service',   'badge' => 'info text-dark',   'icon' => 'fa-bullhorn'],
            'examen'        => ['label' => 'Devoirs & Examens', 'badge' => 'warning text-dark','icon' => 'fa-file-signature'],
            'emploi_temps'  => ['label' => 'Emploi du temps',   'badge' => 'primary',          'icon' => 'fa-calendar-week'],
            'activite_club' => ['label' => 'Activité de club',  'badge' => 'success',          'icon' => 'fa-users'],
            'orientation'   => ['label' => 'Orientation / Bac', 'badge' => 'secondary',        'icon' => 'fa-compass'],
            'autre'         => ['label' => 'Information',       'badge' => 'dark',             'icon' => 'fa-info-circle'],
        ];
    }
}

if (!function_exists('cslmdb_info_lmdb_niveaux')) {
    function cslmdb_info_lmdb_niveaux() {
        return ['Seconde', 'Première', 'Terminale', 'Général'];
    }
}

if (!function_exists('cslmdb_info_lmdb_formater_taille')) {
    function cslmdb_info_lmdb_formater_taille($bytes) {
        $bytes = (int) $bytes;
        if ($bytes <= 0) {
            return '';
        }
        if ($bytes < 1024) {
            return $bytes . ' o';
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024) . ' Ko';
        }
        return str_replace('.', ',', number_format($bytes / (1024 * 1024), 2)) . ' Mo';
    }
}

if (!function_exists('cslmdb_info_lmdb_expiration_defaut')) {
    /**
     * Retourne par défaut 18h00 aujourd'hui (heure de Dakar), ou demain 18h00 si 18h00 est déjà passé.
     */
    function cslmdb_info_lmdb_expiration_defaut($htmlInputFormat = true) {
        try {
            $tz = new DateTimeZone('Africa/Dakar');
            $now = new DateTimeImmutable('now', $tz);
            $today18 = new DateTimeImmutable($now->format('Y-m-d') . ' 18:00:00', $tz);
            $target = ($now < $today18) ? $today18 : $today18->modify('+1 day');
            return $target->format($htmlInputFormat ? 'Y-m-d\TH:i' : 'Y-m-d H:i:s');
        } catch (Throwable $e) {
            return date($htmlInputFormat ? 'Y-m-d\TH:i' : 'Y-m-d H:i:s', strtotime('+6 hours'));
        }
    }
}

if (!function_exists('cslmdb_info_lmdb_upload_pj')) {
    /**
     * Valide et enregistre une pièce jointe PDF ou image (objectif 500 Ko, maximum 2 Mo).
     */
    function cslmdb_info_lmdb_upload_pj($file, $dossier = 'info_lmdb') {
        if (empty($file) || !isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            return ['ok' => true, 'fichier' => null, 'nom' => null, 'taille' => 0, 'erreur' => null];
        }
        if ((int) $file['error'] !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'fichier' => null, 'nom' => null, 'taille' => 0, 'erreur' => "Erreur lors du téléversement du fichier (code " . (int) $file['error'] . ")."];
        }
        $taille = (int) ($file['size'] ?? 0);
        $maxBytes = 2 * 1024 * 1024;
        if ($taille <= 0 || $taille > $maxBytes) {
            return ['ok' => false, 'fichier' => null, 'nom' => null, 'taille' => $taille, 'erreur' => "La pièce jointe ne doit pas dépasser 2 Mo (objectif recommandé : 500 Ko)."];
        }

        $tmp = $file['tmp_name'] ?? '';
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return ['ok' => false, 'fichier' => null, 'nom' => null, 'taille' => 0, 'erreur' => "Fichier temporaire invalide."];
        }

        $mimes = [
            'application/pdf' => 'pdf',
            'image/jpeg'      => 'jpg',
            'image/png'       => 'png',
            'image/webp'      => 'webp',
        ];
        $mime = detecter_mime_securise($tmp, array_keys($mimes));
        if ($mime === null || !isset($mimes[$mime])) {
            return ['ok' => false, 'fichier' => null, 'nom' => null, 'taille' => 0, 'erreur' => "Format refusé : seuls les fichiers PDF, JPG, PNG ou WEBP sont acceptés."];
        }

        $dossierClean = preg_replace('/[^a-z0-9_-]/i', '', (string) $dossier) ?: 'info_lmdb';
        $ext = $mimes[$mime];
        $nomFichier = 'ilmdb_' . date('Ymd_His') . '_' . bin2hex(random_bytes(5)) . '.' . $ext;
        $racine = realpath(__DIR__ . '/..');
        $baseDir = ($racine ? dirname($racine) : __DIR__ . '/../..') . '/uploads/' . $dossierClean;
        if (!blob_actif() && !is_dir($baseDir)) {
            @mkdir($baseDir, 0755, true);
        }
        $dest = $baseDir . '/' . $nomFichier;

        if (!stocker_upload($tmp, $dest, $nomFichier, array_keys($mimes))) {
            return ['ok' => false, 'fichier' => null, 'nom' => null, 'taille' => 0, 'erreur' => "Impossible d'enregistrer le fichier sur le serveur."];
        }

        $nomOriginal = substr(basename((string) ($file['name'] ?? $nomFichier)), 0, 200);
        return [
            'ok'      => true,
            'fichier' => $nomFichier,
            'nom'     => $nomOriginal,
            'taille'  => $taille,
            'erreur'  => null,
        ];
    }
}

if (!function_exists('cslmdb_info_lmdb_classes_actives')) {
    function cslmdb_info_lmdb_classes_actives($mysqli) {
        if (!($mysqli instanceof mysqli)) {
            return [];
        }
        try {
            $res = $mysqli->query("SELECT id, nom, niveau FROM info_lmdb_classes WHERE actif = 1 ORDER BY ordre_affichage ASC, nom ASC");
            return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('cslmdb_info_lmdb_clubs_actifs')) {
    function cslmdb_info_lmdb_clubs_actifs($mysqli) {
        if (!($mysqli instanceof mysqli)) {
            return [];
        }
        try {
            $res = $mysqli->query("SELECT id, nom, slug, description, referent_nom FROM info_lmdb_clubs WHERE actif = 1 ORDER BY nom ASC");
            return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('cslmdb_info_lmdb_compter_abonnes_cibles')) {
    /**
     * Retourne uniquement le nombre d'abonnés confirmés ciblés (aucune donnée personnelle exposée).
     */
    function cslmdb_info_lmdb_compter_abonnes_cibles($mysqli, array $classes = [], $toutes = false) {
        if (!($mysqli instanceof mysqli)) {
            return 0;
        }
        try {
            if ($toutes) {
                return (int) ($mysqli->query("SELECT COUNT(*) FROM info_lmdb_abonnes WHERE statut = 'confirme'")->fetch_row()[0] ?? 0);
            }
            $classesClean = array_values(array_unique(array_filter(array_map('trim', $classes), function ($c) {
                return $c !== '';
            })));
            if (empty($classesClean)) {
                return 0;
            }
            $placeholders = implode(',', array_fill(0, count($classesClean), '?'));
            $types = str_repeat('s', count($classesClean));
            $st = $mysqli->prepare("SELECT COUNT(*) FROM info_lmdb_abonnes WHERE statut = 'confirme' AND classe_nom IN ($placeholders)");
            if (!$st) {
                return 0;
            }
            $st->bind_param($types, ...$classesClean);
            $st->execute();
            $cnt = (int) ($st->get_result()->fetch_row()[0] ?? 0);
            $st->close();
            return $cnt;
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('cslmdb_info_lmdb_envoyer_confirmation_abonne')) {
    function cslmdb_info_lmdb_envoyer_confirmation_abonne($email, $classe_nom, $confirm_token) {
        $email = trim((string) $email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => 'Adresse e-mail invalide.'];
        }
        try {
            require_once __DIR__ . '/../config_mail.php';
            require_once __DIR__ . '/../SMTPMailer.php';
            $baseUrl = function_exists('cslmdb_base_url') ? cslmdb_base_url() : 'https://cslmdb.vercel.app';
            $confirmUrl = rtrim($baseUrl, '/') . '/info-lmdb.php?confirm_token=' . urlencode((string) $confirm_token);
            $safeClasse = htmlspecialchars((string) $classe_nom, ENT_QUOTES, 'UTF-8');
            $safeUrl = htmlspecialchars($confirmUrl, ENT_QUOTES, 'UTF-8');

            $subject = 'Confirmez votre inscription à Info-LMDB';
            $html = "<!DOCTYPE html><html lang='fr'><head><meta charset='UTF-8'></head>"
                . "<body style='font-family:Arial,sans-serif;background:#f1f5f9;padding:24px;color:#1e293b;'>"
                . "<div style='max-width:560px;margin:0 auto;background:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #cbd5e1;'>"
                . "<div style='background:#0a192f;color:#ffffff;padding:18px 24px;border-bottom:3px solid #64ffda;'>"
                . "<div style='font-size:12px;color:#64ffda;font-weight:700;'>INFO-LMDB • LYCÉE MABA DIAKHOU BA</div>"
                . "<h2 style='margin:6px 0 0;font-size:18px;'>Confirmation d'inscription</h2></div>"
                . "<div style='padding:22px 24px;line-height:1.6;'>"
                . "<p>Bonjour,</p>"
                . "<p>Vous avez demandé à recevoir les annonces de la classe <strong>{$safeClasse}</strong> sur le portail <strong>Info-LMDB</strong>.</p>"
                . "<p style='text-align:center;margin:22px 0;'><a href='{$safeUrl}' style='background:#0d6efd;color:#ffffff;text-decoration:none;padding:11px 22px;border-radius:6px;font-weight:700;display:inline-block;'>Confirmer mon inscription</a></p>"
                . "<p style='font-size:13px;color:#64748b;'>Si vous n'êtes pas à l'origine de cette demande, ignorez simplement ce message.</p>"
                . "</div></div></body></html>";

            $mailer = new SMTPMailer(SMTP_USER, SMTP_PASS);
            $ok = $mailer->send($email, $subject, $html, [
                'From'     => SMTP_FROM . ' <' . SMTP_USER . '>',
                'Reply-To' => CLUB_CONTACT_EMAIL,
            ]);
            return ['ok' => $ok, 'error' => $ok ? '' : ($mailer->getLastError() ?: 'Échec SMTP')];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}

if (!function_exists('cslmdb_info_lmdb_diffuser_annonce_email')) {
    /**
     * Envoie une annonce Info-LMDB par e-mail aux abonnés confirmés ciblés,
     * avec lien individuel de désinscription.
     */
    function cslmdb_info_lmdb_diffuser_annonce_email($mysqli, array $annonce, array $classes_cibles = [], $toutes = false) {
        if (!($mysqli instanceof mysqli)) {
            return ['sent' => 0, 'failed' => 0, 'error' => 'Base indisponible.'];
        }
        try {
            if ($toutes) {
                $res = $mysqli->query("SELECT id, email, classe_nom, unsub_token FROM info_lmdb_abonnes WHERE statut = 'confirme'");
                $subs = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
            } else {
                $classesClean = array_values(array_unique(array_filter(array_map('trim', $classes_cibles), function ($c) {
                    return $c !== '';
                })));
                if (empty($classesClean)) {
                    return ['sent' => 0, 'failed' => 0, 'error' => 'Aucune classe sélectionnée.'];
                }
                $placeholders = implode(',', array_fill(0, count($classesClean), '?'));
                $types = str_repeat('s', count($classesClean));
                $st = $mysqli->prepare("SELECT id, email, classe_nom, unsub_token FROM info_lmdb_abonnes WHERE statut = 'confirme' AND classe_nom IN ($placeholders)");
                if (!$st) {
                    return ['sent' => 0, 'failed' => 0, 'error' => 'Erreur requête abonnés.'];
                }
                $st->bind_param($types, ...$classesClean);
                $st->execute();
                $subs = $st->get_result()->fetch_all(MYSQLI_ASSOC);
                $st->close();
            }

            if (empty($subs)) {
                return ['sent' => 0, 'failed' => 0, 'error' => 'Aucun abonné confirmé pour cette cible.'];
            }

            require_once __DIR__ . '/../config_mail.php';
            require_once __DIR__ . '/../SMTPMailer.php';
            $baseUrl = function_exists('cslmdb_base_url') ? cslmdb_base_url() : 'https://cslmdb.vercel.app';
            $portailUrl = rtrim($baseUrl, '/') . '/info-lmdb.php?annonce=' . (int) ($annonce['id'] ?? 0);
            $safePortail = htmlspecialchars($portailUrl, ENT_QUOTES, 'UTF-8');
            $safeTitre = htmlspecialchars((string) ($annonce['titre'] ?? 'Nouveau message'), ENT_QUOTES, 'UTF-8');
            $safeExtrait = nl2br(htmlspecialchars(tronquerTexte((string) ($annonce['contenu'] ?? ''), 380), ENT_QUOTES, 'UTF-8'));
            $estUrgent = !empty($annonce['est_urgent']);

            $items = [];
            foreach ($subs as $sub) {
                $classeLabel = (string) $sub['classe_nom'];
                $safeClasse = htmlspecialchars($classeLabel, ENT_QUOTES, 'UTF-8');
                $unsubUrl = rtrim($baseUrl, '/') . '/info-lmdb.php?unsub_token=' . urlencode((string) $sub['unsub_token']);
                $safeUnsub = htmlspecialchars($unsubUrl, ENT_QUOTES, 'UTF-8');

                $tagUrgent = $estUrgent ? 'message urgent' : 'nouvelle annonce';
                $sujet = $toutes
                    ? "[Info-LMDB] Lycée : {$safeTitre}"
                    : "[Info-LMDB] {$classeLabel} : " . ($estUrgent ? 'message urgent' : $annonce['titre']);

                $html = "<!DOCTYPE html><html lang='fr'><head><meta charset='UTF-8'></head>"
                    . "<body style='font-family:Arial,sans-serif;background:#f1f5f9;padding:24px;color:#1e293b;'>"
                    . "<div style='max-width:580px;margin:0 auto;background:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #cbd5e1;'>"
                    . "<div style='background:" . ($estUrgent ? '#991b1b' : '#0a192f') . ";color:#ffffff;padding:18px 24px;'>"
                    . "<div style='font-size:12px;color:#64ffda;font-weight:700;'>INFO-LMDB • LYCÉE MABA DIAKHOU BA</div>"
                    . "<h2 style='margin:6px 0 0;font-size:18px;'>{$safeTitre}</h2></div>"
                    . "<div style='padding:22px 24px;line-height:1.6;'>"
                    . "<p>Bonjour,</p>"
                    . "<p>Un(e) <strong>{$tagUrgent}</strong> concernant la classe <strong>{$safeClasse}</strong> vient d'être publié(e) sur Info-LMDB :</p>"
                    . "<div style='background:#f8fafc;border-left:4px solid #0d6efd;padding:12px 14px;margin:14px 0;'>{$safeExtrait}</div>"
                    . "<p style='text-align:center;margin:20px 0;'><a href='{$safePortail}' style='background:#0d6efd;color:#ffffff;text-decoration:none;padding:11px 22px;border-radius:6px;font-weight:700;display:inline-block;'>Consulter sur Info-LMDB</a></p>"
                    . "<p style='font-size:13px;color:#475569;'>L'administration du LMDB &amp; Laboratoire Numérique du CSLMDB</p>"
                    . "<hr style='border:none;border-top:1px solid #e2e8f0;margin:16px 0;'>"
                    . "<p style='font-size:11px;color:#64748b;'>Vous recevez cet e-mail car vous êtes inscrit pour la classe {$safeClasse}. <a href='{$safeUnsub}' style='color:#dc2626;'>Se désinscrire</a></p>"
                    . "</div></div></body></html>";

                $items[] = [
                    'id'      => (int) $sub['id'],
                    'to'      => $sub['email'],
                    'subject' => $sujet,
                    'message' => $html,
                ];
            }

            $mailer = new SMTPMailer(SMTP_USER, SMTP_PASS);
            $res = $mailer->sendPersonalizedBatch($items, [
                'From'     => SMTP_FROM . ' <' . SMTP_USER . '>',
                'Reply-To' => CLUB_CONTACT_EMAIL,
            ]);

            if (!empty($annonce['id']) && (int) ($res['sent'] ?? 0) > 0) {
                $aid = (int) $annonce['id'];
                $nb = (int) $res['sent'];
                $stUp = $mysqli->prepare("UPDATE info_lmdb_annonces SET email_envoye_at = NOW(), email_nb_destinataires = email_nb_destinataires + ? WHERE id = ?");
                if ($stUp) {
                    $stUp->bind_param('ii', $nb, $aid);
                    $stUp->execute();
                    $stUp->close();
                }
            }

            return $res;
        } catch (Throwable $e) {
            error_log('CSLMDB info_lmdb email dispatch error: ' . $e->getMessage());
            return ['sent' => 0, 'failed' => 0, 'error' => $e->getMessage()];
        }
    }
}

if (!function_exists('cslmdb_info_lmdb_charger_flux_public')) {
    /**
     * Charge les alertes urgentes actives, annonces actives et emplois du temps pour le portail public et l'écran du hall.
     */
    function cslmdb_info_lmdb_charger_flux_public($mysqli, array $filtres = [], $limite = 40) {
        $result = [
            'alertes'  => [],
            'annonces' => [],
            'emplois'  => [],
            'maj_at'   => gmdate('c'),
        ];
        if (!($mysqli instanceof mysqli)) {
            return $result;
        }
        try {
            $sqlAlertes = "
                SELECT a.*, c.nom AS club_nom
                FROM info_lmdb_annonces a
                LEFT JOIN info_lmdb_clubs c ON c.id = a.club_id
                WHERE a.statut = 'active'
                  AND a.est_urgent = 1
                  AND (a.expire_at IS NULL OR a.expire_at > NOW())
                ORDER BY a.created_at DESC
                LIMIT 10
            ";
            if ($resA = $mysqli->query($sqlAlertes)) {
                $result['alertes'] = $resA->fetch_all(MYSQLI_ASSOC);
            }

            $where = ["a.statut = 'active'", "(a.expire_at IS NULL OR a.expire_at > NOW())"];
            $types = '';
            $params = [];

            $cat = trim((string) ($filtres['categorie'] ?? ''));
            if ($cat !== '') {
                $where[] = "a.categorie = ?";
                $types .= 's';
                $params[] = $cat;
            }
            $niveau = trim((string) ($filtres['niveau'] ?? ''));
            $classe = trim((string) ($filtres['classe'] ?? ''));

            if ($classe !== '') {
                $niveauDeClasse = '';
                try {
                    $stN = $mysqli->prepare("SELECT niveau FROM info_lmdb_classes WHERE nom = ? LIMIT 1");
                    if ($stN) {
                        $stN->bind_param('s', $classe);
                        $stN->execute();
                        $rN = $stN->get_result()->fetch_assoc();
                        $niveauDeClasse = (string) ($rN['niveau'] ?? '');
                        $stN->close();
                    }
                } catch (Throwable $e) {
                }
                $exactCls = '%,' . str_replace(' ', '', $classe) . ',%';
                if ($niveauDeClasse !== '') {
                    $where[] = "(a.portee = 'lycee' OR (a.portee = 'niveau' AND a.niveau_cible = ?) OR (a.portee = 'classes' AND CONCAT(',', REPLACE(COALESCE(a.classes_cibles, ''), ' ', ''), ',') LIKE ?))";
                    $types .= 'ss';
                    $params[] = $niveauDeClasse;
                    $params[] = $exactCls;
                } else {
                    $where[] = "(a.portee = 'lycee' OR (a.portee = 'classes' AND CONCAT(',', REPLACE(COALESCE(a.classes_cibles, ''), ' ', ''), ',') LIKE ?))";
                    $types .= 's';
                    $params[] = $exactCls;
                }
            } elseif ($niveau !== '') {
                $where[] = "(a.portee = 'lycee' OR (a.portee = 'niveau' AND a.niveau_cible = ?))";
                $types .= 's';
                $params[] = $niveau;
            }
            $clubId = (int) ($filtres['club_id'] ?? 0);
            if ($clubId > 0) {
                $where[] = "a.club_id = ?";
                $types .= 'i';
                $params[] = $clubId;
            }
            $q = trim((string) ($filtres['q'] ?? ''));
            if ($q !== '') {
                $likeQ = '%' . $q . '%';
                $where[] = "(a.titre LIKE ? OR a.contenu LIKE ?)";
                $types .= 'ss';
                $params[] = $likeQ;
                $params[] = $likeQ;
            }

            $lim = max(1, min(100, (int) $limite));
            $sqlAnn = "
                SELECT a.*, c.nom AS club_nom
                FROM info_lmdb_annonces a
                LEFT JOIN info_lmdb_clubs c ON c.id = a.club_id
                WHERE " . implode(' AND ', $where) . "
                ORDER BY a.est_urgent DESC, a.created_at DESC
                LIMIT {$lim}
            ";
            $st = $mysqli->prepare($sqlAnn);
            if ($st) {
                if ($types !== '') {
                    $st->bind_param($types, ...$params);
                }
                $st->execute();
                $result['annonces'] = $st->get_result()->fetch_all(MYSQLI_ASSOC);
                $st->close();
            }

            $sqlEmp = "
                SELECT e.*
                FROM info_lmdb_emplois e
                WHERE e.actif = 1
                ORDER BY e.classe_nom ASC, e.updated_at DESC
            ";
            if ($resE = $mysqli->query($sqlEmp)) {
                $result['emplois'] = $resE->fetch_all(MYSQLI_ASSOC);
            }
        } catch (Throwable $e) {
            error_log('CSLMDB info_lmdb flux error: ' . $e->getMessage());
        }
        return $result;
    }
}
