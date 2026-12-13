-- freedns.my - batch name submission: one e-mail, a list of names, reviewed by hand.
--
-- The public form no longer registers a single name per request. A visitor sends one batch (their
-- address + any number of names), an operator approves or rejects it, and approving a batch creates
-- the names as active and ties them to that address - the address is the ownership, as everywhere else.

CREATE TABLE IF NOT EXISTS `batch_requests` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email`       VARCHAR(190) NOT NULL,
  `email_lower` VARCHAR(190) NOT NULL,
  `language`    VARCHAR(16)  NOT NULL DEFAULT 'en',
  `purpose`     TEXT         DEFAULT NULL,
  `status`      ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `admin_note`  TEXT         DEFAULT NULL,
  `created_ip`  VARCHAR(64)  DEFAULT NULL,
  `decided_by`  VARCHAR(64)  DEFAULT NULL,
  `decided_at`  DATETIME     DEFAULT NULL,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_batch_status` (`status`),
  KEY `idx_batch_email` (`email_lower`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `batch_request_names` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `batch_id`   INT UNSIGNED NOT NULL,
  `name`       VARCHAR(190) NOT NULL,
  `zone`       VARCHAR(63)  NOT NULL,
  `label`      VARCHAR(63)  NOT NULL,
  `state`      ENUM('queued','created','skipped','rejected') NOT NULL DEFAULT 'queued',
  `domain_id`  INT UNSIGNED DEFAULT NULL,
  `reason`     VARCHAR(190) DEFAULT NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_bn_batch` (`batch_id`),
  UNIQUE KEY `uniq_batch_name` (`batch_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`)
VALUES ('batch_requests_open', '1', NOW())
ON DUPLICATE KEY UPDATE `updated_at` = NOW();

SELECT COUNT(*) AS batch_tables_ok FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('batch_requests','batch_request_names');