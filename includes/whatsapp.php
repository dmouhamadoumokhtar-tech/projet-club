<?php
/**
 * Intégration officielle Meta WhatsApp Cloud API (v19.0) — CSLMDB
 * Variables d'environnement requises :
 *   WHATSAPP_PHONE_NUMBER_ID
 *   WHATSAPP_ACCESS_TOKEN
 */

if (!function_exists('cslmdb_whatsapp_est_configure')) {
    function cslmdb_whatsapp_est_configure() {
        $phoneId = trim((string) (getenv('WHATSAPP_PHONE_NUMBER_ID') ?: ''));
        $token = trim((string) (getenv('WHATSAPP_ACCESS_TOKEN') ?: ''));
        return ($phoneId !== '' && $token !== '');
    }
}

if (!function_exists('cslmdb_whatsapp_formater_numero_sn')) {
    /**
     * Formate un numéro sénégalais pour l'API WhatsApp Cloud (ex: "+221 77 123 45 67" ou "77 123 45 67" -> "221771234567").
     */
    function cslmdb_whatsapp_formater_numero_sn($telephone) {
        $clean = preg_replace('/[^\d+]/', '', trim((string) $telephone));
        $clean = ltrim((string) $clean, '+');
        if (strpos($clean, '00') === 0) {
            $clean = substr($clean, 2);
        }
        if ($clean === '') {
            return '';
        }
        if (strlen($clean) === 9 && preg_match('/^7[05678]\d{7}$/', $clean)) {
            $clean = '221' . $clean;
        }
        if (!preg_match('/^\d{8,15}$/', $clean)) {
            return '';
        }
        return $clean;
    }
}

if (!function_exists('cslmdb_whatsapp_envoyer_template')) {
    /**
     * Envoie un message modèle (template) via Meta WhatsApp Cloud API v19.0.
     *
     * @param string $telephone Numéro brut ou formaté
     * @param string $templateName 'inscription_enregistree' | 'inscription_validee'
     * @param array  $variables Liste ordonnée des valeurs {{1}}, {{2}}, ...
     * @param string $langCode Code langue du modèle ('fr')
     * @return array ['ok' => bool, 'configured' => bool, 'status' => int, 'error' => string]
     */
    function cslmdb_whatsapp_envoyer_template($telephone, $templateName, array $variables = [], $langCode = 'fr') {
        $phoneId = trim((string) (getenv('WHATSAPP_PHONE_NUMBER_ID') ?: ''));
        $token = trim((string) (getenv('WHATSAPP_ACCESS_TOKEN') ?: ''));

        if ($phoneId === '' || $token === '') {
            return [
                'ok'         => false,
                'configured' => false,
                'status'     => 0,
                'error'      => 'WhatsApp Cloud API à configurer (WHATSAPP_PHONE_NUMBER_ID / WHATSAPP_ACCESS_TOKEN manquants).',
            ];
        }

        $to = cslmdb_whatsapp_formater_numero_sn($telephone);
        if ($to === '') {
            return [
                'ok'         => false,
                'configured' => true,
                'status'     => 0,
                'error'      => 'Numéro WhatsApp invalide.',
            ];
        }

        if (!function_exists('curl_init')) {
            return [
                'ok'         => false,
                'configured' => true,
                'status'     => 0,
                'error'      => 'Extension cURL PHP indisponible.',
            ];
        }

        $params = [];
        foreach ($variables as $val) {
            $params[] = [
                'type' => 'text',
                'text' => (string) $val,
            ];
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to'                => $to,
            'type'              => 'template',
            'template'          => [
                'name'       => (string) $templateName,
                'language'   => ['code' => (string) $langCode],
                'components' => empty($params) ? [] : [[
                    'type'       => 'body',
                    'parameters' => $params,
                ]],
            ],
        ];

        $url = 'https://graph.facebook.com/v19.0/' . rawurlencode($phoneId) . '/messages';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
            ],
        ]);

        $response = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false) {
            error_log('CSLMDB WhatsApp cURL error: ' . $curlErr);
            return ['ok' => false, 'configured' => true, 'status' => 0, 'error' => $curlErr ?: 'Erreur réseau WhatsApp'];
        }

        if ($httpCode >= 200 && $httpCode < 300) {
            return ['ok' => true, 'configured' => true, 'status' => $httpCode, 'error' => ''];
        }

        error_log('CSLMDB WhatsApp API HTTP ' . $httpCode . ': ' . $response);
        return ['ok' => false, 'configured' => true, 'status' => $httpCode, 'error' => 'HTTP ' . $httpCode . ' — ' . $response];
    }
}

if (!function_exists('cslmdb_whatsapp_envoyer_inscription_enregistree')) {
    /**
     * Envoie le modèle "inscription_enregistree" ({{1}} = Prénom Nom).
     */
    function cslmdb_whatsapp_envoyer_inscription_enregistree($telephone, $nomComplet) {
        return cslmdb_whatsapp_envoyer_template(
            $telephone,
            'inscription_enregistree',
            [trim((string) $nomComplet)],
            'fr'
        );
    }
}

if (!function_exists('cslmdb_whatsapp_envoyer_inscription_validee')) {
    /**
     * Envoie le modèle "inscription_validee" ({{1}} = Prénom Nom, {{2}} = URL de connexion).
     */
    function cslmdb_whatsapp_envoyer_inscription_validee($telephone, $nomComplet, $urlConnexion = '') {
        $url = trim((string) $urlConnexion);
        if ($url === '' && function_exists('cslmdb_base_url')) {
            $url = rtrim(cslmdb_base_url(), '/') . '/connexion.php';
        }
        return cslmdb_whatsapp_envoyer_template(
            $telephone,
            'inscription_validee',
            [trim((string) $nomComplet), $url],
            'fr'
        );
    }
}
