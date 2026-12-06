<?php
/**
 * Configuration centralisée de l'envoi d'e-mails (CSLMDB).
 * Les identifiants SMTP doivent être définis dans les variables d'environnement Vercel :
 *   SMTP_USER, SMTP_PASS (ou SMTP_PASSWORD), SMTP_FROM, SMTP_HOST, SMTP_PORT.
 */
if (!defined('CLUB_CONTACT_EMAIL')) {
    define('CLUB_CONTACT_EMAIL', getenv('CLUB_CONTACT_EMAIL') ?: 'clubscientifiquelyceemabadiakh@gmail.com');
}
if (!defined('SMTP_HOST')) {
    define('SMTP_HOST', getenv('SMTP_HOST') ?: 'smtp.gmail.com');
}
if (!defined('SMTP_PORT')) {
    define('SMTP_PORT', (int) (getenv('SMTP_PORT') ?: 587));
}
if (!defined('SMTP_USER')) {
    define('SMTP_USER', getenv('SMTP_USER') ?: 'abibdrame70@gmail.com');
}
if (!defined('SMTP_PASS')) {
    $envPass = getenv('SMTP_PASS');
    if ($envPass === false || trim($envPass) === '') {
        $envPass = getenv('SMTP_PASSWORD');
    }
    define('SMTP_PASS', $envPass !== false ? trim($envPass) : '');
}
if (!defined('SMTP_FROM')) {
    define('SMTP_FROM', getenv('SMTP_FROM') ?: 'Club Scientifique LMDB');
}
