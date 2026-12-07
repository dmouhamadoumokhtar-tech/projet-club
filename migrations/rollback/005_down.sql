-- Rollback réversible Étape 2 (supprime uniquement les nouvelles tables sans toucher aux projets existants)
DROP TABLE IF EXISTS defi_soumissions;
DROP TABLE IF EXISTS defis_senegal;
DROP TABLE IF EXISTS projet_etapes;
DROP TABLE IF EXISTS projet_membres;
