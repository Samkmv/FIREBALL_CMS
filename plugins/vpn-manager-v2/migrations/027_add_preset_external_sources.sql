SET @vpn_v2_external_preset_column_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'vpn_v2_external_sources' AND COLUMN_NAME = 'preset_id'),
    'SELECT 1',
    'ALTER TABLE vpn_v2_external_sources ADD COLUMN preset_id INT UNSIGNED NULL DEFAULT NULL AFTER plan_id'
);
PREPARE vpn_v2_external_preset_column_stmt FROM @vpn_v2_external_preset_column_sql;
EXECUTE vpn_v2_external_preset_column_stmt;
DEALLOCATE PREPARE vpn_v2_external_preset_column_stmt;

SET @vpn_v2_external_preset_unique_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'vpn_v2_external_sources' AND INDEX_NAME = 'uq_vpn_v2_external_sources_preset'),
    'SELECT 1',
    'ALTER TABLE vpn_v2_external_sources ADD UNIQUE KEY uq_vpn_v2_external_sources_preset (preset_id, relation_key)'
);
PREPARE vpn_v2_external_preset_unique_stmt FROM @vpn_v2_external_preset_unique_sql;
EXECUTE vpn_v2_external_preset_unique_stmt;
DEALLOCATE PREPARE vpn_v2_external_preset_unique_stmt;

SET @vpn_v2_external_preset_order_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'vpn_v2_external_sources' AND INDEX_NAME = 'idx_vpn_v2_external_sources_preset_order'),
    'SELECT 1',
    'ALTER TABLE vpn_v2_external_sources ADD KEY idx_vpn_v2_external_sources_preset_order (preset_id, sort_order, id)'
);
PREPARE vpn_v2_external_preset_order_stmt FROM @vpn_v2_external_preset_order_sql;
EXECUTE vpn_v2_external_preset_order_stmt;
DEALLOCATE PREPARE vpn_v2_external_preset_order_stmt;
