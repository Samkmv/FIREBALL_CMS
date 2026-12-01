<?php

namespace Fireball\VpnManagerV2\Repositories;

final class SubscriptionConfigRepository
{
    public function findByToken(string $token): ?array
    {
        $rows = db()->query(
            'SELECT id, user_id, plan_id, status, starts_at, expires_at, traffic_limit_bytes,
                    traffic_used_bytes, device_limit, ip_limit, subscription_token, revision, config_updated_at, created_by,
                    created_at, updated_at
             FROM vpn_v2_subscriptions WHERE subscription_token_hash = ? LIMIT 3',
            [hash('sha256', $token)]
        )->get() ?: [];
        foreach ($rows as $row) {
            if (is_array($row) && hash_equals((string)($row['subscription_token'] ?? ''), $token)) {
                return $row;
            }
        }

        return null;
    }

    public function activeNodes(int $subscriptionId): array
    {
        return $this->activeNodesForSubscriptions([$subscriptionId]);
    }

    public function trafficBreakdown(int $subscriptionId): array
    {
        if ($subscriptionId <= 0) {
            return ['upload_bytes' => 0, 'download_bytes' => 0, 'traffic_used_bytes' => 0];
        }

        $row = db()->query(
            "SELECT COALESCE(SUM(upload_bytes), 0) AS upload_bytes,
                    COALESCE(SUM(download_bytes), 0) AS download_bytes,
                    COALESCE(SUM(traffic_used_bytes), 0) AS traffic_used_bytes
             FROM vpn_v2_subscription_nodes
             WHERE subscription_id = ? AND (status <> 'deleted' OR sync_status = 'server_removed')",
            [$subscriptionId]
        )->getOne();

        return [
            'upload_bytes' => max(0, (int)($row['upload_bytes'] ?? 0)),
            'download_bytes' => max(0, (int)($row['download_bytes'] ?? 0)),
            'traffic_used_bytes' => max(0, (int)($row['traffic_used_bytes'] ?? 0)),
        ];
    }

    public function activeNodesForSubscriptions(array $subscriptionIds): array
    {
        $subscriptionIds = array_values(array_unique(array_filter(array_map('intval', $subscriptionIds))));
        if ($subscriptionIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($subscriptionIds), '?'));
        $rows = db()->query(
            "SELECT n.id AS node_id, n.subscription_id, COALESCE(pn.sort_order, n.sort_order) AS sort_order, n.remote_client_id,
                    n.client_uuid, n.encrypted_client_credential,
                    n.client_email,
                    n.client_sub_id, n.flow, n.traffic_limit_bytes, n.sync_status,
                    n.lkg_snapshot_json, n.lkg_snapshot_hash, n.lkg_validity,
                    n.updated_at AS node_updated_at,
                    s.id AS server_id, s.name AS server_name, s.code AS server_code,
                    s.panel_url, s.country_code, s.country_name, s.city, s.show_flag, s.maintenance_mode,
                    s.updated_at AS server_updated_at,
                    i.id AS inbound_id, i.remote_inbound_id, i.name AS inbound_name,
                    i.remark AS inbound_remark, i.status AS inbound_status, i.protocol, i.port, i.network, i.security,
                    i.settings_json, i.stream_settings_json, i.synced_at,
                    i.updated_at AS inbound_updated_at
             FROM vpn_v2_subscription_nodes n
             INNER JOIN vpn_v2_servers s ON s.id = n.server_id
             INNER JOIN vpn_v2_inbounds i ON i.id = n.inbound_id AND i.server_id = n.server_id
             INNER JOIN vpn_v2_subscriptions sub ON sub.id = n.subscription_id
             LEFT JOIN vpn_v2_plan_nodes pn ON pn.plan_id = sub.plan_id
               AND pn.server_id = n.server_id AND pn.inbound_id = n.inbound_id AND pn.is_enabled = 1
             WHERE n.subscription_id IN (" . $placeholders . ") AND n.status = 'active' AND n.desired_enabled = 1
               AND (n.is_obsolete = 0 OR pn.id IS NOT NULL)
               AND s.is_enabled = 1 AND i.is_enabled = 1
               AND (i.status = 'active' OR (i.status = 'sync_missing' AND n.lkg_validity = 'valid'
                    AND n.lkg_snapshot_json IS NOT NULL AND n.lkg_snapshot_json <> ''))
             ORDER BY COALESCE(pn.sort_order, n.sort_order) ASC, pn.id ASC, n.id ASC",
            $subscriptionIds
        )->get() ?: [];

        $nodes = [];
        foreach ($rows as $row) {
            $snapshot = [];
            if ((string)($row['lkg_validity'] ?? '') === 'valid'
                && trim((string)($row['lkg_snapshot_json'] ?? '')) !== '') {
                $decoded = json_decode((string)$row['lkg_snapshot_json'], true);
                $snapshot = is_array($decoded) ? $decoded : [];
            }
            if (($row['inbound_status'] ?? '') === 'sync_missing' && $snapshot === []) {
                continue;
            }
            unset($row['lkg_snapshot_json'], $row['inbound_status']);
            $nodes[] = $snapshot !== [] ? array_replace($row, $snapshot) : $row;
        }

        return $nodes;
    }

    public function activeNode(int $nodeId): ?array
    {
        $row = db()->query(
            "SELECT subscription_id FROM vpn_v2_subscription_nodes
             WHERE id = ? AND status = 'active' LIMIT 1",
            [$nodeId]
        )->getOne();
        if (!is_array($row)) {
            return null;
        }
        foreach ($this->activeNodesForSubscriptions([(int)$row['subscription_id']]) as $node) {
            if ((int)($node['node_id'] ?? 0) === $nodeId) {
                return $node;
            }
        }

        return null;
    }

    public function revisionMetadata(int $subscriptionId): ?array
    {
        $row = db()->query(
            'SELECT id, subscription_token, revision, config_updated_at, updated_at
             FROM vpn_v2_subscriptions WHERE id = ? LIMIT 1',
            [$subscriptionId]
        )->getOne();

        return is_array($row) ? $row : null;
    }

    public function incrementRevision(int $subscriptionId, bool $touchConfig): bool
    {
        $now = date('Y-m-d H:i:s');
        $configSql = $touchConfig ? ', config_updated_at = ?' : '';
        $params = $touchConfig ? [$now, $now, $subscriptionId] : [$now, $subscriptionId];
        db()->query(
            'UPDATE vpn_v2_subscriptions
             SET revision = revision + 1, updated_at = ?' . $configSql . '
             WHERE id = ?',
            $params
        );

        return db()->rowCount() === 1;
    }

    public function subscriptionIdsForServer(int $serverId): array
    {
        $rows = db()->query(
            "SELECT DISTINCT sub.id
             FROM vpn_v2_subscriptions sub
             INNER JOIN vpn_v2_subscription_nodes n ON n.subscription_id = sub.id
             WHERE n.server_id = ? AND sub.status IN ('active', 'partial_sync', 'sync_error')
               AND sub.starts_at <= NOW()
               AND (sub.expires_at IS NULL OR sub.expires_at > NOW())",
            [$serverId]
        )->get() ?: [];

        return array_values(array_filter(array_map(
            static fn(array $row): int => (int)($row['id'] ?? 0),
            $rows
        )));
    }

    public function activeRevisionMetadata(): array
    {
        return db()->query(
            "SELECT id, subscription_token, revision, config_updated_at, updated_at
             FROM vpn_v2_subscriptions
             WHERE status IN ('active', 'partial_sync', 'sync_error')
             ORDER BY id ASC"
        )->get() ?: [];
    }

    public function subscriptionIdsForGlobalConfig(): array
    {
        return array_values(array_filter(array_map(
            static fn(array $row): int => (int)($row['id'] ?? 0),
            $this->activeRevisionMetadata()
        )));
    }

    public function tokenForSubscription(int $subscriptionId): ?string
    {
        $token = db()->query(
            'SELECT subscription_token FROM vpn_v2_subscriptions WHERE id = ? LIMIT 1',
            [$subscriptionId]
        )->getColumn();
        $token = trim((string)$token);

        return $token !== '' ? $token : null;
    }
}
