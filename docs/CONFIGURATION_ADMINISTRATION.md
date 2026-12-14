# CSLMDB — Science & Innovation Ecosystem : Configuration & Administration

Ce document décrit l'architecture complète de la plateforme **CSLMDB** (Club Scientifique du Lycée Maba Diakhou Ba — Nioro du Rip) déployée sur Vercel avec base de données MySQL / TiDB Cloud.

---

## 1. Variables d'environnement & Services

### Obligatoires en production (déjà configurées sur Vercel)
| Variable | Rôle | Statut |
|---|---|---|
| `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS`, `DB_NAME` | Connexion TLS vers la base MySQL / TiDB Cloud | Opérationnel |
| `BLOB_READ_WRITE_TOKEN` | Stockage Vercel Blob (photos membres, alumni, couvertures projets/média, supports PDF Academy & Bibliothèque) | Opérationnel |
| `CSLMDB_SECRET_KEY` (ou fallback interne) | Signature de session / jetons applicatifs | Opérationnel |

### Optionnelles (*à configurer selon vos besoins*)
| Variable / Service | Rôle | État actuel |
|---|---|---|
| `VAPID_PUBLIC_KEY` & `VAPID_PRIVATE_KEY` | Notifications Web Push navigateur en temps réel (`includes/modules/notifications.php`) | **À configurer** (actuellement les notifications internes base de données dans l'icône cloche fonctionnent sans clé externe) |
| `SMTP_HOST`, `SMTP_USER`, `SMTP_PASS`, `SMTP_PORT` (`includes/config_mail.php`) | Envoi d'e-mails transactionnels (alertes admin, confirmations) | Configurer les identifiants SMTP si activation souhaitée |

---

## 2. Architecture des modules & Migrations SQL

Toutes les migrations sont **non destructives** (`CREATE TABLE IF NOT EXISTS`, `SHOW COLUMNS` / `ALTER TABLE` conditionnel) et exécutées automatiquement au chargement via `cslmdb_assurer_schema_phase1($mysqli)` dans `includes/plateforme.php`, tout en restant disponibles en SQL pur dans `migrations/` avec scripts de retour arrière dans `migrations/rollback/` :

- `001` à `004` : Socle écosystème, RBAC multi-rôles, commissions, bureaux, alumni, rate-limiting, notifications, compétences vérifiées (`includes/plateforme.php`, `includes/modules/rate_limit.php`, `notifications.php`).
- `005` (`migrations/005_innovation_lab_defis_senegal.sql`) : Innovation Lab (`projets`, `projet_membres`, `projet_candidatures`, `projet_etapes`), Équipes (`equipes`, `equipe_membres`) et Programme *Défi des 12 problèmes du Sénégal* (`defis_senegal`, `defi_soumissions`).
- `006` (`migrations/006_academy_challenges_agenda.sql`) : CSLMDB Academy (`formations`, `academy_inscriptions`), Challenges (`challenges`, `challenge_soumissions`) et Agenda (`evenements`, `evenement_inscriptions`).
- `007` (`migrations/007_forum_mentorat_alumni.sql`) : Forum modéré (`forum_sujets`, `forum_reponses`, `signalements`), Mentorat bilatéral (`mentorat_demandes`, `mentorat_propositions`, `mentorat_seances`) et enrichissement `alumni_profiles` (`competences`, `disponible_mentorat`, `disponible_interventions`).
- `008` (`migrations/008_presences_qr_palmares.sql`) : Présences QR sécurisées (`seances_presence`, `presences`) et Palmarès vérifié (`distinctions`).
- `009` (`migrations/009_media_bibliotheque_impact_partenaires.sql`) : CSLMDB Media (`media_contenus`), Bibliothèque (`bibliotheque_ressources`), Réseau National (`clubs_partenaires`, `partenariats_demandes`).
- `011` (`migrations/011_info_lmdb.sql`, `includes/modules/info_lmdb.php`) : Portail scolaire **Info-LMDB** (`info_lmdb_classes`, `info_lmdb_clubs`, `info_lmdb_annonces`, `info_lmdb_emplois`, `info_lmdb_abonnes`).

---

## 3. Sécurité, Confidentialité & Protection des mineurs

1. **Authentification & RBAC** : Chaque page d'administration (`admin/*.php`) applique `cslmdb_exiger_permission('<permission>')`, vérifie les jetons CSRF (`cslmdb_verifier_csrf`) sur chaque action `POST` et journalise toute action sensible dans `audit_logs` (`cslmdb_log_audit`).
2. **Protection des données personnelles** : Les pages publiques (`annuaire.php` réservé aux membres connectés, `alumni.php`, `partenaires.php`, `challenges.php`, `forum.php`, `verification-membre.php`, `admin/gestion-presences.php?export_csv=...`) n'exposent **jamais** les adresses e-mail ni les numéros de téléphone privés sans autorisation explicite.
3. **Protection des mineurs** :
   - Aucune messagerie privée libre adulte ↔ mineur sur la plateforme.
   - Le **Forum** (`forum.php`) est un espace public modéré avec signalement direct (`signalements`) traité dans `admin/gestion-communaute.php`.
   - Le **Mentorat** (`mentorat.php`) est strictement réservé aux membres connectés, exige un statut de mentor vérifié (`membre_competences.peut_mentorer = 1`, professeur ou alumni validé), l'accord bilatéral explicite du mentoré avant jumelage, et impose des lieux autorisés (salle scientifique du lycée, CDI, atelier supervisé ou visio officielle encadrée).
4. **Rigueur documentaire** : Aucune distinction (`palmares.php`), aucun chiffre d'impact (`impact.php`), aucun partenaire (`partenaires.php`) ni aucune preuve de test de solution (`defis-senegal.php`) n'est inventé — 100 % des statistiques proviennent de la base de données.
5. **Présences QR** : `admin/gestion-presences.php` valide les QR codes (`token_verification` 64 hex) ou numéros de carte (`CSLMDB-YYYY-NNNN`) côté serveur, vérifie le statut effectif `ACTIF` (refuse toute carte suspendue/expirée/en attente), bloque les doubles pointages (`UNIQUE(seance_id, membre_id)`), calcule les retards selon la tolérance configurée, et exporte en CSV (Excel) et PDF imprimable.

---

## 4. Guide rapide d'administration

- **Gestion Academy & Challenges** : `admin/gestion-academy.php` — format simple des quiz QCM :
  ```text
  Q: Quelle est la tension d'une carte Arduino Uno ?
  A) 3.3V uniquement
  B) 5V
  C) 12V
  R: B
  ```
- **Gestion Agenda** : `admin/gestion-agenda.php` — passer le statut d'un événement à *Modifié* ou *Annulé* notifie automatiquement tous les membres inscrits.
- **Modération & Compétences** : `admin/gestion-communaute.php` — traiter les signalements et activer l'autorisation `peut_mentorer` sur les compétences validées.
- **Pointage QR** : `admin/gestion-presences.php` — créer une séance, activer la caméra (ou saisir le n° de carte), consulter le taux de présence en direct et exporter en CSV/PDF.
- **Palmarès / Media / Bibliothèque / Réseau** : `admin/gestion-palmares.php`, `admin/gestion-media-biblio.php`, `admin/gestion-partenaires.php`.


---

## 5. Module CSLMDB Attendance Manager (Pointage délégué multi-agents)

- **Administration (`admin/gestion-presences.php`)** :
  - Création de réunion avec sélection multi-agents (au moins 3 agents recommandés pour accélérer le contrôle d'entrée, sans limite fixe).
  - Modification en direct de la liste des agents et révocation immédiate (`en_attente`, `actif`, `suspendu`, `revoque`).
  - Suivi temps réel (`?ajax_live=<id>` toutes les 5 s), clôture consolidée avec calcul automatique des absents, corrections exceptionnelles justifiées & journalisées dans `audit_logs`, exports Excel (CSV UTF-8 BOM) et rapport PDF imprimable.
- **Espace Agent (`pointage-agent.php`)** :
  - Réservé aux membres connectés et limité aux seules réunions où `reunion_agents.statut = 'actif'`.
  - Messages standardisés côté serveur (`cslmdb_attendance_traiter_scan`) :
    - `Présence enregistrée avec succès`
    - `Ce membre a déjà été pointé`
    - `Carte non reconnue`
    - `Ce membre n'est pas autorisé`
    - `Le pointage de cette réunion est fermé`
    - `Vous n'êtes pas autorisé à pointer cette réunion`
  - **Mode hors-ligne chiffré** : en cas de perte de connexion Internet, ne confirme jamais la présence ; stocke le scan localement dans `sessionStorage` chiffré via Web Crypto API (`AES-GCM` 256 bits) avec identifiant unique (`client_scan_uuid`) puis synchronise et résout les conflits côté serveur dès le retour de la connexion.
- **Procédure terrain sans connexion Internet** :
  1. Avant de quitter la zone couverte (avec connexion), chaque agent ouvre `pointage-agent.php?seance=<id>&mode=scan` : le Service Worker `/sw-pointage.js` met l'interface scanner en cache et télécharge le pack hors-ligne anonymisé (empreintes `SHA-256`, aucune donnée sensible ni jeton brut).
  2. Sur place sans Internet, l'agent ouvre l'onglet déjà chargé (ou la page en cache) et scanne les badges via **« Démarrer le scanner »** ou **« Scanner depuis une photo du badge »** : les scans sont enregistrés et chiffrés localement (`AES-GCM` dans `localStorage`, résistant au verrouillage/redémarrage) avec détection des doublons locaux.
  3. À la fin du contrôle : soit l'agent se reconnecte et la synchronisation démarre automatiquement (ou via **« Synchroniser maintenant »**), soit l'agent clique sur **« Exporter fichier (.json) »** et transfère le fichier au responsable qui l'importe dans `admin/gestion-presences.php` (**« Importer lot (.json) »**).

---

## 6. Module Info-LMDB (Portail Lycée & Écran du Hall)

- **Portail public mobile-first (`info-lmdb.php`)** : accès libre sans compte aux alertes urgentes (expiration par défaut à 18h00), annonces filtrées par catégorie / niveau / classe / club, emplois du temps PDF/image (<= 2 Mo), partage WhatsApp, cache hors-ligne `localStorage`, et inscription volontaire par e-mail avec double opt-in et lien de désinscription individuel.
- **Écran numérique du Hall (`info-lmdb-ecran.php`)** : affichage plein écran temps réel, horloge Dakar, reconnexion automatique, cache de secours et QR code généré localement (`js/qrcode-gen.js`).
- **Dossier Direction imprimable (`info-lmdb-projet.php`)** : présentation structurée prête pour export PDF A4 incluant le comparatif des 2 options de diffusion e-mail (Option A admin ciblé V1 vs Option B envoi automatique + résumé quotidien V2).
- **Administration (`admin/gestion-info-lmdb.php`)** : protégée par la permission RBAC `info_lmdb`, cloisonnement des responsables de club (sans alerte urgente), diffusion e-mail décochée par défaut avec aperçu exact du nombre d'abonnés confirmés (zéro e-mail exposé publiquement).
