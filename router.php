<?php
/**
 * Routeur léger pour le serveur PHP intégré (Docker / Railway / développement local).
 * Gère les URLs propres /verification-membre/<IDENTIFIANT-SECURISE> et laisse les fichiers statiques/PHP fonctionner normalement.
 */

$uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

// Route publique de vérification par QR code
if (preg_match('#^/verification-membre/([a-f0-9]{16,64})/?$#i', $uri, $matches)) {
    $_GET['token'] = $matches[1];
    require __DIR__ . '/verification-membre.php';
    return true;
}

// Laisser le serveur PHP servir tout fichier existant (CSS, JS, images, PHP, HTML)
$chemin = __DIR__ . $uri;
if ($uri !== '/' && is_file($chemin)) {
    return false;
}

// Par défaut, charger index.php si on demande /
if ($uri === '/' || $uri === '/index.php') {
    require __DIR__ . '/index.php';
    return true;
}

return false;
