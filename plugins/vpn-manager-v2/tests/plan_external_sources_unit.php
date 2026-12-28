<?php
// Real services/repositories/cipher, isolated in-memory SQL boundary. Never boots the CMS.
namespace Fireball\VpnManagerV2\Repositories {
    function db(): object { return $GLOBALS['planExternalDb']; }
}
namespace {
    define('CHAT_ENCRYPTION_KEY', 'isolated-vpn-plan-external-test-key-not-used-by-any-site');
    require dirname(__DIR__, 3) . '/app/Services/ChatCipher.php';
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Fireball\\VpnManagerV2\\';
        if (str_starts_with($class, $prefix)) require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    });
    class FireballPluginVpnManagerV2 {
        const SLUG = 'vpn-manager-v2';
        public static function t(string $key): string {
            static $lang; $lang ??= require dirname(__DIR__) . '/lang/ru.php'; return $lang[$key] ?? $key;
        }
    }
    function db(): object { return $GLOBALS['planExternalDb']; }
    function cache(): object { return $GLOBALS['planExternalCache']; }
    function get_user(): array { return ['id' => 1, 'role' => $GLOBALS['fixtureRole'] ?? 'creator']; }
    function abort(string $message, int $code): never { throw new \RuntimeException('HTTP ' . $code); }
    function htmlSC(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
    function base_href(string $path): string { return $path; }
    function get_csrf_field(): string { return '<input type="hidden" name="needCSRFToken" value="fixture">'; }
    $GLOBALS['planExternalCache'] = new class {
        public array $removed = [];
        private array $values = [];
        public function get(string $key): mixed { return $this->values[$key] ?? null; }
        public function set(string $key, mixed $value, int $ttl): void { $this->values[$key] = $value; }
        public function remove(string $key): void { $this->removed[] = $key; unset($this->values[$key]); }
    };
    $GLOBALS['planExternalDb'] = new class {
        public array $sources = [], $subscriptions = [], $parents = [], $events = [], $queries = [], $nodes = [];
        public array $plans = [1 => ['id' => 1], 2 => ['id' => 2], 3 => ['id' => 3]];
        public mixed $result = null;
        private int $insertId = 0, $affected = 0;
        private ?array $backup = null;
        public function beginTransaction(): void { if ($this->backup !== null) throw new \RuntimeException('Nested transaction'); $this->backup = $this->sources; }
        public function commit(): void { $this->backup = null; }
        public function rollBack(): void { $this->sources = $this->backup ?? []; $this->backup = null; }
        public function inTransaction(): bool { return $this->backup !== null; }
        public function rowCount(): int { return $this->affected; }
        public function getInsertId(): int { return $this->insertId; }
        public function getOne(): mixed { return $this->result; }
        public function get(): array { return is_array($this->result) ? $this->result : []; }
        public function getColumn(): mixed { return $this->result; }
        public function query(string $query, array $params = []): self {
            $sql = preg_replace('/\s+/', ' ', trim($query));
            $this->queries[] = [$sql, $params]; $this->affected = 0; $this->result = false;
            if (str_starts_with($sql, 'SELECT GET_LOCK') || str_starts_with($sql, 'SELECT RELEASE_LOCK')) { $this->result = 1; }
            elseif (str_contains($sql, 'FROM vpn_v2_plans WHERE')) { $this->result = $this->plans[(int)$params[0]] ?? false; }
            elseif (str_contains($sql, 'INSERT INTO vpn_v2_events')) { $this->events[] = $params; }
            elseif (str_starts_with($sql, 'UPDATE vpn_v2_subscriptions SET revision')) {
                $id = (int)$params[array_key_last($params)];
                if (isset($this->subscriptions[$id])) { $this->subscriptions[$id]['revision']++; $this->affected = 1; }
            } elseif (str_contains($sql, 'FROM vpn_v2_subscription_items')) {
                // Revision propagation, plus empty dependencies for builder tests.
                $this->result = str_contains($sql, ' AS id') ? array_map(static fn($id) => ['id' => $id], $this->parents[(int)$params[0]] ?? []) : [];
                if (str_contains($sql, 'LIMIT 1')) $this->result = false;
            } elseif (str_contains($sql, 'INNER JOIN vpn_v2_servers s ON s.id = n.server_id')) {
                $this->result = $this->nodes[(int)$params[0]] ?? [];
            } elseif (str_contains($sql, 'FROM vpn_v2_subscription_nodes')) { $this->result = []; }
            elseif (str_contains($sql, 'FROM vpn_v2_servers WHERE')) { $this->result = ['id' => (int)$params[0]]; }
            elseif (str_contains($sql, 'FROM plugin_settings')) { $this->result = []; }
            elseif (str_contains($sql, 'FROM vpn_v2_subscriptions') && !str_contains($sql, 'FROM vpn_v2_external_sources')) {
                if (str_contains($sql, 'WHERE subscription_token_hash = ?')) {
                    $this->result = array_values(array_filter($this->subscriptions,
                        static fn(array $row): bool => hash('sha256', $row['subscription_token']) === $params[0]));
                } elseif (str_contains($sql, 'WHERE plan_id = ?')) {
                    $this->result = array_values(array_filter($this->subscriptions, static fn($row) => $row['plan_id'] === (int)$params[0] && !in_array($row['status'], ['deleted', 'deleting'], true)));
                } else {
                    $row = $this->subscriptions[(int)$params[0]] ?? false;
                    if (str_starts_with($sql, 'SELECT plan_id')) $this->result = $row && !in_array($row['status'], ['deleted', 'deleting'], true) ? $row['plan_id'] : 0;
                    else $this->result = $row;
                }
            } elseif (str_starts_with($sql, 'INSERT INTO vpn_v2_external_sources')) {
                $owner = str_contains($sql, '(plan_id,') ? 'plan_id' : 'parent_subscription_id';
                $id = ++$this->insertId;
                $this->sources[$id] = ['id' => $id, 'plan_id' => null, 'parent_subscription_id' => null,
                    'preset_id' => null, 'balancer_group_id' => null, 'sync_retry_at' => null, 'sync_failures' => 0,
                    $owner => (int)$params[0], 'source_type' => $params[1], 'name' => $params[2],
                    'encrypted_source' => $params[3], 'source_hash' => $params[4], 'source_preview' => $params[5],
                    'encrypted_snapshot' => $params[6], 'snapshot_hash' => $params[7], 'config_count' => $params[8],
                    'is_enabled' => 1, 'sort_order' => $params[9], 'sync_status' => 'synced', 'last_sync_at' => $params[10],
                    'relation_key' => $params[11], 'created_by' => $params[12], 'created_at' => $params[13],
                    'updated_at' => $params[14], 'deleted_at' => null, 'last_error' => null, 'diagnostics_json' => $params[15]];
                $this->affected = 1;
            } elseif (str_starts_with($sql, 'SELECT') && str_contains($sql, 'FROM vpn_v2_external_sources')) {
                $rows = array_values($this->sources);
                if (preg_match('/WHERE (plan_id|parent_subscription_id) = \?/', $sql, $match)) {
                    $rows = array_values(array_filter($rows, static fn($row) => (int)($row[$match[1]] ?? 0) === (int)$params[0]));
                } elseif (preg_match('/WHERE id = \? AND (plan_id|parent_subscription_id) = \?/', $sql, $match)) {
                    $rows = array_values(array_filter($rows, static fn($row) => $row['id'] === (int)$params[0] && (int)($row[$match[1]] ?? 0) === (int)$params[1]));
                }
                if (str_contains($sql, 'deleted_at IS NULL')) $rows = array_values(array_filter($rows, static fn($row) => $row['deleted_at'] === null));
                if (str_contains($sql, 'relation_key = ?')) $rows = array_values(array_filter($rows, static fn($row) => $row['relation_key'] === $params[1]));
                if (str_contains($sql, 'is_enabled = 1')) $rows = array_values(array_filter($rows, static fn($row) => $row['is_enabled'] === 1));
                if (str_contains($sql, "source_type = 'subscription_url'")) $rows = array_values(array_filter($rows, static fn($row) => $row['source_type'] === 'subscription_url'));
                if (str_contains($sql, 'FROM vpn_v2_external_sources src')) {
                    $rows = array_values(array_filter($rows, static fn(array $row): bool => $row['id'] > (int)$params[0]));
                    $offset = 1;
                    if (str_contains($sql, 'src.updated_at <= CASE')) {
                        $offset = 4;
                        $rows = array_values(array_filter($rows, static fn(array $row): bool =>
                            $row['updated_at'] <= $params[2] && ($row['sync_retry_at'] === null || $row['sync_retry_at'] <= $params[1])));
                    }
                    if (preg_match('/src.parent_subscription_id IN [(]([?,]+)[)]/', $sql, $scope)) {
                        $ids = array_slice($params, $offset, substr_count($scope[1], '?'));
                        $plans = array_column(array_intersect_key($this->subscriptions, array_fill_keys($ids, true)), 'plan_id');
                        $rows = array_values(array_filter($rows, static fn(array $row): bool =>
                            in_array($row['parent_subscription_id'], $ids, true) || in_array($row['plan_id'], $plans, true)));
                    }
                    preg_match('/LIMIT (\d+)$/', $sql, $limit);
                    $this->result = array_slice($rows, 0, (int)($limit[1] ?? 100));
                    return $this;
                }
                if (str_contains($sql, 'encrypted_snapshot IS NOT NULL')) $rows = array_values(array_filter($rows, static fn($row) => !empty($row['encrypted_snapshot'])));
                usort($rows, static fn($left, $right) => [$left['sort_order'], $left['id']] <=> [$right['sort_order'], $right['id']]);
                if (str_contains($sql, 'MAX(sort_order)')) $this->result = $rows ? max(array_column($rows, 'sort_order')) + 10 : 10;
                elseif (str_contains($sql, 'SUM(config_count)')) $this->result = array_sum(array_column($rows, 'config_count'));
                elseif (str_contains($sql, 'LIMIT 1')) $this->result = $rows[0] ?? false;
                elseif (str_starts_with($sql, 'SELECT encrypted_snapshot')) $this->result = array_map(static fn($row) => ['encrypted_snapshot' => $row['encrypted_snapshot']], $rows);
                elseif (str_starts_with($sql, 'SELECT *')) $this->result = $rows;
                else $this->result = array_map(static fn($row) => array_diff_key($row, array_flip(['encrypted_source', 'encrypted_snapshot'])), $rows);
            } elseif (str_starts_with($sql, 'UPDATE vpn_v2_external_sources')) {
                if (str_contains($sql, 'SET encrypted_snapshot')) {
                    $id = (int)$params[6]; if (isset($this->sources[$id])) $this->sources[$id] = array_replace($this->sources[$id], ['encrypted_snapshot' => $params[0], 'snapshot_hash' => $params[1], 'config_count' => $params[2], 'sync_status' => 'synced', 'last_sync_at' => $params[3], 'last_error' => null, 'updated_at' => $params[4], 'diagnostics_json' => $params[5]]);
                } elseif (str_contains($sql, "SET sync_status = 'sync_error'")) {
                    $id = (int)$params[4]; if (isset($this->sources[$id])) $this->sources[$id] = array_replace($this->sources[$id], ['sync_status' => 'sync_error', 'last_error' => $params[0], 'updated_at' => $params[1]]);
                } else {
                    $owner = str_contains($sql, 'AND plan_id = ?') ? 'plan_id' : 'parent_subscription_id';
                    if (str_contains($sql, 'SET sort_order')) { $id = (int)$params[2]; $ownerId = (int)$params[3]; $changes = ['sort_order' => $params[0]]; }
                    elseif (str_contains($sql, 'SET is_enabled = ?')) { $id = (int)$params[3]; $ownerId = (int)$params[4]; $changes = ['is_enabled' => $params[0], 'sync_status' => $params[0] ? 'synced' : 'disabled']; }
                    else { $id = (int)$params[2]; $ownerId = (int)$params[3]; $changes = ['is_enabled' => 0, 'sync_status' => 'detached', 'relation_key' => null, 'deleted_at' => $params[0]]; }
                    if (isset($this->sources[$id]) && (int)($this->sources[$id][$owner] ?? 0) === $ownerId && $this->sources[$id]['deleted_at'] === null) {
                        $this->sources[$id] = array_replace($this->sources[$id], $changes); $this->affected = 1;
                    }
                }
            } else { throw new \RuntimeException('Unexpected SQL in isolated test: ' . $sql); }
            return $this;
        }
    };
    foreach ([14 => 1, 15 => 1, 16 => 1, 17 => 2, 30 => 3, 1 => 2] as $id => $planId) {
        db()->subscriptions[$id] = ['id' => $id, 'plan_id' => $planId, 'status' => $id === 16 ? 'deleted' : 'active', 'user_id' => 1,
            'subscription_token' => 'fixture-token-' . $id, 'revision' => 1, 'traffic_limit_bytes' => null,
            'starts_at' => date('Y-m-d H:i:s', time() - 3600), 'expires_at' => date('Y-m-d H:i:s', time() + 86400)];
    }
    if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'plan_external_sources_render.php') { return; }
    $checks = 0;
    $check = static function (bool $ok, string $message) use (&$checks): void { $checks++; if (!$ok) throw new \RuntimeException($message); };
    $expectError = static function (callable $action) use ($check): void {
        try { $action(); } catch (\InvalidArgumentException|\Fireball\VpnManagerV2\Exceptions\ValidationException) { $check(true, 'Rejected'); return; }
        throw new \RuntimeException('Expected rejection');
    };
    $uri = 'vless://00000000-0000-4000-8000-000000000017@vpn.example.test:443?encryption=none&security=tls&type=tcp#Shared';
    $startUrl = 'http://93.184.216.34/subscription';
    $finalUrl = 'https://1.1.1.1/subscription';
    $hops = [];
    $httpClient = new \Fireball\VpnManagerV2\Services\ExternalSubscriptionHttpClient(
        static function (string $url, array $resolve, int $remainingMs, int $limit) use (&$hops, $startUrl, $finalUrl, $uri) {
            $hops[] = [$url, $remainingMs, $limit];
            return match ($url) {
                $startUrl => ['status' => 301, 'redirect' => $finalUrl, 'body' => ''],
                $finalUrl => ['status' => 200, 'redirect' => '', 'body' => $uri],
                default => throw new RuntimeException('Unexpected subscription hop.'),
            };
        }
    );
    $check($httpClient->fetch($startUrl, 2, 1024) === $uri
        && array_column($hops, 0) === [$startUrl, $finalUrl]
        && $hops[1][1] <= $hops[0][1] && $hops[1][2] === 1024, 'Public redirects share the original timeout and body limits.');
    foreach (['https://localhost/subscription', 'http://1.1.1.1/subscription', 'https://93.184.216.34/subscription'] as $target) {
        $requests = 0;
        $blocked = new \Fireball\VpnManagerV2\Services\ExternalSubscriptionHttpClient(
            static function () use (&$requests, $target): array {
                $requests++;
                return ['status' => 302, 'redirect' => $target, 'body' => ''];
            }
        );
        $expectError(static fn() => $blocked->fetch('https://93.184.216.34/subscription', 2, 1024));
        $check($requests === 1, 'Local, downgraded and cyclic redirects stop before the next request.');
    }
    $httpFailure = new \Fireball\VpnManagerV2\Services\ExternalSubscriptionHttpClient(
        static fn(): array => ['status' => 403, 'redirect' => '', 'body' => 'untrusted response']
    );
    try {
        $httpFailure->fetch($finalUrl, 2, 1024);
        throw new RuntimeException('Non-success HTTP response was accepted.');
    } catch (\Fireball\VpnManagerV2\Exceptions\ValidationException $exception) {
        $check(str_contains($exception->getMessage(), '403') && !str_contains($exception->getMessage(), 'untrusted response'),
            'The error identifies the HTTP status without including the provider body.');
    }
    $personalUri = str_replace('000017', '000018', $uri);
    $fetches = 0; $lastFetched = null; $payload = base64_encode($uri); $failFetch = false;
    $fetcher = static function (string $url) use (&$fetches, &$payload, &$failFetch, &$lastFetched): string {
        $lastFetched = $url;
        $fetches++; if (db()->inTransaction()) throw new \RuntimeException('Network inside transaction');
        if ($failFetch) throw new \Fireball\VpnManagerV2\Exceptions\ValidationException('fixture fetch failure'); return $payload;
    };
    $planService = new \Fireball\VpnManagerV2\Services\ExternalVpnSourceService(forPlan: true, fetcher: $fetcher);
    $personalService = new \Fireball\VpnManagerV2\Services\ExternalVpnSourceService(fetcher: $fetcher);
    $shared = $planService->attachConnection(1, $uri, 'Shared connection', 1);
    $check(db()->sources[$shared]['plan_id'] === 1 && db()->sources[$shared]['parent_subscription_id'] === null, 'Plan source has exactly its plan owner');
    $check(db()->subscriptions[14]['revision'] === 2 && db()->subscriptions[15]['revision'] === 2, 'Plan source invalidates all subscribers');
    $check(db()->subscriptions[16]['revision'] === 1 && db()->subscriptions[17]['revision'] === 1, 'Other plan and deleted subscriber unaffected');
    $check(count(cache()->removed) === 12, 'Old and new public cache formats invalidated');
    $check(!str_contains(db()->sources[$shared]['encrypted_source'], $uri) && !str_contains(db()->sources[$shared]['encrypted_snapshot'], $uri), 'Encrypted credentials and snapshot at rest');
    $check(!str_contains(json_encode($planService->itemsForParent(1)), '00000000-0000-4000'), 'Admin list hides credentials');
    $check($personalService->urisForParent(14) === [$uri] && $personalService->urisForParent(15) === [$uri], 'Existing subscriptions inherit shared source');
    $check($personalService->urisForParent(17) === [], 'Other plan cannot inherit source');
    $check($personalService->itemsForParent(14) === [] && count($personalService->planItemsForParent(14)) === 1, 'Inherited and personal admin lists remain distinct');
    $personal = $personalService->attachConnection(14, $personalUri, 'Personal connection', 1);
    $check($personalService->urisForParent(14) === [$uri, $personalUri] && $personalService->urisForParent(15) === [$uri], 'Plan sources precede personal sources, which remain private to the subscription');
    $check($personalService->configCountForSubscriptions([14, 15, 14]) === 2, 'Shared plan counted once across subscriptions');
    $expectError(static fn() => $planService->attachConnection(1, $uri, 'Duplicate'));
    $check(!$planService->toggle(2, $shared, false) && !$personalService->toggle(1, $shared, false), 'Wrong plan and same-number subscription cannot toggle plan source');
    $check(!$planService->detach(2, $shared) && !$personalService->detach(1, $shared), 'Wrong scope cannot detach shared source');
    $expectError(static fn() => $personalService->sync(1, $shared));
    $expectError(static fn() => $planService->sync(2, $shared));
    $expectError(static fn() => $planService->attachConnection(999, $uri));
    $check($fetches === 0, 'Invalid ownership and direct URI never fetch a URL');
    $planService->toggle(1, $shared, false);
    $check($personalService->urisForParent(14) === [$personalUri] && $personalService->urisForParent(15) === [], 'Disable affects every subscriber, not personal source');
    $planService->toggle(1, $shared, true);
    $sourceUrl = 'https://subscriptions.example.test/private-token';
    $wrapped = 'https://translate.yandex.ru/translate?url=' . rawurlencode($sourceUrl) . '&lang=de-de';
    $remote = $planService->attachSubscription(1, $wrapped, 'External subscription', 1);
    $check($lastFetched === $sourceUrl, 'Translator links fetch the original subscription without using the translation proxy');
    $check($fetches === 1 && !str_contains(db()->sources[$remote]['source_preview'], 'private-token'), 'URL fetched through existing parser, token masked');
    $expectError(static fn() => $planService->reorder(1, [$remote, $personal]));
    $check($planService->reorder(1, [$remote, $shared]), 'Plan source order updated');
    $check(array_column($planService->itemsForParent(1), 'id') === [$remote, $shared], 'Stable plan order');
    $check(!$planService->reorder(1, [$remote, $shared]), 'Identical order is no-op');
    $expectError(static fn() => $planService->reorder(1, [$remote, $remote]));
    $payload = base64_encode(str_replace('000017', '000019', $uri));
    $planService->sync(1, $remote);
    $check(str_contains(implode('', $personalService->urisForParent(15)), '000019'), 'Refreshing plan URL updates all subscribers without copying sources');
    $revision = db()->subscriptions[15]['revision'];
    $fetchesBefore = $fetches;
    $result = $personalService->syncForSubscriptions([14, 15], 1);
    $check($result === ['synced' => 1, 'failed' => 0] && $fetches === $fetchesBefore + 1,
        'Manual subscription sync fetches a shared plan source once');
    $check(db()->subscriptions[15]['revision'] === $revision, 'An unchanged snapshot leaves the subscription revision unchanged');

    $failFetch = true; $saved = $personalService->urisForParent(15);
    $expectError(static fn() => $planService->sync(1, $remote));
    $check($personalService->urisForParent(15) === $saved && db()->sources[$remote]['sync_status'] === 'sync_error', 'Failed refresh retains last confirmed snapshot, never substitutes another source');
    $failFetch = false;
    db()->parents[14] = [30]; $parentRevision = db()->subscriptions[30]['revision'];
    $planService->toggle(1, $shared, false);
    $check(db()->subscriptions[30]['revision'] > $parentRevision, 'Inherited plan changes invalidate dependent parents too');
    db()->parents = []; $planService->toggle(1, $shared, true);
    db()->subscriptions[15]['plan_id'] = 2;
    $check($personalService->urisForParent(15) === [], 'Changing a subscription plan immediately stops inheritance from old plan');
    db()->subscriptions[15]['plan_id'] = 1;
    $builder = new \Fireball\VpnManagerV2\Services\VpnSubscriptionBuilder();
    $check(count($builder->build(db()->subscriptions[14])) === 3, 'Real public builder merges own and plan external configurations with technical deduplication');
    foreach (['expired', 'suspended', 'traffic_exceeded', 'deleted'] as $inactive) {
        $check($builder->build(array_replace(db()->subscriptions[14], ['status' => $inactive])) === [], 'Inactive subscription must not expose inherited configs');
    }
    $firstParty = str_replace('#Shared', '#First-party', $uri);
    $check($builder->mergeUris([$firstParty], [$uri]) === [$firstParty], 'First-party config wins technical duplicates');
    $planService->detach(1, $shared);
    $check(!in_array($uri, $personalService->urisForParent(15), true) && in_array($personalUri, $personalService->urisForParent(14), true), 'Detaching plan source affects all subscribers, preserves personal source');
    $readded = $planService->attachConnection(1, $uri, 'Re-added', 1);
    $check($readded !== $shared, 'Detached source can be safely re-added');
    $personalRemote = $personalService->attachSubscription(14, $sourceUrl, 'Personal URL', 1);
    $check($personalRemote !== $remote, 'Same URL allowed in separate scopes');
    $old = date('Y-m-d H:i:s', time() - 3600);
    $token = str_repeat('a', 64);
    db()->subscriptions[15]['subscription_token'] = $token;
    db()->sources[$remote]['updated_at'] = $old;
    db()->sources[$personalRemote]['updated_at'] = $old;
    $payload = str_replace('000017', '000021', $uri);
    $endpoint = new \Fireball\VpnManagerV2\Services\VpnSubscriptionEndpointService(externalSources: $personalService);
    $previousEtag = $endpoint->etag($token, db()->subscriptions[15]['revision'], 'plain');
    $before = $fetches;
    $response = $endpoint->respond($token, 'plain', $previousEtag);
    $check($response->status === 200 && str_contains($response->body, '000021') && $fetches === $before + 1,
        'Happ refresh updates its inherited source before answering an old ETag and skips unrelated sources');
    $before = $fetches;
    $response = $endpoint->respond($token, 'plain', $response->headers['ETag']);
    $check($response->status === 304 && $fetches === $before, 'Recently refreshed sources are not fetched again');
    db()->sources[$remote]['updated_at'] = $old;
    $failFetch = true;
    $response = $endpoint->respond($token, 'plain');
    $check($response->status === 200 && str_contains($response->body, '000021')
        && db()->sources[$remote]['sync_status'] === 'sync_error', 'A failed upstream refresh keeps serving the last confirmed list');
    $failFetch = false;

    db()->sources[$remote]['updated_at'] = $old;
    $before = $fetches; $batch = $personalService->syncAll(20);
    $check($batch['synced'] === 2 && $batch['failed'] === 0 && $fetches === $before + 2, 'Existing scheduler refreshes both plan and subscription URLs');
    $check(count(db()->sources) === 5, 'No credential copies per subscriber or per refresh');

    db()->subscriptions[15]['device_limit'] = 1;
    $node = [
        'node_id' => 1, 'server_id' => 1, 'server_name' => 'Online', 'client_sub_id' => 'online',
        'panel_url' => 'https://online.example.test', 'protocol' => 'vless', 'network' => 'tcp',
        'security' => 'none', 'port' => 443, 'stream_settings_json' => '{"network":"tcp","security":"none"}',
        'client_uuid' => '70cc48c5-b2f4-4fc7-a4dd-123456789abc',
    ];
    db()->nodes[15] = [$node, array_replace($node, [
        'node_id' => 2, 'server_id' => 2, 'client_sub_id' => 'offline', 'panel_url' => 'https://offline.example.test',
    ])];
    $client = new class {
        public array $statuses = ['online' => 200, 'offline' => 503];
        public function probeSubscriptionHwid(string $id, array $headers): int { return $this->statuses[$id]; }
    };
    $gateway = new \Fireball\VpnManagerV2\Services\SubscriptionHwidGatewayService(static fn() => $client);
    $endpoint = new \Fireball\VpnManagerV2\Services\VpnSubscriptionEndpointService(hwidGateway: $gateway, externalSources: $personalService);
    $headers = ['X-HWID' => 'fixture-device'];
    db()->sources[$remote]['updated_at'] = $old;
    $payload = str_replace('000017', '000022', $uri);
    $before = $fetches;
    $response = $endpoint->respond($token, 'base64', requestHeaders: $headers);
    $body = base64_decode($response->body);
    $check($response->status === 200 && $response->headers['X-Fireball-HWID-Gate'] === 'partial'
        && str_contains($body, 'online.example.test') && !str_contains($body, 'offline.example.test'),
        'Only verified managed servers are served when one panel is offline');
    $check(str_contains($body, '000022') && !str_contains($body, '000021') && $fetches === $before + 1
        && !isset($response->headers['ETag']), 'Live device confirmation preserves and refreshes inherited sources without caching a partial list');

    $client->statuses['online'] = 503;
    $response = $endpoint->respond($token, 'plain', requestHeaders: $headers);
    $check($response->status === 200 && str_contains($response->body, 'online.example.test')
        && !str_contains($response->body, '000022'), 'A cache-only partial response remains limited to confirmed managed servers');
    $response = $endpoint->respond($token, 'plain', requestHeaders: ['X-HWID' => 'unknown-device']);
    $check($response->status === 503 && $response->body === '', 'An unconfirmed device cannot retrieve inherited configurations during a panel outage');
    $client->statuses = ['online' => 200, 'offline' => 404];
    $response = $endpoint->respond($token, 'plain', requestHeaders: $headers);
    $check($response->status === 404 && $response->body === '', 'An explicit panel denial cannot be bypassed by an inherited source');

    $realityUri = str_replace('security=tls', 'security=reality', $uri);
    $publicKey = rtrim(strtr(base64_encode(str_repeat('B', 32)), '+/', '-_'), '=');
    $realityUri = str_replace('#Shared', '&sni=cover.example.test&pbk=' . $publicKey . '&sid=01#Reality', $realityUri);
    $payload = $realityUri;
    $xraySource = $planService->attachSubscription(1, 'https://subscriptions.example.test/xray', 'Xray source', 1);
    db()->subscriptions[15]['device_limit'] = 0;
    cache()->set('vpn-v2:settings:v1', ['xray_auto' => ['enabled' => true]], 300);
    $xray = $endpoint->respond($token, 'xray');
    $check($xray->configCount === 1 && str_contains($xray->body, $publicKey), 'Xray uses the inherited external snapshot.');
    $ordinary = base64_decode($endpoint->respond($token)->body);
    $check(str_contains($ordinary, $uri) && str_contains($ordinary, $realityUri),
        'The normal subscription preserves compatible and incompatible external links in native URI format.');
    $payload = str_replace('vpn.example.test', 'changed.example.test', $realityUri);
    $planService->sync(1, $xraySource);
    $check(str_contains($endpoint->respond($token, 'xray')->body, 'changed.example.test'), 'Xray uses the latest external snapshot.');
    cache()->set('vpn-v2:settings:v1', ['xray_auto' => ['enabled' => true, 'include_external' => false]], 300);
    $check($endpoint->respond($token, 'xray')->configCount === 0, 'Xray respects the external source switch.');
    $check(str_contains($endpoint->respond($token, 'plain')->body, 'changed.example.test'),
        'Disabling external connections in Xray must leave the latest external source available on the ordinary link.');
    foreach (db()->events as $event) {
        $check(!str_contains((string)$event[6], 'private-token') && !str_contains((string)$event[6], 'vless://'), 'Audit event contains no credentials');
        if (str_starts_with($event[0], 'plan.')) $check($event[1] === null && json_decode($event[6], true)['plan_id'] === 1, 'Plan audit event must not point to same-number subscription');
    }
    $router = new class {
        public array $routes = [];
        public function get(string $path, mixed $handler): self { $this->routes[] = ['method' => 'GET', 'path' => $path]; return $this; }
        public function post(string $path, mixed $handler): self { $this->routes[] = ['method' => 'POST', 'path' => $path]; return $this; }
        public function middleware(array $middleware): self { $this->routes[array_key_last($this->routes)]['middleware'] = $middleware; return $this; }
    };
    require dirname(__DIR__) . '/routes/admin.php';
    $routes = array_values(array_filter($router->routes, static fn($route) => str_contains($route['path'], '/plans/') && str_contains($route['path'], '/external/')));
    $check(count($routes) === 7, 'All plan external actions registered');
    foreach ($routes as $route) $check($route['method'] === 'POST' && $route['middleware'] === ['auth', 'admin'], 'Mutations remain admin/auth protected POSTs');
    $GLOBALS['fixtureRole'] = 'user';
    foreach (['attachExternalSubscription', 'attachExternalConnection', 'syncExternalSource', 'toggleExternalSource', 'detachExternalSource', 'updateExternalSourceOrder', 'checkExternalSourceAutoSelect'] as $method) {
        try { (new \Fireball\VpnManagerV2\Controllers\Admin\PlanController())->$method(); throw new \LogicException('Access granted'); }
        catch (\RuntimeException $error) { $check($error->getMessage() === 'HTTP 403', 'Unauthorized plan action blocked before side effects'); }
    }
    $sql = file_get_contents(dirname(__DIR__) . '/migrations/017_add_plan_external_sources.sql');
    $check(str_contains($sql, 'MODIFY parent_subscription_id BIGINT UNSIGNED NULL') && str_contains($sql, '(plan_id, relation_key)') && !preg_match('/\b(DROP|DELETE|TRUNCATE)\b/i', $sql), 'Migration preserves subscription sources and adds scoped uniqueness');
    foreach (['ru', 'en', 'de', 'zh-cn'] as $language) {
        $lang = require dirname(__DIR__) . '/lang/' . $language . '.php';
        foreach (['title', 'help', 'save_first', 'create_help', 'inherited_title', 'inherited_help'] as $key) $check(!empty($lang['vpn_manager_v2_plan_external_' . $key]), 'Missing translation');
    }
    echo "PASS plan external sources: $checks checks; actual cipher, CRUD scopes, inheritance, revisions/cache/parents, builder access guard/deduplication, scheduler, ownership and routes; no live database or HTTP\n";
}
