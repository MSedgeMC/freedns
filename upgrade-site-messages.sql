-- freedns.my - console inbox / site messages.
CREATE TABLE IF NOT EXISTS site_messages (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    INT UNSIGNED NOT NULL,
    title      VARCHAR(190) NOT NULL,
    body       TEXT NULL,
    url        VARCHAR(500) NULL,
    kind       VARCHAR(32) NOT NULL DEFAULT 'system',
    read_at    DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_site_msg_user (user_id, created_at),
    KEY idx_site_msg_unread (user_id, read_at, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
