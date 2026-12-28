SET @vpn_external_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'vpn_v2_external_sources' AND COLUMN_NAME = 'sync_retry_at'),
    'SELECT 1',
    'ALTER TABLE vpn_v2_external_sources ADD COLUMN sync_retry_at DATETIME NULL DEFAULT NULL'
);
PREPARE vpn_external_stmt FROM @vpn_external_sql;
EXECUTE vpn_external_stmt;
DEALLOCATE PREPARE vpn_external_stmt;

SET @vpn_external_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'vpn_v2_external_sources' AND COLUMN_NAME = 'sync_failures'),
    'SELECT 1',
    'ALTER TABLE vpn_v2_external_sources ADD COLUMN sync_failures TINYINT UNSIGNED NOT NULL DEFAULT 0'
);
PREPARE vpn_external_stmt FROM @vpn_external_sql;
EXECUTE vpn_external_stmt;
DEALLOCATE PREPARE vpn_external_stmt;

SET @vpn_external_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'vpn_v2_external_sources' AND COLUMN_NAME = 'previous_configuration'),
    'SELECT 1',
    'ALTER TABLE vpn_v2_external_sources ADD COLUMN previous_configuration MEDIUMTEXT NULL'
);
PREPARE vpn_external_stmt FROM @vpn_external_sql;
EXECUTE vpn_external_stmt;
DEALLOCATE PREPARE vpn_external_stmt;
