-- Base de données : club_scientifique
-- Script de création des tables

-- Suppression des tables si elles existent déjà
DROP TABLE IF EXISTS messages_contact;
DROP TABLE IF EXISTS informations;
DROP TABLE IF EXISTS projets;
DROP TABLE IF EXISTS membres;
DROP TABLE IF EXISTS admins;

-- Structure de la table `admins`
-- Table des administrateurs du site
CREATE TABLE admins (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nom VARCHAR(50) NOT NULL,
  prenom VARCHAR(50) NOT NULL,
  email VARCHAR(100) NOT NULL UNIQUE,
  mot_de_passe VARCHAR(255) NOT NULL,
  date_creation DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Structure de la table `membres`
-- Table des membres du club (candidats et validés)
CREATE TABLE membres (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nom VARCHAR(50) NOT NULL,
  prenom VARCHAR(50) NOT NULL,
  profile_type ENUM('eleve', 'professeur', 'autre') NOT NULL DEFAULT 'eleve',
  email VARCHAR(100) DEFAULT NULL UNIQUE,
  telephone VARCHAR(20) NOT NULL,
  classe ENUM('Seconde', 'Première', 'Terminale', 'Supérieur') DEFAULT NULL,
  serie ENUM('S', 'S1', 'S2', 'Autre') DEFAULT NULL,
  profession VARCHAR(120) DEFAULT NULL,
  photo VARCHAR(500) DEFAULT NULL,
  mot_de_passe VARCHAR(255) NOT NULL,
  statut ENUM('en_attente', 'valide', 'refuse') NOT NULL DEFAULT 'en_attente',
  date_candidature DATETIME NOT NULL,
  KEY idx_membres_profile_type (profile_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Table de séquence atomique pour les numéros de cartes (CSLMDB-YYYY-NNNN)
CREATE TABLE IF NOT EXISTS compteurs_cartes (
  annee INT NOT NULL PRIMARY KEY,
  dernier_numero INT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Structure de la table `cartes_membres`
CREATE TABLE IF NOT EXISTS cartes_membres (
  id INT AUTO_INCREMENT PRIMARY KEY,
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
  CONSTRAINT fk_cartes_membres_membre FOREIGN KEY (membre_id) REFERENCES membres(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Structure de la table `projets`
-- Table des projets scientifiques
CREATE TABLE projets (
  id INT AUTO_INCREMENT PRIMARY KEY,
  titre VARCHAR(100) NOT NULL,
  description TEXT NOT NULL,
  date_creation DATE NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Structure de la table `informations`
-- Table des articles d'information
CREATE TABLE informations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  titre VARCHAR(100) NOT NULL,
  contenu TEXT NOT NULL,
  document_url VARCHAR(255) DEFAULT NULL,
  image VARCHAR(500) DEFAULT NULL,
  date_publication DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Table des jetons de réinitialisation de mot de passe
CREATE TABLE IF NOT EXISTS password_resets (
  id INT AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(100) NOT NULL,
  token VARCHAR(128) NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_password_resets_email (email),
  KEY idx_password_resets_token (token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Table des sessions PHP pour environnement serverless (Vercel)
CREATE TABLE IF NOT EXISTS php_sessions (
  id VARCHAR(128) NOT NULL PRIMARY KEY,
  data MEDIUMTEXT NOT NULL,
  expires INT NOT NULL,
  KEY idx_php_sessions_expires (expires)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Structure de la table `messages_contact`
-- Table des messages envoyés via le formulaire de contact
CREATE TABLE messages_contact (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nom VARCHAR(100) NOT NULL,
  email VARCHAR(100) NOT NULL,
  objet VARCHAR(100) NOT NULL,
  message TEXT NOT NULL,
  lu TINYINT(1) NOT NULL DEFAULT 0,
  date_envoi DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Structure de la table `galerie`
-- Table pour stocker les images de la galerie
CREATE TABLE galerie (
  id INT AUTO_INCREMENT PRIMARY KEY,
  titre VARCHAR(100) NOT NULL,
  description TEXT,
  categorie_id INT NOT NULL,
  fichier VARCHAR(500) NOT NULL,
  type VARCHAR(20) NOT NULL DEFAULT 'image',
  date_ajout DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Structure de la table `categories_galerie`
-- Table pour les catégories d'images
CREATE TABLE categories_galerie (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nom VARCHAR(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Insertion d'un administrateur par défaut
-- Email: admin@club-scientifique.fr
-- Mot de passe: Admin123!
INSERT INTO admins (nom, prenom, email, mot_de_passe, date_creation) VALUES
('Admin', 'Super', 'admin@club-scientifique.fr', '$2y$10$Gl9EQK4A9UlCIqIJVyxJueW.EFZQQEDfGZqHXc8OL8Zh36XAdRrta', NOW());

-- Insertion des catégories de galerie par défaut
INSERT INTO categories_galerie (nom) VALUES
('Projets scientifiques'),
('Événements et sorties'),
('Réunions du club');
