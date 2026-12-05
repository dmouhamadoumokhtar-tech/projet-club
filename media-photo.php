<?php
/**
 * Proxy same-origin sécurisé pour servir la photo d'un membre lors du rendu Canvas/PDF
 * (évite les blocages CORS lorsque la photo est stockée sur Vercel Blob).
 *
 * Autorise l'accès uniquement si :
 * - un jeton de carte valide (?t=...) est fourni ET (la photo publique est autorisée,
 *   OU l'utilisateur connecté est ce membre, OU l'utilisateur est administrateur).
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/fonctions.php';
require_once __DIR__ . '/includes/cartes_membres.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$token = trim((string) ($_GET['t'] ?? ''));
if (!preg_match('/^[a-f0-9]{16,64}$/i', $token)) {
    http_response_code(400);
    exit;
}

cslmdb_assurer_schema_cartes($mysqli);

$stmt = $mysqli->prepare("
    SELECT m.id AS membre_id, m.photo, c.afficher_photo_publique
    FROM cartes_membres c
    INNER JOIN membres m ON m.id = c.membre_id
    WHERE c.token_verification = ?
    LIMIT 1
");
$stmt->bind_param("s", $token);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row || empty($row['photo'])) {
    header('Location: assets/default-avatar.svg');
    exit;
}

$est_proprietaire = estConnecte() && ((int) $_SESSION['utilisateur_id'] === (int) $row['membre_id']);
$est_admin = estAdmin() && isset($_SESSION['admin_id']);
$publique = ((int) $row['afficher_photo_publique']) === 1;

if (!$publique && !$est_proprietaire && !$est_admin) {
    header('Location: assets/default-avatar.svg');
    exit;
}

$photo = (string) $row['photo'];

// Fichier local dans uploads/membres/
if (!preg_match('#^https?://#i', $photo)) {
    $chemin = realpath(__DIR__ . '/uploads/membres/' . basename($photo));
    $dossier = realpath(__DIR__ . '/uploads/membres');
    if ($chemin && $dossier && strpos($chemin, $dossier) === 0 && is_file($chemin)) {
        $info = @getimagesize($chemin);
        $mime = $info['mime'] ?? 'image/jpeg';
        header('Content-Type: ' . $mime);
        header('Cache-Control: private, max-age=3600');
        readfile($chemin);
        exit;
    }
    header('Location: assets/default-avatar.svg');
    exit;
}

// URL distante autorisée (Vercel Blob du projet uniquement — anti-SSRF)
$prefixe_blob = blob_actif() ? blob_url_prefix() : 'https://';
$host = strtolower((string) parse_url($photo, PHP_URL_HOST));
if (!preg_match('/\.public\.blob\.vercel-storage\.com$/', $host)) {
    http_response_code(403);
    exit;
}

$ch = curl_init($photo);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_TIMEOUT        => 15,
]);
$data = curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
curl_close($ch);

if ($code === 200 && $data !== false && strpos($ctype, 'image/') === 0) {
    header('Content-Type: ' . $ctype);
    header('Cache-Control: private, max-age=3600');
    echo $data;
    exit;
}

header('Location: assets/default-avatar.svg');
