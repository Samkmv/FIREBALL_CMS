SET @vpn_v2_balancer_source_column_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'vpn_v2_external_sources' AND COLUMN_NAME = 'balancer_group_id'),
    'SELECT 1',
    'ALTER TABLE vpn_v2_external_sources ADD COLUMN balancer_group_id INT UNSIGNED NULL DEFAULT NULL'
);
PREPARE vpn_v2_balancer_source_column_stmt FROM @vpn_v2_balancer_source_column_sql;
EXECUTE vpn_v2_balancer_source_column_stmt;
DEALLOCATE PREPARE vpn_v2_balancer_source_column_stmt;

SET @vpn_v2_balancer_source_unique_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'vpn_v2_external_sources' AND INDEX_NAME = 'uq_vpn_v2_external_group'),
    'SELECT 1',
    'ALTER TABLE vpn_v2_external_sources ADD UNIQUE KEY uq_vpn_v2_external_group (balancer_group_id, relation_key)'
);
PREPARE vpn_v2_balancer_source_unique_stmt FROM @vpn_v2_balancer_source_unique_sql;
EXECUTE vpn_v2_balancer_source_unique_stmt;
DEALLOCATE PREPARE vpn_v2_balancer_source_unique_stmt;

SET @vpn_v2_balancer_source_fk_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
           AND TABLE_NAME = 'vpn_v2_external_sources' AND CONSTRAINT_NAME = 'fk_vpn_v2_external_group'),
    'SELECT 1',
    'ALTER TABLE vpn_v2_external_sources ADD CONSTRAINT fk_vpn_v2_external_group
        FOREIGN KEY (balancer_group_id) REFERENCES vpn_v2_balancer_groups(id) ON DELETE CASCADE'
);
PREPARE vpn_v2_balancer_source_fk_stmt FROM @vpn_v2_balancer_source_fk_sql;
EXECUTE vpn_v2_balancer_source_fk_stmt;
DEALLOCATE PREPARE vpn_v2_balancer_source_fk_stmt;
