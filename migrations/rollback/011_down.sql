-- Rollback Migration 011 : Suppression des tables Info-LMDB
DROP TABLE IF EXISTS info_lmdb_abonnes;
DROP TABLE IF EXISTS info_lmdb_emplois;
DROP TABLE IF EXISTS info_lmdb_annonces;
DROP TABLE IF EXISTS info_lmdb_clubs;
DROP TABLE IF EXISTS info_lmdb_classes;
