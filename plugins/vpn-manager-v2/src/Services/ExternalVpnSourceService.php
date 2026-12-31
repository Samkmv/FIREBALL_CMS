<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Exceptions\VpnManagerV2Exception;
use Fireball\VpnManagerV2\Repositories\BalancerGroupRepository;
use Fireball\VpnManagerV2\Repositories\ExternalSourceRepository;
use Fireball\VpnManagerV2\Repositories\PlanRepository;
use Fireball\VpnManagerV2\Repositories\SubscriptionItemRepository;
use Fireball\VpnManagerV2\Repositories\SubscriptionRepository;
use Fireball\VpnManagerV2\Repositories\ServerPresetRepository;
use Fireball\VpnManagerV2\Support\SecretCipher;
use Fireball\VpnManagerV2\Support\NetworkTargetGuard;
use Fireball\VpnManagerV2\Support\VpnReconciliationLock;
use Fireball\VpnManagerV2\Support\XrayProfileImport;
use Fireball\VpnManagerV2\Support\XrayExtendedTransport;
use Fireball\VpnManagerV2\Support\XrayLinkOutbound;

final class ExternalVpnSourceService
{
    private const MAX_SOURCE_BYTES = 2_097_152;
    private const MAX_CONFIGS = 500;
    private const MAX_CONNECTIONS_PER_IMPORT = 50;
    public const MAX_CONNECTION_IMPORT_BYTES = 65_536;
    private const URI_SCHEMES = ['vless', 'vmess', 'trojan', 'ss', 'hysteria2', 'hy2'];

    public function __construct(
        private readonly ?ExternalSourceRepository $repository = null,
        private readonly ?VpnSubscriptionRevisionService $revisions = null,
        private readonly bool $forPlan = false,
        private readonly bool $forPreset = false,
        private readonly ?\Closure $fetcher = null,
        private readonly int $fetchTimeout = 30,
        private readonly bool $forBalancer = false,
    ) {
        if ((int)$this->forPlan + (int)$this->forPreset + (int)$this->forBalancer > 1) {
            throw new \InvalidArgumentException('external_source_scope_invalid');
        }
    }

    public function attachSubscription(
        int $parentId,
        string $url,
        ?string $name = null,
        ?int $adminId = null
    ): int {
        $this->assertParent($parentId);
        [$uris, $diagnostics, $url] = $this->readConfiguration($parentId, 'subscription_url', $url);

        return $this->store($parentId, 'subscription_url', $url, $uris, $name, $adminId, diagnostics: $diagnostics);
    }

    public function attachConnection(
        int $parentId,
        string $uri,
        ?string $name = null,
        ?int $adminId = null
    ): int {
        $this->assertParent($parentId);
        $uri = trim($uri);
        $this->validateUri($uri);

        return $this->store($parentId, 'connection_uri', $uri, [$uri], $name, $adminId);
    }

    /** @return array{saved: int, duplicates: int} */
    public function attachConnections(int $parentId, string $input, ?string $name = null, ?int $adminId = null): array
    {
        $this->assertParent($parentId);
        if (strlen($input) > self::MAX_CONNECTION_IMPORT_BYTES) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_external_import_limit'));
        }
        $uris = array_filter(
            array_map('trim', preg_split('/\R/u', $input) ?: []),
            static fn(string $uri): bool => $uri !== ''
        );
        if ($uris === []) {
            $this->invalidPayload();
        }
        if (count($uris) > self::MAX_CONNECTIONS_PER_IMPORT) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_external_import_limit'));
        }
        foreach ($uris as $index => $uri) {
            try {
                $this->validateUri($uri);
            } catch (VpnManagerV2Exception $exception) {
                $message = sprintf(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_external_import_line'), $index + 1);
                throw new ValidationException($message . ' ' . $exception->getMessage());
            }
        }

        $database = db();
        $database->beginTransaction();
        $saved = $duplicates = 0;
        try {
            foreach ($uris as $uri) {
                try {
                    $this->store($parentId, 'connection_uri', $uri, [$uri], $name, $adminId, touch: false);
                    $saved++;
                } catch (\InvalidArgumentException $exception) {
                    if ($exception->getMessage() !== 'external_source_duplicate') {
                        throw $exception;
                    }
                    $duplicates++;
                }
            }
            if ($saved > 0) {
                $this->touch($parentId);
            }
            $database->commit();
        } catch (\Throwable $exception) {
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            throw $exception;
        }

        return ['saved' => $saved, 'duplicates' => $duplicates];
    }

    public function itemsForParent(int $parentId): array
    {
        return $this->sources()->itemsForParent($parentId);
    }

    public function describeAutoSelectCompatibility(int $parentId, int $sourceId): string
    {
        $sources = $this->sources();
        $source = $sources->find($parentId, $sourceId);
        if ($source === null) {
            throw new \InvalidArgumentException('external_source_missing');
        }

        $t = static fn(string $key): string => \FireballPluginVpnManagerV2::t('vpn_manager_v2_xray_source_' . $key);
        if (empty($source['is_enabled'])) {
            return sprintf($t('disabled'), $sourceId);
        }
        $settings = $this->autoSettings($parentId);
        $uris = $sources->snapshotUris($source);
        if ($uris === []) {
            return sprintf($t('empty'), $sourceId);
        }
        $result = (new XrayAutoConfigService())->diagnose($uris, $settings);
        $messages = [sprintf($t('summary'), $sourceId, $result['compatible'], $result['total'])];
        if (!$settings['enabled'] || !$settings['export'] || !$settings['include_external']
            || ($this->forBalancer && empty($settings['groups_enabled']))) {
            $messages[] = $t('export_disabled');
        }
        foreach ($result['reasons'] as $reason => $count) {
            $messages[] = sprintf($t('skip_' . $reason), $count);
        }
        if (($source['sync_status'] ?? '') === 'sync_error') {
            $messages[] = $t('old_snapshot');
        }

        return implode(' ', $messages);
    }

    public function checkGroupConnection(int $groupId, int $id): string
    {
        $item = $this->groupSource($groupId, $id);
        $t = static fn(string $key): string => \FireballPluginVpnManagerV2::t('vpn_manager_v2_external_probe_' . $key);
        if ($item['source_type'] !== 'connection_uri' || empty($item['is_enabled'])) {
            return $t('unavailable');
        }
        $uri = $this->sources()->source($item);
        $settings = $this->autoSettings($groupId);
        $target = (new XrayAutoConfigService())->probeTarget($uri, $settings);
        if ($target === null) {
            return $this->describeAutoSelectCompatibility($groupId, $id);
        }
        if ($target['udp']) {
            return $t('udp');
        }

        $host = str_contains($target['address'], ':') ? '[' . $target['address'] . ']' : $target['address'];
        try {
            $addresses = (new NetworkTargetGuard())->validatedRequestAddresses('https://' . $host . ':' . $target['port'], false);
        } catch (\Fireball\VpnManagerV2\Exceptions\ThreeXuiTransportException) {
            return $t('address');
        }
        $address = str_contains($addresses[0], ':') ? '[' . $addresses[0] . ']' : $addresses[0];
        $connection = @stream_socket_client('tcp://' . $address . ':' . $target['port'], timeout: 1.5);
        if (!is_resource($connection)) {
            return $t('failed');
        }
        fclose($connection);
        return $t('connected');
    }

    /** Plan-owned sources shown read-only on the client's subscription. */
    public function planItemsForParent(int $parentId): array
    {
        $planId = $this->sources()->planIdForSubscription($parentId);
        return $planId > 0 ? (new ExternalSourceRepository(forPlan: true))->itemsForParent($planId) : [];
    }

    public function urisForParent(int $parentId): array
    {
        if ($this->forPlan || $this->forPreset || $this->forBalancer) {
            return $this->validUris($this->sources()->activeUris($parentId));
        }

        return $this->urisForSubscriptions([$parentId]);
    }

    /** Apply scope priority across the main subscription and all of its active dependencies. */
    public function urisForSubscriptions(array $subscriptionIds): array
    {
        $sources = $this->sources();
        $presetIds = $planIds = [];
        foreach ($subscriptionIds as $id) {
            $presetId = $sources->presetIdForSubscription($id);
            if ($presetId > 0) {
                $presetIds[$presetId] = true;
            }
            $planId = $sources->planIdForSubscription($id);
            if ($planId > 0) {
                $planIds[$planId] = true;
            }
        }

        $snapshots = [];
        foreach ([
            [new ExternalSourceRepository(forPreset: true), array_keys($presetIds)],
            [new ExternalSourceRepository(forPlan: true), array_keys($planIds)],
            [$sources, $subscriptionIds],
        ] as [$repository, $ids]) {
            foreach ($ids as $id) {
                array_push($snapshots, ...$repository->activeUris($id));
            }
        }

        return $this->validUris($snapshots);
    }

    private function validUris(array $snapshots): array
    {
        $uris = [];
        foreach ($snapshots as $uri) {
            try {
                $this->validateUri($uri);
                $uris[] = $uri;
            } catch (\Throwable) {
                // Broken snapshot entries never reach the public subscription.
            }
        }

        return $uris;
    }

    public function configCountForParent(int $parentId): int
    {
        if ($this->forBalancer) {
            return $this->sources()->activeConfigCount($parentId);
        }
        return $this->configCountForSubscriptions([$parentId]);
    }

    public function configCountForSubscriptions(array $subscriptionIds): int
    {
        $count = 0;
        $plans = [];
        foreach (array_values(array_unique(array_filter(array_map('intval', $subscriptionIds)))) as $id) {
            $count += $this->sources()->activeConfigCount($id);
            if (!$this->forPlan) {
                $planId = $this->sources()->planIdForSubscription($id);
                if ($planId > 0) { $plans[$planId] = true; }
                $presetId = $this->sources()->presetIdForSubscription($id);
                if ($presetId > 0) { $plans['preset:' . $presetId] = true; }
            }
        }
        foreach (array_keys($plans) as $scopeId) {
            if (str_starts_with((string)$scopeId, 'preset:')) {
                $count += (new ExternalSourceRepository(forPreset: true))->activeConfigCount((int)substr((string)$scopeId, 7));
            } else {
                $count += (new ExternalSourceRepository(forPlan: true))->activeConfigCount((int)$scopeId);
            }
        }

        return $count;
    }

    public function sync(int $parentId, int $id, ?int $adminId = null, bool $onlyDue = false): int
    {
        return (new VpnReconciliationLock())->externalSource(
            $id,
            fn(): int => $this->refreshSnapshot($parentId, $id, $adminId, $onlyDue)
        );
    }

    private function refreshSnapshot(int $parentId, int $id, ?int $adminId, bool $onlyDue): int
    {
        $item = $this->sources()->find($parentId, $id);
        if (!$item) {
            throw new \InvalidArgumentException('external_source_missing');
        }
        $interval = $this->forBalancer
            ? (int)(new SettingsService())->current()['xray_auto']['group_source_interval']
            : ExternalSourceRepository::REFRESH_INTERVAL_SECONDS;
        $nextAttempt = max(strtotime((string)$item['updated_at']) + $interval, strtotime((string)($item['sync_retry_at'] ?? '')));
        if ($onlyDue && (empty($item['is_enabled']) || $nextAttempt > time())) {
            return 0;
        }
        try {
            [$uris, $diagnostics] = $this->readConfiguration($parentId, (string)$item['source_type'], $this->sources()->source($item));
            if ($this->forBalancer && ($diagnostics['compatible'] ?? 0) === 0) {
                $saved = $this->sources()->snapshotUris($item);
                $report = (new XrayAutoConfigService())->diagnose($saved, $this->autoSettings($parentId));
                if ($report['compatible'] > 0) {
                    throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_external_edit_incompatible'));
                }
            }
        } catch (\Throwable $exception) {
            $this->sources()->recordFailure($id, $item, $this->safeError($exception), $interval);
            throw $exception;
        }

        $database = db();
        $database->beginTransaction();
        try {
            $current = $this->sources()->find($parentId, $id, true);
            if (!$current || $current['encrypted_source'] !== $item['encrypted_source']
                || (bool)$current['is_enabled'] !== (bool)$item['is_enabled']) {
                $database->commit();
                return 0;
            }
            $this->sources()->updateSnapshot($id, $uris, $diagnostics);
            $hash = hash('sha256', json_encode($uris, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (!empty($current['is_enabled'])
                && (empty($current['encrypted_snapshot']) || $hash !== (string)$current['snapshot_hash'])) {
                $this->touch($parentId);
            }
            $database->commit();
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }
        $this->log('subscription.external_source_synced', $parentId, $id, $adminId, [
            'source_type' => (string)$item['source_type'],
            'config_count' => count($uris),
        ]);

        return count($uris);
    }

    private function autoSettings(int $parentId): array
    {
        $settings = (new SettingsService())->current()['xray_auto'];
        if ($this->forBalancer) {
            $row = (new BalancerGroupRepository())->find($parentId);
            if ($row) {
                $settings = array_replace($settings, BalancerGroupService::unpack($row)['options']);
            }
        }
        return $settings;
    }

    /** Normalize and fetch a source once, using the same validator for previews and refreshes. */
    private function readConfiguration(int $parentId, string $type, string $source, bool $requireGroupCompatibility = false): array
    {
        $diagnostics = null;
        if ($type === 'subscription_url') {
            $source = $this->subscriptionUrl($source);
            $uris = $this->extractUrisFromPayload($this->fetch($source), $diagnostics);
        } else {
            $source = trim($source);
            $this->validateUri($source);
            $uris = [$source];
        }
        if ($this->forBalancer) {
            $settings = $this->autoSettings($parentId);
            $report = (new XrayAutoConfigService())->diagnose($uris, $settings);
            $diagnostics = ($diagnostics ?? ['received' => 1, 'parsed' => 1]) + [
                'compatible' => $report['compatible'],
                'incompatible' => $report['total'] - $report['compatible'],
                'reasons' => $report['reasons'],
            ];
            if ($requireGroupCompatibility && $report['compatible'] === 0) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_external_edit_incompatible'));
            }
        }

        return [$uris, $diagnostics, $source];
    }

    public function previewGroupEdit(int $groupId, int $id, string $name, string $newSource): array
    {
        $current = $this->groupSource($groupId, $id);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 160) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_external_name'));
        }
        $before = $this->sources()->snapshotUris($current);
        $configuration = $this->configuration($current);
        $configuration['name'] = $name;
        $after = $before;
        if (trim($newSource) !== '') {
            $type = (string)$current['source_type'];
            [$after, $report, $source] = $this->readConfiguration($groupId, $type, $newSource, true);
            $json = json_encode($after, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $configuration = array_replace($configuration, [
                'encrypted_source' => SecretCipher::encrypt($source),
                'source_hash' => hash('sha256', $type . "\0" . $source),
                'source_preview' => $this->preview($type, $source),
                'encrypted_snapshot' => SecretCipher::encrypt($json),
                'snapshot_hash' => hash('sha256', $json),
                'config_count' => count($after),
                'diagnostics_json' => json_encode($report, JSON_THROW_ON_ERROR),
                'last_sync_at' => date('Y-m-d H:i:s'),
            ]);
        }

        return [
            'version' => $this->configurationVersion($current),
            'configuration' => $configuration,
            'changes' => $this->summarizeChanges($before, $after),
        ];
    }

    public function applyGroupEdit(int $groupId, int $id, array $preview, ?int $adminId = null): void
    {
        $this->updateGroupConfiguration($groupId, $id, $preview, $adminId);
    }

    public function restoreGroupConfiguration(int $groupId, int $id, ?int $adminId = null): void
    {
        $this->updateGroupConfiguration($groupId, $id, null, $adminId);
    }

    private function updateGroupConfiguration(int $groupId, int $id, ?array $preview, ?int $adminId): void
    {
        (new VpnReconciliationLock())->externalSource($id, function () use ($groupId, $id, $preview): void {
            $database = db();
            $database->beginTransaction();
            try {
                $current = $this->groupSource($groupId, $id, true);
                if ($preview === null && !empty($current['previous_configuration'])) {
                    $configuration = json_decode(SecretCipher::decrypt($current['previous_configuration']), true, 16, JSON_THROW_ON_ERROR);
                } elseif ($preview !== null && hash_equals($this->configurationVersion($current), $preview['version'])) {
                    $configuration = $preview['configuration'];
                } else {
                    throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_external_edit_stale'));
                }
                $original = $this->configuration($current);
                if ($configuration !== $original) {
                    $previous = SecretCipher::encrypt(json_encode($original, JSON_THROW_ON_ERROR));
                    $this->sources()->replaceGroupConfiguration($current, $configuration, $previous);
                    if (!empty($current['is_enabled']) && $configuration['snapshot_hash'] !== $original['snapshot_hash']) {
                        $this->touch($groupId);
                    }
                }
                $database->commit();
            } catch (\Throwable $exception) {
                $database->rollBack();
                throw $exception;
            }
        });
        $this->log($preview === null ? 'subscription.external_source_restored' : 'subscription.external_source_edited',
            $groupId, $id, $adminId);
    }

    private function groupSource(int $groupId, int $id, bool $lock = false): array
    {
        $item = $this->forBalancer ? $this->sources()->find($groupId, $id, $lock) : null;
        if (!$item) {
            throw new \InvalidArgumentException('external_source_missing');
        }
        return $item;
    }

    private function configuration(array $item): array
    {
        return array_intersect_key($item, array_flip(['name', 'encrypted_source', 'source_hash', 'source_preview',
            'encrypted_snapshot', 'snapshot_hash', 'config_count', 'diagnostics_json', 'last_sync_at']));
    }

    private function configurationVersion(array $item): string
    {
        return hash('sha256', json_encode([$item['name'], $item['encrypted_source'], $item['snapshot_hash']], JSON_THROW_ON_ERROR));
    }

    private function summarizeChanges(array $before, array $after): array
    {
        $key = $this->technicalKey(...);
        $old = array_combine(array_map($key, $before), $before);
        $new = array_combine(array_map($key, $after), $after);
        $removed = array_diff_key($old, $new);
        $added = array_diff_key($new, $old);
        $modified = count(array_diff_assoc(array_intersect_key($old, $new), $new));

        // Match changed credentials and transport parameters at the same endpoint without exposing them.
        $endpoint = static function (string $uri): string {
            $parts = parse_url($uri);
            return strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . ':' . ($parts['port'] ?? ''));
        };
        $removedEndpoints = array_count_values(array_map($endpoint, $removed));
        foreach ($added as $uri) {
            $address = $endpoint($uri);
            if (!empty($removedEndpoints[$address])) {
                $removedEndpoints[$address]--;
                $modified++;
                unset($added[$key($uri)]);
            }
        }

        return ['added' => count($added), 'removed' => array_sum($removedEndpoints), 'changed' => $modified];
    }

    public function toggle(int $parentId, int $id, bool $enabled, ?int $adminId = null): bool
    {
        $item = $this->sources()->find($parentId, $id);
        if (!$item) {
            return false;
        }
        if ((bool)$item['is_enabled'] === $enabled) {
            return true;
        }
        if (!$this->sources()->setEnabled($parentId, $id, $enabled)) {
            return false;
        }
        $this->touch($parentId);
        $this->log(
            $enabled ? 'subscription.external_source_enabled' : 'subscription.external_source_disabled',
            $parentId,
            $id,
            $adminId
        );

        return true;
    }

    public function reorder(int $parentId, array $sourceIds, ?int $adminId = null): bool
    {
        $this->assertParent($parentId);
        $changed = $this->sources()->reorder($parentId, $sourceIds);
        if (!$changed) {
            return false;
        }
        $this->touch($parentId);
        $this->log('subscription.external_source_order_updated', $parentId, null, $adminId, [
            'external_source_ids' => array_values(array_map('intval', $sourceIds)),
        ]);

        return true;
    }

    public function detach(int $parentId, int $id, ?int $adminId = null): bool
    {
        $detached = $this->forBalancer ? $this->detachGroupSource($parentId, $id) : $this->sources()->detach($parentId, $id);
        if (!$detached) {
            return false;
        }
        $this->touch($parentId);
        $this->log('subscription.external_source_detached', $parentId, $id, $adminId);

        return true;
    }

    private function detachGroupSource(int $parentId, int $id): bool
    {
        $database = db();
        $database->beginTransaction();
        try {
            $groups = new BalancerGroupRepository();
            $group = $groups->find($parentId, lock: true);
            $detached = $group !== null && $this->sources()->detach($parentId, $id);
            if ($detached) {
                $groups->changeSourceMembership($group, $id, false);
            }
            $database->commit();
            return $detached;
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }
    }

    /** Force a refresh of inherited sources and the enabled groups assigned to the selected subscriptions. */
    public function syncForSubscriptions(array $subscriptionIds, ?int $adminId = null): array
    {
        $groupPlans = [];
        foreach ($subscriptionIds as $subscriptionId) {
            $plan = $this->sources()->planIdForSubscription((int)$subscriptionId);
            if ($plan > 0) {
                $groupPlans[$plan] = $plan;
            }
        }

        $result = ['synced' => 0, 'failed' => 0];
        $cursor = 0;
        do {
            $items = $this->sources()->syncCandidates(100, $subscriptionIds, array_values($groupPlans), force: true, afterId: $cursor);
            $batch = $this->refreshCandidates($items, false, $adminId);
            $result['synced'] += $batch['synced'];
            $result['failed'] += $batch['failed'];
            if (count($items) === 100) {
                $cursor = (int)end($items)['id'];
            }
        } while (count($items) === 100);

        return $result;
    }

    public function syncAll(int $limit = 20, ?array $subscriptionIds = null, array $groupPlanIds = []): array
    {
        $interval = (int)(new SettingsService())->current()['xray_auto']['group_source_interval'];
        return $this->refreshCandidates($this->sources()->syncCandidates($limit, $subscriptionIds, $groupPlanIds, $interval), true);
    }

    private function refreshCandidates(array $items, bool $onlyDue, ?int $adminId = null): array
    {
        $result = ['processed' => 0, 'synced' => 0, 'failed' => 0, 'configs' => 0];
        foreach ($items as $item) {
            $result['processed']++;
            $planId = (int)$item['plan_id'];
            $presetId = (int)$item['preset_id'];
            $balancerId = (int)$item['balancer_group_id'];
            $forBalancer = $balancerId > 0;
            $forPreset = $presetId > 0 && !$forBalancer;
            $forPlan = $planId > 0 && !$forPreset && !$forBalancer;
            $service = ($forPlan === $this->forPlan && $forPreset === $this->forPreset && $forBalancer === $this->forBalancer) ? $this
                : new self(revisions: $this->revisions, forPlan: $forPlan, forPreset: $forPreset, fetcher: $this->fetcher,
                    fetchTimeout: $this->fetchTimeout, forBalancer: $forBalancer);
            try {
                $count = $service->sync(
                    $balancerId ?: ($presetId ?: ($planId ?: (int)$item['parent_subscription_id'])),
                    (int)$item['id'], $adminId, $onlyDue
                );
                if ($count > 0) {
                    $result['configs'] += $count;
                    $result['synced']++;
                }
            } catch (\Throwable) {
                $result['failed']++;
            }
        }

        return $result;
    }

    public function extractUrisFromPayload(string $payload, ?array &$diagnostics = null): array
    {
        $diagnostics = ['received' => 0, 'parsed' => 0, 'duplicates' => 0, 'excluded' => 0, 'protocols' => []];
        if (str_starts_with($payload, "\xEF\xBB\xBF")) {
            $payload = substr($payload, 3);
        }
        $payload = trim($payload);
        if ($payload === '' || strlen($payload) > self::MAX_SOURCE_BYTES) {
            $this->invalidPayload();
        }
        $json = json_decode($payload, true, 64);
        if (!is_array($json) && !$this->containsSupportedUri($payload)) {
            $decoded = $this->decodeBase64($payload);
            if ($decoded !== null) {
                $payload = $decoded;
                $json = json_decode($payload, true, 64);
            }
        }
        $unique = [];
        $validationError = null;
        $lines = is_array($json) ? $this->jsonCandidates($json) : (preg_split('/\R+/', $payload) ?: []);
        foreach ($lines as $line) {
            $uri = trim($line ?? '');
            if ($line !== null && $uri === '') {
                continue;
            }
            $diagnostics['received']++;
            $scheme = strtolower((string)parse_url($uri, PHP_URL_SCHEME));
            $protocol = in_array($scheme, self::URI_SCHEMES, true) ? $scheme : 'other';
            $diagnostics['protocols'][$protocol] = ($diagnostics['protocols'][$protocol] ?? 0) + 1;
            if (!in_array($scheme, self::URI_SCHEMES, true) || count($unique) >= self::MAX_CONFIGS) {
                $diagnostics['excluded']++;
                continue;
            }
            try {
                $this->validateUri($uri);
            } catch (ValidationException $exception) {
                $validationError ??= $exception;
                $diagnostics['excluded']++;
                continue;
            } catch (\Throwable) {
                $diagnostics['excluded']++;
                continue;
            }
            $diagnostics['parsed']++;
            $key = $this->technicalKey($uri);
            if (isset($unique[$key])) {
                $diagnostics['duplicates']++;
            } else {
                $unique[$key] = $uri;
            }
        }
        if ($unique === []) {
            if ($validationError !== null) {
                throw $validationError;
            }
            $this->invalidPayload();
        }

        return array_values($unique);
    }

    private function jsonCandidates(array $json): iterable
    {
        $import = new XrayProfileImport();
        if (array_key_exists('outbounds', $json)) {
            $settings = (new SettingsService())->current()['xray_auto'];
            if (!empty($settings['import_profiles']) || !empty($settings['multiprotocol'])) {
                yield from $this->profileCandidates($import, $json, !empty($settings['extended_transports']), !empty($settings['multiprotocol']));
            }
            return;
        }
        $entries = $json['configs'] ?? $json['links'] ?? $json['subscriptions'] ?? $json;
        if (!is_array($entries)) {
            return;
        }
        $settings = null;
        foreach ($entries as $entry) {
            if (is_string($entry)) {
                yield from preg_split('/\R+/', $entry) ?: [];
            } elseif (is_array($entry)) {
                $settings ??= (new SettingsService())->current()['xray_auto'];
                if (!empty($settings['import_profiles']) || !empty($settings['multiprotocol'])) {
                    yield from $this->profileCandidates($import, $entry, !empty($settings['extended_transports']), !empty($settings['multiprotocol']));
                }
            }
        }
    }

    private function profileCandidates(XrayProfileImport $import, array $profile, bool $extended, bool $modern): iterable
    {
        if (!is_array($profile['outbounds'] ?? null)) {
            yield null;
            return;
        }
        foreach ($profile['outbounds'] as $outbound) {
            $parsed = false;
            try {
                foreach ($import->uris(['outbounds' => [$outbound], 'remarks' => $profile['remarks'] ?? ''], $extended, $modern) as $uri) {
                    $parsed = true;
                    yield $uri;
                }
            } catch (\TypeError | \ValueError | \JsonException) {
                yield null;
                continue;
            }
            if (!$parsed) {
                yield null;
            }
        }
    }

    public function technicalKey(string $uri): string
    {
        $uri = trim($uri);
        if (str_starts_with(strtolower($uri), 'vmess://')) {
            $payload = $this->decodeBase64(substr($uri, 8));
            $data = $payload !== null ? json_decode($payload, true) : null;
            if (is_array($data)) {
                $identity = array_intersect_key($data, array_flip([
                    'add', 'port', 'id', 'aid', 'scy', 'net', 'type', 'host', 'path', 'tls', 'sni', 'alpn', 'fp',
                ]));
                ksort($identity);

                return hash('sha256', 'vmess|' . json_encode($identity, JSON_UNESCAPED_SLASHES));
            }
        }
        $withoutName = explode('#', $uri, 2)[0];
        $parts = parse_url($withoutName);
        if (is_array($parts) && isset($parts['scheme'])) {
            $query = [];
            parse_str((string)($parts['query'] ?? ''), $query);
            ksort($query);
            $identity = [
                strtolower((string)$parts['scheme']),
                rawurldecode((string)($parts['user'] ?? '')),
                rawurldecode((string)($parts['pass'] ?? '')),
                strtolower((string)($parts['host'] ?? '')),
                (int)($parts['port'] ?? 0),
                $query,
            ];

            return hash('sha256', json_encode($identity, JSON_UNESCAPED_SLASHES));
        }

        return hash('sha256', strtolower($withoutName));
    }

    private function store(
        int $parentId,
        string $type,
        string $source,
        array $uris,
        ?string $name,
        ?int $adminId,
        bool $touch = true,
        ?array $diagnostics = null,
    ): int {
        $name = trim((string)$name);
        if ($name === '') {
            $name = \FireballPluginVpnManagerV2::t($type === 'subscription_url'
                ? 'vpn_manager_v2_external_subscription_default_name'
                : 'vpn_manager_v2_external_connection_default_name');
        }
        if (mb_strlen($name) > 160) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_external_name'));
        }
        if ($this->forBalancer && $diagnostics === null) {
            $settings = $this->autoSettings($parentId);
            $report = (new XrayAutoConfigService())->diagnose($uris, $settings);
            $diagnostics = ['received' => count($uris), 'parsed' => count($uris), 'compatible' => $report['compatible'],
                'incompatible' => $report['total'] - $report['compatible'], 'reasons' => $report['reasons']];
        }
        $json = json_encode(array_values($uris), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $sourceHash = hash('sha256', $type . "\0" . $source);
        $id = $this->sources()->create(
            $parentId,
            $type,
            $name,
            SecretCipher::encrypt($source),
            $sourceHash,
            $this->preview($type, $source),
            SecretCipher::encrypt($json),
            hash('sha256', $json),
            count($uris),
            $adminId,
            $diagnostics,
        );
        if ($touch) {
            $this->touch($parentId);
        }
        $this->log('subscription.external_source_attached', $parentId, $id, $adminId, [
            'source_type' => $type,
            'config_count' => count($uris),
        ]);

        return $id;
    }

    private function subscriptionUrl(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (is_array($parts) && strtolower((string)($parts['scheme'] ?? '')) === 'https'
            && strtolower((string)($parts['host'] ?? '')) === 'translate.yandex.ru'
            && ($parts['path'] ?? '') === '/translate' && strlen($url) <= 8192) {
            parse_str((string)($parts['query'] ?? ''), $query);
            $url = is_string($query['url'] ?? null) ? trim($query['url']) : '';
            $parts = parse_url($url);
        }
        if (strlen($url) > 2048 || !is_array($parts)
            || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($parts['host'])
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_external_url'));
        }

        return $url;
    }

    private function fetch(string $url): string
    {
        // Trusted dependency injection for offline tests; requests never supply this callback.
        if ($this->fetcher !== null) {
            $body = ($this->fetcher)($url);
            if (!is_string($body) || strlen($body) > self::MAX_SOURCE_BYTES) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_external_fetch'));
            }
            return $body;
        }
        return (new ExternalSubscriptionHttpClient())->fetch($url, $this->fetchTimeout, self::MAX_SOURCE_BYTES);
    }

    private function validateUri(string $uri): void
    {
        if (!$this->isSupportedUri($uri) || strlen($uri) > 16_384
            || str_contains($uri, "\n") || str_contains($uri, "\r")) {
            $this->invalidPayload();
        }
        $scheme = strtolower((string)parse_url($uri, PHP_URL_SCHEME));
        if (in_array($scheme, ['hysteria2', 'hy2'], true)) {
            $result = XrayExtendedTransport::hysteria($uri, '', false);
            if (is_string($result)) {
                $key = match ($result) {
                    'security' => 'vpn_manager_v2_external_hysteria_tls',
                    'options', 'transport' => 'vpn_manager_v2_external_hysteria_options',
                    default => 'vpn_manager_v2_error_external_payload',
                };
                throw new ValidationException(\FireballPluginVpnManagerV2::t($key));
            }
            return;
        }
        if (str_starts_with(strtolower($uri), 'ss://')) {
            if (is_array(XrayLinkOutbound::parse($uri, '', false))) {
                return;
            }
            $payload = explode('#', substr($uri, 5), 2)[0];
            $decoded = null;
            if (str_contains($payload, '@')) {
                [$credentials, $target] = explode('@', $payload, 2);
                $credentials = rawurldecode($credentials);
                if (!str_contains($credentials, ':')) {
                    $credentials = $this->decodeBase64($credentials) ?? '';
                }
                $decoded = $credentials . '@' . $target;
            } else {
                $decoded = $this->decodeBase64($payload);
            }
            if (!is_string($decoded) || !str_contains($decoded, '@')
                || preg_match('/^.+:.+@(?:\[[0-9a-f:]+\]|[^:@\/]+):(\d{1,5})$/i', $decoded, $matches) !== 1
                || (int)$matches[1] < 1 || (int)$matches[1] > 65535
                || preg_match('/[\x00-\x1F\x7F]/', $decoded) === 1) {
                $this->invalidPayload();
            }

            return;
        }
        (new VpnConfigValidator())->validateUri($uri);
    }

    private function isSupportedUri(string $uri): bool
    {
        $scheme = strtolower((string)(parse_url(trim($uri), PHP_URL_SCHEME) ?: ''));

        return in_array($scheme, self::URI_SCHEMES, true);
    }

    private function containsSupportedUri(string $payload): bool
    {
        foreach (self::URI_SCHEMES as $scheme) {
            if (stripos($payload, $scheme . '://') !== false) {
                return true;
            }
        }

        return false;
    }

    private function decodeBase64(string $value): ?string
    {
        $value = preg_replace('/\s+/', '', trim($value)) ?? '';
        if ($value === '') {
            return null;
        }
        $value = strtr($value, '-_', '+/');
        $remainder = strlen($value) % 4;
        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode($value, true);

        return is_string($decoded) && $decoded !== '' ? $decoded : null;
    }

    private function preview(string $type, string $source): string
    {
        if ($type === 'subscription_url') {
            $parts = parse_url($source);
            $scheme = strtolower((string)($parts['scheme'] ?? 'https'));
            $host = (string)($parts['host'] ?? '');
            $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';

            return mb_substr($scheme . '://' . $host . $port . '/…', 0, 255);
        }
        $scheme = strtolower((string)(parse_url($source, PHP_URL_SCHEME) ?: 'vpn'));
        $withoutName = explode('#', $source, 2)[0];
        $parts = parse_url($withoutName);
        if (str_contains($withoutName, '@') && is_array($parts) && !empty($parts['host'])) {
            return mb_substr($scheme . '://••••@' . $parts['host']
                . (isset($parts['port']) ? ':' . (int)$parts['port'] : ''), 0, 255);
        }

        return $scheme . '://••••';
    }

    private function assertParent(int $parentId): void
    {
        if ($this->forBalancer) {
            if (!(new BalancerGroupRepository())->find($parentId)) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_balancer_invalid'));
            }
            return;
        }
        if ($this->forPlan) {
            if (!(new PlanRepository())->find($parentId)) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_plan_not_found'));
            }
            return;
        }
        if ($this->forPreset) {
            if (!(new ServerPresetRepository())->find($parentId)) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_preset_missing'));
            }
            return;
        }
        $parent = (new SubscriptionItemRepository())->subscription($parentId);
        if (!$parent || in_array((string)$parent['status'], ['deleting', 'deleted'], true)) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_subscription_not_found'));
        }
    }

    private function touch(int $parentId): void
    {
        $revisions = $this->revisions ?? new VpnSubscriptionRevisionService();
        if ($this->forPlan) { $revisions->touchByPlan($parentId); }
        elseif ($this->forPreset) { $revisions->touchByPreset($parentId); }
        elseif ($this->forBalancer) {
            foreach ((new BalancerGroupRepository())->plans($parentId) as $planId) {
                $revisions->touchByPlan($planId);
            }
        }
        else { $revisions->touchConfig($parentId); }
    }

    private function log(
        string $event,
        int $parentId,
        ?int $externalId,
        ?int $adminId,
        array $context = []
    ): void {
        [$scope, $owner] = match (true) {
            $this->forPlan => ['plan', 'plan_id'],
            $this->forPreset => ['server_preset', 'preset_id'],
            $this->forBalancer => ['balancer_group', 'balancer_group_id'],
            default => ['subscription', 'subscription_id'],
        };
        $parent = $scope === 'subscription' ? (new SubscriptionItemRepository())->subscription($parentId) : null;
        (new SubscriptionRepository())->logEvent(
            str_replace('subscription.', $scope . '.', $event),
            $scope === 'subscription' ? $parentId : null,
            null,
            null,
            $parent ? (int)$parent['user_id'] : null,
            $adminId,
            ($scope === 'subscription' ? [] : [$owner => $parentId])
                + ($externalId !== null ? ['external_source_id' => $externalId] : []) + $context
        );
    }

    private function safeError(\Throwable $exception): string
    {
        // Fetch/parse validation messages are localized and contain no provider data.
        return $exception instanceof ValidationException ? mb_substr($exception->getMessage(), 0, 1000)
            : \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_external_fetch');
    }

    private function invalidPayload(): never
    {
        throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_external_payload'));
    }

    private function sources(): ExternalSourceRepository
    {
        return $this->repository ?? new ExternalSourceRepository(
            forPlan: $this->forPlan, forPreset: $this->forPreset, forBalancer: $this->forBalancer
        );
    }
}
