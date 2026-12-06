<?php
/**
 * Déconnexion administrateur — CSLMDB
 */
require_once '../includes/fonctions.php';

session_start();
$_SESSION = [];
session_regenerate_id(true);

$_SESSION['message'] = "Vous avez été déconnecté de l'espace administrateur.";
$_SESSION['type_message'] = "info";

rediriger('connexion.php');
