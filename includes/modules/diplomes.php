<?php
/**
 * Module de gestion, d'attribution et de génération des distinctions
 * et attestations des Alumni du Club Scientifique du LMDB (CSLMDB).
 *
 * Règles fondamentales :
 * - Tous les Alumni validés reçoivent obligatoirement l'Attestation de participation.
 * - Les distinctions supplémentaires sont attribuées exclusivement par l'administration.
 * - Aucun document non attribué ne peut être généré, affiché ou téléchargé.
 * - Aucun alumni ne peut accéder aux documents personnels d'un autre alumni.
 */

require_once __DIR__ . '/../plateforme.php';

if (!function_exists('cslmdb_assurer_schema_diplomes')) {
    function cslmdb_assurer_schema_diplomes($mysqli) {
        static $done = false;
        if ($done || !($mysqli instanceof mysqli)) {
            return;
        }
        $done = true;

        $sqls = [
            "CREATE TABLE IF NOT EXISTS alumni_distinctions (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
            "CREATE TABLE IF NOT EXISTS alumni_distinctions_historique (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        ];

        foreach ($sqls as $sql) {
            try {
                $mysqli->query($sql);
            } catch (Throwable $e) {
                error_log('CSLMDB ensure schema diplomes warning: ' . $e->getMessage());
            }
        }
    }
}

if (!function_exists('cslmdb_catalogue_distinctions')) {
    /**
     * Retourne les 5 catégories officielles de distinctions CSLMDB.
     */
    function cslmdb_catalogue_distinctions() {
        return [
            'participation' => [
                'code'        => 'PART',
                'titre'       => 'Attestation de Participation',
                'sous_titre'  => 'PARCOURS & ENGAGEMENT SCIENTIFIQUE',
                'description' => 'Obligatoire pour tous les Alumni enregistrés et validés du CSLMDB.',
                'obligatoire' => true,
                'ordre'       => 1,
                'badge_class' => 'bg-info text-dark',
                'accent_hex'  => '#0B1D3A',
                'or_hex'      => '#B8964A',
                'mention_lat' => 'CERTIFICATUM PARTICIPATIONIS',
            ],
            'merite' => [
                'code'        => 'MER',
                'titre'       => 'Diplôme de Mérite',
                'sous_titre'  => 'DYNAMISME & CONTRIBUTION ACTIVE',
                'description' => 'Pour les anciens membres particulièrement actifs, assidus et engagés.',
                'obligatoire' => false,
                'ordre'       => 2,
                'badge_class' => 'bg-success',
                'accent_hex'  => '#123524',
                'or_hex'      => '#C5A059',
                'mention_lat' => 'DIPLOMA MERITI',
            ],
            'honneur' => [
                'code'        => 'HON',
                'titre'       => "Diplôme d'Honneur",
                'sous_titre'  => 'RESPONSABILITÉ & DÉVOUEMENT INSTITUTIONNEL',
                'description' => 'Pour les anciens responsables ayant contribué à la gestion et au développement du club.',
                'obligatoire' => false,
                'ordre'       => 3,
                'badge_class' => 'bg-danger',
                'accent_hex'  => '#58111A',
                'or_hex'      => '#D4AF37',
                'mention_lat' => 'DIPLOMA HONORIS',
            ],
            'haute_distinction' => [
                'code'        => 'HDIS',
                'titre'       => 'Diplôme de Haute Distinction',
                'sous_titre'  => 'EXCELLENCE & RAYONNEMENT EXCEPTIONNEL',
                'description' => 'Pour les personnes ayant apporté une contribution scientifique ou organisationnelle exceptionnelle.',
                'obligatoire' => false,
                'ordre'       => 4,
                'badge_class' => 'bg-warning text-dark',
                'accent_hex'  => '#071428',
                'or_hex'      => '#D8B154',
                'mention_lat' => 'SUMMA CUM LAUDE • EXCELLENTIA',
            ],
            'membre_honneur' => [
                'code'        => 'MHON',
                'titre'       => "Distinction de Membre d'Honneur",
                'sous_titre'  => 'HÉRITAGE & RECONNAISSANCE PERPÉTUELLE',
                'description' => "Pour les personnalités et anciens ayant durablement marqué l'histoire du CSLMDB.",
                'obligatoire' => false,
                'ordre'       => 5,
                'badge_class' => 'bg-primary',
                'accent_hex'  => '#181C24',
                'or_hex'      => '#C9A24D',
                'mention_lat' => 'SOCIUM HONORIS CAUSA',
            ],
        ];
    }
}

if (!function_exists('cslmdb_formater_periode_alumni')) {
    /**
     * Construit un libellé de période/promotion non vide à partir du profil Alumni.
     */
    function cslmdb_formater_periode_alumni(array $alumni) {
        $promo = trim((string) ($alumni['promotion'] ?? ''));
        $annee = !empty($alumni['annee_adhesion']) ? (int) $alumni['annee_adhesion'] : 0;
        if ($promo !== '' && $annee > 0 && stripos($promo, (string) $annee) === false) {
            return 'Promotion ' . $promo . ' (Adhésion ' . $annee . ')';
        }
        if ($promo !== '') {
            return stripos($promo, 'promo') === false ? 'Promotion ' . $promo : $promo;
        }
        if ($annee > 0) {
            return 'Année ' . $annee;
        }
        return 'Promotion CSLMDB';
    }
}

if (!function_exists('cslmdb_texte_distinction')) {
    /**
     * Retourne le texte institutionnel personnalisé pour chaque catégorie de distinction.
     */
    function cslmdb_texte_distinction($type, $nom_complet, array $alumni = [], $motif_personnalise = '') {
        $motif = trim((string) $motif_personnalise);
        if ($motif !== '') {
            return $motif;
        }

        $nom = trim((string) $nom_complet);
        if ($nom === '') {
            $nom = trim(((string) ($alumni['prenom'] ?? '')) . ' ' . ((string) ($alumni['nom'] ?? '')));
        }
        $fonction = trim((string) ($alumni['ancienne_fonction'] ?? ''));
        $clause_fonction = ($fonction !== '') ? " notamment en qualité de « " . $fonction . " »," : '';

        switch ($type) {
            case 'participation':
                return "Le Club Scientifique du Lycée Maba Diakhou Ba certifie que {$nom} a été membre du club et a participé à ses activités. Cette attestation lui est délivrée en reconnaissance de son parcours au sein de notre communauté scientifique.";

            case 'merite':
                return "Le Club Scientifique du Lycée Maba Diakhou Ba décerne ce diplôme de mérite à {$nom} en reconnaissance de son engagement, de son dynamisme et de sa contribution active aux activités, travaux et initiatives scientifiques du club.";

            case 'honneur':
                return "En reconnaissance de ses responsabilités assumées{$clause_fonction} de son dévouement constant et de sa contribution majeure au fonctionnement et au développement du Club Scientifique du Lycée Maba Diakhou Ba, le présent diplôme d'honneur est décerné à {$nom}.";

            case 'haute_distinction':
                return "Pour l'excellence remarquable de son parcours, la portée exceptionnelle de ses réalisations et son rayonnement exemplaire au service de l'innovation scientifique et technologique, le Club Scientifique du Lycée Maba Diakhou Ba élève {$nom} au rang de récipiendaire du Diplôme de Haute Distinction.";

            case 'membre_honneur':
                return "En témoignage d'une empreinte durable laissée dans l'histoire, les valeurs et la transmission du savoir au sein de notre institution, le Bureau Exécutif et le Conseil d'Encadrement confèrent solennellement à {$nom} la Distinction de Membre d'Honneur du Club Scientifique du Lycée Maba Diakhou Ba.";

            default:
                return "Le Club Scientifique du Lycée Maba Diakhou Ba décerne la présente distinction officielle à {$nom} en reconnaissance de sa contribution à la communauté scientifique.";
        }
    }
}

if (!function_exists('cslmdb_generer_reference_diplome')) {
    /**
     * Génère un numéro de référence unique (ex: CSLMDB-PART-2026-0001).
     */
    function cslmdb_generer_reference_diplome($mysqli, $type, $annee = null) {
        $catalogue = cslmdb_catalogue_distinctions();
        $code = $catalogue[$type]['code'] ?? 'DIP';
        $yr = ($annee && preg_match('/^\d{4}$/', (string) $annee)) ? (string) $annee : date('Y');
        $prefix = "CSLMDB-{$code}-{$yr}-";

        $seq = 1;
        try {
            $like = $prefix . '%';
            $stmt = $mysqli->prepare("SELECT COUNT(*) AS nb FROM alumni_distinctions WHERE reference_numero LIKE ?");
            if ($stmt) {
                $stmt->bind_param("s", $like);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $seq = (int) ($row['nb'] ?? 0) + 1;
            }
        } catch (Throwable $e) {
            $seq = random_int(100, 999);
        }

        for ($try = 0; $try < 30; $try++) {
            $candidate = $prefix . str_pad((string) ($seq + $try), 4, '0', STR_PAD_LEFT);
            $stmtChk = $mysqli->prepare("SELECT id FROM alumni_distinctions WHERE reference_numero = ? LIMIT 1");
            if ($stmtChk) {
                $stmtChk->bind_param("s", $candidate);
                $stmtChk->execute();
                $exists = $stmtChk->get_result()->fetch_assoc();
                $stmtChk->close();
                if (!$exists) {
                    return $candidate;
                }
            }
        }

        return $prefix . strtoupper(bin2hex(random_bytes(3)));
    }
}

if (!function_exists('cslmdb_journaliser_distinction')) {
    function cslmdb_journaliser_distinction($mysqli, $alumni_id, $type_diplome, $action, $admin_id = null, $admin_nom = null, $details = '') {
        if (!($mysqli instanceof mysqli) || $alumni_id <= 0) {
            return;
        }
        try {
            $stmt = $mysqli->prepare("
                INSERT INTO alumni_distinctions_historique (alumni_id, type_diplome, action, admin_id, admin_nom, details)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            if ($stmt) {
                $aid = (int) $alumni_id;
                $admId = $admin_id ? (int) $admin_id : null;
                $admNom = $admin_nom ? mb_substr(trim((string) $admin_nom), 0, 140, 'UTF-8') : null;
                $det = mb_substr(trim((string) $details), 0, 1000, 'UTF-8');
                $stmt->bind_param("ississ", $aid, $type_diplome, $action, $admId, $admNom, $det);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('CSLMDB log distinction error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('cslmdb_assurer_attestation_participation')) {
    /**
     * Garantit que l'alumni dispose de l'Attestation de participation obligatoire.
     * N'attribue JAMAIS aucune autre distinction automatiquement.
     */
    function cslmdb_assurer_attestation_participation($mysqli, $alumni_id, $admin_id = null, $admin_nom = null, $marquer_generee = true) {
        cslmdb_assurer_schema_diplomes($mysqli);
        $aid = (int) $alumni_id;
        if ($aid <= 0) {
            return null;
        }

        $stmtChk = $mysqli->prepare("SELECT * FROM alumni_distinctions WHERE alumni_id = ? AND type_diplome = 'participation' LIMIT 1");
        if ($stmtChk) {
            $stmtChk->bind_param("i", $aid);
            $stmtChk->execute();
            $existing = $stmtChk->get_result()->fetch_assoc();
            $stmtChk->close();
            if ($existing) {
                if ($marquer_generee && (int) ($existing['genere'] ?? 0) === 0) {
                    $eid = (int) $existing['id'];
                    $stmtGen = $mysqli->prepare("UPDATE alumni_distinctions SET genere = 1, date_generation = COALESCE(date_generation, NOW()) WHERE id = ?");
                    if ($stmtGen) {
                        $stmtGen->bind_param("i", $eid);
                        $stmtGen->execute();
                        $stmtGen->close();
                        $existing['genere'] = 1;
                    }
                }
                return $existing;
            }
        }

        $stmtAl = $mysqli->prepare("SELECT id, promotion, annee_adhesion, statut FROM alumni_profiles WHERE id = ? LIMIT 1");
        if (!$stmtAl) {
            return null;
        }
        $stmtAl->bind_param("i", $aid);
        $stmtAl->execute();
        $al = $stmtAl->get_result()->fetch_assoc();
        $stmtAl->close();
        if (!$al) {
            return null;
        }

        $ref = cslmdb_generer_reference_diplome($mysqli, 'participation');
        $jeton = bin2hex(random_bytes(24));
        $dateDeliv = date('Y-m-d');
        $periode = cslmdb_formater_periode_alumni($al);
        $gen = $marquer_generee ? 1 : 0;
        $dateGen = $marquer_generee ? date('Y-m-d H:i:s') : null;
        $sigNom = 'Le Président du CSLMDB';
        $sigFonc = 'Club Scientifique du Lycée Maba Diakhou Ba';

        $stmtIn = $mysqli->prepare("
            INSERT INTO alumni_distinctions
            (alumni_id, type_diplome, reference_numero, jeton_acces, genere, date_attribution, date_generation, date_delivrance, periode_ou_promo, signataire_nom, signataire_fonction, admin_id, admin_nom)
            VALUES (?, 'participation', ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?)
        ");
        if ($stmtIn) {
            $admId = $admin_id ? (int) $admin_id : null;
            $admNom = $admin_nom ?: 'Système CSLMDB';
            $stmtIn->bind_param("ississsssis", $aid, $ref, $jeton, $gen, $dateGen, $dateDeliv, $periode, $sigNom, $sigFonc, $admId, $admNom);
            if ($stmtIn->execute()) {
                $stmtIn->close();
                cslmdb_journaliser_distinction($mysqli, $aid, 'participation', 'auto_participation', $admId, $admNom, 'Attestation obligatoire attribuée (' . $ref . ')');
                $stmtGet = $mysqli->prepare("SELECT * FROM alumni_distinctions WHERE alumni_id = ? AND type_diplome = 'participation' LIMIT 1");
                $stmtGet->bind_param("i", $aid);
                $stmtGet->execute();
                $row = $stmtGet->get_result()->fetch_assoc();
                $stmtGet->close();
                return $row;
            }
            $stmtIn->close();
        }
        return null;
    }
}

if (!function_exists('cslmdb_synchroniser_attestations_tous_alumni')) {
    /**
     * S'assure que tous les Alumni validés possèdent l'attestation de participation obligatoire.
     */
    function cslmdb_synchroniser_attestations_tous_alumni($mysqli) {
        cslmdb_assurer_schema_diplomes($mysqli);
        try {
            $sql = "
                SELECT a.id
                FROM alumni_profiles a
                LEFT JOIN alumni_distinctions d
                  ON d.alumni_id = a.id AND d.type_diplome = 'participation'
                WHERE a.statut = 'valide' AND (d.id IS NULL OR d.genere = 0)
            ";
            if ($res = $mysqli->query($sql)) {
                while ($r = $res->fetch_assoc()) {
                    cslmdb_assurer_attestation_participation($mysqli, (int) $r['id'], null, 'Système CSLMDB', true);
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB sync attestations alumni error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('cslmdb_enregistrer_distinctions_alumni')) {
    /**
     * Enregistre les distinctions sélectionnées par un administrateur autorisé.
     * L'attestation de participation reste TOUJOURS cochée et active.
     */
    function cslmdb_enregistrer_distinctions_alumni($mysqli, $alumni_id, array $types_selectionnes, array $options = [], $admin_id = null, $admin_nom = null) {
        cslmdb_assurer_schema_diplomes($mysqli);
        $aid = (int) $alumni_id;
        if ($aid <= 0) {
            return ['ok' => false, 'erreur' => 'Alumni introuvable.'];
        }

        $stmtAl = $mysqli->prepare("SELECT * FROM alumni_profiles WHERE id = ? LIMIT 1");
        $stmtAl->bind_param("i", $aid);
        $stmtAl->execute();
        $alumni = $stmtAl->get_result()->fetch_assoc();
        $stmtAl->close();
        if (!$alumni) {
            return ['ok' => false, 'erreur' => 'Profil Alumni introuvable.'];
        }

        $catalogue = cslmdb_catalogue_distinctions();
        $valides = ['participation']; // Obligatoire pour tous
        foreach ($types_selectionnes as $t) {
            $t = trim((string) $t);
            if (isset($catalogue[$t]) && $t !== 'participation') {
                $valides[] = $t;
            }
        }
        $valides = array_values(array_unique($valides));

        // Toujours garantir l'attestation de participation
        cslmdb_assurer_attestation_participation($mysqli, $aid, $admin_id, $admin_nom, false);

        // Charger les distinctions actuelles
        $actuelles = [];
        $stmtCur = $mysqli->prepare("SELECT * FROM alumni_distinctions WHERE alumni_id = ?");
        $stmtCur->bind_param("i", $aid);
        $stmtCur->execute();
        $resCur = $stmtCur->get_result();
        while ($row = $resCur->fetch_assoc()) {
            $actuelles[$row['type_diplome']] = $row;
        }
        $stmtCur->close();

        $dateDeliv = !empty($options['date_delivrance']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $options['date_delivrance'])
            ? (string) $options['date_delivrance']
            : date('Y-m-d');
        $periode = trim((string) ($options['periode_ou_promo'] ?? ''));
        if ($periode === '') {
            $periode = cslmdb_formater_periode_alumni($alumni);
        }
        $sigNom = trim((string) ($options['signataire_nom'] ?? ''));
        if ($sigNom === '') {
            $sigNom = 'Le Président du CSLMDB';
        }
        $sigFonc = trim((string) ($options['signataire_fonction'] ?? ''));
        if ($sigFonc === '') {
            $sigFonc = 'Club Scientifique du Lycée Maba Diakhou Ba';
        }
        $motifs = is_array($options['motifs'] ?? null) ? $options['motifs'] : [];
        $genererDirect = !empty($options['generer_pdf']);

        $ajoutees = [];
        $retirees = [];

        // 1. Ajouter ou mettre à jour les distinctions sélectionnées
        foreach ($valides as $type) {
            $motifPerso = isset($motifs[$type]) ? trim((string) $motifs[$type]) : '';
            $motifBdd = ($motifPerso !== '') ? $motifPerso : null;

            if (!isset($actuelles[$type])) {
                $ref = cslmdb_generer_reference_diplome($mysqli, $type);
                $jeton = bin2hex(random_bytes(24));
                $gen = $genererDirect ? 1 : 0;
                $dateGen = $genererDirect ? date('Y-m-d H:i:s') : null;
                $admId = $admin_id ? (int) $admin_id : null;
                $admNom = $admin_nom ?: null;

                $stmtIn = $mysqli->prepare("
                    INSERT INTO alumni_distinctions
                    (alumni_id, type_diplome, reference_numero, jeton_acces, genere, date_attribution, date_generation, date_delivrance, periode_ou_promo, motif_personnalise, signataire_nom, signataire_fonction, admin_id, admin_nom)
                    VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmtIn->bind_param("isssissssssis", $aid, $type, $ref, $jeton, $gen, $dateGen, $dateDeliv, $periode, $motifBdd, $sigNom, $sigFonc, $admId, $admNom);
                $stmtIn->execute();
                $stmtIn->close();

                $ajoutees[] = $catalogue[$type]['titre'];
                cslmdb_journaliser_distinction($mysqli, $aid, $type, 'attribue', $admId, $admNom, 'Attribution : ' . $ref);
                if ($genererDirect) {
                    cslmdb_journaliser_distinction($mysqli, $aid, $type, 'genere', $admId, $admNom, 'Document généré : ' . $ref);
                }
            } else {
                $cur = $actuelles[$type];
                $gen = $genererDirect ? 1 : (int) $cur['genere'];
                $dateGen = ($genererDirect && empty($cur['date_generation'])) ? date('Y-m-d H:i:s') : ($cur['date_generation'] ?? null);
                $admId = $admin_id ? (int) $admin_id : ($cur['admin_id'] ?? null);
                $admNom = $admin_nom ?: ($cur['admin_nom'] ?? null);

                $stmtUp = $mysqli->prepare("
                    UPDATE alumni_distinctions
                    SET date_delivrance = ?, periode_ou_promo = ?, motif_personnalise = COALESCE(?, motif_personnalise),
                        signataire_nom = ?, signataire_fonction = ?, genere = ?, date_generation = ?,
                        admin_id = COALESCE(?, admin_id), admin_nom = COALESCE(?, admin_nom)
                    WHERE id = ?
                ");
                $curId = (int) $cur['id'];
                $stmtUp->bind_param("sssssisisi", $dateDeliv, $periode, $motifBdd, $sigNom, $sigFonc, $gen, $dateGen, $admId, $admNom, $curId);
                $stmtUp->execute();
                $stmtUp->close();

                if ($genererDirect && (int) $cur['genere'] === 0) {
                    cslmdb_journaliser_distinction($mysqli, $aid, $type, 'genere', $admin_id, $admin_nom, 'Document généré : ' . $cur['reference_numero']);
                }
            }
        }

        // 2. Retirer les distinctions optionnelles décochées (JAMAIS 'participation')
        foreach ($actuelles as $type => $cur) {
            if ($type === 'participation') {
                continue;
            }
            if (!in_array($type, $valides, true)) {
                $curId = (int) $cur['id'];
                $stmtDel = $mysqli->prepare("DELETE FROM alumni_distinctions WHERE id = ? AND type_diplome <> 'participation'");
                $stmtDel->bind_param("i", $curId);
                $stmtDel->execute();
                $stmtDel->close();

                $retirees[] = $catalogue[$type]['titre'] ?? $type;
                cslmdb_journaliser_distinction($mysqli, $aid, $type, 'retire', $admin_id, $admin_nom, 'Distinction retirée (' . ($cur['reference_numero'] ?? '') . ')');
            }
        }

        if (function_exists('cslmdb_log_audit')) {
            $nomAl = trim(($alumni['prenom'] ?? '') . ' ' . ($alumni['nom'] ?? ''));
            cslmdb_log_audit($mysqli, $genererDirect ? 'alumni_diplomes_generer' : 'alumni_distinctions_maj', 'alumni', $aid, $nomAl . ' (' . implode(', ', $valides) . ')');
        }

        return [
            'ok'       => true,
            'types'    => $valides,
            'ajoutees' => $ajoutees,
            'retirees' => $retirees,
        ];
    }
}

if (!function_exists('cslmdb_lister_distinctions_alumni')) {
    function cslmdb_lister_distinctions_alumni($mysqli, $alumni_id, $uniquement_generes = false) {
        cslmdb_assurer_schema_diplomes($mysqli);
        $aid = (int) $alumni_id;
        if ($aid <= 0) {
            return [];
        }
        $sql = "SELECT * FROM alumni_distinctions WHERE alumni_id = ?";
        if ($uniquement_generes) {
            $sql .= " AND genere = 1";
        }
        $sql .= " ORDER BY FIELD(type_diplome, 'participation','merite','honneur','haute_distinction','membre_honneur'), id ASC";

        $stmt = $mysqli->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param("i", $aid);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows ?: [];
    }
}

if (!function_exists('cslmdb_trouver_distinction_par_jeton')) {
    function cslmdb_trouver_distinction_par_jeton($mysqli, $jeton) {
        cslmdb_assurer_schema_diplomes($mysqli);
        $t = trim((string) $jeton);
        if ($t === '' || !preg_match('/^[a-f0-9]{24,64}$/i', $t)) {
            return null;
        }
        $stmt = $mysqli->prepare("
            SELECT d.*,
                   a.membre_id, a.prenom, a.nom, a.email AS alumni_email, a.telephone AS alumni_tel,
                   a.photo AS alumni_photo, a.promotion, a.annee_adhesion, a.ancienne_fonction,
                   a.statut AS alumni_statut, a.edit_token
            FROM alumni_distinctions d
            INNER JOIN alumni_profiles a ON a.id = d.alumni_id
            WHERE d.jeton_acces = ?
            LIMIT 1
        ");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("s", $t);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }
}

if (!function_exists('cslmdb_utilisateur_peut_acceder_diplome')) {
    /**
     * Contrôle d'accès strict :
     * - Administrateur avec permission 'alumni'
     * - Ou membre connecté propriétaire du profil Alumni (membre_id)
     * - Ou détenteur du jeton personnel d'accès (edit_token envoyé par e-mail à l'alumni)
     */
    function cslmdb_utilisateur_peut_acceder_diplome(array $row, $access_token = '') {
        if (function_exists('estAdmin') && estAdmin()) {
            if (!function_exists('cslmdb_a_permission') || cslmdb_a_permission('alumni')) {
                return true;
            }
        }
        if (function_exists('estConnecte') && estConnecte() && !empty($_SESSION['utilisateur_id'])) {
            $uid = (int) $_SESSION['utilisateur_id'];
            $mid = (int) ($row['membre_id'] ?? 0);
            if ($uid > 0 && $mid > 0 && $uid === $mid) {
                return true;
            }
        }
        $tk = trim((string) $access_token);
        $editTk = trim((string) ($row['edit_token'] ?? ''));
        if ($tk !== '' && $editTk !== '' && hash_equals($editTk, $tk)) {
            return true;
        }
        return false;
    }
}
