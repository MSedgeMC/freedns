-- freedns.my - unified redemption codes and suffix-restricted permanent vouchers.
ALTER TABLE star_vouchers
    ADD COLUMN IF NOT EXISTS restrict_suffix VARCHAR(190) NULL AFTER product_name;

CREATE TABLE IF NOT EXISTS redeem_codes (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code         VARCHAR(64)  NOT NULL,
    type         VARCHAR(20)  NOT NULL,
    stars        INT          NOT NULL DEFAULT 0,
    quota        INT          NOT NULL DEFAULT 0,
    suffix       VARCHAR(190) NULL,
    product_id   INT UNSIGNED NULL,
    product_name VARCHAR(120) NULL,
    note         VARCHAR(255) NULL,
    status       VARCHAR(20)  NOT NULL DEFAULT 'unused',
    expires_at   DATETIME     NULL,
    created_by   INT UNSIGNED NULL,
    created_at   DATETIME     NOT NULL,
    used_by      INT UNSIGNED NULL,
    used_at      DATETIME     NULL,
    result_ref   VARCHAR(190) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_redeem_code (code),
    KEY idx_redeem_status (status, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
