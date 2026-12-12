-- DocVault database schema
-- Target: MySQL 8 / MariaDB 10.4+ (XAMPP ships MariaDB), InnoDB, utf8mb4
-- Import with phpMyAdmin (Import tab) or:  mysql -u root < sql/schema.sql

CREATE DATABASE IF NOT EXISTS docvault_db
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE docvault_db;

SET NAMES utf8mb4;

-- ---------------------------------------------------------------
-- users
-- ---------------------------------------------------------------
CREATE TABLE users (
  id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  name             VARCHAR(100)     NOT NULL,
  email            VARCHAR(150)     NOT NULL,
  google_id        VARCHAR(64)      NULL DEFAULT NULL COMMENT 'Verified Google OpenID Connect sub identifier',
  password         VARCHAR(255)     NOT NULL COMMENT 'password_hash() output',
  role             ENUM('user','admin')  NOT NULL DEFAULT 'user',
  theme_preference ENUM('light','dark')  NOT NULL DEFAULT 'light',
  failed_attempts  TINYINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until     DATETIME         NULL DEFAULT NULL,
  created_at       TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_google_id (google_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------
-- categories (each category belongs to exactly one user)
-- ---------------------------------------------------------------
CREATE TABLE categories (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NOT NULL,
  name       VARCHAR(100) NOT NULL,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_categories_user_name (user_id, name),
  -- Target of the composite foreign key in documents (same-owner rule)
  UNIQUE KEY uq_categories_id_user (id, user_id),
  CONSTRAINT fk_categories_user
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------
-- documents
-- ---------------------------------------------------------------
CREATE TABLE documents (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id           INT UNSIGNED NOT NULL,
  category_id       INT UNSIGNED NULL DEFAULT NULL,
  title             VARCHAR(150) NOT NULL,
  person_name       VARCHAR(100) NULL DEFAULT NULL COMMENT 'family member the document belongs to',
  original_filename VARCHAR(255) NOT NULL,
  stored_filename   VARCHAR(255) NOT NULL COMMENT 'random server-generated name',
  file_path         VARCHAR(500) NOT NULL COMMENT 'relative to the private storage root',
  file_type         VARCHAR(100) NOT NULL COMMENT 'verified MIME type',
  file_size         BIGINT UNSIGNED NOT NULL COMMENT 'bytes',
  file_data         MEDIUMBLOB   NULL DEFAULT NULL COMMENT 'optional binary payload when STORAGE_DRIVER=database',
  notes             TEXT         NULL,
  expiry_date       DATE         NULL DEFAULT NULL,
  created_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_documents_stored_filename (stored_filename),
  KEY idx_documents_user_created (user_id, created_at),
  KEY idx_documents_user_expiry  (user_id, expiry_date),
  KEY idx_documents_user_title   (user_id, title),
  KEY idx_documents_category     (category_id, user_id),
  CONSTRAINT fk_documents_user
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  -- A document's category must belong to the same user.
  -- When category_id is NULL the constraint is not checked (uncategorised).
  CONSTRAINT fk_documents_category
    FOREIGN KEY (category_id, user_id) REFERENCES categories (id, user_id)
    ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------------------------------------------------------------
-- document_activity (history survives document deletion)
-- ---------------------------------------------------------------
CREATE TABLE document_activity (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  document_id INT UNSIGNED NULL DEFAULT NULL,
  action      VARCHAR(50)  NOT NULL COMMENT 'upload, update, download, delete',
  details     VARCHAR(255) NULL DEFAULT NULL COMMENT 'title snapshot etc.',
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_activity_user_created (user_id, created_at),
  KEY idx_activity_document (document_id),
  CONSTRAINT fk_activity_user
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_activity_document
    FOREIGN KEY (document_id) REFERENCES documents (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------
-- notifications (one row per document per alert type & reminder interval)
-- ---------------------------------------------------------------
CREATE TABLE notifications (
  id            INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  user_id       INT UNSIGNED      NOT NULL,
  document_id   INT UNSIGNED      NOT NULL,
  type          ENUM('expired','expiring_soon') NOT NULL,
  title         VARCHAR(150)      NOT NULL DEFAULT '',
  reminder_days SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '30, 7, 1 for upcoming reminders; 0 for expired',
  message       VARCHAR(255)      NOT NULL,
  status        ENUM('unread','read','dismissed') NOT NULL DEFAULT 'unread',
  created_at    TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_notifications_document_interval (document_id, type, reminder_days),
  KEY idx_notifications_user_status (user_id, status),
  CONSTRAINT fk_notifications_user
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_notifications_document
    FOREIGN KEY (document_id) REFERENCES documents (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------
-- sessions (optional DB-backed PHP sessions when SESSION_DRIVER=database)
-- ---------------------------------------------------------------
CREATE TABLE sessions (
  id         CHAR(64)     NOT NULL COMMENT 'SHA-256 hash of PHP session ID',
  payload    MEDIUMBLOB   NOT NULL COMMENT 'Serialized PHP session payload',
  expires_at INT UNSIGNED NOT NULL COMMENT 'UNIX timestamp when session expires',
  updated_at INT UNSIGNED NOT NULL COMMENT 'UNIX timestamp of last write/touch',
  PRIMARY KEY (id),
  KEY idx_sessions_expires_at (expires_at)
) ENGINE=InnoDB;
