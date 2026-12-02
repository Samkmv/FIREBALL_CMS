CREATE TABLE IF NOT EXISTS vpn_v2_panel_backups (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    server_id BIGINT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NULL,
    backup_format VARCHAR(20) NOT NULL,
    panel_version VARCHAR(80) NULL,
    size_bytes INT UNSIGNED NOT NULL,
    checksum CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    encrypted_payload MEDIUMBLOB NOT NULL,
    created_at DATETIME NOT NULL,
    verified_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_vpn_v2_panel_backup_server (server_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
