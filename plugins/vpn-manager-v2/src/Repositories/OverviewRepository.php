<?php

namespace Fireball\VpnManagerV2\Repositories;

final class OverviewRepository
{
    private const TABLES = [
        'vpn_v2_servers',
        'vpn_v2_inbounds',
        'vpn_v2_plans',
        'vpn_v2_plan_nodes',
        'vpn_v2_server_presets',
        'vpn_v2_server_preset_nodes',
        'vpn_v2_subscriptions',
        'vpn_v2_subscription_nodes',
        'vpn_v2_subscription_items',
        'vpn_v2_external_sources',
        'vpn_v2_balancer_groups',
        'vpn_v2_balancer_group_plans',
        'vpn_v2_routing_profiles',
        'vpn_v2_events',
        'vpn_v2_notifications',
        'vpn_v2_access_requests',
    ];

    private const REQUIRED_COLUMNS = [
        'vpn_v2_plans.server_preset_id',
        'vpn_v2_servers.auth_type',
        'vpn_v2_subscriptions.revision',
        'vpn_v2_subscriptions.subscription_token_hash',
        'vpn_v2_subscriptions.internal_comment',
        'vpn_v2_subscriptions.client_display_name',
        'vpn_v2_subscriptions.traffic_used_bytes',
        'vpn_v2_subscription_nodes.flow',
        'vpn_v2_subscription_nodes.sort_order',
        'vpn_v2_subscription_nodes.traffic_used_bytes',
        'vpn_v2_subscription_nodes.traffic_base_download',
        'vpn_v2_subscription_nodes.traffic_base_upload',
        'vpn_v2_subscription_nodes.traffic_base_bytes',
        'vpn_v2_subscription_nodes.traffic_generation',
        'vpn_v2_subscription_nodes.encrypted_client_credential',
        'vpn_v2_subscription_nodes.presence_last_online_at',
        'vpn_v2_subscription_items.effective_status',
        'vpn_v2_external_sources.encrypted_snapshot',
        'vpn_v2_external_sources.plan_id',
        'vpn_v2_external_sources.preset_id',
        'vpn_v2_external_sources.diagnostics_json',
        'vpn_v2_external_sources.balancer_group_id',
        'vpn_v2_external_sources.sync_retry_at',
        'vpn_v2_external_sources.sync_failures',
        'vpn_v2_external_sources.previous_configuration',
        'vpn_v2_plans.deleted_at',
        'vpn_v2_notifications.occurrence_key',
    ];

    private const AVAILABLE_SUBSCRIPTION = "sub.status IN ('active', 'partial_sync', 'sync_error')
            AND sub.starts_at <= NOW() AND (sub.expires_at IS NULL OR sub.expires_at > NOW())
            AND (sub.traffic_limit_bytes IS NULL OR sub.traffic_limit_bytes = 0
                 OR COALESCE(sub.traffic_used_bytes, 0) < sub.traffic_limit_bytes)";

    public function diagnostics(): array
    {
        $presentTables = $this->presentTables();
        $presentColumns = $this->presentColumns();
        $migrationFiles = $this->migrationFiles();
        $appliedMigrations = $this->appliedMigrations();
        $pendingMigrations = array_values(array_diff($migrationFiles, array_keys($appliedMigrations)));
        $missingColumns = array_values(array_diff(self::REQUIRED_COLUMNS, $presentColumns));
        $missingTables = array_values(array_diff(self::TABLES, $presentTables));
        $plugin = $this->pluginMetadata();

        return [
            'available' => true,
            'is_ready' => $missingTables === [] && $missingColumns === [] && $pendingMigrations === [],
            'version' => $plugin['disk_version'],
            'installed_version' => $plugin['installed_version'],
            'plugin_status' => $plugin['status'],
            'jobs_count' => count(\FireballPluginVpnManagerV2::jobs()),
            'schema' => [
                'required_columns' => self::REQUIRED_COLUMNS,
                'present_columns' => $presentColumns,
                'missing_columns' => $missingColumns,
                'missing_tables' => $missingTables,
            ],
            'migrations' => [
                'files_count' => count($migrationFiles),
                'applied_count' => count(array_intersect($migrationFiles, array_keys($appliedMigrations))),
                'pending' => $pendingMigrations,
                'last_executed_at' => $this->lastMigrationDate($appliedMigrations),
            ],
            'data' => $this->dataSummary($presentTables),
        ];
    }

    public static function unavailable(): array
    {
        return [
            'available' => false,
            'is_ready' => false,
            'version' => '—',
            'installed_version' => '—',
            'plugin_status' => 'unknown',
            'jobs_count' => count(\FireballPluginVpnManagerV2::jobs()),
            'schema' => [
                'required_columns' => self::REQUIRED_COLUMNS,
                'present_columns' => [],
                'missing_columns' => [],
                'missing_tables' => [],
            ],
            'migrations' => [
                'files_count' => 0,
                'applied_count' => 0,
                'pending' => [],
                'last_executed_at' => null,
            ],
            'data' => self::emptyDataSummary(),
        ];
    }

    public function dashboard(): array
    {
        $active = self::AVAILABLE_SUBSCRIPTION;
        return [
            'traffic' => $this->safeCount("SELECT COALESCE(SUM(sub.traffic_used_bytes), 0)
                FROM vpn_v2_subscriptions sub WHERE {$active}"),
            'groups' => $this->readRows('SELECT COUNT(*) AS total,
                COALESCE(SUM(is_enabled = 1), 0) AS enabled FROM vpn_v2_balancer_groups')[0] ?? null,
            'external_errors' => $this->safeCount("SELECT COUNT(*) FROM vpn_v2_external_sources
                WHERE deleted_at IS NULL AND is_enabled = 1 AND sync_status = 'sync_error'"),
            'operation_errors' => $this->safeCount("SELECT COUNT(*) FROM vpn_v2_operations
                WHERE status IN ('failed', 'retrying', 'remote_unavailable')"),
            'expiring' => $this->readRows("SELECT sub.id, sub.expires_at,
                COALESCE(NULLIF(TRIM(sub.client_display_name), ''), NULLIF(TRIM(sub.manual_customer_name), ''),
                         NULLIF(TRIM(u.name), ''), NULLIF(TRIM(u.login), '')) AS subscription_label
                FROM vpn_v2_subscriptions sub LEFT JOIN users u ON u.id = sub.user_id
                WHERE {$active} AND sub.expires_at <= DATE_ADD(NOW(), INTERVAL 7 DAY)
                ORDER BY sub.expires_at, sub.id LIMIT 5"),
        ];
    }

    private function readRows(string $sql): ?array
    {
        try {
            return db()->query($sql)->get() ?: [];
        } catch (\Throwable) {
            return null;
        }
    }

    private function presentTables(): array
    {
        $placeholders = implode(', ', array_fill(0, count(self::TABLES), '?'));
        $rows = db()->query(
            'SELECT TABLE_NAME
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME IN (' . $placeholders . ')',
            self::TABLES
        )->get() ?: [];
        $tables = array_values(array_filter(array_map(
            static fn(array $row): string => (string)($row['TABLE_NAME'] ?? $row['table_name'] ?? ''),
            $rows
        )));
        sort($tables);

        return $tables;
    }

    private function presentColumns(): array
    {
        $placeholders = implode(', ', array_fill(0, count(self::TABLES), '?'));
        $rows = db()->query(
            'SELECT TABLE_NAME, COLUMN_NAME
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME IN (' . $placeholders . ')',
            self::TABLES
        )->get() ?: [];
        $columns = [];
        foreach ($rows as $row) {
            $table = (string)($row['TABLE_NAME'] ?? $row['table_name'] ?? '');
            $column = (string)($row['COLUMN_NAME'] ?? $row['column_name'] ?? '');
            if ($table !== '' && $column !== '') {
                $columns[] = $table . '.' . $column;
            }
        }

        return array_values(array_intersect(self::REQUIRED_COLUMNS, $columns));
    }

    private function migrationFiles(): array
    {
        $files = glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: [];
        $migrations = array_map('basename', $files);
        sort($migrations);

        return $migrations;
    }

    private function appliedMigrations(): array
    {
        $rows = db()->query(
            'SELECT migration, executed_at
             FROM plugin_migrations
             WHERE plugin_slug = ?
             ORDER BY id ASC',
            [\FireballPluginVpnManagerV2::SLUG]
        )->get() ?: [];
        $migrations = [];
        foreach ($rows as $row) {
            $name = (string)($row['migration'] ?? '');
            if ($name !== '') {
                $migrations[$name] = (string)($row['executed_at'] ?? '');
            }
        }

        return $migrations;
    }

    private function lastMigrationDate(array $migrations): ?string
    {
        $dates = array_values(array_filter($migrations, static fn(string $date): bool => $date !== ''));
        if ($dates === []) {
            return null;
        }
        rsort($dates);

        return $dates[0];
    }

    private function pluginMetadata(): array
    {
        $metadataPath = dirname(__DIR__, 2) . '/plugin.json';
        $metadata = is_file($metadataPath)
            ? json_decode((string)file_get_contents($metadataPath), true)
            : null;
        $row = db()->query(
            'SELECT version, status FROM plugins WHERE slug = ? LIMIT 1',
            [\FireballPluginVpnManagerV2::SLUG]
        )->getOne() ?: [];

        return [
            'disk_version' => is_array($metadata) ? (string)($metadata['version'] ?? '—') : '—',
            'installed_version' => (string)($row['version'] ?? '—'),
            'status' => (string)($row['status'] ?? 'unknown'),
        ];
    }

    private function dataSummary(array $presentTables): array
    {
        $data = self::emptyDataSummary();
        if (in_array('vpn_v2_servers', $presentTables, true)) {
            $data['servers'] = [
                'total' => $this->safeCount("SELECT COUNT(*) FROM vpn_v2_servers WHERE status <> 'archived'"),
                'active' => $this->safeCount("SELECT COUNT(*) FROM vpn_v2_servers WHERE status = 'online'"),
                'enabled' => $this->safeCount('SELECT COUNT(*) FROM vpn_v2_servers WHERE is_enabled = 1'),
                'errors' => $this->safeCount("SELECT COUNT(*) FROM vpn_v2_servers WHERE status IN ('offline', 'error')"),
            ];
        }
        if (in_array('vpn_v2_inbounds', $presentTables, true)) {
            $data['inbounds'] = [
                'total' => $this->safeCount("SELECT COUNT(*) FROM vpn_v2_inbounds WHERE status <> 'archived'"),
                'active' => $this->safeCount("SELECT COUNT(*) FROM vpn_v2_inbounds WHERE status = 'active'"),
                'enabled' => $this->safeCount('SELECT COUNT(*) FROM vpn_v2_inbounds WHERE is_enabled = 1'),
                'errors' => $this->safeCount("SELECT COUNT(*) FROM vpn_v2_inbounds WHERE status IN ('sync_missing', 'error')"),
            ];
        }
        if (in_array('vpn_v2_plans', $presentTables, true)) {
            $data['plans'] = [
                'total' => $this->safeCount('SELECT COUNT(*) FROM vpn_v2_plans WHERE deleted_at IS NULL'),
                'active' => $this->safeCount('SELECT COUNT(*) FROM vpn_v2_plans WHERE is_active = 1 AND deleted_at IS NULL'),
                'enabled' => null,
                'errors' => null,
            ];
        }
        $availableSubscription = self::AVAILABLE_SUBSCRIPTION;
        if (in_array('vpn_v2_subscriptions', $presentTables, true)) {
            $data['subscriptions'] = [
                'total' => $this->safeCount("SELECT COUNT(*) FROM vpn_v2_subscriptions WHERE status <> 'deleted'"),
                'active' => $this->safeCount("SELECT COUNT(*) FROM vpn_v2_subscriptions sub WHERE {$availableSubscription}"),
                'enabled' => null,
                'errors' => $this->safeCount("SELECT COUNT(*) FROM vpn_v2_subscriptions WHERE status IN ('provisioning_failed', 'partial_sync', 'sync_error', 'delete_failed')"),
            ];
        }
        if (in_array('vpn_v2_subscription_nodes', $presentTables, true)) {
            $currentConnections = "FROM vpn_v2_subscription_nodes n
                INNER JOIN vpn_v2_subscriptions sub ON sub.id = n.subscription_id
                INNER JOIN vpn_v2_servers s ON s.id = n.server_id
                INNER JOIN vpn_v2_inbounds i ON i.id = n.inbound_id AND i.server_id = n.server_id
                WHERE sub.status <> 'deleted' AND n.status <> 'deleted' AND i.status <> 'archived'
                  AND (n.is_obsolete = 0 OR EXISTS (
                      SELECT 1 FROM vpn_v2_plan_nodes pn
                      WHERE pn.plan_id = sub.plan_id AND pn.server_id = n.server_id
                        AND pn.inbound_id = n.inbound_id AND pn.is_enabled = 1
                  ))";
            $data['connections'] = [
                'total' => $this->safeCount("SELECT COUNT(*) {$currentConnections}"),
                'active' => $this->safeCount("SELECT COUNT(*) {$currentConnections}
                    AND {$availableSubscription} AND n.status = 'active' AND s.is_enabled = 1
                    AND s.maintenance_mode = 0 AND i.is_enabled = 1 AND i.status = 'active'"),
                'enabled' => null,
                'errors' => $this->safeCount("SELECT COUNT(*) {$currentConnections}
                    AND n.status IN ('create_failed', 'sync_error', 'delete_failed')"),
            ];
        }

        return $data;
    }

    private function safeCount(string $sql): ?int
    {
        try {
            return (int)db()->query($sql)->getColumn();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function emptyDataSummary(): array
    {
        $empty = ['total' => null, 'active' => null, 'enabled' => null, 'errors' => null];

        return [
            'servers' => $empty,
            'inbounds' => $empty,
            'plans' => $empty,
            'subscriptions' => $empty,
            'connections' => $empty,
        ];
    }
}
