-- freedns.my - one reward per invited account, after the invited account has a real site.
CREATE TABLE IF NOT EXISTS invite_rewards (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    invited_user_id  INT UNSIGNED NOT NULL,
    referrer_user_id INT UNSIGNED NOT NULL,
    domain_id        INT UNSIGNED NULL,
    stars            INT          NOT NULL DEFAULT 1,
    created_at       DATETIME     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_invited_user (invited_user_id),
    KEY idx_invite_referrer (referrer_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
