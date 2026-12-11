-- Safe migration: add title and reminder_days to notifications
-- Preserves all existing notification rows and upgrades duplicate prevention
-- to (document_id, type, reminder_days) for 30-day, 7-day, 1-day, and expired alerts.

USE docvault_db;

ALTER TABLE notifications
  ADD COLUMN title VARCHAR(150) NOT NULL DEFAULT '' AFTER type,
  ADD COLUMN reminder_days SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '30, 7, 1 for upcoming reminders; 0 for expired' AFTER title,
  ADD UNIQUE KEY uq_notifications_document_interval (document_id, type, reminder_days),
  DROP INDEX uq_notifications_document_type;
