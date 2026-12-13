-- freedns.my - reusable STAR codes: one use per user, optional total-use limit.
ALTER TABLE redeem_codes
    ADD COLUMN IF NOT EXISTS use_policy VARCHAR(20) NOT NULL DEFAULT 'once' AFTER status,
    ADD COLUMN IF NOT EXISTS max_uses INT NOT NULL DEFAULT 1 AFTER use_policy,
    ADD COLUMN IF NOT EXISTS used_count INT NOT NULL DEFAULT 0 AFTER max_uses;

CREATE TABLE IF NOT EXISTS redeem_code_uses (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code_id    BIGINT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    stars      INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_redeem_user (code_id, user_id),
    KEY idx_redeem_uses_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
