<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Clients\ServerClientFactory;
use Fireball\VpnManagerV2\Clients\ThreeXuiClientInterface;
use Fireball\VpnManagerV2\Clients\ThreeXuiResponseMapper;
use Fireball\VpnManagerV2\Exceptions\ClientVerificationException;
use Fireball\VpnManagerV2\Exceptions\ObsoleteOperationException;
use Fireball\VpnManagerV2\Exceptions\ThreeXuiHttpException;
use Fireball\VpnManagerV2\Exceptions\ThreeXuiResponseException;
use Fireball\VpnManagerV2\Exceptions\VpnManagerV2Exception;
use Fireball\VpnManagerV2\Repositories\ConfigurationSyncRepository;
use Fireball\VpnManagerV2\Repositories\OperationQueueRepository;
use Fireball\VpnManagerV2\Repositories\PlanReconciliationRepository;
use Fireball\VpnManagerV2\Repositories\ServerRepository;
use Fireball\VpnManagerV2\Repositories\ServerRecoveryRepository;
use Fireball\VpnManagerV2\Repositories\SubscriptionRepository;

final class FastServerRecoveryService
{
    private const REMOVED = ['deleted', 'deleting', 'pending_remote_delete', 'delete_failed'];

    public function __construct(private readonly ?\Closure $clientFactory = null)
    {
    }

    public static function targets(PlanReconciliationRepository $plans, int $planId, int $serverId): array
    {
        return array_values(array_filter($plans->activePlanNodes($planId),
            static fn(array $row): bool => (int)$row['server_id'] === $serverId));
    }

    public static function targetSignature(array $targets): string
    {
        return hash('sha256', json_encode($targets, JSON_THROW_ON_ERROR));
    }

    public function run(array $operation, array $payload, callable $repairIndividually, ?int $sliceSize = null): array
    {
        $serverId = (int)$operation['server_id'];
        $server = (new ServerRepository())->findWithSecrets($serverId);
        if (!$server || empty($server['is_enabled']) || !empty($server['maintenance_mode'])
            || empty($server['allow_new_connections'])
            || (new ServerRecoveryRepository())->latestBatchRun($serverId) !== ($payload['recovery_run'] ?? null)) {
            throw new ObsoleteOperationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_check_required'));
        }
        $config = (new ServerSecretService())->clientConfig($server);
        $client = $this->clientFactory ? ($this->clientFactory)($config) : ServerClientFactory::create($config);
        $plans = new PlanReconciliationRepository();
        $queue = new OperationQueueRepository();
        $operationRowId = (int)$operation['id'];
        $requested = $payload['subscription_plans'];
        $total = count($requested);
        $progress = (json_decode((string)($operation['recovery_progress_json'] ?? ''), true) ?: [])
            + ['results' => [], 'creating' => [], 'revision_pending' => [], 'started_at' => time()];
        $remaining = $progress['remaining'] ?? array_keys($requested);
        $remaining = array_values(array_filter($remaining, static fn(int $id): bool =>
            isset($requested[$id]) && !in_array($progress['results'][$id]['status'] ?? '', ['completed', 'skipped'], true)));
        $selected = $sliceSize === null ? $remaining : array_slice($remaining, 0, $sliceSize);
        $save = static function () use ($queue, $operationRowId, &$progress, $total): void {
            $queue->saveRecoveryProgress($operationRowId, $progress, $total);
        };
        $save();
        $targetsByPlan = [];
        $work = [];
        foreach ($selected as $id) {
            $planId = $requested[$id];
            $subscription = $plans->eligibleSubscription((int)$id);
            if (!$subscription) {
                $progress['results'][$id] = ['status' => 'skipped'];
                continue;
            }
            $targets = $targetsByPlan[$planId] ??= self::targets($plans, (int)$planId, $serverId);
            if ((int)$subscription['plan_id'] !== (int)$planId || !$plans->plan((int)$planId) || $targets === []
                || !hash_equals((string)($payload['target_signatures'][$planId] ?? ''), self::targetSignature($targets))) {
                $progress['results'][$id] = self::failure('vpn_manager_v2_recovery_preview_stale');
                continue;
            }
            $work[$id] = ['subscription' => $subscription, 'targets' => $targets];
        }
        $save();

        if ($work !== []) {
            $export = method_exists($client, 'exportClientInventory') ? $this->clientExport($client) : null;
            if ($export === null) {
                foreach ($work as $id => $entry) {
                    try {
                        $result = $repairIndividually($id);
                        $progress['results'][$id] = empty($result['errors'])
                            ? ['status' => 'completed'] : self::failure();
                    } catch (\Exception $exception) {
                        $progress['results'][$id] = self::failure(exception: $exception);
                    }
                    $save();
                }
            } else {
                $this->recoverGroups($client, $server, $operation, $plans, $work, $export, $progress, $save);
            }
        }

        $remaining = array_slice($remaining, count($selected));
        if ($remaining !== []) {
            $progress['remaining'] = $remaining;
        } else {
            unset($progress['remaining']);
        }
        $save();
        $failed = count(array_filter($progress['results'], static fn(array $result): bool => $result['status'] === 'failed'));
        return ['processed' => count($progress['results']) - $failed, 'total' => $total,
            'errors' => $failed, 'yielded' => $remaining !== []];
    }

    private function recoverGroups(
        ThreeXuiClientInterface $client, array $server, array $operation, PlanReconciliationRepository $plans,
        array $work, array $export, array &$progress, callable $save
    ): void {
        $groups = [];
        foreach ($work as $id => $item) {
            unset($progress['results'][$id]);
            $nodes = array_column(array_filter($plans->subscriptionNodes($id),
                static fn(array $node): bool => (int)$node['server_id'] === (int)$server['id']), null, 'inbound_id');
            foreach ($item['targets'] as $target) {
                $groups[(int)$target['remote_inbound_id']][$id] = [
                    'subscription' => $item['subscription'],
                    'target' => $target,
                    'node' => $nodes[(int)$target['inbound_id']] ?? null,
                ];
            }
        }

        $revisions = new VpnSubscriptionRevisionService();
        foreach ($groups as $remoteId => $items) {
            $save();
            try {
                $this->recoverInbound($client, $remoteId, $server, $operation, $plans, $items,
                    $export, $progress, $save);
            } catch (\Exception $exception) {
                if ($exception instanceof ThreeXuiHttpException && $exception->httpStatus() === 429) {
                    throw $exception;
                }
                foreach ($items as $id => $item) {
                    $progress['results'][$id] ??= self::failure(exception: $exception);
                }
            }
        }
        foreach ($work as $id => $entry) {
            if (!empty($progress['revision_pending'][$id])) {
                $revisions->touchConfig($id);
                unset($progress['revision_pending'][$id]);
            }
            $progress['results'][$id] ??= ['status' => 'completed'];
            $save();
        }
    }

    private function recoverInbound(
        ThreeXuiClientInterface $client, int $remoteId, array $server, array $operation,
        PlanReconciliationRepository $plans, array $items, array &$export, array &$progress, callable $save
    ): void {
        $inbound = $client->getInbound($remoteId);
        $parsedInbound = (new InboundParser())->parse($inbound)->toRepositoryArray();
        $inventory = $this->inboundClients($inbound);
        $reconciler = new VpnPlanSubscriptionReconciler();
        $factory = new ClientPayloadFactory();
        $verifier = new ClientVerifier();
        $sync = new RemoteClientSyncService(payloadFactory: $factory, verifier: $verifier);
        $connections = new SubscriptionRepository();
        $snapshots = new ConfigurationSnapshotService();
        $credentials = new RemoteClientCredentialService();
        $preparations = [];
        $conflicts = [];
        $emailOwners = [];
        foreach ($items as $id => $item) {
            try {
                $subscription = $plans->eligibleSubscription($id);
                if (!$subscription || (int)$subscription['plan_id'] !== (int)$item['subscription']['plan_id']) {
                    throw new ObsoleteOperationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_preview_stale'));
                }
                $target = $item['target'];
                $flow = $reconciler->resolveFlow($target);
                $node = $item['node'];
                if ($node && in_array($node['status'], self::REMOVED, true)
                    && !($node['status'] === 'deleted' && $node['sync_status'] === 'remote_deleted')) {
                    throw new ObsoleteOperationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_operation_obsolete'));
                }
                // Keep the target verified against the live inbound, even after a long queue wait.
                $this->assertInbound($parsedInbound, $target);
                if (!$node) {
                    $identity = (new RemoteClientIdentityService())->forSubscription($subscription, $target);
                    $claim = $plans->createOrClaimNode($subscription, $target, $flow, $identity, preserveDisable: true);
                    $node = $plans->node((int)$claim['id']);
                }
                if (!$node) {
                    throw new ObsoleteOperationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_connection_not_found'));
                }
                $email = (string)$node['client_email'];
                if (isset($emailOwners[strtolower($email)])) {
                    $conflicts[$emailOwners[strtolower($email)]] = true;
                    $conflicts[$id] = true;
                }
                $emailOwners[strtolower($email)] = $id;

                $payload = $factory->build($subscription, array_replace($node, ['flow' => $flow]));
                $remote = $verifier->findInInbound($inbound, $credentials->credential($node), $email, '', (string)$node['client_sub_id']);
                $global = $export[strtolower($email)] ?? null;
                if ($remote !== null) {
                    $this->assertIdentity($verifier, $remote, $payload);
                } elseif (isset($inventory[strtolower($email)]) || in_array($remoteId, $global['inbound_ids'] ?? [], true)) {
                    throw new ClientVerificationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_client_identity_changed'));
                }
                if ($global !== null) {
                    $this->assertIdentity($verifier, $global['client'], $payload);
                }
                if ($remote === null || $node['status'] === 'deleted') {
                    (new ConfigurationSyncRepository())->markMissingRemote($node, (string)$operation['operation_id'], replacement: true);
                    $claim = $plans->createOrClaimNode($subscription, $target, $flow, preserveDisable: true);
                    $node = $plans->node((int)$claim['id']);
                    if (!$node || $node['status'] !== 'creating') {
                        throw new ObsoleteOperationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_operation_obsolete'));
                    }
                    $payload = $factory->build($subscription, array_replace($node, ['flow' => $flow]));
                }
                $preparations[$id] = ['payload' => $payload, 'node' => $node, 'remote' => $remote, 'global' => $global,
                    'eligibility' => $subscription, 'target' => $target];
            } catch (\Exception $exception) {
                $progress['results'][$id] = self::failure(exception: $exception);
            }
        }

        $creates = $attaches = [];
        foreach ($preparations as $id => $item) {
            if (isset($conflicts[$id])) {
                $progress['results'][$id] = self::failure('vpn_manager_v2_error_client_identity_changed');
                unset($preparations[$id]);
                continue;
            }
            if ($item['remote'] !== null) {
                continue;
            }
            if ($item['global'] !== null) {
                try {
                    $verifier->verify($item['global']['client'], $item['payload']);
                    $attaches[$id] = $item['payload']['email'];
                } catch (ClientVerificationException $exception) {
                    $progress['results'][$id] = self::failure(exception: $exception);
                    unset($preparations[$id]);
                }
            } else {
                $creates[$id] = $item['payload'];
            }
        }

        // Recheck authorization and desired state just before each mutating request.
        $guard = function (array $ids) use (&$preparations, &$progress, $plans, $factory): array {
            return array_filter($ids, function (int $id) use (&$preparations, &$progress, $plans, $factory): bool {
                $item = $preparations[$id];
                $current = $plans->eligibleSubscription($id);
                $node = $plans->node((int)$item['node']['id']);
                $target = $plans->planNode((int)$item['target']['plan_node_id']);
                if (!$current || !$node || !$target || (int)$current['plan_id'] !== (int)$target['plan_id']
                    || (int)$target['inbound_id'] !== (int)$node['inbound_id'] || empty($target['is_enabled'])
                    || empty($target['server_is_enabled']) || empty($target['allow_new_connections'])
                    || !empty($target['maintenance_mode']) || empty($target['inbound_is_enabled'])
                    || $target['inbound_status'] !== 'active' || in_array($node['status'], self::REMOVED, true)
                    || self::targetSignature([$target]) !== self::targetSignature([$item['target']])
                    || $factory->build($current, array_replace($node, ['flow' => $item['payload']['flow']])) !== $item['payload']) {
                    $progress['results'][$id] = self::failure('vpn_manager_v2_recovery_preview_stale');
                    unset($preparations[$id]);
                    return false;
                }
                return true;
            }, ARRAY_FILTER_USE_KEY);
        };

        $writeError = null;
        if ($creates !== [] || $attaches !== []) {
            try {
                $this->writeBatch($guard($creates), function (array $payloads) use (
                    $client, $remoteId, &$progress, &$preparations, $save
                ): bool {
                    foreach (array_keys($payloads) as $id) {
                        $progress['creating'][(int)$preparations[$id]['node']['id']] = true;
                    }
                    $save();
                    return $client->addClients($remoteId, array_values($payloads));
                }, fn(array $payload) => $client->addClient($remoteId, $payload), $guard);
            } catch (VpnManagerV2Exception $exception) {
                $writeError = $exception;
            }
            if ($writeError === null || $writeError instanceof ThreeXuiResponseException) {
                try {
                    $this->writeBatch($guard($attaches), fn(array $emails): bool => $client->attachClients($remoteId, array_values($emails)),
                        fn(string $email) => $client->attachGlobalClient($email, $remoteId), $guard);
                } catch (VpnManagerV2Exception $exception) {
                    $writeError ??= $exception;
                }
            }
            if ($writeError instanceof ThreeXuiHttpException && $writeError->httpStatus() === 429) {
                throw $writeError;
            }
            $inbound = $client->getInbound($remoteId);
            $parsedInbound = (new InboundParser())->parse($inbound)->toRepositoryArray();
            $export = $this->clientExport($client) ?? throw new ClientVerificationException(
                \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_client_not_confirmed'));
        }

        foreach ($guard($preparations) as $id => $item) {
            $node = $item['node'];
            try {
                $payload = $item['payload'];
                $this->assertInbound($parsedInbound, $item['target']);
                $remote = $verifier->findInInbound($inbound, $credentials->credential($node),
                    $payload['email'], '', (string)$node['client_sub_id']);
                if ($remote === null) {
                    throw $writeError ?? new ClientVerificationException(
                        \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_client_not_confirmed'));
                }
                $this->assertIdentity($verifier, $remote, $payload);
                $global = $export[strtolower($payload['email'])] ?? null;
                if ($global === null || !in_array($remoteId, $global['inbound_ids'], true)) {
                    throw new ClientVerificationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_client_not_confirmed'));
                }
                $remote = $sync->resolveGlobalPolicy($client, $remote, $global, $remoteId);
                if (array_diff($global['inbound_ids'] ?? [], [$remoteId]) && $verifier->changedFields($remote, $payload) !== []) {
                    throw new ClientVerificationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_client_verification_failed'));
                }
                $push = $sync->applyClientState($client, $remoteId, $node, $payload, $inbound, beforeClient: $remote);
                $confirmedInbound = $push['confirmed_inbound'];
                $confirmed = $push['confirmed_client'];
                if ($push['remote_updated']) {
                    $this->assertInbound((new InboundParser())->parse($confirmedInbound)->toRepositoryArray(), $item['target']);
                }
                $this->assertIdentity($verifier, $confirmed, $payload);
                $snapshot = $snapshots->fromRemote($server, $confirmedInbound, $confirmed, array_replace($node, ['flow' => null]));
                if ($snapshots->validate($snapshot) !== null) {
                    throw new ClientVerificationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_config_invalid'));
                }
                $hash = $snapshots->hash($snapshot);
                $status = $push['enable'] ? 'active' : 'disabled';
                $nodeId = (int)$node['id'];
                if ($node['status'] === 'creating' || $push['remote_updated'] || ($node['lkg_snapshot_hash'] ?? '') !== $hash) {
                    if (empty($progress['revision_pending'][$id])) {
                        $progress['revision_pending'][$id] = true;
                        $save();
                    }
                }
                if ($node['status'] === 'creating') {
                    $connections->markNodeActive($nodeId, $credentials->usesPassword((string)$node['protocol'])
                        ? ($node['remote_client_id'] ?: null) : $credentials->credential($node),
                        $status, !empty($progress['creating'][$nodeId]));
                }
                (new ConfigurationSyncRepository())->storeSnapshot($node, $snapshot, $hash,
                    'reconciliation', (string)$operation['operation_id'], $credentials->remoteCredential($snapshot['protocol'], $confirmed));
                $connections->updateNodeConfirmed($nodeId, $push['flow'], $push['traffic_limit_bytes'], $push['traffic_used_bytes'],
                    $status, null, $item['eligibility']);
                unset($progress['creating'][$nodeId]);
            } catch (\Exception $exception) {
                $progress['results'][$id] = self::failure(exception: $exception);
            }
        }
        $save();
    }

    private function writeBatch(array $items, callable $bulk, callable $single, callable $guard): void
    {
        if ($items === []) {
            return;
        }
        try {
            if ($bulk($items)) {
                return;
            }
        } catch (ThreeXuiHttpException $exception) {
            if ($exception->httpStatus() !== 413 || count($items) === 1) {
                throw $exception;
            }
            foreach (array_chunk($items, (int)ceil(count($items) / 2), true) as $part) {
                $this->writeBatch($guard($part), $bulk, $single, $guard);
            }
            return;
        }
        foreach ($items as $id => $item) {
            if ($guard([$id => $item]) !== []) {
                $single($item);
            }
        }
    }

    private function inboundClients(array $inbound): array
    {
        $indexed = [];
        foreach ((new ThreeXuiResponseMapper())->clients($inbound) as $client) {
            $indexed[strtolower((string)($client['email'] ?? ''))] = true;
        }
        return $indexed;
    }

    private function clientExport(ThreeXuiClientInterface $client): ?array
    {
        $rows = $client->exportClientInventory();
        if ($rows === null) {
            return null;
        }
        $indexed = array_change_key_case($rows, CASE_LOWER);
        return count($indexed) === count($rows) ? $indexed : null;
    }

    private function assertInbound(array $inbound, array $target): void
    {
        if ((int)$inbound['remote_inbound_id'] !== (int)$target['remote_inbound_id'] || $inbound['status'] !== 'active'
            || $inbound['protocol'] !== $target['protocol'] || (int)$inbound['port'] !== (int)$target['port']
            || (string)$inbound['network'] !== (string)$target['network']
            || (string)$inbound['security'] !== (string)$target['security']
            || json_decode((string)$inbound['stream_settings_json'], true) != json_decode((string)$target['stream_settings_json'], true)
            || json_decode((string)$inbound['settings_json'], true) != json_decode((string)$target['settings_json'], true)) {
            throw new ObsoleteOperationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_preview_stale'));
        }
    }

    private function assertIdentity(ClientVerifier $verifier, array $remote, array $payload): void
    {
        $verifier->assertIdentity($remote, $payload);
        if (!empty($payload['subId']) && (string)($remote['subId'] ?? $remote['subid'] ?? '') !== $payload['subId']) {
            throw new ClientVerificationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_client_identity_changed'));
        }
    }

    private static function failure(string $key = 'vpn_manager_v2_error_client_not_confirmed', ?\Exception $exception = null): array
    {
        return ['status' => 'failed', 'last_error' => $exception instanceof VpnManagerV2Exception
            && !$exception instanceof ThreeXuiResponseException
            ? $exception->getMessage() : \FireballPluginVpnManagerV2::t($key)];
    }
}
