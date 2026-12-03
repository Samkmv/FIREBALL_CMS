CREATE TABLE IF NOT EXISTS vpn_v2_panel_backup_schedules (
    server_id INT UNSIGNED NOT NULL,
    interval_hours SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    retention_days SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    next_attempt_at DATETIME NULL,
    last_attempt_at DATETIME NULL,
    last_status VARCHAR(16) NULL,
    PRIMARY KEY (server_id),
    KEY idx_vpn_v2_backup_due (next_attempt_at),
    CONSTRAINT fk_vpn_v2_backup_schedule_server FOREIGN KEY (server_id)
        REFERENCES vpn_v2_servers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
