<?php
/**
 * Page de déconnexion — CSLMDB
 */
require_once __DIR__ . '/includes/fonctions.php';

session_start();

// Effacer les données d'authentification et régénérer un nouvel identifiant de session propre
$_SESSION = [];
session_regenerate_id(true);

$_SESSION['message'] = "Vous avez été déconnecté avec succès.";
$_SESSION['type_message'] = "success";

rediriger('index.php');
