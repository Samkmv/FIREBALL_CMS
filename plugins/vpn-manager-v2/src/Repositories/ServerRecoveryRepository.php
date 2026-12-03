<?php

namespace Fireball\VpnManagerV2\Repositories;

use Fireball\VpnManagerV2\Exceptions\ValidationException;

final class ServerRecoveryRepository
{
    public function targets(int $serverId): array
    {
        return db()->query(
            "SELECT i.*, COUNT(DISTINCT pn.plan_id) AS plan_count
             FROM vpn_v2_inbounds i
             INNER JOIN vpn_v2_plan_nodes pn ON pn.inbound_id = i.id AND pn.server_id = i.server_id
             WHERE i.server_id = ? AND pn.is_enabled = 1
             GROUP BY i.id ORDER BY i.id",
            [$serverId]
        )->get() ?: [];
    }

    public function subscriptions(int $serverId, bool $availableOnly = false): array
    {
        return db()->query(
            "SELECT sub.id, sub.status, sub.plan_id, p.name AS plan_name,
                    COALESCE(u.name, sub.manual_customer_name) AS customer_name,
                    sub.last_error,
                    (SELECT COUNT(*) FROM vpn_v2_subscription_nodes n
                     WHERE n.subscription_id = sub.id AND n.server_id = ?
                       AND n.status IN ('active', 'disabled') AND n.sync_status = 'synced') AS ready_count
             FROM vpn_v2_subscriptions sub
             INNER JOIN vpn_v2_plans p ON p.id = sub.plan_id AND p.deleted_at IS NULL
             LEFT JOIN users u ON u.id = sub.user_id
             WHERE sub.status IN ('active', 'provisioning', 'provisioning_failed', 'partial_sync', 'sync_error', 'suspended')
               AND sub.starts_at <= NOW() AND (sub.expires_at IS NULL OR sub.expires_at > NOW())
               AND EXISTS (SELECT 1 FROM vpn_v2_plan_nodes pn
                           INNER JOIN vpn_v2_inbounds i ON i.id = pn.inbound_id AND i.server_id = pn.server_id
                           WHERE pn.plan_id = sub.plan_id AND pn.server_id = ? AND pn.is_enabled = 1"
            . ($availableOnly ? " AND i.status = 'active' AND i.is_enabled = 1" : '') . ")
             ORDER BY sub.id",
            [$serverId, $serverId]
        )->get() ?: [];
    }

    /** Compare plan assignments with the last locally confirmed panel state. */
    public function discrepancies(int $serverId, int $offset): array
    {
        return db()->query(
            "SELECT sub.id, p.name AS plan_name,
                    COALESCE(u.name, sub.manual_customer_name) AS customer_name,
                    COUNT(*) AS expected_count,
                    SUM(CASE WHEN i.status <> 'active' OR i.is_enabled <> 1 THEN 1 ELSE 0 END) AS unavailable_inbound_count,
                    SUM(CASE WHEN i.status = 'active' AND i.is_enabled = 1 AND n.id IS NULL THEN 1 ELSE 0 END) AS missing_connection_count,
                    SUM(CASE WHEN n.sync_status = 'synced' AND n.is_obsolete = 0
                                  AND i.status = 'active' AND i.is_enabled = 1
                                  AND n.status = IF(sub.status = 'suspended', 'disabled', 'active')
                             THEN 1 ELSE 0 END) AS confirmed_count
             FROM vpn_v2_plan_nodes pn
             INNER JOIN vpn_v2_inbounds i ON i.id = pn.inbound_id AND i.server_id = pn.server_id
             INNER JOIN vpn_v2_plans p ON p.id = pn.plan_id AND p.deleted_at IS NULL
             INNER JOIN vpn_v2_subscriptions sub ON sub.plan_id = p.id
             LEFT JOIN users u ON u.id = sub.user_id
             LEFT JOIN vpn_v2_subscription_nodes n ON n.subscription_id = sub.id
                 AND n.server_id = pn.server_id AND n.inbound_id = pn.inbound_id
             WHERE pn.server_id = ? AND pn.is_enabled = 1
               AND sub.status IN ('active', 'provisioning', 'provisioning_failed', 'partial_sync', 'sync_error', 'suspended')
               AND sub.starts_at <= NOW() AND (sub.expires_at IS NULL OR sub.expires_at > NOW())
             GROUP BY sub.id, p.name, customer_name
             HAVING expected_count > confirmed_count
             ORDER BY sub.id LIMIT 51 OFFSET " . max(0, $offset),
            [$serverId]
        )->get() ?: [];
    }

    public function suggestMapping(array $targets, array $inbounds): ?array
    {
        $existing = array_fill_keys(array_column($targets, 'id'), true);
        $mapping = [];
        foreach ($targets as $target) {
            $oldId = (int)$target['id'];
            $matches = array_filter($inbounds, static fn(array $row): bool =>
                $row['status'] === 'active' && !empty($row['is_enabled'])
                && ((int)$row['id'] === $oldId || !isset($existing[(int)$row['id']]))
                && strtolower($row['protocol']) === strtolower($target['protocol'])
                && (int)$row['port'] === (int)$target['port']
                && $row['network'] === $target['network'] && $row['security'] === $target['security']
            );
            if (count($matches) !== 1) {
                return null;
            }
            $newId = (int)reset($matches)['id'];
            if (in_array($newId, $mapping, true)) {
                return null;
            }
            $mapping[$oldId] = $newId;
        }

        return $mapping;
    }

    /** Read-only preview of the CMS changes covered by a submitted recovery mapping. */
    public function preview(int $serverId, array $mapping): array
    {
        [$targets, $inbounds, $resolved] = $this->validatedMapping($serverId, $mapping);
        $configurations = db()->query(
            "SELECT id, SHA2(COALESCE(stream_settings_json, ''), 256) AS stream_hash,
                        SHA2(COALESCE(settings_json, ''), 256) AS settings_hash
             FROM vpn_v2_inbounds WHERE server_id = ?",
            [$serverId]
        )->get() ?: [];
        $configurationById = array_column($configurations, null, 'id');
        $rows = [];
        $destinations = [];
        $moving = 0;
        foreach ($targets as $target) {
            $oldId = (int)$target['id'];
            $newId = $resolved[$oldId];
            $new = $inbounds[$newId] ?? null;
            if ($new !== null) {
                $destinations[$newId] = [
                    'id' => $newId,
                    'remote_inbound_id' => (int)$new['remote_inbound_id'],
                    'protocol' => (string)$new['protocol'],
                    'port' => (int)$new['port'],
                    'network' => $new['network'],
                    'security' => $new['security'],
                    'default_flow' => $new['default_flow'],
                    'stream_hash' => $configurationById[$newId]['stream_hash'] ?? '',
                    'settings_hash' => $configurationById[$newId]['settings_hash'] ?? '',
                ];
            }
            $moving += $newId !== 0 && $newId !== $oldId ? 1 : 0;
            $rows[] = [
                'source' => (string)$target['name'],
                'destination' => $new['name'] ?? null,
                'plan_count' => (int)$target['plan_count'],
            ];
        }

        $assignments = db()->query(
            "SELECT pn.id, pn.plan_id, pn.inbound_id
             FROM vpn_v2_plan_nodes pn WHERE pn.server_id = ? AND pn.is_enabled = 1 ORDER BY pn.id",
            [$serverId]
        )->get() ?: [];
        $subscriptions = db()->query(
            "SELECT sub.id, sub.plan_id, sub.status, sub.starts_at, sub.expires_at, sub.traffic_limit_bytes,
                    sub.device_limit, sub.ip_limit
             FROM vpn_v2_subscriptions sub
             INNER JOIN vpn_v2_plans p ON p.id = sub.plan_id AND p.deleted_at IS NULL
             WHERE sub.status IN ('active', 'provisioning', 'provisioning_failed', 'partial_sync', 'sync_error', 'suspended')
               AND sub.starts_at <= NOW() AND (sub.expires_at IS NULL OR sub.expires_at > NOW())
               AND EXISTS (SELECT 1 FROM vpn_v2_plan_nodes pn
                           WHERE pn.plan_id = sub.plan_id AND pn.server_id = ? AND pn.is_enabled = 1)
             ORDER BY sub.id",
            [$serverId]
        )->get() ?: [];
        $planIds = [];
        foreach ($assignments as $assignment) {
            if (!empty($resolved[(int)$assignment['inbound_id']])) {
                $planIds[(int)$assignment['plan_id']] = true;
            }
        }
        $subscriptions = array_values(array_filter(
            $subscriptions,
            static fn(array $row): bool => isset($planIds[(int)$row['plan_id']])
        ));

        return [
            'mapping' => $resolved,
            'destinations' => $destinations,
            'rows' => $rows,
            'moving' => $moving,
            'subscription_count' => count($subscriptions),
            'signature' => hash('sha256', json_encode(
                [$resolved, $destinations, $assignments, $subscriptions],
                JSON_THROW_ON_ERROR
            )),
        ];
    }

    private function validatedMapping(int $serverId, array $mapping): array
    {
        $database = db();
        $targets = $this->targets($serverId);
        $inbounds = [];
        foreach ((new InboundRepository())->forServer($serverId) as $inbound) {
            $inbounds[(int)$inbound['id']] = $inbound;
        }
        $selected = [];
        $resolved = [];
        $existingTargets = array_fill_keys(array_column($targets, 'id'), true);
        foreach ($targets as $target) {
            $oldId = (int)$target['id'];
            $newId = filter_var($mapping[$oldId] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $old = $inbounds[$oldId] ?? null;
            if (($mapping[$oldId] ?? null) === 'skip'
                && (!$old || $old['status'] !== 'active' || empty($old['is_enabled']))) {
                $resolved[$oldId] = 0;
                continue;
            }
            $new = $newId === false ? null : ($inbounds[$newId] ?? null);
            if (!$new || $new['status'] !== 'active' || empty($new['is_enabled'])
                || strtolower((string)$target['protocol']) !== strtolower((string)$new['protocol'])
                || isset($selected[$newId]) || ($oldId !== $newId && isset($existingTargets[$newId]))) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_mapping_error'));
            }
            $selected[$newId] = true;
            $resolved[$oldId] = $newId;
            if ($oldId === $newId) {
                continue;
            }
            // A target already used by any subscription cannot silently absorb another identity.
            $collision = $database->query(
                'SELECT a.id FROM vpn_v2_subscription_nodes a
                 INNER JOIN vpn_v2_subscription_nodes b ON b.subscription_id = a.subscription_id
                 WHERE a.server_id = ? AND a.inbound_id = ? AND b.server_id = ? AND b.inbound_id = ? LIMIT 1',
                [$serverId, $newId, $serverId, $oldId]
            )->getOne();
            if ($collision) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_mapping_error'));
            }
            $planCollision = $database->query(
                'SELECT a.id FROM vpn_v2_plan_nodes a INNER JOIN vpn_v2_plan_nodes b ON b.plan_id = a.plan_id
                 WHERE a.server_id = ? AND a.inbound_id = ? AND b.server_id = ? AND b.inbound_id = ? LIMIT 1',
                [$serverId, $newId, $serverId, $oldId]
            )->getOne();
            if ($planCollision) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_mapping_error'));
            }
        }
        if ($targets !== [] && $selected === []) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_no_targets'));
        }

        return [$targets, $inbounds, $resolved];
    }

    /** Validate every mapping before changing topology; never merge two credentials. */
    public function remap(int $serverId, array $mapping, ?string $expectedSignature = null): void
    {
        $database = db();
        $ownsTransaction = !$database->inTransaction();
        if ($ownsTransaction) {
            $database->beginTransaction();
        }
        try {
            if (!$database->query("SELECT id FROM vpn_v2_servers WHERE id = ? AND status <> 'archived' FOR UPDATE", [$serverId])->getOne()) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_server_not_found'));
            }
            $plan = $this->assertPreviewSignature($serverId, $mapping, $expectedSignature);
            foreach ($plan['mapping'] as $oldId => $newId) {
                if ($newId === 0 || $oldId === $newId) {
                    continue;
                }
                $database->query(
                    'UPDATE vpn_v2_plan_nodes SET inbound_id = ?, updated_at = ? WHERE server_id = ? AND inbound_id = ?',
                    [$newId, date('Y-m-d H:i:s'), $serverId, $oldId]
                );
                $database->query(
                    'UPDATE vpn_v2_server_preset_nodes node
                     LEFT JOIN vpn_v2_server_preset_nodes replacement ON replacement.preset_id = node.preset_id
                         AND replacement.server_id = node.server_id AND replacement.inbound_id = ?
                     SET node.inbound_id = ?
                     WHERE node.server_id = ? AND node.inbound_id = ? AND replacement.id IS NULL',
                    [$newId, $newId, $serverId, $oldId]
                );
                // Preserve UUID/password, subId, URL, counters and the local node id.
                $database->query(
                    'UPDATE vpn_v2_subscription_nodes SET inbound_id = ?, network = ?, security = ?,
                         sync_status = CASE WHEN status = \'deleted\' AND sync_status = \'remote_deleted\'
                                            THEN sync_status ELSE \'replacement_pending\' END, updated_at = ?
                     WHERE server_id = ? AND inbound_id = ? AND status NOT IN (\'deleting\', \'pending_remote_delete\', \'delete_failed\')',
                    [$newId, $plan['destinations'][$newId]['network'], $plan['destinations'][$newId]['security'],
                        date('Y-m-d H:i:s'), $serverId, $oldId]
                );
            }
            if ($ownsTransaction) {
                $database->commit();
            }
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $database->inTransaction()) {
                $database->rollBack();
            }
            throw $exception;
        }
    }

    public function assertPreviewSignature(int $serverId, array $mapping, ?string $expectedSignature): array
    {
        $plan = $this->preview($serverId, $mapping);
        if ($expectedSignature !== null && !hash_equals($expectedSignature, $plan['signature'])) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_preview_stale'));
        }
        return $plan;
    }

    public function operations(int $serverId): array
    {
        return db()->query(
            "SELECT operation_id, subscription_id, status, processed_count, total_count, last_error, updated_at,
                    payload_json, recovery_progress_json
             FROM vpn_v2_operations
             WHERE server_id = ? AND operation_type IN ('sync_subscription', 'recover_server_batch') AND source = 'manual_sync'
             ORDER BY id DESC",
            [$serverId]
        )->get() ?: [];
    }

    public function operation(int $serverId, string $uuid): ?array
    {
        $row = db()->query(
            "SELECT * FROM vpn_v2_operations WHERE server_id = ? AND operation_id = ?
             AND operation_type IN ('sync_subscription', 'recover_server_batch') AND source = 'manual_sync' LIMIT 1",
            [$serverId, $uuid]
        )->getOne();
        $payload = json_decode((string)($row['payload_json'] ?? ''), true);
        return is_array($row) && (int)($payload['repair_server_id'] ?? 0) === $serverId ? $row : null;
    }

    public function hasPendingRecovery(int $serverId): bool
    {
        return (bool)db()->query(
            "SELECT id FROM vpn_v2_operations WHERE server_id = ? AND source = 'manual_sync'
             AND operation_type IN ('recover_server_batch', 'sync_subscription')
             AND status IN ('pending', 'running', 'retry')
             AND JSON_EXTRACT(payload_json, '$.repair_server_id') IS NOT NULL LIMIT 1",
            [$serverId]
        )->getColumn();
    }

    public function latestBatchRun(int $serverId): ?string
    {
        $run = db()->query(
            "SELECT JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.recovery_run')) FROM vpn_v2_operations
             WHERE server_id = ? AND operation_type = 'recover_server_batch' ORDER BY id DESC LIMIT 1",
            [$serverId]
        )->getColumn();
        return is_string($run) ? $run : null;
    }
}
