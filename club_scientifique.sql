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
  role_admin ENUM('super_admin','president','secretaire_general','tresorier','responsable_commission','responsable_seance') NOT NULL DEFAULT 'super_admin',
  commission_id INT DEFAULT NULL,
  actif TINYINT(1) NOT NULL DEFAULT 1,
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
  est_alumni TINYINT(1) NOT NULL DEFAULT 0,
  commission_id INT DEFAULT NULL,
  fonction_club VARCHAR(100) DEFAULT NULL,
  promotion VARCHAR(20) DEFAULT NULL,
  annee_adhesion INT DEFAULT NULL,
  afficher_dans_annuaire TINYINT(1) NOT NULL DEFAULT 1,
  afficher_photo_annuaire TINYINT(1) NOT NULL DEFAULT 1,
  afficher_classe_annuaire TINYINT(1) NOT NULL DEFAULT 1,
  afficher_commission_annuaire TINYINT(1) NOT NULL DEFAULT 1,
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

-- Tables Phase 1 (Audit, Réglages annuaire, Commissions, Bureaux, Alumni, Historique)
CREATE TABLE IF NOT EXISTS audit_logs (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  actor_type VARCHAR(30) NOT NULL DEFAULT 'admin',
  actor_id INT DEFAULT NULL,
  action VARCHAR(100) NOT NULL,
  entity_type VARCHAR(60) NOT NULL,
  entity_id INT DEFAULT NULL,
  details TEXT DEFAULT NULL,
  ip_address VARCHAR(64) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_audit_created (created_at),
  KEY idx_audit_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS site_settings (
  cle VARCHAR(80) NOT NULL PRIMARY KEY,
  valeur VARCHAR(255) NOT NULL DEFAULT '',
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO site_settings (cle, valeur) VALUES
('annuaire_afficher_photo', '1'),
('annuaire_afficher_numero', '1'),
('annuaire_afficher_classe', '1'),
('annuaire_afficher_commission', '1'),
('annuaire_afficher_fonction', '1'),
('annuaire_afficher_annee', '1');

CREATE TABLE IF NOT EXISTS commissions (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nom VARCHAR(120) NOT NULL,
  slug VARCHAR(120) NOT NULL,
  icone VARCHAR(60) NOT NULL DEFAULT 'fa-atom',
  couleur VARCHAR(30) NOT NULL DEFAULT '#64ffda',
  description TEXT DEFAULT NULL,
  missions TEXT DEFAULT NULL,
  responsable_membre_id INT DEFAULT NULL,
  responsable_nom VARCHAR(120) DEFAULT NULL,
  activites TEXT DEFAULT NULL,
  ordre_affichage INT NOT NULL DEFAULT 0,
  actif TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_commissions_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS bureaux_mandats (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  annee_academique VARCHAR(20) NOT NULL,
  est_actuel TINYINT(1) NOT NULL DEFAULT 0,
  poste VARCHAR(120) NOT NULL,
  categorie_poste ENUM('bureau_executif','responsable_commission','professeur_encadreur') NOT NULL DEFAULT 'bureau_executif',
  membre_id INT DEFAULT NULL,
  nom_complet VARCHAR(120) NOT NULL,
  classe_ou_profession VARCHAR(120) DEFAULT NULL,
  commission_id INT DEFAULT NULL,
  photo VARCHAR(500) DEFAULT NULL,
  ordre_affichage INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_bureaux_annee (annee_academique),
  KEY idx_bureaux_actuel (est_actuel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS alumni_profiles (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  membre_id INT DEFAULT NULL,
  prenom VARCHAR(80) NOT NULL,
  nom VARCHAR(80) NOT NULL,
  email VARCHAR(120) DEFAULT NULL,
  telephone VARCHAR(30) DEFAULT NULL,
  photo VARCHAR(500) DEFAULT NULL,
  promotion VARCHAR(30) NOT NULL,
  annee_adhesion INT DEFAULT NULL,
  ancienne_fonction VARCHAR(120) DEFAULT NULL,
  parcours_academique TEXT DEFAULT NULL,
  etablissement_actuel VARCHAR(160) DEFAULT NULL,
  profession VARCHAR(160) DEFAULT NULL,
  realisations TEXT DEFAULT NULL,
  temoignage TEXT DEFAULT NULL,
  afficher_etablissement TINYINT(1) NOT NULL DEFAULT 1,
  afficher_profession TINYINT(1) NOT NULL DEFAULT 1,
  afficher_parcours TINYINT(1) NOT NULL DEFAULT 1,
  afficher_photo TINYINT(1) NOT NULL DEFAULT 1,
  statut ENUM('en_attente','valide','refuse') NOT NULL DEFAULT 'en_attente',
  mis_en_avant TINYINT(1) NOT NULL DEFAULT 0,
  edit_token VARCHAR(64) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_alumni_statut (statut),
  KEY idx_alumni_promo (promotion),
  KEY idx_alumni_membre (membre_id),
  KEY idx_alumni_token (edit_token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS club_historique (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  annee INT NOT NULL,
  titre VARCHAR(150) NOT NULL,
  categorie ENUM('fondation','generation','evenement','realisation','partenariat') NOT NULL DEFAULT 'evenement',
  description TEXT NOT NULL,
  photo VARCHAR(500) DEFAULT NULL,
  ordre_affichage INT NOT NULL DEFAULT 0,
  publie TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_historique_annee (annee, ordre_affichage)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Tables Étape 1 Écosystème (Rate-limit, Notifications, Compétences, Rapports annuels)
CREATE TABLE IF NOT EXISTS rate_limits (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  cle_hash VARCHAR(64) NOT NULL,
  action VARCHAR(50) NOT NULL,
  hits INT NOT NULL DEFAULT 1,
  window_start DATETIME NOT NULL,
  blocked_until DATETIME DEFAULT NULL,
  UNIQUE KEY uniq_rl (cle_hash, action),
  KEY idx_rl_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notifications (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  destinataire_type ENUM('membre','admin') NOT NULL DEFAULT 'membre',
  destinataire_id INT NOT NULL,
  categorie VARCHAR(40) NOT NULL DEFAULT 'general',
  titre VARCHAR(160) NOT NULL,
  message TEXT NOT NULL,
  lien VARCHAR(255) DEFAULT NULL,
  lu TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_notif_dest (destinataire_type, destinataire_id, lu, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS membre_competences (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  membre_id INT NOT NULL,
  domaine VARCHAR(80) NOT NULL,
  competence VARCHAR(120) NOT NULL,
  niveau ENUM('debutant','intermediaire','avance','expert') NOT NULL DEFAULT 'intermediaire',
  peut_mentorer TINYINT(1) NOT NULL DEFAULT 0,
  statut_validation ENUM('en_attente','valide','refuse') NOT NULL DEFAULT 'en_attente',
  valide_par_admin_id INT DEFAULT NULL,
  validated_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_mc_membre (membre_id, statut_validation),
  KEY idx_mc_domaine (domaine, statut_validation)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rapports_annuels (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  annee_academique VARCHAR(20) NOT NULL,
  titre VARCHAR(160) NOT NULL,
  resume TEXT DEFAULT NULL,
  fichier_url VARCHAR(500) DEFAULT NULL,
  publie TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_rapports_annee (annee_academique, publie)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Tables Étape 2 (Innovation Lab, Équipes & 12 Problèmes du Sénégal)
CREATE TABLE IF NOT EXISTS projet_membres (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  projet_id INT NOT NULL,
  membre_id INT NOT NULL,
  role_equipe VARCHAR(80) NOT NULL DEFAULT 'Contributeur',
  motivation TEXT DEFAULT NULL,
  competences_apportees VARCHAR(255) DEFAULT NULL,
  statut ENUM('candidat','accepte','refuse') NOT NULL DEFAULT 'candidat',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_pm (projet_id, membre_id),
  KEY idx_pm_membre (membre_id, statut)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS projet_etapes (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  projet_id INT NOT NULL,
  auteur_membre_id INT DEFAULT NULL,
  titre VARCHAR(160) NOT NULL,
  type_etape ENUM('etude','prototype','test','document','demonstration','bilan') NOT NULL DEFAULT 'etude',
  contenu TEXT NOT NULL,
  date_etape DATE NOT NULL,
  media_url VARCHAR(500) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pe_projet (projet_id, date_etape)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS defis_senegal (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  annee INT NOT NULL,
  numero_defi TINYINT NOT NULL DEFAULT 1,
  titre VARCHAR(180) NOT NULL,
  source_acteur VARCHAR(160) DEFAULT NULL,
  domaine VARCHAR(80) NOT NULL,
  contexte TEXT NOT NULL,
  description TEXT NOT NULL,
  criteres TEXT DEFAULT NULL,
  ressources_url VARCHAR(500) DEFAULT NULL,
  date_limite DATE DEFAULT NULL,
  statut ENUM('ouvert','en_cours','evaluation','cloture','archive') NOT NULL DEFAULT 'ouvert',
  bilan TEXT DEFAULT NULL,
  publie TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_defis_annee (annee, numero_defi)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS defi_soumissions (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  defi_id INT NOT NULL,
  projet_id INT DEFAULT NULL,
  nom_equipe VARCHAR(120) NOT NULL,
  porteur_membre_id INT NOT NULL,
  membres_equipe TEXT DEFAULT NULL,
  proposition TEXT NOT NULL,
  prototype_url VARCHAR(500) DEFAULT NULL,
  preuve_test_url VARCHAR(500) DEFAULT NULL,
  preuve_test_resume TEXT DEFAULT NULL,
  test_verifie_admin TINYINT(1) NOT NULL DEFAULT 0,
  statut ENUM('soumis','retenu','prototype','teste_verifie','finaliste','refuse') NOT NULL DEFAULT 'soumis',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ds_defi (defi_id, statut),
  KEY idx_ds_porteur (porteur_membre_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
