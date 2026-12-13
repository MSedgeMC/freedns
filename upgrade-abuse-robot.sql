-- freedns.my - review flags raised by the strict abuse robot (never a ban by itself).
CREATE TABLE IF NOT EXISTS abuse_robot_flags (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind        VARCHAR(32)  NOT NULL,
    fingerprint VARCHAR(190) NOT NULL,
    user_id     INT UNSIGNED NULL,
    domain_id   INT UNSIGNED NULL,
    detail      VARCHAR(500) NULL,
    status      ENUM('open','ignored') NOT NULL DEFAULT 'open',
    created_at  DATETIME     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_robot_fingerprint (fingerprint),
    KEY idx_robot_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
