-- ============================================================================
-- freedns.my — partner_ratings
-- 用途：登录用户给“其它免费二级域名平台”打 1–5 星，每个用户对每个平台一条记录。
-- 特性：可重复执行（IF NOT EXISTS），不会动到既有资料。
-- 前置：users 表必须已存在。
-- 用法：aaPanel → 数据库 → 导入此档（或 phpMyAdmin → 导入）。
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `partner_ratings` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `partner_key` CHAR(40)        NOT NULL COMMENT '平台网址的 sha1，见 inc/partners.php partner_key()',
  `partner_url` VARCHAR(190)    NOT NULL COMMENT '评分当时的平台网址，仅作后台辨识',
  `user_id`     INT UNSIGNED    NOT NULL COMMENT '评分用户（users.id）',
  `stars`       TINYINT UNSIGNED NOT NULL COMMENT '1–5 星',
  `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_partner_user` (`partner_key`, `user_id`),
  KEY `idx_partner_rating` (`partner_key`),
  KEY `idx_partner_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='freedns.my 其它平台星级评分';

-- ---------------------------------------------------------------------------
-- 验证（导入后应显示 1 列、7 个栏位）
-- ---------------------------------------------------------------------------
-- SHOW TABLES LIKE 'partner_ratings';
-- SHOW COLUMNS FROM `partner_ratings`;
-- SELECT COUNT(*) FROM `partner_ratings`;
