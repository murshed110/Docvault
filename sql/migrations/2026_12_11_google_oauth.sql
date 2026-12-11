-- Migration: add optional google_id column to users for Google OAuth 2.0 account linking.
-- Compatible with MySQL 8+, MariaDB 10.4+ (XAMPP), and TiDB Cloud Starter.

ALTER TABLE users
  ADD COLUMN google_id VARCHAR(64) NULL DEFAULT NULL COMMENT 'Verified Google OpenID Connect sub identifier' AFTER email,
  ADD UNIQUE KEY uq_users_google_id (google_id);
