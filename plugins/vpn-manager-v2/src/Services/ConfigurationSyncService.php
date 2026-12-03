<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Clients\NativeXrayClient;
use Fireball\VpnManagerV2\Clients\ThreeXuiCapabilities;
use Fireball\VpnManagerV2\Clients\ThreeXuiClient;
use Fireball\VpnManagerV2\Clients\ServerClientFactory;
use Fireball\VpnManagerV2\Clients\ThreeXuiClientInterface;
use Fireball\VpnManagerV2\Clients\ThreeXuiResponseMapper;
use Fireball\VpnManagerV2\Exceptions\ThreeXuiException;
use Fireball\VpnManagerV2\Exceptions\VpnManagerV2Exception;
use Fireball\VpnManagerV2\Repositories\ConfigurationSyncRepository;
use Fireball\VpnManagerV2\Repositories\InboundRepository;
use Fireball\VpnManagerV2\Repositories\OperationQueueRepository;
use Fireball\VpnManagerV2\Repositories\ServerRepository;
use Fireball\VpnManagerV2\Repositories\SyncAuditRepository;
use Fireball\VpnManagerV2\Support\ServerConfigurationSignature;
use Fireball\VpnManagerV2\Support\VpnReconciliationLock;

final class ConfigurationSyncService
{
    public function __construct(
        private readonly ?ConfigurationSyncRepository $repository = null,
        private readonly ?InboundRepository $inbounds = null,
        private readonly ?ServerRepository $servers = null,
        private readonly ?ServerSecretService $secrets = null,
        private readonly ?InboundParser $parser = null,
        private readonly ?ConfigurationSnapshotService $snapshots = null,
        private readonly ?RemoteClientNameGenerator $names = null,
        private readonly ?RemoteClientIdentityService $identities = null,
        private readonly ?OperationQueueRepository $operations = null,
        private readonly ?SyncAuditRepository $audit = null,
        private readonly ?\Closure $clientFactory = null,
        private readonly ?VpnSubscriptionRevisionService $revisions = null,
    ) {
    }

    public function syncServer(int $serverId, string $source = 'reconciliation', ?string $operationId = null, bool $preserveMissing = false): array
    {
        return (new VpnReconciliationLock())->server($serverId, fn(): array => $this->syncServerLocked(
            $serverId, $source, $operationId, $preserveMissing
                || (new \Fireball\VpnManagerV2\Repositories\ServerRecoveryRepository())->hasPendingRecovery($serverId)
        ));
    }

    private function syncServerLocked(int $serverId, string $source, ?string $operationId, bool $preserveMissing): array
    {
        $started = microtime(true);
        $repository = $this->repository ?? new ConfigurationSyncRepository();
        $server = ($this->servers ?? new ServerRepository())->findWithSecrets($serverId);
        if (!$server || empty($server['is_enabled'])) {
            throw new \RuntimeException('VPN server is unavailable for synchronization.');
        }

        try {
            $client = $this->client($server);
            $remoteInbounds = $client->listInbounds();
            $parsed = [];
            $receivedInboundIds = [];
            $mapper = new ThreeXuiResponseMapper();
            foreach ($remoteInbounds as $remoteInbound) {
                $mapper->clients($remoteInbound);
                $receivedInboundIds[(int)($remoteInbound['id'] ?? 0)] = true;
                $parsed[] = ($this->parser ?? new InboundParser())->parse($remoteInbound);
            }
            ($this->inbounds ?? new InboundRepository())->syncServer($serverId, $parsed);
            $repository->beginRemoteInventorySync($serverId);
            $localInbounds = $this->indexInbounds($repository->inboundsForServer($serverId));
            $remoteClients = $this->remoteClients($remoteInbounds, $localInbounds);
            $identities = $this->indexRemoteClients($remoteClients);
            $nodes = $repository->nodesForServer($serverId);
            $discovery = $client instanceof ThreeXuiClient ? $this->discoverCapabilities($client, $server) : [];
            $globalClients = $client instanceof ThreeXuiClient && $nodes !== [] && !empty($discovery['advertised']['client_export'])
                ? ($client->exportClientInventory() ?? [])
                : [];
            $remoteSync = new RemoteClientSyncService();
            $matchedRemote = [];
            $changedSubscriptions = [];
            $counts = [
                'servers' => 1,
                'inbounds' => count($remoteInbounds),
                'clients' => count($remoteClients),
                'matched' => 0,
                'changed' => 0,
                'missing' => 0,
                'deleted' => 0,
                'conflicts' => 0,
                'queued' => 0,
                'unmanaged' => 0,
                'errors' => 0,
            ];

            foreach ($nodes as $node) {
                $match = $this->match($node, $identities);
                if ($match['conflict']) {
                    $counts['conflicts']++;
                    $conflictType = $match['conflict'];
                    $repository->markInventoryUncertain((int)$node['id'], $operationId);
                    ($this->audit ?? new SyncAuditRepository())->conflict([
                        'conflict_type' => $conflictType,
                        'server_id' => $serverId,
                        'subscription_id' => (int)$node['subscription_id'],
                        'connection_id' => (int)$node['id'],
                        'local_value' => $this->maskedIdentity($node),
                        'remote_value' => $conflictType === 'ambiguous_match' ? 'multiple_candidates' : null,
                        'recommended_action' => 'manual_link',
                        'operation_id' => $operationId,
                    ]);
                    $this->log($node, $source, $operationId, 'sync_conflict', $started, $conflictType);
                    continue;
                }
                if (!is_array($match['remote'])) {
                    $counts['missing']++;
                    if (!empty($server['maintenance_mode'])
                        || (string)($node['sync_status'] ?? '') === 'replacement_pending') {
                        continue;
                    }

                    // A missing result is not proof of remote deletion. Keep the
                    // last confirmed configuration until identity can be verified.
                    if ($preserveMissing || $this->wasConfirmedRemote($node)) {
                        $repository->markInventoryUncertain((int)$node['id'], $operationId);
                        $this->log($node, $source, $operationId, 'inventory_unconfirmed', $started, 'client_missing');
                        continue;
                    }

                    if (!isset($receivedInboundIds[(int)$node['remote_inbound_id']])) {
                        continue;
                    }

                    $repository->markMissingRemote($node, $operationId);
                    if ($this->shouldRestore($node)) {
                        ($this->operations ?? new OperationQueueRepository())->enqueue(
                            'create_client',
                            $source,
                            $serverId,
                            (int)$node['subscription_id'],
                            (int)$node['id'],
                            [],
                            null
                        );
                        $counts['queued']++;
                    }
                    $this->log($node, $source, $operationId, 'missing_remote', $started, 'client_missing');
                    continue;
                }

                $remote = $match['remote'];
                if (isset($matchedRemote[(string)$remote['key']])) {
                    $counts['conflicts']++;
                    ($this->audit ?? new SyncAuditRepository())->conflict([
                        'conflict_type' => 'remote_already_bound',
                        'server_id' => $serverId,
                        'subscription_id' => (int)$node['subscription_id'],
                        'connection_id' => (int)$node['id'],
                        'local_value' => $this->maskedIdentity($node),
                        'remote_value' => 'already_matched',
                        'recommended_action' => 'resolve_subscription_overlap',
                        'operation_id' => $operationId,
                    ]);
                    $this->log($node, $source, $operationId, 'sync_conflict', $started, 'remote_already_bound');
                    continue;
                }
                $matchedRemote[(string)$remote['key']] = true;
                $counts['matched']++;
                if ((int)$remote['inbound']['id'] !== (int)$node['inbound_id']) {
                    if (!$repository->moveNodeInbound((int)$node['id'], (int)$remote['inbound']['id'])) {
                        $counts['conflicts']++;
                        ($this->audit ?? new SyncAuditRepository())->conflict([
                            'conflict_type' => 'inbound_move_conflict',
                            'server_id' => $serverId,
                            'subscription_id' => (int)$node['subscription_id'],
                            'connection_id' => (int)$node['id'],
                            'local_value' => 'inbound#' . (int)$node['inbound_id'],
                            'remote_value' => 'inbound#' . (int)$remote['inbound']['id'],
                            'recommended_action' => 'resolve_duplicate_target',
                            'operation_id' => $operationId,
                        ]);
                        continue;
                    }
                    $node['inbound_id'] = (int)$remote['inbound']['id'];
                }

                $identity = ($this->identities ?? new RemoteClientIdentityService())->forSubscription(
                    ['id' => (int)$node['subscription_id'], 'user_id' => (int)$node['user_id'],
                        'profile_id' => $node['profile_id'] ?? null,
                        'client_display_name' => $node['client_display_name'] ?? null,
                        'manual_customer_name' => $node['manual_customer_name'] ?? null],
                    [
                        'server_id' => $serverId,
                        'inbound_id' => (int)$node['inbound_id'],
                        'country_code' => (string)$server['country_code'],
                        'protocol' => (string)$node['protocol'],
                    ]
                );
                $credentials = new RemoteClientCredentialService();
                if ($credentials->usesPassword((string)$node['protocol'])) {
                    // Password protocols keep a non-secret logical UUID locally;
                    // the factual remote password is encrypted separately below.
                    $node['client_uuid'] = (string)$identity['client_uuid'];
                }
                // Existing remote names are durable identities. Connection-scoped
                // names apply to newly provisioned rows without renaming legacy
                // clients during an ordinary configuration poll.
                $expectedName = trim((string)($node['remote_client_name'] ?? ''));
                if ($expectedName === '') {
                    $expectedName = trim((string)($node['client_email'] ?? ''));
                }
                $expectedName = $expectedName !== ''
                    ? $expectedName
                    : (string)$identity['remote_client_name'];
                $remoteName = trim((string)($remote['client']['email'] ?? ''));
                if ($remoteName !== $expectedName) {
                    $repository->setExpectedRemoteName((int)$node['id'], $expectedName, (string)$server['country_code']);
                    $node['client_email'] = $expectedName;
                    $node['remote_client_name'] = $expectedName;
                    ($this->operations ?? new OperationQueueRepository())->enqueue(
                        'rename_client',
                        'three_x_ui',
                        $serverId,
                        (int)$node['subscription_id'],
                        (int)$node['id'],
                        [],
                        null
                    );
                    $counts['queued']++;
                }

                $policyClient = $remoteSync->resolveGlobalPolicy(
                    $client,
                    $remote['client'],
                    $globalClients[$remoteName] ?? null,
                    (int)$remote['raw_inbound']['id']
                );
                $snapshotClient = $policyClient;
                $snapshotClient['email'] = $expectedName;
                $snapshot = ($this->snapshots ?? new ConfigurationSnapshotService())->fromRemote(
                    $server,
                    $remote['raw_inbound'],
                    $snapshotClient,
                    $node
                );
                $validationError = ($this->snapshots ?? new ConfigurationSnapshotService())->validate($snapshot);
                if ($validationError !== null) {
                    $repository->markInvalidSnapshot((int)$node['id'], $validationError);
                    $counts['errors']++;
                    $this->log($node, $source, $operationId, 'invalid_snapshot', $started, $validationError);
                    continue;
                }
                $hash = ($this->snapshots ?? new ConfigurationSnapshotService())->hash($snapshot);
                $remoteCredential = $credentials->remoteCredential((string)$node['protocol'], $remote['client']);
                $stored = $repository->storeSnapshot(
                    $node,
                    $snapshot,
                    $hash,
                    $source,
                    $operationId,
                    $remoteCredential
                );
                $repository->upsertRemoteClient(
                    $serverId,
                    (int)$remote['inbound']['id'],
                    $remote['client'],
                    (string)$node['protocol'],
                    (string)$remote['hash'],
                    (int)$node['id']
                );
                if (!empty($stored['changed'])) {
                    $counts['changed']++;
                    $changedSubscriptions[(int)$node['subscription_id']] = true;
                }
                if ($this->remotePolicyMismatch($node, $policyClient, $expectedName)) {
                    ($this->operations ?? new OperationQueueRepository())->enqueue(
                        'update_client',
                        'reconciliation',
                        $serverId,
                        (int)$node['subscription_id'],
                        (int)$node['id'],
                        [],
                        null
                    );
                    $counts['queued']++;
                }
                $changedFields = ($this->snapshots ?? new ConfigurationSnapshotService())->changedFields(
                    (array)($stored['previous_snapshot'] ?? []),
                    $snapshot
                );
                $this->log(
                    $node,
                    $source,
                    $operationId,
                    !empty($stored['changed']) ? 'changed' : 'synced',
                    $started,
                    null,
                    $stored['previous_hash'] ?? null,
                    $hash,
                    $changedFields
                );
            }

            foreach ($remoteClients as $remote) {
                if (isset($matchedRemote[(string)$remote['key']])) {
                    continue;
                }
                $repository->upsertRemoteClient(
                    $serverId,
                    (int)$remote['inbound']['id'],
                    $remote['client'],
                    (string)($remote['inbound']['protocol'] ?? ''),
                    (string)$remote['hash'],
                    null
                );
                $counts['unmanaged']++;
            }

            foreach (array_keys($changedSubscriptions) as $subscriptionId) {
                ($this->revisions ?? new VpnSubscriptionRevisionService())->touchConfig((int)$subscriptionId);
            }
            $capabilities = (new ThreeXuiCapabilities())->detect($remoteInbounds, $discovery, $client instanceof NativeXrayClient);
            $repository->markServerSynced($serverId, $capabilities, count($remoteInbounds));

            return $counts;
        } catch (\Throwable $exception) {
            $safeError = $this->safeError($exception);
            $repository->markServerUnavailable($serverId, $safeError);
            ($this->audit ?? new SyncAuditRepository())->log([
                'operation_id' => $operationId,
                'operation_type' => 'sync_server',
                'source' => $source,
                'server_id' => $serverId,
                'status' => 'remote_unavailable',
                'error_code' => $this->errorCode($exception),
                'safe_error' => $safeError,
                'duration_ms' => (int)round((microtime(true) - $started) * 1000),
            ]);
            throw $exception;
        }
    }

    public function syncAll(int $afterServerId = 0, int $limit = 20, string $source = 'reconciliation'): array
    {
        $result = ['servers' => 0, 'changed' => 0, 'errors' => 0, 'last_server_id' => $afterServerId];
        foreach (($this->repository ?? new ConfigurationSyncRepository())->enabledServers($afterServerId, $limit) as $server) {
            $result['servers']++;
            $result['last_server_id'] = (int)$server['id'];
            try {
                $sync = $this->syncServer((int)$server['id'], $source);
                $result['changed'] += (int)($sync['changed'] ?? 0);
            } catch (\Throwable) {
                $result['errors']++;
            }
        }

        return $result;
    }

    public function syncAllPages(int $maximumServers = 1000, int $batchSize = 100, string $source = 'reconciliation'): array
    {
        $maximumServers = max(1, min(10000, $maximumServers));
        $batchSize = max(1, min(100, $batchSize));
        $aggregate = ['servers' => 0, 'changed' => 0, 'errors' => 0, 'last_server_id' => 0];
        do {
            $remaining = $maximumServers - $aggregate['servers'];
            if ($remaining <= 0) {
                break;
            }
            $pageLimit = min($batchSize, $remaining);
            $page = $this->syncAll($aggregate['last_server_id'], $pageLimit, $source);
            $aggregate['servers'] += (int)$page['servers'];
            $aggregate['changed'] += (int)$page['changed'];
            $aggregate['errors'] += (int)$page['errors'];
            $aggregate['last_server_id'] = (int)$page['last_server_id'];
        } while ((int)$page['servers'] === $pageLimit);

        $aggregate['processed'] = $aggregate['servers'];
        $aggregate['total'] = $aggregate['servers'];

        return $aggregate;
    }

    private function client(array $server): ThreeXuiClientInterface
    {
        if ($this->clientFactory !== null) {
            $client = ($this->clientFactory)($server);
            if (!$client instanceof ThreeXuiClientInterface) {
                throw new \RuntimeException('Invalid 3x-ui client factory result.');
            }

            return $client;
        }

        return ServerClientFactory::create(($this->secrets ?? new ServerSecretService())->clientConfig($server));
    }

    private function discoverCapabilities(ThreeXuiClient $client, array $server): array
    {
        $stored = json_decode((string)($server['capabilities_json'] ?? ''), true);
        $discovery = $stored['discovery'] ?? [];
        $signature = ServerConfigurationSignature::hash($server);
        if (($discovery['checked_at'] ?? 0) > time() - 86400
            && hash_equals($signature, (string)($discovery['configuration_signature'] ?? ''))) {
            return $discovery;
        }

        $versions = [];
        try {
            $status = $client->serverStatus();
            foreach (['panel_version' => $status['panelVersion'] ?? null, 'xray_version' => $status['xray']['version'] ?? null] as $name => $version) {
                if (is_string($version) && preg_match('/\A[a-zA-Z0-9.+_-]{1,80}\z/', $version) === 1) {
                    $versions[$name] = $version;
                }
            }
        } catch (ThreeXuiException) {
            // Versions are diagnostic metadata. Inventory remains usable.
        }

        return $client->discoverAdvertisedMethods() + $versions + [
            'checked_at' => time(),
            'configuration_signature' => $signature,
        ];
    }

    private function indexInbounds(array $inbounds): array
    {
        $indexed = [];
        foreach ($inbounds as $inbound) {
            $indexed[(string)$inbound['remote_inbound_id']] = $inbound;
        }

        return $indexed;
    }

    private function remoteClients(array $remoteInbounds, array $localInbounds): array
    {
        $mapper = new ThreeXuiResponseMapper();
        $snapshots = $this->snapshots ?? new ConfigurationSnapshotService();
        $items = [];
        foreach ($remoteInbounds as $remoteInbound) {
            $remoteInboundId = (string)($remoteInbound['id'] ?? '');
            $inbound = $localInbounds[$remoteInboundId] ?? null;
            if (!is_array($inbound)) {
                continue;
            }
            foreach ($mapper->clients($remoteInbound) as $position => $client) {
                $protocol = strtolower(trim((string)($inbound['protocol'] ?? $remoteInbound['protocol'] ?? '')));
                $credentials = new RemoteClientCredentialService();
                $usesPassword = $credentials->usesPassword($protocol);
                $credential = $credentials->remoteCredential($protocol, $client);
                $identity = [
                    'remote_client_id' => $usesPassword
                        ? ''
                        : trim((string)($client['remote_client_id'] ?? $client['id'] ?? $client['uuid'] ?? '')),
                    'uuid' => $credential,
                    'name' => trim((string)($client['email'] ?? '')),
                    'sub_id' => trim((string)($client['subId'] ?? $client['subid'] ?? '')),
                ];
                $hash = $snapshots->hash($client);
                $items[] = [
                    'key' => $remoteInboundId . ':' . $position . ':' . $hash,
                    'inbound' => $inbound,
                    'raw_inbound' => $remoteInbound,
                    'client' => $client,
                    'identity' => $identity,
                    'hash' => $hash,
                ];
            }
        }

        return $items;
    }

    private function indexRemoteClients(array $remoteClients): array
    {
        $index = ['credentials' => [], 'names' => []];
        foreach ($remoteClients as $position => $remote) {
            $identity = $remote['identity'];
            if ($identity['uuid'] !== '') {
                $index['credentials'][$identity['uuid']][$position] = $remote;
            }
            if ($identity['name'] !== '') {
                $index['names'][$identity['name']][$position] = $remote;
            }
        }

        return $index;
    }

    private function match(array $node, array $index): array
    {
        $localCredential = (new RemoteClientCredentialService())->credential($node);
        $requireCredential = $this->wasConfirmedRemote($node)
            || ($node['sync_status'] ?? '') === 'replacement_pending';
        $expectedName = trim((string)($node['remote_client_name'] ?? ''))
            ?: trim((string)($node['client_email'] ?? ''));
        $credentialMatches = $index['credentials'][$localCredential] ?? [];
        $nameMatches = $index['names'][$expectedName] ?? [];
        $candidates = $requireCredential ? $credentialMatches : $credentialMatches + $nameMatches;
        if ($candidates === []) {
            return [
                'remote' => null,
                'conflict' => $requireCredential && $nameMatches !== [] ? 'credential_mismatch' : null,
            ];
        }

        $best = null;
        $bestScore = 0;
        $ambiguous = false;
        $subIdMismatch = false;
        $subId = trim((string)($node['client_sub_id'] ?? ''));
        $remoteId = trim((string)($node['remote_client_id'] ?? ''));
        foreach ($candidates as $position => $remote) {
            $remoteSubId = $remote['identity']['sub_id'];
            if ($requireCredential && $subId !== '' && $remoteSubId !== '' && !hash_equals($subId, $remoteSubId)) {
                $subIdMismatch = true;
                continue;
            }
            $score = isset($credentialMatches[$position])
                ? (isset($nameMatches[$position]) ? 110 : 90)
                : 60;
            if ($remoteId !== '' && hash_equals($remoteId, $remote['identity']['remote_client_id'])) {
                $score += 10;
            }
            if ((int)$remote['inbound']['id'] === (int)$node['inbound_id']) {
                $score += 5;
            }
            if ($score > $bestScore) {
                $best = $remote;
                $bestScore = $score;
                $ambiguous = false;
            } elseif ($score === $bestScore) {
                $ambiguous = true;
            }
        }

        return [
            'remote' => $ambiguous ? null : $best,
            'conflict' => $ambiguous ? 'ambiguous_match' : ($best === null && $subIdMismatch ? 'client_sub_id_mismatch' : null),
        ];
    }

    private function remotePolicyMismatch(array $node, array $client, string $expectedName): bool
    {
        $expected = (new ClientPayloadFactory())->build([
            'status' => $node['subscription_status'], 'starts_at' => $node['starts_at'] ?? null,
            'expires_at' => $node['expires_at'] ?? null, 'device_limit' => $node['device_limit'] ?? 0,
            'ip_limit' => $node['ip_limit'] ?? 0, 'traffic_limit_bytes' => $node['subscription_traffic_limit_bytes'] ?? null,
            'traffic_used_bytes' => $node['subscription_traffic_used_bytes'] ?? 0,
        ], array_replace($node, ['client_email' => $expectedName]));
        return (new ClientVerifier())->changedFields($client, $expected) !== [];
    }

    private function wasConfirmedRemote(array $node): bool
    {
        return in_array((string)($node['status'] ?? ''), ['active', 'disabled'], true)
            || !empty($node['last_seen_remote_at'])
            || trim((string)($node['last_remote_hash'] ?? '')) !== ''
            || trim((string)($node['lkg_snapshot_hash'] ?? '')) !== '';
    }

    private function shouldRestore(array $node): bool
    {
        return in_array((string)$node['subscription_status'], [
            'active', 'provisioning', 'provisioning_failed', 'partial_sync', 'sync_error', 'suspended',
        ], true)
            && (strtotime((string)($node['starts_at'] ?? '')) ?: 0) <= time()
            && (empty($node['expires_at']) || (strtotime((string)$node['expires_at']) ?: 0) > time());
    }

    private function log(
        array $node,
        string $source,
        ?string $operationId,
        string $status,
        float $started,
        ?string $errorCode = null,
        ?string $previousHash = null,
        ?string $newHash = null,
        array $changedFields = []
    ): void {
        ($this->audit ?? new SyncAuditRepository())->log([
            'operation_id' => $operationId,
            'operation_type' => 'sync_client',
            'source' => $source,
            'server_id' => (int)$node['server_id'],
            'subscription_id' => (int)$node['subscription_id'],
            'user_id' => (int)$node['user_id'],
            'connection_id' => (int)$node['id'],
            'previous_hash' => $previousHash,
            'new_hash' => $newHash,
            'changed_fields' => $changedFields,
            'status' => $status,
            'error_code' => $errorCode,
            'duration_ms' => (int)round((microtime(true) - $started) * 1000),
        ]);
    }

    private function maskedIdentity(array $node): string
    {
        $value = trim((string)($node['remote_client_name'] ?? $node['client_email'] ?? ''));

        return $value !== '' ? mb_substr($value, 0, 8) . '…' : 'connection#' . (int)$node['id'];
    }

    private function safeError(\Throwable $exception): string
    {
        return $exception instanceof VpnManagerV2Exception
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
