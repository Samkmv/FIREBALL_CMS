SET @vpn_v2_external_diagnostics = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'vpn_v2_external_sources' AND COLUMN_NAME = 'diagnostics_json'),
    'SELECT 1',
    'ALTER TABLE vpn_v2_external_sources ADD COLUMN diagnostics_json TEXT NULL'
);
PREPARE vpn_v2_external_diagnostics_stmt FROM @vpn_v2_external_diagnostics;
EXECUTE vpn_v2_external_diagnostics_stmt;
DEALLOCATE PREPARE vpn_v2_external_diagnostics_stmt;
