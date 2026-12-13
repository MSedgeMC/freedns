-- Adds the "applied" flag: only root can write into the panel's vhost directory, so the admin page
-- queues the nginx work and a root cron applies it within minutes.
ALTER TABLE `safety_flags`
  ADD COLUMN `applied` TINYINT(1) NOT NULL DEFAULT 0 AFTER `enabled`,
  ADD COLUMN `apply_note` VARCHAR(255) DEFAULT NULL AFTER `applied`;
