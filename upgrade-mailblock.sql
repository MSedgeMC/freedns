-- freedns.my - the mail blacklist: addresses that never receive anything from this site again.
--
-- Separate from `blocklist` on purpose. That table decides who may use the console or open the site; this
-- one decides whether a mailbox gets any message at all - including the registration confirmation and the
-- password reset, which is exactly what an "unsubscribe" request asks for.

CREATE TABLE IF NOT EXISTS `mail_blacklist` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email`      VARCHAR(190) NOT NULL,
  `email_norm` VARCHAR(190) NOT NULL,
  `source`     VARCHAR(32)  NOT NULL DEFAULT 'unsubscribe',  -- unsubscribe | imap | manual
  `note`       VARCHAR(190) DEFAULT NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_mail_blacklist` (`email_norm`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
