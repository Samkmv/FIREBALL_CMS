SET @vpn_counter_generation_sql = IF(
    EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vpn_v2_subscription_nodes'
          AND COLUMN_NAME = 'traffic_generation'
    ),
    'SELECT 1',
    'ALTER TABLE vpn_v2_subscription_nodes
        ADD COLUMN traffic_generation BIGINT UNSIGNED NOT NULL DEFAULT 0,
        ADD COLUMN traffic_base_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
        ADD COLUMN traffic_base_upload BIGINT UNSIGNED NOT NULL DEFAULT 0,
        ADD COLUMN traffic_base_download BIGINT UNSIGNED NOT NULL DEFAULT 0'
);
PREPARE vpn_counter_generation_stmt FROM @vpn_counter_generation_sql;
EXECUTE vpn_counter_generation_stmt;
DEALLOCATE PREPARE vpn_counter_generation_stmt;
