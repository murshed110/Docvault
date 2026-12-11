-- Migration: add database-backed PHP sessions table (opt-in via SESSION_DRIVER=database)
-- Compatible with MySQL 8+, MariaDB 10.4+ (XAMPP), and TiDB Cloud Starter.
-- Safe to run multiple times (CREATE TABLE IF NOT EXISTS).

CREATE TABLE IF NOT EXISTS sessions (
  id         CHAR(64)     NOT NULL COMMENT 'SHA-256 hash of PHP session ID',
  payload    MEDIUMBLOB   NOT NULL COMMENT 'Serialized PHP session payload',
  expires_at INT UNSIGNED NOT NULL COMMENT 'UNIX timestamp when session expires',
  updated_at INT UNSIGNED NOT NULL COMMENT 'UNIX timestamp of last write/touch',
  PRIMARY KEY (id),
  KEY idx_sessions_expires_at (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
