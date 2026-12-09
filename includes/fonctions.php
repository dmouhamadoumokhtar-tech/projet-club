<?php
/**
 * Fonctions utilitaires globales pour l'application CSLMDB.
 */

if (!function_exists('nettoyer')) {
    /**
     * Nettoie une entrée utilisateur avant validation / stockage en base.
     * Ne fait PAS d'encodage HTML (l'échappement se fait uniquement à l'affichage via e()).
     */
    function nettoyer($donnee) {
        return trim((string) ($donnee ?? ''));
    }
}

if (!function_exists('e')) {
    /**
     * Échappe proprement une chaîne pour l'affichage HTML sans double-encodage
     * des anciennes entrées déjà encodées en base (ex. l&#039;année, &amp;JDAS).
     */
    function e($str) {
        $decoded = html_entity_decode((string) ($str ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return htmlspecialchars($decoded, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('estConnecte')) {
    /**
     * Vérifie si un utilisateur (membre ou administrateur) est connecté.
     */
    function estConnecte() {
        return (isset($_SESSION['utilisateur_id']) && !empty($_SESSION['utilisateur_id']))
            || (isset($_SESSION['admin_id']) && !empty($_SESSION['admin_id']));
    }
}

if (!function_exists('estAdmin')) {
    /**
     * Vérifie si l'utilisateur est un administrateur authentifié.
     */
    function estAdmin() {
        return isset($_SESSION['role']) && $_SESSION['role'] === 'admin' && !empty($_SESSION['admin_id']);
    }
}

if (!function_exists('rediriger')) {
    function rediriger($url) {
        header("Location: $url");
        exit();
    }
}

if (!function_exists('getClasseAlerte')) {
    function getClasseAlerte($type) {
        switch ($type) {
            case 'success':
                return 'alert-success';
            case 'error':
            case 'danger':
                return 'alert-danger';
            case 'info':
                return 'alert-info';
            case 'warning':
                return 'alert-warning';
            default:
                return 'alert-info';
        }
    }
}

if (!function_exists('formaterDate')) {
    function formaterDate($date) {
        if (empty($date)) {
            return '—';
        }
        $timestamp = strtotime((string) $date);
        return $timestamp ? date('d/m/Y', $timestamp) : '—';
    }
}

if (!function_exists('genererSlug')) {
    function genererSlug($texte) {
        $texte = mb_strtolower((string) $texte, 'UTF-8');
        $texte = str_replace(
            ['à','á','â','ã','ä','ç','è','é','ê','ë','ì','í','î','ï','ñ','ò','ó','ô','õ','ö','ù','ú','û','ü','ý','ÿ'],
            ['a','a','a','a','a','c','e','e','e','e','i','i','i','i','n','o','o','o','o','o','u','u','u','u','y','y'],
            $texte
        );
        $texte = preg_replace('/[^a-z0-9\-]/', '-', $texte);
        $texte = preg_replace('/-+/', '-', $texte);
        return trim($texte, '-');
    }
}

if (!function_exists('estEmailValide')) {
    function estEmailValide($email) {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}

if (!function_exists('normaliserTelephone')) {
    /**
     * Normalise un numéro de téléphone sénégalais en 9 chiffres (ex: 771234567).
     */
    function normaliserTelephone($telephone) {
        $clean = preg_replace('/[\s.\-()]+/', '', trim((string) ($telephone ?? '')));
        $clean = preg_replace('/^(?:\+|00)?221/', '', $clean);
        return $clean;
    }
}

if (!function_exists('estTelephoneValide')) {
    function estTelephoneValide($telephone) {
        $clean = normaliserTelephone($telephone);
        return preg_match('/^(77|78|76|70|75)[0-9]{7}$/', $clean) === 1;
    }
}

if (!function_exists('estUrlHttpValide')) {
    /**
     * Autorise uniquement les URLs http:// ou https:// (bloque javascript:, data:, etc.).
     */
    function estUrlHttpValide($url) {
        $url = trim((string) ($url ?? ''));
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true);
    }
}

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

if (!function_exists('cslmdb_csrf_input')) {
    function cslmdb_csrf_input() {
        return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(cslmdb_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
    }
}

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

if (!function_exists('cslmdb_normaliser_classe_pour_bdd')) {
    /**
     * Adapte la valeur de `classe` à la définition ENUM réelle de la table `membres`
     * (compatibilité transparente entre TiDB/sauvegarde sans accents et schémas avec accents).
     */
    function cslmdb_normaliser_classe_pour_bdd($mysqli, $classe) {
        static $valeurs_enum = null;
        $classe = trim((string) $classe);
        if ($classe === '') {
            return '';
        }

        // Normalisation canonique (avec accents)
        $canon = [
            'seconde'   => 'Seconde',
            'premiere'  => 'Première',
            'première'  => 'Première',
            'terminal'  => 'Terminale',
            'terminale' => 'Terminale',
            'superieur' => 'Supérieur',
            'supérieur' => 'Supérieur',
        ];
        $cle = mb_strtolower($classe, 'UTF-8');
        if (!isset($canon[$cle])) {
            return '';
        }
        $accentue = $canon[$cle];
        $sans_accent = [
            'Seconde'   => 'Seconde',
            'Première'  => 'Premiere',
            'Terminale' => 'Terminal',
            'Supérieur' => 'Superieur',
        ][$accentue];

        if ($valeurs_enum === null && $mysqli) {
            $valeurs_enum = [];
            try {
                $res = $mysqli->query("SHOW COLUMNS FROM membres LIKE 'classe'");
                if ($res && ($col = $res->fetch_assoc())) {
                    if (preg_match_all("/'([^']+)'/", (string) ($col['Type'] ?? ''), $m)) {
                        $valeurs_enum = $m[1];
                    }
                }
            } catch (Throwable $e) {
                $valeurs_enum = [];
            }
        }

        if (!empty($valeurs_enum)) {
            if (in_array($accentue, $valeurs_enum, true)) {
                return $accentue;
            }
            if (in_array($sans_accent, $valeurs_enum, true)) {
                return $sans_accent;
            }
        }

        return $sans_accent;
    }
}

if (!function_exists('getNombreMembresParStatut')) {
    function getNombreMembresParStatut($mysqli, $statut) {
        $stmt = $mysqli->prepare("SELECT COUNT(*) FROM membres WHERE statut = ?");
        $stmt->bind_param("s", $statut);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_row();
        return $row ? (int) $row[0] : 0;
    }
}

if (!function_exists('tronquerTexte')) {
    /**
     * Tronque proprement un texte UTF-8 (multi-octets) AVANT échappement HTML.
     */
    function tronquerTexte($texte, $longueur = 150) {
        $texte = html_entity_decode((string) ($texte ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (mb_strlen($texte, 'UTF-8') <= $longueur) {
            return $texte;
        }
        $tronque = mb_substr($texte, 0, $longueur, 'UTF-8');
        $position = mb_strrpos($tronque, ' ', 0, 'UTF-8');
        if ($position !== false && $position > (int) ($longueur * 0.5)) {
            $tronque = mb_substr($tronque, 0, $position, 'UTF-8');
        }
        return rtrim($tronque) . '...';
    }
}

if (!function_exists('cslmdb_frais_inscription_par_profil')) {
    /**
     * Retourne les frais d'adhésion applicables selon le type de profil
     * (500 F CFA pour les élèves, 5 000 F CFA pour les professeurs et autres membres).
     */
    function cslmdb_frais_inscription_par_profil($profile_type) {
        $type = strtolower(trim((string) ($profile_type ?? 'eleve')));
        if ($type === 'professeur' || $type === 'autre') {
            return [
                'montant' => 5000,
                'libelle' => '5 000 F CFA',
                'profil'  => ($type === 'professeur') ? 'Professeur' : 'Autre membre',
            ];
        }
        return [
            'montant' => 500,
            'libelle' => '500 F CFA',
            'profil'  => 'Élève',
        ];
    }
}
