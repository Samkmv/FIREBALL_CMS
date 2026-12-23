<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Clients\ServerClientFactory;
use Fireball\VpnManagerV2\Exceptions\ObsoleteOperationException;
use Fireball\VpnManagerV2\Repositories\AutomationRepository;
use Fireball\VpnManagerV2\Repositories\ConfigurationSyncRepository;
use Fireball\VpnManagerV2\Repositories\OperationQueueRepository;
use Fireball\VpnManagerV2\Repositories\PlanReconciliationRepository;
use Fireball\VpnManagerV2\Repositories\ServerRepository;
use Fireball\VpnManagerV2\Repositories\SubscriptionRepository;
use Fireball\VpnManagerV2\Repositories\SyncAuditRepository;
use Fireball\VpnManagerV2\Support\VpnReconciliationLock;

final class RemoteOperationProcessor
{
    public function __construct(
        private readonly ?OperationQueueRepository $operations = null,
        private readonly ?ConfigurationSyncRepository $configuration = null,
        private readonly ?ConfigurationSyncService $sync = null,
        private readonly ?VpnPlanSubscriptionReconciler $reconciler = null,
        private readonly ?RemoteClientSyncService $remoteSync = null,
        private readonly ?RemoteClientDeletionService $remoteDeletion = null,
        private readonly ?PlanReconciliationRepository $plans = null,
        private readonly ?SubscriptionRepository $subscriptions = null,
        private readonly ?SyncAuditRepository $audit = null,
        private readonly ?VpnV2SubscriptionDependencyService $dependencies = null,
        private readonly ?FastServerRecoveryService $fastRecovery = null,
    ) {
    }

    public function processNext(?array $types = null): array
    {
        $queue = $this->operations ?? new OperationQueueRepository();
        $operation = $queue->claimNext($types);

        return $this->processClaimed($queue, $operation);
    }

    public function processOperation(string $operationId, ?int $recoverySliceSize = null): array
    {
        $queue = $this->operations ?? new OperationQueueRepository();
        $operation = $queue->claimByOperationId($operationId);

        return $this->processClaimed($queue, $operation, $recoverySliceSize);
    }

    public function processDue(int $limit = 10, ?array $types = null): array
    {
        $result = [
            'processed' => 0,
            'success' => 0,
            'failure' => 0,
            'cancelled' => 0,
            'idle' => false,
            'operation_ids' => [],
        ];
        for ($index = 0; $index < max(1, min(50, $limit)); $index++) {
            $item = $this->processNext($types);
            if (!empty($item['idle'])) {
                $result['idle'] = $result['processed'] === 0;
                break;
            }
            $result['processed']++;
            $result['success'] += (int)($item['success'] ?? 0);
            $result['failure'] += (int)($item['failure'] ?? 0);
            $result['cancelled'] += (int)($item['cancelled'] ?? 0);
            if (!empty($item['operation_id'])) {
                $result['operation_ids'][] = (string)$item['operation_id'];
            }
        }

        return $result;
    }

    private function processClaimed(OperationQueueRepository $queue, ?array $operation, ?int $recoverySliceSize = null): array
    {
        if (!$operation) {
            return ['idle' => true, 'processed' => 0, 'success' => 0, 'failure' => 0];
        }
        $started = microtime(true);
        try {
            $serverId = (int)($operation['server_id'] ?? 0);
            $result = $serverId > 0
                ? (new VpnReconciliationLock())->server($serverId, fn(): array => $this->execute($operation, $recoverySliceSize))
                : $this->execute($operation, $recoverySliceSize);
            $processed = max($operation['operation_type'] === 'recover_server_batch' ? 0 : 1, (int)($result['processed'] ?? 1));
            $total = max($processed, (int)($result['total'] ?? $processed));
            if (!empty($result['yielded'])) {
                $queue->yieldRecoveryBatch((int)$operation['id']);
                return ['idle' => false, 'success' => 0, 'failure' => 0, 'status' => 'pending',
                    'operation_id' => (string)$operation['operation_id']] + $result;
            }
            if ((int)($result['errors'] ?? 0) > 0) {
                $queue->heartbeat((int)$operation['id'], $processed, $total);
                throw new \Fireball\VpnManagerV2\Exceptions\ProvisioningException(
                    \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_sync_generic')
                );
            }
            $completionStatus = 'completed';
            $queue->complete((int)$operation['id'], $processed, $total, $completionStatus);
            ($this->audit ?? new SyncAuditRepository())->log([
                'operation_id' => (string)$operation['operation_id'],
                'operation_type' => (string)$operation['operation_type'],
                'source' => (string)$operation['source'],
                'server_id' => $operation['server_id'] ?? null,
                'subscription_id' => $operation['subscription_id'] ?? null,
                'connection_id' => $operation['connection_id'] ?? null,
                'status' => $completionStatus,
                'duration_ms' => (int)round((microtime(true) - $started) * 1000),
            ]);

            return ['idle' => false, 'processed' => $processed, 'success' => 1, 'failure' => 0]
                + $result + ['operation_id' => (string)$operation['operation_id']];
        } catch (\Throwable $exception) {
            $safeError = $this->safeError($exception);
            $obsolete = $exception instanceof ObsoleteOperationException;
            if ($obsolete) {
                $queue->cancelObsolete((int)$operation['id'], $safeError);
                $status = 'cancelled';
            } else {
                $status = $queue->fail((int)$operation['id'], $safeError);
            }
            ($this->audit ?? new SyncAuditRepository())->log([
                'operation_id' => (string)$operation['operation_id'],
                'operation_type' => (string)$operation['operation_type'],
                'source' => (string)$operation['source'],
                'server_id' => $operation['server_id'] ?? null,
                'subscription_id' => $operation['subscription_id'] ?? null,
                'connection_id' => $operation['connection_id'] ?? null,
                'status' => $status,
                'error_code' => $this->errorCode($exception),
                'safe_error' => $safeError,
                'duration_ms' => (int)round((microtime(true) - $started) * 1000),
            ]);

            return [
                'idle' => false,
                'processed' => 1,
                'success' => 0,
                'failure' => $obsolete ? 0 : 1,
                'cancelled' => $obsolete ? 1 : 0,
                'status' => $status,
                'operation_id' => (string)$operation['operation_id'],
            ];
        }
    }

    private function execute(array $operation, ?int $recoverySliceSize = null): array
    {
        $type = (string)$operation['operation_type'];
        $serverId = (int)($operation['server_id'] ?? 0);
        $subscriptionId = (int)($operation['subscription_id'] ?? 0);
        $nodeId = (int)($operation['connection_id'] ?? 0);
        $source = (string)($operation['source'] ?? 'reconciliation');
        $operationId = (string)$operation['operation_id'];
        $payload = json_decode((string)($operation['payload_json'] ?? ''), true);
        $this->assertOperationTarget($operation);
        if (!empty($payload['repair_server_signature'])) {
            $server = (new ServerRepository())->findWithSecrets($serverId) ?? [];
            if (!hash_equals((string)$payload['repair_server_signature'],
                \Fireball\VpnManagerV2\Support\ServerConfigurationSignature::hash($server))) {
                throw new ObsoleteOperationException(
                    \FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_check_required'));
            }
        }

        return match ($type) {
            'sync_server', 'sync_inbound' => ($this->sync ?? new ConfigurationSyncService())
                ->syncServer($serverId, $source, $operationId),
            'sync_client' => $this->syncClient($nodeId, $source, $operationId),
            'sync_subscription' => $this->syncSubscription(
                $subscriptionId,
                $source,
                $operationId,
                isset($operation['initiated_by']) ? (int)$operation['initiated_by'] : null,
                (int)($payload['repair_server_id'] ?? 0)
            ),
            'recover_server_batch' => ($this->fastRecovery ?? new FastServerRecoveryService())
                ->run($operation, $payload, fn(int $id): array => $this->syncSubscription(
                    $id, $source, $operationId,
                    isset($operation['initiated_by']) ? (int)$operation['initiated_by'] : null,
                    $serverId
                ), $recoverySliceSize),
            'full_reconcile' => ($this->sync ?? new ConfigurationSyncService())->syncAllPages(1000, 100, $source),
            'create_client' => $this->provision($nodeId),
            'update_client', 'rename_client', 'enable_client' => $this->push($nodeId, $source, $operationId),
            'disable_client' => $this->push($nodeId, $source, $operationId, true),
            'delete_client' => $this->delete($nodeId),
            'reset_traffic' => $this->resetTraffic($nodeId),
            'cascade_disable_children' => $this->processDependencyCascade($operation, false),
            'cascade_enable_children' => $this->processDependencyCascade($operation, true),
            'recalculate_effective_status' => $this->recalculateDependencies($subscriptionId),
            'detach_child_subscription', 'detach_child_connection' => $this->detachDependency($operation),
            default => throw new \RuntimeException('The queued VPN operation is not implemented.'),
        };
    }

    private function assertOperationTarget(array $operation): void
    {
        $type = (string)$operation['operation_type'];
        $nodeOperation = in_array($type, [
            'sync_client', 'create_client', 'update_client', 'rename_client',
            'enable_client', 'disable_client', 'delete_client', 'reset_traffic',
        ], true);
        if (!$nodeOperation && $type !== 'sync_subscription') {
            return;
        }
        $plans = $this->plans ?? new PlanReconciliationRepository();
        $subscriptionId = (int)($operation['subscription_id'] ?? 0);
        $subscription = $subscriptionId > 0 ? $plans->subscription($subscriptionId) : null;
        $node = $nodeOperation ? $plans->node((int)($operation['connection_id'] ?? 0)) : null;
        // Never follow a connection to a different owner/server than the queued target.
        // Deleted targets are terminal, not network failures to retry eight times.
        $obsolete = !$subscription || ($nodeOperation && (
            !$node
            || (int)$node['subscription_id'] !== $subscriptionId
            || (int)$node['server_id'] !== (int)($operation['server_id'] ?? 0)
        ));
        if ($type === 'delete_client') {
            // A restored/retained connection must not be removed by an old cleanup job.
            $obsolete = $obsolete || !in_array((string)($node['status'] ?? ''),
                ['deleting', 'pending_remote_delete', 'delete_failed'], true);
        } else {
            $removed = ['deleted', 'deleting', 'pending_remote_delete', 'delete_failed'];
            $obsolete = $obsolete
                || in_array((string)($subscription['status'] ?? ''), $removed, true)
                || ($nodeOperation && (in_array((string)($node['status'] ?? ''), $removed, true)
                    || !empty($node['is_obsolete'])));
        }
        if ($obsolete) {
            throw new ObsoleteOperationException(
                \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_operation_obsolete')
            );
        }
    }

    private function recalculateDependencies(int $subscriptionId): array
    {
        $result = ($this->dependencies ?? new VpnV2SubscriptionDependencyService())
            ->recalculateEffectiveStatuses($subscriptionId);

        return [
            'processed' => (int)$result['active'] + (int)$result['inactive'],
            'total' => (int)$result['active'] + (int)$result['inactive'],
            'changed' => 0,
        ];
    }

    private function processDependencyCascade(array $operation, bool $enable): array
    {
        $payload = json_decode((string)($operation['payload_json'] ?? ''), true);
        $nodeIds = is_array($payload) && is_array($payload['node_ids'] ?? null)
            ? $payload['node_ids']
            : [];
        $itemId = is_array($payload) && (int)($payload['item_id'] ?? 0) > 0
            ? (int)$payload['item_id']
            : null;

        return ($this->dependencies ?? new VpnV2SubscriptionDependencyService())->processQueuedCascade(
            (int)($operation['subscription_id'] ?? 0),
            $enable,
            $nodeIds,
            $itemId
        );
    }

    private function detachDependency(array $operation): array
    {
        $payload = json_decode((string)($operation['payload_json'] ?? ''), true);
        $itemId = is_array($payload) ? (int)($payload['item_id'] ?? 0) : 0;
        if ($itemId <= 0) {
            throw new \RuntimeException('VPN dependency item was not specified.');
        }
        $changed = ($this->dependencies ?? new VpnV2SubscriptionDependencyService())->detachItem(
            (int)($operation['subscription_id'] ?? 0),
            $itemId,
            isset($operation['initiated_by']) ? (int)$operation['initiated_by'] : null
        );

        return ['processed' => 1, 'total' => 1, 'changed' => $changed ? 1 : 0];
    }

    private function syncClient(int $nodeId, string $source, string $operationId): array
    {
        $node = ($this->plans ?? new PlanReconciliationRepository())->node($nodeId);
        if (!$node) {
            throw new \RuntimeException('VPN connection not found.');
        }

        return ($this->sync ?? new ConfigurationSyncService())
            ->syncServer((int)$node['server_id'], $source, $operationId);
    }

    private function syncSubscription(
        int $subscriptionId,
        string $source,
        string $operationId,
        ?int $adminId = null,
        int $repairServerId = 0
    ): array {
        // FIREBALL_VPN_RENEW_SYNC_PATCH_V1: subscription-repair
        // Manual subscription sync is a repair operation:
        // tariff reconciliation -> push desired state -> factual server inventory.
        $plans = $this->plans ?? new PlanReconciliationRepository();
        $subscription = $plans->subscription($subscriptionId);
        if (!$subscription) {
            throw new \RuntimeException('VPN subscription not found.');
        }

        // Explicit server replacement is allowed to restore clients which the
        // old inventory scan archived. Scheduled scans retain the confirmed configuration.
        $repairTargets = [];
        if ($repairServerId > 0 && $plans->eligibleSubscription($subscriptionId)) {
            foreach ($plans->activePlanNodes((int)$subscription['plan_id']) as $target) {
                if ((int)$target['server_id'] === $repairServerId) {
                    $repairTargets[(int)$target['inbound_id']] = true;
                }
            }
            if ($repairTargets === []) {
                throw new ObsoleteOperationException(
                    \FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_no_targets')
                );
            }
            foreach ($plans->subscriptionNodes($subscriptionId) as $summary) {
                if ((int)$summary['server_id'] !== $repairServerId
                    || in_array($summary['status'], ['deleting', 'pending_remote_delete', 'delete_failed'], true)
                    || ($summary['status'] === 'deleted' && $summary['sync_status'] !== 'remote_deleted')
                    || !isset($repairTargets[(int)$summary['inbound_id']])) {
                    continue;
                }
                $node = $plans->node((int)$summary['id']);
                if (!$node) {
                    continue;
                }
                $node['remote_client_id'] = null;
                $inspection = ($this->remoteSync ?? new RemoteClientSyncService())->inspect($node, $subscription);
                if (!empty($inspection['missing']) || $summary['status'] === 'deleted') {
                    ($this->configuration ?? new ConfigurationSyncRepository())->markMissingRemote($node, $operationId, replacement: true);
                }
            }
        }

        $reconcile = ($this->reconciler ?? new VpnPlanSubscriptionReconciler())
            ->reconcileSubscription(
                $subscriptionId,
                [
                    'initiated_by' => $adminId,
                    'authorized' => true,
                    'provision_missing' => true,
                    'sync_flow' => true,
                    'server_id' => $repairServerId,
                ]
            );

        // Re-read the subscription because reconciliation may have changed its state.
        $subscription = $plans->subscription($subscriptionId) ?? $subscription;
        $nodeRows = $plans->subscriptionNodes($subscriptionId);
        // Recovery confirms its snapshots from the same factual reads that
        // verify the repaired clients. A full panel scan per subscription is
        // unnecessary and would inspect unrelated customers.
        $serverIds = $repairServerId === 0
            ? ($this->configuration ?? new ConfigurationSyncRepository())->serverIdsForSubscription($subscriptionId)
            : [];
        $pushable = array_values(array_filter(
            $nodeRows,
            static fn(array $node): bool => empty($node['is_obsolete'])
                && ($repairServerId === 0 || ((int)$node['server_id'] === $repairServerId
                    && isset($repairTargets[(int)$node['inbound_id']])))
                && in_array((string)($node['status'] ?? ''), ['active', 'disabled'], true)
        ));

        $result = [
            'processed' => 1,
            'changed' => $reconcile->created + $reconcile->reused + $reconcile->changedSubscriptions,
            'errors' => $reconcile->failed + $reconcile->syncErrors,
            'total' => 1 + count($pushable) + count($serverIds),
        ];

        // Push the current CMS expiry/status/limits into every confirmed client.
        foreach ($pushable as $summaryNode) {
            try {
                $node = $plans->node((int)$summaryNode['id']);
                if (!$node) {
                    throw new \RuntimeException('VPN connection not found.');
                }

                $push = ($this->remoteSync ?? new RemoteClientSyncService())
                    ->push($node, $subscription, refreshSnapshot: $repairServerId > 0);

                ($this->subscriptions ?? new SubscriptionRepository())->updateNodeConfirmed(
                    (int)$node['id'],
                    $push['flow'] ?? null,
                    $push['traffic_limit_bytes'] ?? null,
                    $push['traffic_used_bytes'] ?? null,
                    !empty($push['enable']) ? 'active' : 'disabled',
                    !empty($node['desired_enabled'])
                );

                $snapshotChanged = !empty($push['snapshot_changed']);
                if ($snapshotChanged) {
                    (new VpnSubscriptionRevisionService())->touchConfig($subscriptionId);
                }
                $result['changed'] += !empty($push['remote_updated']) || $snapshotChanged ? 1 : 0;
            } catch (\Throwable) {
                $result['errors']++;
            }

            $result['processed']++;
            ($this->operations ?? new OperationQueueRepository())->heartbeat(
                (int)($this->operationRowId($operationId) ?? 0),
                $result['processed'],
                $result['total']
            );
        }

        // Final factual inventory confirms what is really present in 3x-ui.
        foreach ($serverIds as $serverId) {
            try {
                $sync = ($this->sync ?? new ConfigurationSyncService())
                    ->syncServer($serverId, $source, $operationId);
                $result['changed'] += (int)($sync['changed'] ?? 0);
                $result['errors'] += (int)($sync['errors'] ?? 0);
                $result['errors'] += (int)($sync['conflicts'] ?? 0);
            } catch (\Throwable) {
                $result['errors']++;
            }

            $result['processed']++;
            ($this->operations ?? new OperationQueueRepository())->heartbeat(
                (int)($this->operationRowId($operationId) ?? 0),
                $result['processed'],
                $result['total']
            );
        }

        // FIREBALL_VPN_REPAIR_V2: final-state-wins
        // Intermediate failures do not keep an operation in retry if the final
        // factual state now matches the active tariff topology.
        $finalSubscription = $plans->subscription($subscriptionId) ?? $subscription;
        if ($this->subscriptionMatchesCurrentPlan(
            $plans,
            $finalSubscription,
            $subscriptionId,
            $repairServerId
        )) {
            if ($repairServerId === 0) {
                $plans->finishSubscription(
                    $subscriptionId,
                    (string)($finalSubscription['status'] ?? 'active'),
                    null
                );
            }
            if ($repairServerId === 0) {
                $result['errors'] = 0;
            }
        } else {
            $result['errors'] = max(1, $result['errors']);
            if ($repairServerId === 0) {
                $plans->finishSubscription(
                    $subscriptionId,
                    (string)($finalSubscription['status'] ?? 'active'),
                    $finalSubscription['last_error']
                        ?: \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_client_not_confirmed')
                );
            }
        }

        if ($source === 'manual_sync' && $repairServerId === 0) {
            $dependencies = $this->dependencies ?? new VpnV2SubscriptionDependencyService();
            $ids = $dependencies->collectEffectiveSubscriptionIds($subscriptionId);
            $external = (new ExternalVpnSourceService())->syncForSubscriptions($ids, $adminId);
            $result['external_sources'] = $external;
            $result['errors'] += $external['failed'];
        }

        return $result;
    }

    private function subscriptionMatchesCurrentPlan(
        PlanReconciliationRepository $plans,
        array $subscription,
        int $subscriptionId,
        int $serverId = 0
    ): bool {
        $planId = (int)($subscription['plan_id'] ?? 0);
        if ($planId <= 0) {
            return false;
        }

        $targets = $plans->activePlanNodes($planId);
        if ($serverId > 0) {
            $targets = array_filter($targets, static fn(array $target): bool => (int)$target['server_id'] === $serverId);
        }
        if ($targets === []) {
            return false;
        }

        $nodes = [];
        foreach ($plans->subscriptionNodes($subscriptionId) as $node) {
            if (!empty($node['is_obsolete'])) {
                continue;
            }
            $key = (int)$node['server_id'] . ':' . (int)$node['inbound_id'];
            $nodes[$key] = $node;
        }

        $subscriptionStatus = (string)($subscription['status'] ?? 'active');
        $allowedStatuses = $subscriptionStatus === 'suspended'
            ? ['disabled']
            : ['active'];

        foreach ($targets as $target) {
            $key = (int)$target['server_id'] . ':' . (int)$target['inbound_id'];
            $node = $nodes[$key] ?? null;
            $expectedStatuses = $serverId > 0 && $node
                ? [\Fireball\VpnManagerV2\Support\SubscriptionAccessPolicy::enabled($subscription, $node) ? 'active' : 'disabled']
                : $allowedStatuses;
            if (!is_array($node)
                || !in_array((string)($node['status'] ?? ''), $expectedStatuses, true)
                || (string)($node['sync_status'] ?? '') !== 'synced') {
                return false;
            }
            try {
                $inspection = ($this->remoteSync ?? new RemoteClientSyncService())->inspect(
                    $plans->node((int)$node['id']), $subscription
                );
                if (!empty($inspection['missing']) || $inspection['changed_fields'] !== []) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return true;
    }

    private function provision(int $nodeId): array
    {
        $result = ($this->reconciler ?? new VpnPlanSubscriptionReconciler())->retryFailedNode($nodeId);

        return [
            'processed' => 1,
            'total' => 1,
            'changed' => $result->changed ? 1 : 0,
        ];
    }

    private function push(int $nodeId, string $source, string $operationId, bool $disabling = false): array
    {
        $plans = $this->plans ?? new PlanReconciliationRepository();
        $node = $plans->node($nodeId);
        if (!$node) {
            throw new \RuntimeException('VPN connection not found.');
        }
        $subscription = $plans->subscription((int)$node['subscription_id']);
        if (!$subscription) {
            throw new \RuntimeException('VPN subscription not found.');
        }
        if ($disabling && ($this->dependencies ?? new VpnV2SubscriptionDependencyService())
            ->countActiveConsumers($nodeId, (int)$node['subscription_id']) > 0) {
            return ['processed' => 1, 'total' => 1, 'changed' => 0, 'skipped_shared' => 1];
        }
        $result = ($this->remoteSync ?? new RemoteClientSyncService())->push($node, $subscription);
        ($this->subscriptions ?? new SubscriptionRepository())->updateNodeConfirmed(
            $nodeId,
            $result['flow'] ?? null,
            $result['traffic_limit_bytes'] ?? null,
            $result['traffic_used_bytes'] ?? null,
            !empty($result['enable']) ? 'active' : 'disabled',
            !empty($node['desired_enabled'])
        );
        ($this->sync ?? new ConfigurationSyncService())->syncServer(
            (int)$node['server_id'],
            $source,
            $operationId
        );

        return ['processed' => 1, 'total' => 1, 'changed' => !empty($result['remote_updated']) ? 1 : 0];
    }

    private function delete(int $nodeId): array
    {
        $node = ($this->plans ?? new PlanReconciliationRepository())->node($nodeId);
        if (!$node) {
            return ['processed' => 1, 'total' => 1, 'changed' => 0];
        }
        ($this->remoteDeletion ?? new RemoteClientDeletionService())->delete($node);
        $subscriptions = $this->subscriptions ?? new SubscriptionRepository();
        $subscriptions->markNodeDeleted($nodeId);
        if ($subscriptions->allNodesFinalizable((int)$node['subscription_id'])) {
            $subscription = $subscriptions->findForDeletion((int)$node['subscription_id']);
            if ($subscription && in_array((string)$subscription['status'],
                ['deleting', 'pending_remote_delete', 'delete_failed'], true)) {
                (new VpnSubscriptionCache())->invalidate(
                    (string)$subscription['subscription_token'],
                    (int)$subscription['revision']
                );
                (new QrCodeService())->invalidateToken((string)$subscription['subscription_token']);
                $subscriptions->finalizeDeletion(
                    (int)$node['subscription_id'],
                    'revoked-' . bin2hex(random_bytes(32))
                );
            }
        }

        return ['processed' => 1, 'total' => 1, 'changed' => 1];
    }

    private function resetTraffic(int $nodeId): array
    {
        $node = ($this->subscriptions ?? new SubscriptionRepository())->connectionForProvisioning($nodeId);
        if (!$node) {
            throw new \RuntimeException('VPN connection not found.');
        }
        $server = (new ServerRepository())->findWithSecrets((int)$node['server_id']);
        $inbound = ($this->subscriptions ?? new SubscriptionRepository())->inbound((int)$node['inbound_id']);
        if (!$server || !$inbound) {
            throw new \RuntimeException('VPN server or inbound not found.');
        }
        $client = ServerClientFactory::create((new ServerSecretService())->clientConfig($server));
        $client->resetClientTraffic((int)$inbound['remote_inbound_id'], (string)$node['client_email']);
        $traffic = TrafficSyncService::trafficFromResponse($client->getClientTraffic((string)$node['client_email']));
        if ($traffic['total'] !== 0) {
            throw new \RuntimeException('3x-ui did not confirm the traffic reset.');
        }
        $subscriptionId = (new AutomationRepository())->recordExplicitTrafficReset($nodeId);
        (new SubscriptionRepository())->logEvent(
            'connection.traffic_reset',
            $subscriptionId,
            $nodeId,
            (int)$node['server_id'],
            (int)$node['user_id'],
            null,
            ['confirmed' => true]
        );

        return ['processed' => 1, 'total' => 1, 'changed' => 1];
    }

    private function operationRowId(string $operationId): ?int
    {
        $value = db()->query(
            'SELECT id FROM vpn_v2_operations WHERE operation_id = ? LIMIT 1',
            [$operationId]
        )->getColumn();

        return (int)$value > 0 ? (int)$value : null;
    }

    private function safeError(\Throwable $exception): string
    {
        return $exception instanceof \Fireball\VpnManagerV2\Exceptions\VpnManagerV2Exception
            ? mb_substr(trim($exception->getMessage()), 0, 1000)
            : \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_sync_generic');
    }

    private function errorCode(\Throwable $exception): string
    {
        $class = get_class($exception);
        $position = strrpos($class, '\\');

        return mb_substr($position === false ? $class : substr($class, $position + 1), 0, 120);
    }
}
