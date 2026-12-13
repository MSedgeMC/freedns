-- freedns.my - cloud servers (server plans, RCS node pool, assigned servers).
CREATE TABLE IF NOT EXISTS server_plans (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name             VARCHAR(120) NOT NULL,
    cpu              INT          NOT NULL DEFAULT 1,
    memory_gb        INT          NOT NULL DEFAULT 1,
    disk_gb          INT          NOT NULL DEFAULT 10,
    bandwidth_up     INT          NOT NULL DEFAULT 0,
    bandwidth_down   INT          NOT NULL DEFAULT 0,
    traffic_gb       INT          NOT NULL DEFAULT 0,
    ipv4             INT          NOT NULL DEFAULT 1,
    ipv6             INT          NOT NULL DEFAULT 0,
    region           VARCHAR(80)  NOT NULL DEFAULT '',
    filing_required  TINYINT      NOT NULL DEFAULT 0,
    notes            TEXT         NULL,
    price_stars      INT          NOT NULL DEFAULT 0,
    renew_stars      INT          NOT NULL DEFAULT 0,
    duration_months  INT          NOT NULL DEFAULT 1,
    status           VARCHAR(16)  NOT NULL DEFAULT 'listed',
    sort             INT          NOT NULL DEFAULT 0,
    created_at       DATETIME     NOT NULL,
    updated_at       DATETIME     NOT NULL,
    PRIMARY KEY (id),
    KEY idx_server_plans_status (status, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS server_nodes (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    plan_id     BIGINT UNSIGNED NOT NULL,
    rcs_id      VARCHAR(32)  NOT NULL,
    status      VARCHAR(16)  NOT NULL DEFAULT 'available',
    server_id   BIGINT UNSIGNED NULL,
    created_at  DATETIME     NOT NULL,
    assigned_at DATETIME     NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_server_rcs (rcs_id),
    KEY idx_server_nodes_plan (plan_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS servers (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id        BIGINT UNSIGNED NOT NULL,
    plan_id        BIGINT UNSIGNED NOT NULL,
    node_id        BIGINT UNSIGNED NOT NULL,
    rcs_id         VARCHAR(32)  NOT NULL,
    status         VARCHAR(16)  NOT NULL DEFAULT 'active',
    starts_at      DATETIME     NOT NULL,
    expires_at     DATETIME     NOT NULL,
    panel_url      VARCHAR(255) NOT NULL DEFAULT 'https://app.rainyun.com/panel/login',
    panel_username VARCHAR(191) NULL,
    panel_password VARCHAR(191) NULL,
    renew_count    INT          NOT NULL DEFAULT 0,
    created_at     DATETIME     NOT NULL,
    updated_at     DATETIME     NOT NULL,
    PRIMARY KEY (id),
    KEY idx_servers_user (user_id),
    KEY idx_servers_status (status, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
