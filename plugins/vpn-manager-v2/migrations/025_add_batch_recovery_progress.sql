SET @vpn_v2_recovery_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vpn_v2_operations' AND COLUMN_NAME = 'recovery_progress_json'),
    'SELECT 1',
    'ALTER TABLE vpn_v2_operations ADD COLUMN recovery_progress_json LONGTEXT NULL'
);
PREPARE vpn_v2_recovery_stmt FROM @vpn_v2_recovery_ddl;
EXECUTE vpn_v2_recovery_stmt;
DEALLOCATE PREPARE vpn_v2_recovery_stmt;

SET @vpn_v2_archive_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vpn_v2_subscription_nodes'
             AND COLUMN_NAME = 'desired_before_remote_delete'),
    'SELECT 1',
    'ALTER TABLE vpn_v2_subscription_nodes ADD COLUMN desired_before_remote_delete TINYINT UNSIGNED NULL'
);
PREPARE vpn_v2_archive_stmt FROM @vpn_v2_archive_ddl;
EXECUTE vpn_v2_archive_stmt;
DEALLOCATE PREPARE vpn_v2_archive_stmt;
