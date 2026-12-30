<?php

namespace Fireball\VpnManagerV2\Repositories;

use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Support\SecretCipher;
use PDOException;

final class ExternalSourceRepository
{
    public const REFRESH_INTERVAL_SECONDS = 300;

    public function __construct(
        private readonly bool $forPlan = false,
        private readonly bool $forPreset = false,
        private readonly bool $forBalancer = false,
    ) {
        if ((int)$forPlan + (int)$forPreset + (int)$forBalancer > 1) {
            throw new \InvalidArgumentException('external_source_scope_invalid');
        }
    }

    /** Scope is internal, never an SQL identifier supplied by a request. */
    private function ownedQuery(string $sql, array $parameters = []): object
    {
        $column = match (true) {
            $this->forPlan => 'plan_id',
            $this->forPreset => 'preset_id',
            $this->forBalancer => 'balancer_group_id',
            default => 'parent_subscription_id',
        };
        return db()->query($column === 'parent_subscription_id' ? $sql : str_replace('parent_subscription_id', $column, $sql), $parameters);
    }

    public function planIdForSubscription(int $subscriptionId): int
    {
        return (int)db()->query(
            "SELECT plan_id FROM vpn_v2_subscriptions WHERE id = ? AND status NOT IN ('deleted', 'deleting') LIMIT 1",
            [$subscriptionId]
        )->getColumn();
    }

    public function presetIdForSubscription(int $subscriptionId): int
    {
        $row = db()->query(
            'SELECT p.server_preset_id AS preset_id
             FROM vpn_v2_subscriptions s INNER JOIN vpn_v2_plans p ON p.id = s.plan_id
             WHERE s.id = ? AND s.status NOT IN (\'deleted\', \'deleting\') LIMIT 1',
            [$subscriptionId]
        )->getOne();
        return is_array($row) ? (int)($row['preset_id'] ?? 0) : (int)$row;
    }

    public function itemsForParent(int $parentId): array
    {
        return $this->ownedQuery(
            'SELECT id, parent_subscription_id, source_type, name, source_preview, source_hash,
                    config_count, is_enabled, sort_order, sync_status, last_sync_at, last_error,
                    created_at, updated_at, diagnostics_json
                    ' . ($this->forBalancer ? ', sync_retry_at, (previous_configuration IS NOT NULL) AS has_previous' : '') . '
             FROM vpn_v2_external_sources
             WHERE parent_subscription_id = ? AND deleted_at IS NULL
             ORDER BY sort_order ASC, id ASC',
            [$parentId]
        )->get() ?: [];
    }

    public function find(int $parentId, int $id, bool $forUpdate = false): ?array
    {
        $row = $this->ownedQuery(
            'SELECT * FROM vpn_v2_external_sources
             WHERE id = ? AND parent_subscription_id = ? AND deleted_at IS NULL LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''),
            [$id, $parentId]
        )->getOne();

        return is_array($row) ? $row : null;
    }

    public function create(
        int $parentId,
        string $type,
        string $name,
        string $encryptedSource,
        string $sourceHash,
        string $preview,
        string $encryptedSnapshot,
        string $snapshotHash,
        int $configCount,
        ?int $adminId,
        ?array $diagnostics = null,
    ): int {
        $database = db();
        $report = $diagnostics === null ? null : json_encode($diagnostics, JSON_THROW_ON_ERROR);
        $ownTransaction = !$database->inTransaction();
        if ($ownTransaction) {
            $database->beginTransaction();
        }
        try {
            $group = $balancers = null;
            if ($this->forBalancer) {
                $balancers = new BalancerGroupRepository();
                $group = $balancers->find($parentId, lock: true);
                if ($group === null) {
                    throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_balancer_invalid'));
                }
            }
            if ($this->forPreset) {
                // Serialize attachment with preset deletion after the external link has been fetched.
                (new ServerPresetRepository())->requirePreset($parentId);
            }
            $duplicate = $this->ownedQuery(
                'SELECT id, (encrypted_source = \'\' OR encrypted_snapshot = \'\') AS needs_repair
                 FROM vpn_v2_external_sources
                 WHERE parent_subscription_id = ? AND relation_key = ? LIMIT 1 FOR UPDATE',
                [$parentId, $sourceHash]
            )->getOne();
            if (is_array($duplicate)) {
                if (empty($duplicate['needs_repair'])) {
                    throw new \InvalidArgumentException('external_source_duplicate');
                }

                // Older builds stored empty ciphertext when a link or its contents included a bullet.
                // The same scope and relation key prove that the submitted source belongs to this row.
                $id = (int)$duplicate['id'];
                $now = date('Y-m-d H:i:s');
                $this->ownedQuery(
                    'UPDATE vpn_v2_external_sources
                     SET encrypted_source = ?, encrypted_snapshot = ?, snapshot_hash = ?, config_count = ?,
                         sync_status = IF(is_enabled = 1, \'synced\', \'disabled\'),
                         last_sync_at = ?, last_error = NULL, updated_at = ?, diagnostics_json = ?
                     WHERE id = ? AND parent_subscription_id = ? AND deleted_at IS NULL',
                    [$encryptedSource, $encryptedSnapshot, $snapshotHash, $configCount, $now, $now, $report, $id, $parentId]
                );
                if ($group !== null) {
                    $balancers->changeSourceMembership($group, $id, true);
                }
                if ($ownTransaction) {
                    $database->commit();
                }

                return $id;
            }
            $sortOrder = (int)$this->ownedQuery(
                'SELECT COALESCE(MAX(sort_order), 0) + 10 FROM vpn_v2_external_sources
                 WHERE parent_subscription_id = ? AND deleted_at IS NULL FOR UPDATE',
                [$parentId]
            )->getColumn();
            $now = date('Y-m-d H:i:s');
            $this->ownedQuery(
                'INSERT INTO vpn_v2_external_sources
                    (parent_subscription_id, source_type, name, encrypted_source, source_hash,
                     source_preview, encrypted_snapshot, snapshot_hash, config_count, is_enabled,
                     sort_order, sync_status, last_sync_at, relation_key, created_by, created_at, updated_at, diagnostics_json)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, \'synced\', ?, ?, ?, ?, ?, ?)',
                [
                    $parentId,
                    $type,
                    $name,
                    $encryptedSource,
                    $sourceHash,
                    $preview,
                    $encryptedSnapshot,
                    $snapshotHash,
                    $configCount,
                    max(10, $sortOrder),
                    $now,
                    $sourceHash,
                    $adminId !== null && $adminId > 0 ? $adminId : null,
                    $now,
                    $now,
                    $report,
                ]
            );
            $id = (int)$database->getInsertId();
            if ($group !== null) {
                $balancers->changeSourceMembership($group, $id, true);
            }
            if ($ownTransaction) {
                $database->commit();
            }

            return $id;
        } catch (\Throwable $exception) {
            if ($ownTransaction && $database->inTransaction()) {
                $database->rollBack();
            }
            throw $exception;
        }
    }

    public function source(array $item): string
    {
        return SecretCipher::decrypt((string)($item['encrypted_source'] ?? ''));
    }

    public function updateSnapshot(int $id, array $uris, ?array $diagnostics = null): void
    {
        $json = json_encode(array_values($uris), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $now = date('Y-m-d H:i:s');
        $this->ownedQuery(
            'UPDATE vpn_v2_external_sources
             SET encrypted_snapshot = ?, snapshot_hash = ?, config_count = ?,
                 sync_status = IF(is_enabled = 1, \'synced\', \'disabled\'),
                 last_sync_at = ?, last_error = NULL, updated_at = ?, diagnostics_json = ?,
                 sync_failures = 0, sync_retry_at = NULL
             WHERE id = ? AND deleted_at IS NULL',
            [SecretCipher::encrypt($json), hash('sha256', $json), count($uris), $now, $now,
                $diagnostics === null ? null : json_encode($diagnostics, JSON_THROW_ON_ERROR), $id]
        );
    }

    public function recordFailure(int $id, array $original, string $error, int $interval): void
    {
        $failures = min(12, (int)($original['sync_failures'] ?? 0) + 1);
        $delay = $this->forBalancer ? max($interval, min(3600, $interval * (2 ** min(4, $failures - 1)))) : $interval;
        $now = time();
        $this->ownedQuery(
            "UPDATE vpn_v2_external_sources
             SET sync_status = 'sync_error', last_error = ?, updated_at = ?, sync_failures = ?, sync_retry_at = ?
             WHERE id = ? AND is_enabled = 1 AND deleted_at IS NULL AND encrypted_source = ?",
            [mb_substr(trim($error), 0, 1000), date('Y-m-d H:i:s', $now), $failures,
                $this->forBalancer ? date('Y-m-d H:i:s', $now + $delay) : null, $id, $original['encrypted_source']]
        );
    }

    /** The caller locks the source row before replacing it. */
    public function replaceGroupConfiguration(array $current, array $configuration, ?string $previous): void
    {
        if ($current['encrypted_source'] === $configuration['encrypted_source']
            && $current['snapshot_hash'] === $configuration['snapshot_hash']) {
            db()->query(
                'UPDATE vpn_v2_external_sources SET name = ?, previous_configuration = ? WHERE id = ?',
                [$configuration['name'], $previous, $current['id']]
            );
            return;
        }
        try {
            db()->query(
                "UPDATE vpn_v2_external_sources
                 SET name = ?, encrypted_source = ?, source_hash = ?, relation_key = ?, source_preview = ?,
                     encrypted_snapshot = ?, snapshot_hash = ?, config_count = ?, diagnostics_json = ?,
                     previous_configuration = ?, sync_retry_at = NULL, sync_failures = 0,
                     last_error = NULL, last_sync_at = ?, updated_at = ?,
                     sync_status = IF(is_enabled = 1, 'synced', 'disabled')
                 WHERE id = ? AND balancer_group_id = ? AND deleted_at IS NULL",
                [$configuration['name'], $configuration['encrypted_source'], $configuration['source_hash'],
                    $configuration['source_hash'], $configuration['source_preview'], $configuration['encrypted_snapshot'],
                    $configuration['snapshot_hash'], $configuration['config_count'], $configuration['diagnostics_json'],
                    $previous, $configuration['last_sync_at'], date('Y-m-d H:i:s'), $current['id'], $current['balancer_group_id']]
            );
        } catch (PDOException $exception) {
            if ((int)($exception->errorInfo[1] ?? 0) === 1062) {
                throw new \InvalidArgumentException('external_source_duplicate');
            }
            throw $exception;
        }
    }

    public function setEnabled(int $parentId, int $id, bool $enabled): bool
    {
        $this->ownedQuery(
            'UPDATE vpn_v2_external_sources
             SET is_enabled = ?,
                 sync_status = IF(? = 1, IF(encrypted_snapshot IS NULL, \'pending\', \'synced\'), \'disabled\'),
                 updated_at = ?, sync_retry_at = NULL, sync_failures = 0
             WHERE id = ? AND parent_subscription_id = ? AND deleted_at IS NULL',
            [$enabled ? 1 : 0, $enabled ? 1 : 0, date('Y-m-d H:i:s'), $id, $parentId]
        );

        return db()->rowCount() === 1;
    }

    public function reorder(int $parentId, array $sourceIds): bool
    {
        $database = db();
        $database->beginTransaction();
        try {
            $rows = $this->ownedQuery(
                'SELECT id FROM vpn_v2_external_sources
                 WHERE parent_subscription_id = ? AND deleted_at IS NULL
                 ORDER BY sort_order ASC, id ASC FOR UPDATE',
                [$parentId]
            )->get() ?: [];
            $current = array_map(static fn(array $row): int => (int)$row['id'], $rows);
            $submitted = array_values(array_map('intval', $sourceIds));
            $left = $current;
            $right = $submitted;
            sort($left);
            sort($right);
            if ($submitted === [] || count($submitted) !== count(array_unique($submitted)) || $left !== $right) {
                throw new \InvalidArgumentException('external_source_order_invalid');
            }
            if ($current === $submitted) {
                $database->commit();
                return false;
            }
            $now = date('Y-m-d H:i:s');
            foreach ($submitted as $index => $id) {
                $this->ownedQuery(
                    'UPDATE vpn_v2_external_sources SET sort_order = ?, updated_at = ?
                     WHERE id = ? AND parent_subscription_id = ? AND deleted_at IS NULL',
                    [($index + 1) * 10, $now, $id, $parentId]
                );
            }
            $database->commit();

            return true;
        } catch (\Throwable $exception) {
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            throw $exception;
        }
    }

    public function detach(int $parentId, int $id): bool
    {
        $now = date('Y-m-d H:i:s');
        $this->ownedQuery(
            'UPDATE vpn_v2_external_sources
             SET is_enabled = 0, sync_status = \'detached\', relation_key = NULL,
                 deleted_at = ?, updated_at = ?
             WHERE id = ? AND parent_subscription_id = ? AND deleted_at IS NULL',
            [$now, $now, $id, $parentId]
        );

        return db()->rowCount() === 1;
    }

    public function activeUris(int $parentId): array
    {
        $rows = $this->ownedQuery(
            'SELECT encrypted_snapshot FROM vpn_v2_external_sources
             WHERE parent_subscription_id = ? AND is_enabled = 1 AND deleted_at IS NULL
               AND encrypted_snapshot IS NOT NULL AND encrypted_snapshot <> \'\'
             ORDER BY sort_order ASC, id ASC',
            [$parentId]
        )->get() ?: [];
        $uris = [];
        foreach ($rows as $row) {
            array_push($uris, ...$this->snapshotUris($row));
        }

        return $uris;
    }

    public function activeByIds(int $parentId, array $ids, bool $all = false): array
    {
        if (!$all && $ids === []) {
            return [];
        }
        $rows = $this->ownedQuery(
            'SELECT id, encrypted_snapshot FROM vpn_v2_external_sources
             WHERE parent_subscription_id = ? AND is_enabled = 1 AND deleted_at IS NULL
               AND encrypted_snapshot IS NOT NULL AND encrypted_snapshot <> \'\''
                . ($all ? '' : ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')
                . ' ORDER BY sort_order, id',
            $all ? [$parentId] : [$parentId, ...$ids]
        )->get() ?: [];
        $uris = [];
        foreach ($rows as $row) {
            $uris[(int)$row['id']] = $this->snapshotUris($row);
        }
        return $uris;
    }

    public function choices(): array
    {
        return db()->query('SELECT id, name, source_type, diagnostics_json FROM vpn_v2_external_sources
            WHERE deleted_at IS NULL AND (parent_subscription_id IS NOT NULL OR plan_id IS NOT NULL OR preset_id IS NOT NULL)
            ORDER BY id')->get() ?: [];
    }

    public function snapshotUris(array $row): array
    {
        try {
            $snapshot = json_decode(SecretCipher::decrypt((string)($row['encrypted_snapshot'] ?? '')), true);
        } catch (\Fireball\VpnManagerV2\Exceptions\SecretException) {
            // A damaged source snapshot must not suppress healthy sources or managed peers.
            return [];
        }
        return is_array($snapshot) ? array_values(array_filter($snapshot, 'is_string')) : [];
    }

    public function activeConfigCount(int $parentId, ?array $ids = null): int
    {
        if ($ids === []) {
            return 0;
        }
        return (int)$this->ownedQuery(
            'SELECT COALESCE(SUM(config_count), 0) FROM vpn_v2_external_sources
             WHERE parent_subscription_id = ? AND is_enabled = 1 AND deleted_at IS NULL
               AND encrypted_snapshot IS NOT NULL AND encrypted_snapshot <> \'\''
                . ($ids === null ? '' : ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'),
            [$parentId, ...($ids ?? [])]
        )->getColumn();
    }

    /** Read-only admin inventory. Only metadata and authorized owner rows are selected. */
    public function inventory(array $owners, int $offset, int $limit = 31): array
    {
        $parts = [];
        foreach ($owners as $owner) {
            $join = match ($owner) {
                'groups' => ['vpn_v2_balancer_groups', 'balancer_group_id', 'o.is_enabled'],
                'plans' => ['vpn_v2_plans', 'plan_id', '1'],
                'presets' => ['vpn_v2_server_presets', 'preset_id', '1'],
                default => null,
            };
            if ($join === null) {
                continue;
            }
            [$table, $column, $ownerEnabled] = $join;
            $activeOwner = $owner === 'plans' ? ' AND o.deleted_at IS NULL' : '';
            $parts[] = "SELECT s.id, s.name, s.source_type, s.sync_status, s.config_count, s.is_enabled,
                       s.last_sync_at, s.sync_retry_at, s.updated_at, s.last_error, s.diagnostics_json,
                       o.id AS owner_id, o.name AS owner_name, '{$owner}' AS owner_type, {$ownerEnabled} AS owner_enabled
                FROM vpn_v2_external_sources s INNER JOIN {$table} o ON o.id = s.{$column}
                WHERE s.deleted_at IS NULL{$activeOwner}";
        }
        if ($parts === []) {
            return [];
        }

        return db()->query(implode(' UNION ALL ', $parts) . ' ORDER BY id DESC LIMIT '
            . max(1, min(101, $limit)) . ' OFFSET ' . max(0, $offset))->get() ?: [];
    }

    public function syncCandidates(
        int $limit = 20,
        ?array $subscriptionIds = null,
        array $groupPlanIds = [],
        int $groupInterval = self::REFRESH_INTERVAL_SECONDS,
        bool $force = false,
        int $afterId = 0,
    ): array {
        $now = time();
        $parameters = [$afterId];
        $due = '';
        if (!$force) {
            $due = ' AND (src.sync_retry_at IS NULL OR src.sync_retry_at <= ?)
                AND src.updated_at <= CASE WHEN src.balancer_group_id IS NULL THEN ? ELSE ? END';
            array_push($parameters, date('Y-m-d H:i:s', $now),
                date('Y-m-d H:i:s', $now - self::REFRESH_INTERVAL_SECONDS),
                date('Y-m-d H:i:s', $now - $groupInterval));
        }
        $scope = '';
        if ($subscriptionIds !== null) {
            $subscriptionIds = array_values(array_unique(array_filter(array_map('intval', $subscriptionIds))));
            if ($subscriptionIds === []) {
                return [];
            }
            $ids = implode(',', array_fill(0, count($subscriptionIds), '?'));
            $scope = " AND (src.parent_subscription_id IN ({$ids}) OR src.plan_id IN (
                SELECT plan_id FROM vpn_v2_subscriptions WHERE id IN ({$ids})
            ) OR src.preset_id IN (
                SELECT p.server_preset_id FROM vpn_v2_subscriptions s
                INNER JOIN vpn_v2_plans p ON p.id = s.plan_id
                WHERE s.id IN ({$ids}) AND p.server_preset_id IS NOT NULL
            )";
            array_push($parameters, ...$subscriptionIds, ...$subscriptionIds, ...$subscriptionIds);
            if ($groupPlanIds !== []) {
                $plans = implode(',', array_fill(0, count($groupPlanIds), '?'));
                $scope .= " OR EXISTS (
                    SELECT 1 FROM vpn_v2_balancer_group_plans gp
                    INNER JOIN vpn_v2_plans p ON p.id = gp.plan_id AND p.deleted_at IS NULL
                    WHERE gp.group_id = src.balancer_group_id AND gp.plan_id IN ({$plans})
                )";
                array_push($parameters, ...$groupPlanIds);
            }
            $scope .= ')';
        }

        return db()->query(
            "SELECT src.id, src.balancer_group_id, src.preset_id, src.plan_id, src.parent_subscription_id
             FROM vpn_v2_external_sources src
             WHERE src.id > ? AND src.source_type = 'subscription_url' AND src.is_enabled = 1 AND src.deleted_at IS NULL
             AND (src.balancer_group_id IS NULL OR EXISTS (
                SELECT 1 FROM vpn_v2_balancer_groups g WHERE g.id = src.balancer_group_id AND g.is_enabled = 1
             )){$due}{$scope}
             ORDER BY " . ($force ? 'src.id' : 'COALESCE(src.sync_retry_at, src.updated_at), src.id')
                . ' LIMIT ' . max(1, min(200, $limit)),
            $parameters
        )->get() ?: [];
    }

    public function archiveForSubscription(int $subscriptionId): int
    {
        $now = date('Y-m-d H:i:s');
        db()->query(
            'UPDATE vpn_v2_external_sources
             SET is_enabled = 0, sync_status = \'parent_deleted\', relation_key = NULL,
                 deleted_at = ?, updated_at = ?
             WHERE parent_subscription_id = ? AND deleted_at IS NULL',
            [$now, $now, $subscriptionId]
        );

        return db()->rowCount();
    }

    public function archiveForPreset(int $presetId): int
    {
        $now = date('Y-m-d H:i:s');
        db()->query(
            'UPDATE vpn_v2_external_sources
             SET is_enabled = 0, sync_status = \'parent_deleted\', relation_key = NULL,
                 deleted_at = ?, updated_at = ?
             WHERE preset_id = ? AND deleted_at IS NULL',
            [$now, $now, $presetId]
        );

        return db()->rowCount();
    }
}
