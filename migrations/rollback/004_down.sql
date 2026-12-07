-- Rollback réversible Étape 1 (supprime uniquement les nouvelles tables sans toucher aux données historiques)
DROP TABLE IF EXISTS rapports_annuels;
DROP TABLE IF EXISTS membre_competences;
DROP TABLE IF EXISTS notifications;
DROP TABLE IF EXISTS rate_limits;
