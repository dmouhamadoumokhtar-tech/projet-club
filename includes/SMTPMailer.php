<?php
/**
 * Client SMTP fiable (TLS / STARTTLS) conforme RFC 5321 & RFC 5322, sans dépendance externe.
 *
 * Améliorations :
 * - En-têtes RFC complets : Date, Message-ID, To, From encodé UTF-8, Subject RFC 2047
 * - Corps encodé en base64 (élimine les erreurs bare-LF, lignes >998 car. et dot-stuffing)
 * - Mode sendBatch() : réutilise une seule connexion SMTP/TLS pour les envois groupés
 * - Journalisation claire vers error_log (visible dans Vercel Logs) sans jamais exposer le mot de passe
 */
class SMTPMailer {
    private $host;
    private $port;
    private $username;
    private $password;
    private $socket = null;
    private $lastError = '';

    public function __construct($username, $password, $host = null, $port = null) {
        $this->username = trim((string) $username);
        $this->host = $host ?: (defined('SMTP_HOST') ? SMTP_HOST : 'smtp.gmail.com');
        $this->port = (int) ($port ?: (defined('SMTP_PORT') ? SMTP_PORT : 587));
        $pass = trim((string) $password);
        // Pour Gmail App Passwords saisis avec espaces (ex: "xxxx xxxx xxxx xxxx")
        if (stripos($this->host, 'gmail.com') !== false) {
            $pass = preg_replace('/\s+/', '', $pass);
        }
        $this->password = $pass;
    }

    public function getLastError() {
        return $this->lastError;
    }

    /**
     * Envoie un e-mail individuel.
     */
    public function send($to, $subject, $message, $headers = []) {
        $res = $this->sendBatch([$to], $subject, $message, $headers);
        return $res['sent'] === 1;
    }

    /**
     * Envoie le même e-mail à plusieurs destinataires sur UNE seule session SMTP/TLS.
     * Retourne ['sent' => int, 'failed' => int, 'error' => string].
     */
    public function sendBatch(array $recipients, $subject, $message, $headers = []) {
        $items = [];
        foreach ($recipients as $addr) {
            $items[] = [
                'id'      => null,
                'to'      => $addr,
                'subject' => $subject,
                'message' => $message,
            ];
        }
        $res = $this->sendPersonalizedBatch($items, $headers);
        return [
            'sent'   => $res['sent'],
            'failed' => $res['failed'],
            'error'  => $res['error'],
        ];
    }

    /**
     * Envoie des e-mails personnalisés sur UNE seule session SMTP/TLS.
     * Chaque élément de $items : ['id' => mixed, 'to' => string, 'subject' => string, 'message' => string].
     * Retourne ['sent' => int, 'failed' => int, 'sent_ids' => array, 'error' => string].
     */
    public function sendPersonalizedBatch(array $items, array $headers = []) {
        $this->lastError = '';
        $validItems = [];
        foreach ($items as $item) {
            $clean = trim((string) ($item['to'] ?? ''));
            if ($clean === '' || filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $key = strtolower($clean);
            if (!isset($validItems[$key])) {
                $validItems[$key] = [
                    'id'      => $item['id'] ?? null,
                    'to'      => $clean,
                    'subject' => (string) ($item['subject'] ?? ''),
                    'message' => (string) ($item['message'] ?? ''),
                ];
            }
        }
        if (empty($validItems)) {
            $this->lastError = 'Aucun destinataire valide.';
            return ['sent' => 0, 'failed' => 0, 'sent_ids' => [], 'error' => $this->lastError];
        }

        if ($this->username === '' || $this->password === '') {
            $this->lastError = 'Configuration SMTP incomplète (SMTP_USER ou SMTP_PASS manquant).';
            $this->log('ERREUR CONFIG: ' . $this->lastError);
            return ['sent' => 0, 'failed' => count($validItems), 'sent_ids' => [], 'error' => $this->lastError];
        }

        if (!$this->connect()) {
            return ['sent' => 0, 'failed' => count($validItems), 'sent_ids' => [], 'error' => $this->lastError];
        }

        if (!$this->auth()) {
            $this->disconnect();
            return ['sent' => 0, 'failed' => count($validItems), 'sent_ids' => [], 'error' => $this->lastError];
        }

        $sent = 0;
        $failed = 0;
        $sentIds = [];
        $first = true;

        foreach ($validItems as $entry) {
            if (!$first) {
                if (!$this->sendCommand('RSET')) {
                    $failed++;
                    continue;
                }
            }
            $first = false;

            if ($this->sendSingleOnOpenConnection($entry['to'], $entry['subject'], $entry['message'], $headers)) {
                $sent++;
                if ($entry['id'] !== null && $entry['id'] !== '') {
                    $sentIds[] = $entry['id'];
                }
            } else {
                $failed++;
                // Tentative de réinitialisation propre pour le destinataire suivant
                $this->sendCommand('RSET');
            }
        }

        $this->disconnect();
        return ['sent' => $sent, 'failed' => $failed, 'sent_ids' => $sentIds, 'error' => $this->lastError];
    }

    private function sendSingleOnOpenConnection($to, $subject, $message, $headers = []) {
        $safeTo = $this->sanitizeHeaderValue($to);
        $safeFromUser = $this->sanitizeHeaderValue($this->username);

        $fromHeader = isset($headers['From'])
            ? $this->formatAddressHeader($headers['From'], $safeFromUser)
            : $this->formatAddressHeader((defined('SMTP_FROM') ? SMTP_FROM : 'Club Scientifique LMDB') . ' <' . $safeFromUser . '>', $safeFromUser);

        $replyTo = isset($headers['Reply-To'])
            ? $this->sanitizeHeaderValue($headers['Reply-To'])
            : $safeFromUser;

        $domain = 'cslmdb.vercel.app';
        if (strpos($safeFromUser, '@') !== false) {
            $domain = substr(strrchr($safeFromUser, '@'), 1) ?: $domain;
        }
        $msgId = '<' . bin2hex(random_bytes(12)) . '.' . time() . '@' . $domain . '>';

        $finalHeaders = [
            'Date'                      => date('r'),
            'Message-ID'                => $msgId,
            'From'                      => $fromHeader,
            'Reply-To'                  => $replyTo,
            'To'                        => '<' . $safeTo . '>',
            'Subject'                   => $this->encodeMimeHeader($subject),
            'MIME-Version'              => '1.0',
            'Content-Type'              => 'text/html; charset=UTF-8',
            'Content-Transfer-Encoding' => 'base64',
        ];

        // Conserver d'éventuels en-têtes additionnels sûrs
        foreach ($headers as $k => $v) {
            $lk = strtolower((string) $k);
            if (in_array($lk, ['from', 'reply-to', 'to', 'subject', 'date', 'message-id', 'mime-version', 'content-type', 'content-transfer-encoding'], true)) {
                continue;
            }
            $cleanKey = preg_replace('/[^A-Za-z0-9\-]/', '', (string) $k);
            if ($cleanKey !== '') {
                $finalHeaders[$cleanKey] = $this->sanitizeHeaderValue($v);
            }
        }

        if (!$this->sendCommand('MAIL FROM:<' . $safeFromUser . '>')) {
            return false;
        }
        if (!$this->sendCommand('RCPT TO:<' . $safeTo . '>')) {
            return false;
        }
        if (!$this->sendCommand('DATA')) {
            return false;
        }

        $raw = '';
        foreach ($finalHeaders as $key => $val) {
            $raw .= $key . ': ' . $val . "\r\n";
        }
        $raw .= "\r\n";
        $raw .= chunk_split(base64_encode((string) $message), 76, "\r\n");
        $raw .= "\r\n.";

        if (!$this->sendCommand($raw, true)) {
            return false;
        }
        return true;
    }

    private function connect() {
        $context = stream_context_create([
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
                'SNI_enabled'       => true,
                'peer_name'         => $this->host,
            ],
        ]);

        $transport = ($this->port === 465) ? 'ssl://' : 'tcp://';
        $this->socket = @stream_socket_client(
            $transport . $this->host . ':' . $this->port,
            $errno,
            $errstr,
            15,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (!$this->socket) {
            $this->lastError = "Connexion SMTP impossible ({$errno} : {$errstr})";
            $this->log('ERREUR CONNEXION: ' . $this->lastError);
            return false;
        }

        stream_set_timeout($this->socket, 15);
        $banner = $this->getResponse();
        if (substr($banner, 0, 1) !== '2') {
            $this->lastError = 'Bannière SMTP invalide : ' . trim($banner);
            $this->log('ERREUR BANNIERE: ' . $this->lastError);
            $this->disconnect();
            return false;
        }

        $ehloHost = preg_replace('/[^a-zA-Z0-9.\-]/', '', gethostname() ?: 'cslmdb.vercel.app') ?: 'cslmdb.vercel.app';
        if (!$this->sendCommand('EHLO ' . $ehloHost)) {
            $this->disconnect();
            return false;
        }

        if ($this->port !== 465) {
            if (!$this->sendCommand('STARTTLS')) {
                $this->disconnect();
                return false;
            }
            $crypto = @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if (!$crypto) {
                $this->lastError = 'Impossible d\'activer le chiffrement TLS avec le serveur SMTP.';
                $this->log('ERREUR CRYPTO: ' . $this->lastError);
                $this->disconnect();
                return false;
            }
            if (!$this->sendCommand('EHLO ' . $ehloHost)) {
                $this->disconnect();
                return false;
            }
        }

        return true;
    }

    private function auth() {
        if (!$this->sendCommand('AUTH LOGIN')) {
            return false;
        }
        if (!$this->sendCommand(base64_encode($this->username), true)) {
            return false;
        }
        if (!$this->sendCommand(base64_encode($this->password), true)) {
            $this->lastError = 'Authentification SMTP refusée (vérifiez SMTP_USER et SMTP_PASS).';
            return false;
        }
        return true;
    }

    private function disconnect() {
        if (is_resource($this->socket)) {
            @fputs($this->socket, "QUIT\r\n");
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    private function sendCommand($cmd, $isSecretOrData = false) {
        if (!is_resource($this->socket)) {
            $this->lastError = 'Socket SMTP fermée.';
            return false;
        }
        @fputs($this->socket, $cmd . "\r\n");
        $response = $this->getResponse();
        $code = substr($response, 0, 1);

        if ($code !== '2' && $code !== '3') {
            $label = $isSecretOrData ? '[AUTH/DATA]' : substr($cmd, 0, 60);
            $this->lastError = 'Erreur SMTP sur ' . $label . ' : ' . trim($response);
            $this->log($this->lastError);
            return false;
        }
        return true;
    }

    private function getResponse() {
        $response = '';
        while (is_resource($this->socket) && ($str = fgets($this->socket, 515)) !== false) {
            $response .= $str;
            if (strlen($str) >= 4 && $str[3] === ' ') {
                break;
            }
        }
        return $response;
    }

    private function sanitizeHeaderValue($val) {
        return trim(str_replace(["\r", "\n"], '', (string) $val));
    }

    private function encodeMimeHeader($text) {
        $clean = $this->sanitizeHeaderValue($text);
        if ($clean === '') {
            return '';
        }
        if (preg_match('/[^\x20-\x7E]/', $clean)) {
            return '=?UTF-8?B?' . base64_encode($clean) . '?=';
        }
        return $clean;
    }

    private function formatAddressHeader($rawHeader, $fallbackEmail) {
        $clean = $this->sanitizeHeaderValue($rawHeader);
        if (preg_match('/^(.*)<\s*([^<>]+)\s*>$/', $clean, $m)) {
            $name = trim($m[1], " \t\"'");
            $addr = trim($m[2]);
            if ($name !== '') {
                return $this->encodeMimeHeader($name) . ' <' . $addr . '>';
            }
            return '<' . $addr . '>';
        }
        if (filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            return '<' . $clean . '>';
        }
        return $this->encodeMimeHeader($clean) . ' <' . $fallbackEmail . '>';
    }

    private function log($msg) {
        error_log('CSLMDB SMTPMailer: ' . $msg);
    }
}
