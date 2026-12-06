<?php
/**
 * Module central des Cartes de Membres CSLMDB
 *
 * - Migration non destructive automatique (MySQL 8 / TiDB Cloud)
 * - Attribution atomique et idempotente des numéros CSLMDB-YYYY-NNNN
 * - Génération de jetons aléatoires cryptographiques pour les QR codes
 * - Synchronisation des statuts (ACTIF, EN_ATTENTE, SUSPENDU, EXPIRE)
 * - Gestion sécurisée des photos de membres (local uploads/membres ou Vercel Blob)
 * - Protection CSRF et projection minimale pour la vérification publique
 */

require_once __DIR__ . '/stockage.php';

if (!function_exists('cslmdb_assurer_schema_cartes')) {

    /**
     * Vérifie et crée automatiquement les colonnes/tables manquantes sans jamais altérer les données existantes.
     */
    function cslmdb_assurer_schema_cartes($mysqli) {
        static $verifie = false;
        if ($verifie) {
            return;
        }
        $verifie = true;

        try {
            // 1. Vérifier la colonne `photo` sur `membres`
            $resCol = $mysqli->query("SHOW COLUMNS FROM membres LIKE 'photo'");
            if ($resCol && $resCol->num_rows === 0) {
                $mysqli->query("ALTER TABLE membres ADD COLUMN photo VARCHAR(500) DEFAULT NULL AFTER serie");
            }

            // 1b. Vérifier les colonnes de profil (`profile_type`, `profession`) et la nullabilité de `classe`/`serie`
            $resProfType = $mysqli->query("SHOW COLUMNS FROM membres LIKE 'profile_type'");
            if ($resProfType && $resProfType->num_rows === 0) {
                $mysqli->query("ALTER TABLE membres ADD COLUMN profile_type ENUM('eleve', 'professeur', 'autre') NOT NULL DEFAULT 'eleve' AFTER prenom");
                try {
                    $mysqli->query("ALTER TABLE membres ADD INDEX idx_membres_profile_type (profile_type)");
                } catch (Throwable $idxErr) {
                    // Index déjà existant ou non supporté
                }
            }

            $resProfession = $mysqli->query("SHOW COLUMNS FROM membres LIKE 'profession'");
            if ($resProfession && $resProfession->num_rows === 0) {
                $mysqli->query("ALTER TABLE membres ADD COLUMN profession VARCHAR(120) DEFAULT NULL AFTER serie");
            }

            foreach (['classe', 'serie'] as $colNullable) {
                $resNullable = $mysqli->query("SHOW COLUMNS FROM membres LIKE '" . $colNullable . "'");
                if ($resNullable && ($colInfo = $resNullable->fetch_assoc())) {
                    $colType = (string) ($colInfo['Type'] ?? '');
                    if (($colInfo['Null'] ?? '') !== 'YES' && preg_match('/^(enum\([^)]+\)|varchar\(\d+\))$/i', $colType)) {
                        $mysqli->query("ALTER TABLE membres MODIFY COLUMN " . $colNullable . " " . $colType . " DEFAULT NULL");
                    }
                }
            }

            // 2. Table de compteurs atomiques par année
            $mysqli->query("
                CREATE TABLE IF NOT EXISTS compteurs_cartes (
                    annee INT NOT NULL PRIMARY KEY,
                    dernier_numero INT NOT NULL DEFAULT 0,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            ");

            // 3. Table `cartes_membres` (1-à-1 avec `membres`)
            $mysqli->query("
                CREATE TABLE IF NOT EXISTS cartes_membres (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    membre_id INT NOT NULL,
                    numero_membre VARCHAR(32) NOT NULL,
                    token_verification VARCHAR(64) NOT NULL,
                    statut_carte ENUM('ACTIF', 'EN_ATTENTE', 'SUSPENDU', 'EXPIRE') NOT NULL DEFAULT 'ACTIF',
                    annee_academique VARCHAR(20) NOT NULL,
                    date_emission DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    date_expiration DATE DEFAULT NULL,
                    date_reedition DATETIME DEFAULT NULL,
                    nb_reeditions INT NOT NULL DEFAULT 0,
                    motif_suspension VARCHAR(255) DEFAULT NULL,
                    afficher_photo_publique TINYINT(1) NOT NULL DEFAULT 1,
                    valide_par_admin_id INT DEFAULT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_cartes_membre_id (membre_id),
                    UNIQUE KEY uniq_cartes_numero_membre (numero_membre),
                    UNIQUE KEY uniq_cartes_token_verification (token_verification),
                    KEY idx_cartes_statut (statut_carte),
                    KEY idx_cartes_annee (annee_academique),
                    CONSTRAINT fk_cartes_membres_membre FOREIGN KEY (membre_id) REFERENCES membres(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            ");
        } catch (Throwable $e) {
            error_log('CSLMDB schema cartes init error: ' . $e->getMessage());
        }
    }

    /**
     * Retourne l'année académique courante (ex: "2025-2026" ou "2026-2027").
     * Surchargeable via la variable d'environnement CSLMDB_ANNEE_ACADEMIQUE.
     */
    function cslmdb_annee_academique_actuelle() {
        $env = getenv('CSLMDB_ANNEE_ACADEMIQUE');
        if ($env && preg_match('/^\d{4}\s*-\s*\d{4}$/', trim($env))) {
            return preg_replace('/\s+/', '', trim($env));
        }
        $mois = (int) date('n');
        $annee = (int) date('Y');
        if ($mois >= 9) {
            return $annee . '-' . ($annee + 1);
        }
        return ($annee - 1) . '-' . $annee;
    }

    /**
     * Date d'expiration par défaut pour une année académique (31 août de l'année de fin).
     */
    function cslmdb_date_expiration_academique($annee_academique = null) {
        $annee_academique = $annee_academique ?: cslmdb_annee_academique_actuelle();
        if (preg_match('/^(\d{4})-(\d{4})$/', $annee_academique, $m)) {
            return $m[2] . '-08-31';
        }
        return ((int) date('Y') + 1) . '-08-31';
    }

    /**
     * Normalise l'affichage de la classe (gère les anciennes valeurs ENUM sans accent dans sauvegarde.sql).
     */
    function cslmdb_formater_classe($classe) {
        if ($classe === null || $classe === '') {
            return '';
        }
        $map = [
            'Premiere'  => 'Première',
            'Terminal'  => 'Terminale',
            'Superieur' => 'Supérieur',
        ];
        return $map[$classe] ?? (string) $classe;
    }

    /**
     * Normalise le type de profil d'un membre ('eleve', 'professeur', 'autre').
     * Les anciens membres sans profil renseigné sont considérés comme 'eleve'.
     */
    function cslmdb_normaliser_profile_type($type) {
        $clean = strtolower(trim((string) ($type ?? '')));
        if (in_array($clean, ['eleve', 'professeur', 'autre'], true)) {
            return $clean;
        }
        return 'eleve';
    }

    /**
     * Libellé français d'un type de profil.
     */
    function cslmdb_label_profile_type($type) {
        switch (cslmdb_normaliser_profile_type($type)) {
            case 'professeur':
                return 'Professeur';
            case 'autre':
                return 'Autre';
            default:
                return 'Élève';
        }
    }

    /**
     * Métadonnées d'affichage (badge Bootstrap + icône) pour un type de profil.
     */
    function cslmdb_badge_profile_type($type) {
        switch (cslmdb_normaliser_profile_type($type)) {
            case 'professeur':
                return ['label' => 'Professeur', 'bs_class' => 'warning text-dark', 'icon' => 'fa-chalkboard-teacher'];
            case 'autre':
                return ['label' => 'Autre', 'bs_class' => 'info text-dark', 'icon' => 'fa-user-tie'];
            default:
                return ['label' => 'Élève', 'bs_class' => 'primary', 'icon' => 'fa-user-graduate'];
        }
    }

    /**
     * Retourne un résumé lisible du profil (Classe/Série pour élève, Profession/Fonction pour les autres).
     */
    function cslmdb_resumer_profil_membre($row) {
        $type = cslmdb_normaliser_profile_type($row['profile_type'] ?? 'eleve');
        $profession = trim((string) ($row['profession'] ?? ''));

        if ($type === 'professeur') {
            return $profession !== '' ? ('PROFESSEUR — ' . $profession) : 'PROFESSEUR';
        }
        if ($type === 'autre') {
            return $profession !== '' ? $profession : 'Membre';
        }

        $classe = cslmdb_formater_classe($row['classe'] ?? '');
        $serie = trim((string) ($row['serie'] ?? ''));
        if ($classe !== '' && $serie !== '') {
            return $classe . ' (' . $serie . ')';
        }
        return $classe !== '' ? $classe : ($serie !== '' ? $serie : '—');
    }

    /**
     * Retourne le jeton CSRF de la session courante.
     */
    if (!function_exists('cslmdb_csrf_token')) {
        function cslmdb_csrf_token() {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            if (empty($_SESSION['cslmdb_csrf_token'])) {
                $_SESSION['cslmdb_csrf_token'] = bin2hex(random_bytes(32));
            }
            return $_SESSION['cslmdb_csrf_token'];
        }
    }

    /**
     * Vérifie un jeton CSRF soumis.
     */
    if (!function_exists('cslmdb_verifier_csrf')) {
        function cslmdb_verifier_csrf($token) {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            if (empty($_SESSION['cslmdb_csrf_token']) || !is_string($token)) {
                return false;
            }
            return hash_equals($_SESSION['cslmdb_csrf_token'], $token);
        }
    }

    /**
     * Retourne l'URL de base publique du site (sans slash final).
     */
    if (!function_exists('cslmdb_base_url')) {
        function cslmdb_base_url() {
            $env = getenv('CSLMDB_BASE_URL');
            if ($env && preg_match('#^https?://#i', trim($env))) {
                return rtrim(trim($env), '/');
            }
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
                || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
            $scheme = $https ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? 'cslmdb.vercel.app';
            return $scheme . '://' . $host;
        }
    }

    /**
     * Construit l'URL publique de vérification encodée dans le QR code.
     * Ne contient jamais d'email, de téléphone ni d'identifiant séquentiel.
     */
    function cslmdb_url_verification_carte($token) {
        return cslmdb_base_url() . '/verification-membre/' . rawurlencode((string) $token);
    }

    /**
     * Enregistre une photo de membre uploadée (JPG, PNG, WEBP, <= 4 Mo)
     * dans uploads/membres/ ou sur Vercel Blob via stockage.php.
     *
     * @return array ['ok' => bool, 'fichier' => ?string, 'erreur' => ?string]
     */
    function cslmdb_enregistrer_photo_membre($file, $ancien_fichier = null) {
        if (empty($file) || !isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            return ['ok' => true, 'fichier' => $ancien_fichier, 'erreur' => null];
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'fichier' => null, 'erreur' => "Erreur lors du téléversement de la photo (code " . (int) $file['error'] . ")."];
        }

        $taille_max = 4 * 1024 * 1024; // 4 Mo (compatible avec la limite Vercel de 4,5 Mo)
        if ((int) $file['size'] > $taille_max) {
            return ['ok' => false, 'fichier' => null, 'erreur' => "La photo ne doit pas dépasser 4 Mo."];
        }

        $tmp = $file['tmp_name'];
        $info_img = @getimagesize($tmp);
        if ($info_img === false) {
            return ['ok' => false, 'fichier' => null, 'erreur' => "Le fichier envoyé n'est pas une image valide."];
        }

        $mime = $info_img['mime'] ?? '';
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ];
        if (!isset($extensions[$mime])) {
            return ['ok' => false, 'fichier' => null, 'erreur' => "Formats de photo acceptés : JPG, PNG ou WEBP uniquement."];
        }

        $ext = $extensions[$mime];
        $nom = 'membre_' . bin2hex(random_bytes(10)) . '.' . $ext;
        $dossier_local = realpath(__DIR__ . '/..') . '/uploads/membres';
        if (!blob_actif() && !is_dir($dossier_local)) {
            @mkdir($dossier_local, 0755, true);
        }
        $destination = $dossier_local . '/' . $nom;

        if (!stocker_upload($tmp, $destination, $nom)) {
            return ['ok' => false, 'fichier' => null, 'erreur' => "Impossible d'enregistrer la photo sur le serveur."];
        }

        // Supprimer l'ancienne photo si différente
        if (!empty($ancien_fichier) && $ancien_fichier !== $nom) {
            supprimer_media($dossier_local . '/' . basename($ancien_fichier), $ancien_fichier);
        }

        return ['ok' => true, 'fichier' => $nom, 'erreur' => null];
    }

    /**
     * Retourne l'URL affichable de la photo d'un membre, ou null si absente (avatar neutre).
     */
    function cslmdb_url_photo_membre($photo, $prefixe = '') {
        if (empty($photo)) {
            return null;
        }
        if (preg_match('#^https?://#i', (string) $photo)) {
            return $photo;
        }
        $racine = realpath(__DIR__ . '/..');
        if (media_existe('membres', $photo, $racine)) {
            return media_url('membres', $photo, $prefixe);
        }
        return null;
    }

    /**
     * Calcule le statut effectif d'une carte (ACTIF, EN_ATTENTE, SUSPENDU, EXPIRE)
     * en combinant le statut d'adhésion du membre, le statut de la carte et la date d'expiration.
     */
    function cslmdb_calculer_statut_effectif($row) {
        $statut_membre = $row['statut'] ?? 'en_attente';
        $statut_carte = $row['statut_carte'] ?? null;
        $date_expiration = $row['date_expiration'] ?? null;

        if ($statut_membre === 'en_attente' || $statut_carte === 'EN_ATTENTE') {
            return [
                'code'        => 'EN_ATTENTE',
                'label'       => 'EN ATTENTE',
                'valide'      => false,
                'badge_class' => 'status-pending',
                'bs_class'    => 'warning text-dark',
                'description' => "Inscription en attente de validation administrative.",
            ];
        }

        if ($statut_membre === 'refuse' || $statut_carte === 'SUSPENDU') {
            return [
                'code'        => 'SUSPENDU',
                'label'       => 'SUSPENDU',
                'valide'      => false,
                'badge_class' => 'status-suspended',
                'bs_class'    => 'danger',
                'description' => !empty($row['motif_suspension'])
                    ? "Carte suspendue : " . $row['motif_suspension']
                    : "Cette carte a été suspendue par l'administration du club.",
            ];
        }

        $est_expiree = ($statut_carte === 'EXPIRE')
            || (!empty($date_expiration) && $date_expiration < date('Y-m-d'));

        if ($est_expiree) {
            return [
                'code'        => 'EXPIRE',
                'label'       => 'EXPIRÉ',
                'valide'      => false,
                'badge_class' => 'status-expired',
                'bs_class'    => 'secondary',
                'description' => "La validité de cette carte pour l'année académique est expirée.",
            ];
        }

        if ($statut_membre === 'valide' && $statut_carte === 'ACTIF') {
            return [
                'code'        => 'ACTIF',
                'label'       => 'ACTIF',
                'valide'      => true,
                'badge_class' => 'status-active',
                'bs_class'    => 'success',
                'description' => "Membre officiellement reconnu et actif au sein du CSLMDB.",
            ];
        }

        return [
            'code'        => 'EN_ATTENTE',
            'label'       => 'EN ATTENTE',
            'valide'      => false,
            'badge_class' => 'status-pending',
            'bs_class'    => 'warning text-dark',
            'description' => "Statut de la carte en attente de confirmation.",
        ];
    }

    /**
     * Valide une inscription et génère automatiquement la carte officielle de manière
     * ATOMIQUE (sans doublon même sous validations simultanées) et IDEMPOTENTE
     * (revalider un membre ne crée jamais une 2e carte ni un autre numéro).
     *
     * @return array ['ok' => bool, 'created' => bool, 'carte' => ?array, 'membre' => ?array, 'erreur' => ?string]
     */
    function cslmdb_valider_et_generer_carte($mysqli, $membre_id, $admin_id = null, $forcer_validation_membre = true) {
        cslmdb_assurer_schema_cartes($mysqli);
        $membre_id = (int) $membre_id;
        if ($membre_id <= 0) {
            return ['ok' => false, 'created' => false, 'carte' => null, 'membre' => null, 'erreur' => "Identifiant membre invalide."];
        }

        $annee_numero = (int) date('Y');
        $annee_academique = cslmdb_annee_academique_actuelle();
        $date_expiration = cslmdb_date_expiration_academique($annee_academique);

        $mysqli->begin_transaction();
        try {
            // 1. Verrouiller la ligne du membre et vérifier les informations obligatoires selon le profil
            $stmtM = $mysqli->prepare("SELECT id, nom, prenom, profile_type, email, telephone, classe, serie, profession, photo, statut, date_candidature FROM membres WHERE id = ? FOR UPDATE");
            $stmtM->bind_param("i", $membre_id);
            $stmtM->execute();
            $membre = $stmtM->get_result()->fetch_assoc();
            $stmtM->close();

            if (!$membre) {
                $mysqli->rollback();
                return ['ok' => false, 'created' => false, 'carte' => null, 'membre' => null, 'erreur' => "Membre introuvable."];
            }

            $profile_type = cslmdb_normaliser_profile_type($membre['profile_type'] ?? 'eleve');
            if (trim((string) $membre['nom']) === '' || trim((string) $membre['prenom']) === '') {
                $mysqli->rollback();
                return ['ok' => false, 'created' => false, 'carte' => null, 'membre' => $membre, 'erreur' => "Informations obligatoires incomplètes (nom ou prénom manquant)."];
            }
            if ($profile_type === 'eleve') {
                if (trim((string) ($membre['classe'] ?? '')) === '' || trim((string) ($membre['serie'] ?? '')) === '') {
                    $mysqli->rollback();
                    return ['ok' => false, 'created' => false, 'carte' => null, 'membre' => $membre, 'erreur' => "Informations obligatoires incomplètes (classe ou série manquante pour cet élève)."];
                }
            } else {
                if (trim((string) ($membre['profession'] ?? '')) === '') {
                    $mysqli->rollback();
                    return ['ok' => false, 'created' => false, 'carte' => null, 'membre' => $membre, 'erreur' => "Informations obligatoires incomplètes (profession ou fonction manquante)."];
                }
            }

            // 2. Mettre à jour le statut d'inscription du membre si demandé
            if ($forcer_validation_membre && $membre['statut'] !== 'valide') {
                $stmtUpM = $mysqli->prepare("UPDATE membres SET statut = 'valide' WHERE id = ?");
                $stmtUpM->bind_param("i", $membre_id);
                $stmtUpM->execute();
                $stmtUpM->close();
                $membre['statut'] = 'valide';
            }

            // 3. Vérifier si une carte existe déjà (IDEMPOTENCE stricte)
            $stmtC = $mysqli->prepare("SELECT * FROM cartes_membres WHERE membre_id = ? FOR UPDATE");
            $stmtC->bind_param("i", $membre_id);
            $stmtC->execute();
            $carteExistante = $stmtC->get_result()->fetch_assoc();
            $stmtC->close();

            if ($carteExistante) {
                // Réactiver la carte existante sans JAMAIS changer numero_membre ni token_verification
                if ($carteExistante['statut_carte'] !== 'ACTIF' || !empty($carteExistante['motif_suspension'])) {
                    $stmtReact = $mysqli->prepare("UPDATE cartes_membres SET statut_carte = 'ACTIF', motif_suspension = NULL, updated_at = NOW() WHERE id = ?");
                    $stmtReact->bind_param("i", $carteExistante['id']);
                    $stmtReact->execute();
                    $stmtReact->close();
                    $carteExistante['statut_carte'] = 'ACTIF';
                    $carteExistante['motif_suspension'] = null;
                }
                $mysqli->commit();
                return [
                    'ok'      => true,
                    'created' => false,
                    'carte'   => $carteExistante,
                    'membre'  => $membre,
                    'erreur'  => null,
                ];
            }

            // 4. Attribution ATOMIQUE du prochain numéro CSLMDB-YYYY-NNNN
            $stmtInit = $mysqli->prepare("INSERT IGNORE INTO compteurs_cartes (annee, dernier_numero) VALUES (?, 0)");
            $stmtInit->bind_param("i", $annee_numero);
            $stmtInit->execute();
            $stmtInit->close();

            $stmtSeq = $mysqli->prepare("SELECT dernier_numero FROM compteurs_cartes WHERE annee = ? FOR UPDATE");
            $stmtSeq->bind_param("i", $annee_numero);
            $stmtSeq->execute();
            $seqRow = $stmtSeq->get_result()->fetch_assoc();
            $stmtSeq->close();

            $prochain = ((int) ($seqRow['dernier_numero'] ?? 0)) + 1;

            // Filet de sécurité supplémentaire si des cartes avaient été insérées hors compteur
            $prefixe_num = sprintf('CSLMDB-%04d-', $annee_numero);
            $like_num = $prefixe_num . '%';
            $stmtMax = $mysqli->prepare("SELECT MAX(CAST(SUBSTRING(numero_membre, 13) AS UNSIGNED)) AS max_seq FROM cartes_membres WHERE numero_membre LIKE ?");
            $stmtMax->bind_param("s", $like_num);
            $stmtMax->execute();
            $maxRow = $stmtMax->get_result()->fetch_assoc();
            $stmtMax->close();
            $maxExistant = (int) ($maxRow['max_seq'] ?? 0);
            if ($prochain <= $maxExistant) {
                $prochain = $maxExistant + 1;
            }

            $stmtUpSeq = $mysqli->prepare("UPDATE compteurs_cartes SET dernier_numero = ?, updated_at = NOW() WHERE annee = ?");
            $stmtUpSeq->bind_param("ii", $prochain, $annee_numero);
            $stmtUpSeq->execute();
            $stmtUpSeq->close();

            $numero_membre = sprintf('CSLMDB-%04d-%04d', $annee_numero, $prochain);
            $token_verification = bin2hex(random_bytes(16)); // 32 caractères hexadécimaux aléatoires (128 bits)

            // 5. Enregistrer la carte numérique en base
            $stmtIns = $mysqli->prepare("
                INSERT INTO cartes_membres
                    (membre_id, numero_membre, token_verification, statut_carte, annee_academique, date_emission, date_expiration, valide_par_admin_id)
                VALUES
                    (?, ?, ?, 'ACTIF', ?, NOW(), ?, ?)
            ");
            $admin_id_val = $admin_id !== null ? (int) $admin_id : null;
            $stmtIns->bind_param("issssi", $membre_id, $numero_membre, $token_verification, $annee_academique, $date_expiration, $admin_id_val);
            $stmtIns->execute();
            $carte_id = (int) $mysqli->insert_id;
            $stmtIns->close();

            $stmtGet = $mysqli->prepare("SELECT * FROM cartes_membres WHERE id = ?");
            $stmtGet->bind_param("i", $carte_id);
            $stmtGet->execute();
            $nouvelleCarte = $stmtGet->get_result()->fetch_assoc();
            $stmtGet->close();

            $mysqli->commit();
            return [
                'ok'      => true,
                'created' => true,
                'carte'   => $nouvelleCarte,
                'membre'  => $membre,
                'erreur'  => null,
            ];
        } catch (Throwable $e) {
            $mysqli->rollback();
            error_log('CSLMDB erreur génération carte: ' . $e->getMessage());
            return [
                'ok'      => false,
                'created' => false,
                'carte'   => null,
                'membre'  => null,
                'erreur'  => "Erreur interne lors de la génération de la carte.",
            ];
        }
    }

    /**
     * Synchronise le statut d'une carte existante lorsque le statut du membre change (dévalider / refuser).
     * Conserve toujours le même numéro de membre pour préserver l'idempotence.
     */
    function cslmdb_synchroniser_statut_carte_membre($mysqli, $membre_id, $nouveau_statut_membre) {
        cslmdb_assurer_schema_cartes($mysqli);
        $membre_id = (int) $membre_id;
        if ($nouveau_statut_membre === 'en_attente') {
            $stmt = $mysqli->prepare("UPDATE cartes_membres SET statut_carte = 'EN_ATTENTE', updated_at = NOW() WHERE membre_id = ?");
            $stmt->bind_param("i", $membre_id);
            $stmt->execute();
            $stmt->close();
        } elseif ($nouveau_statut_membre === 'refuse') {
            $motif = "Adhésion refusée ou révoquée";
            $stmt = $mysqli->prepare("UPDATE cartes_membres SET statut_carte = 'SUSPENDU', motif_suspension = ?, updated_at = NOW() WHERE membre_id = ?");
            $stmt->bind_param("si", $motif, $membre_id);
            $stmt->execute();
            $stmt->close();
        }
    }

    /**
     * Suspend une carte existante (enregistré en base et immédiatement invalide au scan QR).
     */
    function cslmdb_suspendre_carte($mysqli, $membre_id, $motif = '') {
        cslmdb_assurer_schema_cartes($mysqli);
        $membre_id = (int) $membre_id;
        $motif_clean = trim((string) $motif);
        if ($motif_clean === '') {
            $motif_clean = null;
        }
        $stmt = $mysqli->prepare("UPDATE cartes_membres SET statut_carte = 'SUSPENDU', motif_suspension = ?, updated_at = NOW() WHERE membre_id = ?");
        $stmt->bind_param("si", $motif_clean, $membre_id);
        $ok = $stmt->execute() && $stmt->affected_rows >= 0;
        $stmt->close();
        return $ok;
    }

    /**
     * Réactive une carte suspendue ou expirée et assure que le membre est bien validé.
     */
    function cslmdb_reactiver_carte($mysqli, $membre_id) {
        cslmdb_assurer_schema_cartes($mysqli);
        $membre_id = (int) $membre_id;
        $annee_acad = cslmdb_annee_academique_actuelle();
        $date_exp = cslmdb_date_expiration_academique($annee_acad);

        $mysqli->begin_transaction();
        try {
            $stmtM = $mysqli->prepare("UPDATE membres SET statut = 'valide' WHERE id = ?");
            $stmtM->bind_param("i", $membre_id);
            $stmtM->execute();
            $stmtM->close();

            $stmtC = $mysqli->prepare("
                UPDATE cartes_membres
                SET statut_carte = 'ACTIF',
                    motif_suspension = NULL,
                    date_expiration = CASE WHEN date_expiration IS NULL OR date_expiration < CURDATE() THEN ? ELSE date_expiration END,
                    updated_at = NOW()
                WHERE membre_id = ?
            ");
            $stmtC->bind_param("si", $date_exp, $membre_id);
            $stmtC->execute();
            $stmtC->close();

            $mysqli->commit();
            return true;
        } catch (Throwable $e) {
            $mysqli->rollback();
            return false;
        }
    }

    /**
     * Marque une carte comme expirée.
     */
    function cslmdb_expirer_carte($mysqli, $membre_id) {
        cslmdb_assurer_schema_cartes($mysqli);
        $membre_id = (int) $membre_id;
        $stmt = $mysqli->prepare("UPDATE cartes_membres SET statut_carte = 'EXPIRE', updated_at = NOW() WHERE membre_id = ?");
        $stmt->bind_param("i", $membre_id);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    /**
     * Réédite une carte existante SANS changer son numéro de membre ni créer de doublon.
     */
    function cslmdb_reediter_carte($mysqli, $membre_id, $admin_id = null) {
        cslmdb_assurer_schema_cartes($mysqli);
        $membre_id = (int) $membre_id;
        $annee_acad = cslmdb_annee_academique_actuelle();
        $date_exp = cslmdb_date_expiration_academique($annee_acad);

        $stmt = $mysqli->prepare("
            UPDATE cartes_membres
            SET date_reedition = NOW(),
                nb_reeditions = nb_reeditions + 1,
                annee_academique = ?,
                date_expiration = ?,
                valide_par_admin_id = COALESCE(?, valide_par_admin_id),
                updated_at = NOW()
            WHERE membre_id = ?
        ");
        $admin_val = $admin_id !== null ? (int) $admin_id : null;
        $stmt->bind_param("ssii", $annee_acad, $date_exp, $admin_val, $membre_id);
        $ok = $stmt->execute() && $stmt->affected_rows > 0;
        $stmt->close();
        return $ok;
    }

    /**
     * Génère les cartes manquantes pour tous les membres déjà validés.
     */
    function cslmdb_generer_cartes_membres_valides_manquantes($mysqli, $admin_id = null) {
        cslmdb_assurer_schema_cartes($mysqli);
        $sql = "
            SELECT m.id
            FROM membres m
            LEFT JOIN cartes_membres c ON c.membre_id = m.id
            WHERE m.statut = 'valide' AND c.id IS NULL
            ORDER BY m.date_candidature ASC, m.id ASC
        ";
        $res = $mysqli->query($sql);
        $crees = 0;
        $erreurs = 0;
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $out = cslmdb_valider_et_generer_carte($mysqli, (int) $r['id'], $admin_id, false);
                if ($out['ok'] && $out['created']) {
                    $crees++;
                } elseif (!$out['ok']) {
                    $erreurs++;
                }
            }
        }
        return ['crees' => $crees, 'erreurs' => $erreurs];
    }

    /**
     * Récupère les données complètes (membre + carte) pour un membre donné.
     */
    function cslmdb_obtenir_carte_par_membre($mysqli, $membre_id) {
        cslmdb_assurer_schema_cartes($mysqli);
        $membre_id = (int) $membre_id;
        $stmt = $mysqli->prepare("
            SELECT
                m.id AS membre_id, m.nom, m.prenom, m.profile_type, m.email, m.telephone, m.classe, m.serie, m.profession, m.photo, m.statut, m.date_candidature,
                c.id AS carte_id, c.numero_membre, c.token_verification, c.statut_carte,
                c.annee_academique, c.date_emission, c.date_expiration, c.date_reedition,
                c.nb_reeditions, c.motif_suspension, c.afficher_photo_publique
            FROM membres m
            LEFT JOIN cartes_membres c ON c.membre_id = m.id
            WHERE m.id = ?
            LIMIT 1
        ");
        $stmt->bind_param("i", $membre_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    /**
     * Vérification publique par jeton QR.
     * PROJECTION MINIMALE STRICTEMENT SÉCURISÉE : n'expose jamais l'e-mail, le téléphone ni le mot de passe.
     */
    function cslmdb_verifier_carte_par_token($mysqli, $token) {
        cslmdb_assurer_schema_cartes($mysqli);
        $token = trim((string) $token);
        if (!preg_match('/^[a-f0-9]{16,64}$/i', $token)) {
            return null;
        }

        $stmt = $mysqli->prepare("
            SELECT
                m.nom, m.prenom, m.profile_type, m.classe, m.serie, m.profession, m.photo, m.statut,
                c.numero_membre, c.token_verification, c.statut_carte,
                c.annee_academique, c.date_emission, c.date_expiration,
                c.date_reedition, c.motif_suspension, c.afficher_photo_publique
            FROM cartes_membres c
            INNER JOIN membres m ON m.id = c.membre_id
            WHERE c.token_verification = ?
            LIMIT 1
        ");
        $stmt->bind_param("s", $token);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return null;
        }

        $effectif = cslmdb_calculer_statut_effectif($row);
        $photo_autorisee = ((int) ($row['afficher_photo_publique'] ?? 1)) === 1;
        $photo_url = $photo_autorisee ? cslmdb_url_photo_membre($row['photo'] ?? null, '') : null;
        $profile_type = cslmdb_normaliser_profile_type($row['profile_type'] ?? 'eleve');

        return [
            'prenom'           => $row['prenom'],
            'nom'              => $row['nom'],
            'profile_type'     => $profile_type,
            'profile_label'    => cslmdb_label_profile_type($profile_type),
            'classe'           => cslmdb_formater_classe($row['classe'] ?? ''),
            'serie'            => (string) ($row['serie'] ?? ''),
            'profession'       => (string) ($row['profession'] ?? ''),
            'numero_membre'    => $row['numero_membre'],
            'annee_academique' => $row['annee_academique'],
            'date_emission'    => $row['date_emission'],
            'date_expiration'  => $row['date_expiration'],
            'date_reedition'   => $row['date_reedition'],
            'photo_autorisee'  => $photo_autorisee,
            'photo_url'        => $photo_url,
            'statut_code'      => $effectif['code'],
            'statut_label'     => $effectif['label'],
            'est_valide'       => $effectif['valide'],
            'badge_class'      => $effectif['badge_class'],
            'bs_class'         => $effectif['bs_class'],
            'description'      => $effectif['description'],
        ];
    }

    /**
     * Prépare le tableau JSON propre pour le composant visuel + export HD PNG/PDF (js/carte-membre.js).
     */
    function cslmdb_preparer_payload_carte($row, $prefixe = '') {
        $effectif = cslmdb_calculer_statut_effectif($row);
        $photo_url = cslmdb_url_photo_membre($row['photo'] ?? null, $prefixe);
        $profile_type = cslmdb_normaliser_profile_type($row['profile_type'] ?? 'eleve');

        // Si la photo est stockée sur un domaine externe (ex. Vercel Blob), passer par le proxy same-origin
        // afin que le rendu Canvas / PDF ne soit jamais bloqué par CORS.
        $photo_canvas_url = $photo_url;
        if ($photo_url && preg_match('#^https?://#i', $photo_url) && !empty($row['token_verification'])) {
            $photo_canvas_url = $prefixe . 'media-photo.php?t=' . rawurlencode($row['token_verification']);
        }

        return [
            'membreId'         => (int) ($row['membre_id'] ?? $row['id'] ?? 0),
            'prenom'           => (string) ($row['prenom'] ?? ''),
            'nom'              => (string) ($row['nom'] ?? ''),
            'profileType'      => $profile_type,
            'profileLabel'     => cslmdb_label_profile_type($profile_type),
            'email'            => !empty($row['email']) ? (string) $row['email'] : 'Non renseigné',
            'classe'           => cslmdb_formater_classe($row['classe'] ?? ''),
            'serie'            => (string) ($row['serie'] ?? ''),
            'profession'       => (string) ($row['profession'] ?? ''),
            'numeroMembre'     => (string) ($row['numero_membre'] ?? ''),
            'statutCode'       => $effectif['code'],
            'statutLabel'      => $effectif['label'],
            'estValide'        => $effectif['valide'],
            'anneeAcademique'  => (string) ($row['annee_academique'] ?? cslmdb_annee_academique_actuelle()),
            'dateEmission'     => !empty($row['date_emission']) ? date('d/m/Y', strtotime($row['date_emission'])) : date('d/m/Y'),
            'dateExpiration'   => !empty($row['date_expiration']) ? date('d/m/Y', strtotime($row['date_expiration'])) : '',
            'dateReedition'    => !empty($row['date_reedition']) ? date('d/m/Y', strtotime($row['date_reedition'])) : '',
            'nbReeditions'     => (int) ($row['nb_reeditions'] ?? 0),
            'photoUrl'         => $photo_canvas_url ?: ($prefixe . 'assets/default-avatar.svg'),
            'hasPhoto'         => $photo_url !== null,
            'logoUrl'          => $prefixe . 'assets/logo-cslmdb.png',
            'verificationUrl'  => !empty($row['token_verification']) ? cslmdb_url_verification_carte($row['token_verification']) : '',
            'token'            => (string) ($row['token_verification'] ?? ''),
        ];
    }

    /**
     * Retourne les statistiques des membres par type de profil pour l'administration.
     */
    function cslmdb_statistiques_profils($mysqli) {
        cslmdb_assurer_schema_cartes($mysqli);
        $stats = [
            'total'      => 0,
            'eleve'      => 0,
            'professeur' => 0,
            'autre'      => 0,
        ];
        try {
            $res = $mysqli->query("SELECT COALESCE(profile_type, 'eleve') AS pt, COUNT(*) AS cnt FROM membres GROUP BY pt");
            if ($res) {
                while ($r = $res->fetch_assoc()) {
                    $pt = cslmdb_normaliser_profile_type($r['pt'] ?? 'eleve');
                    $cnt = (int) ($r['cnt'] ?? 0);
                    $stats[$pt] += $cnt;
                    $stats['total'] += $cnt;
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB stats profils error: ' . $e->getMessage());
        }
        return $stats;
    }

    /**
     * Retourne les statistiques des cartes pour le tableau de bord administrateur.
     */
    function cslmdb_statistiques_cartes($mysqli) {
        cslmdb_assurer_schema_cartes($mysqli);
        $stats = [
            'total_cartes'       => 0,
            'actifs'             => 0,
            'suspendus'          => 0,
            'expires'            => 0,
            'en_attente'         => 0,
            'valides_sans_carte' => 0,
        ];

        $sql = "
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN m.statut = 'valide' AND c.statut_carte = 'ACTIF' AND (c.date_expiration IS NULL OR c.date_expiration >= CURDATE()) THEN 1 ELSE 0 END) AS actifs,
                SUM(CASE WHEN m.statut = 'refuse' OR c.statut_carte = 'SUSPENDU' THEN 1 ELSE 0 END) AS suspendus,
                SUM(CASE WHEN m.statut = 'valide' AND c.statut_carte <> 'SUSPENDU' AND (c.statut_carte = 'EXPIRE' OR (c.date_expiration IS NOT NULL AND c.date_expiration < CURDATE())) THEN 1 ELSE 0 END) AS expires,
                SUM(CASE WHEN m.statut = 'en_attente' OR c.statut_carte = 'EN_ATTENTE' THEN 1 ELSE 0 END) AS en_attente
            FROM cartes_membres c
            INNER JOIN membres m ON m.id = c.membre_id
        ";
        $res = $mysqli->query($sql);
        if ($res && ($row = $res->fetch_assoc())) {
            $stats['total_cartes'] = (int) $row['total'];
            $stats['actifs']       = (int) $row['actifs'];
            $stats['suspendus']    = (int) $row['suspendus'];
            $stats['expires']      = (int) $row['expires'];
            $stats['en_attente']   = (int) $row['en_attente'];
        }

        $resMissing = $mysqli->query("
            SELECT COUNT(*) AS cnt
            FROM membres m
            LEFT JOIN cartes_membres c ON c.membre_id = m.id
            WHERE m.statut = 'valide' AND c.id IS NULL
        ");
        if ($resMissing && ($r2 = $resMissing->fetch_assoc())) {
            $stats['valides_sans_carte'] = (int) $r2['cnt'];
        }

        return $stats;
    }
}
