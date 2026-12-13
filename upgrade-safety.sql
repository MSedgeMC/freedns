-- freedns.my - the safety interstitial.
--
-- A flagged name answers from this server instead of from its holder: every visit lands on safety.php,
-- which says the name may be unsafe and offers "continue" (a link to the real target, kept here) or a way
-- back. The A record of the flagged host must point at this server for any of it to be reachable.

CREATE TABLE IF NOT EXISTS `safety_flags` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `domain_id`   INT UNSIGNED DEFAULT NULL,
  `host`        VARCHAR(190) NOT NULL,
  `target`      VARCHAR(255) NOT NULL,
  `note`        VARCHAR(190) DEFAULT NULL,
  `enabled`     TINYINT(1)   NOT NULL DEFAULT 1,
  `hits`        INT UNSIGNED NOT NULL DEFAULT 0,
  `last_hit_at` DATETIME     DEFAULT NULL,
  `created_by`  VARCHAR(64)  DEFAULT NULL,
  `created_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_safety_host` (`host`),
  KEY `idx_safety_enabled` (`enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;