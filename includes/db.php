<?php
/**
 * Connexion à la base de données partagée (MySQL / TiDB Cloud).
 *
 * NOTE DE SÉCURITÉ :
 * Ne jamais réimporter automatiquement un dump SQL contenant DROP TABLE sur chaque requête.
 * L'initialisation initiale doit être faite manuellement via club_scientifique.sql / migrations/.
 */
require_once __DIR__ . '/db_connexion.php';

try {
    $mysqli = cslmdb_connexion_mysql();
    $mysqli->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('CSLMDB DB connection error: ' . $e->getMessage());
    http_response_code(503);
    die('Service temporairement indisponible. Veuillez réessayer dans quelques instants.');
}
