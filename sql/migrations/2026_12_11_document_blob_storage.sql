-- Migration: add optional MEDIUMBLOB column to documents for persistent database file storage
-- Used only when STORAGE_DRIVER=database (e.g., Vercel Preview + TiDB Cloud Starter).
-- Local XAMPP (STORAGE_DRIVER=local) leaves file_data NULL and stores files on disk.

ALTER TABLE documents
  ADD COLUMN file_data MEDIUMBLOB NULL DEFAULT NULL COMMENT 'Binary document payload when STORAGE_DRIVER=database' AFTER file_size;
