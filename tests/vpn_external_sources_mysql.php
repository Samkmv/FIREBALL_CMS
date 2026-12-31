<?php

declare(strict_types=1);

use App\Services\SqlFileRunner;
use Fireball\VpnManagerV2\Repositories\ExternalSourceRepository;
use Fireball\VpnManagerV2\Services\ExternalVpnSourceService;
use Fireball\VpnManagerV2\Support\SecretCipher;

$scratch = realpath($argv[1] ?? '');
if (!$scratch || !str_starts_with($scratch, __DIR__ . '/.tmp/vpn-external-check-')
    || !is_file($scratch . '/db.pid') || @filetype($scratch . '/db.sock') !== 'socket') {
    throw new RuntimeException('An isolated test MySQL socket in tests/.tmp is required.');
}
if (realpath(sys_get_temp_dir()) !== realpath($scratch . '/tmp')) {
    throw new RuntimeException('Run with -d sys_temp_dir=tests/.tmp/<fixture>/tmp.');
}

$project = dirname(__DIR__);
$configFixture = $scratch . '/site-' . bin2hex(random_bytes(6));
mkdir($configFixture . '/config', 0700, true);
mkdir($configFixture . '/storage', 0700);
touch($configFixture . '/storage/installed.lock');
copy($project . '/config/config.php', $configFixture . '/config/config.php');
$fixtureLocalPath = $configFixture . '/config/config.local.php';
file_put_contents($fixtureLocalPath, '<?php return ["CHAT_ENCRYPTION_KEY" => "change-this-chat-key-in-production", "SITE_NAME" => "VPN fixture"];');
require $configFixture . '/config/config.php';
$generated = require $fixtureLocalPath;
if (!preg_match('/^[a-f0-9]{64}$/D', CHAT_ENCRYPTION_KEY)
    || $generated['CHAT_ENCRYPTION_KEY'] !== CHAT_ENCRYPTION_KEY || $generated['SITE_NAME'] !== 'VPN fixture') {
    throw new RuntimeException('Legacy installations must get a private key and keep their settings.');
}
require $configFixture . '/config/config.php';
if ((require $fixtureLocalPath) !== $generated) {
    throw new RuntimeException('An existing private key must stay stable.');
}

require $project . '/vendor/autoload.php';
require $project . '/plugins/vpn-manager-v2/Plugin.php';

function db(): FBL\Database { return $GLOBALS['database']; }
function return_translation(string $key): string { return $key; }
function log_error_details(string $message, array $context = [], ?Throwable $error = null): void {}
function cache(): object
{
    static $cache;
    return $cache ??= new class {
        private array $values = [];
        public function remove(string $key): void { unset($this->values[$key]); }
        public function get(string $key): mixed { return $this->values[$key] ?? null; }
        public function set(string $key, mixed $value, int $ttl): void { $this->values[$key] = $value; }
    };
}

$pdo = new PDO('mysql:unix_socket=' . $scratch . '/db.sock;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$fixture = 'vpn_external_' . bin2hex(random_bytes(6));
$pdo->exec('CREATE DATABASE ' . $fixture);
try {
    $pdo->exec('USE ' . $fixture);
    $database = new FBL\Database($pdo);
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED PRIMARY KEY, name TEXT, login TEXT, email TEXT) ENGINE=InnoDB');
    $pdo->exec('INSERT INTO users (id) VALUES (1)');
    $migrations = $project . '/plugins/vpn-manager-v2/migrations/';
    $pdo->exec('CREATE TABLE plugin_migrations (id INT AUTO_INCREMENT PRIMARY KEY, plugin_slug VARCHAR(191),
        migration VARCHAR(255), executed_at DATETIME, UNIQUE (plugin_slug, migration)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE plugins (slug VARCHAR(191) PRIMARY KEY, version VARCHAR(30), updated_at DATETIME) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE plugin_settings (plugin_slug VARCHAR(191), setting_key VARCHAR(100),
        setting_value LONGTEXT, updated_at DATETIME, PRIMARY KEY (plugin_slug, setting_key)) ENGINE=InnoDB');
    $pdo->exec("INSERT INTO plugins VALUES ('vpn-manager-v2', '4.0.0-dev.11', NOW())");
    $pending = \Fireball\VpnManagerV2\Services\VpnV2SchemaUpgradeService::ADDITIVE_MIGRATIONS;
    foreach (glob($migrations . '*.sql') as $file) {
        if (in_array(basename($file), $pending, true)) {
            continue;
        }
        (new SqlFileRunner())->executeDatabase((string)file_get_contents($file));
        db()->query('INSERT INTO plugin_migrations (plugin_slug, migration, executed_at) VALUES (?, ?, NOW())',
            ['vpn-manager-v2', basename($file)]);
    }

    $pdo->exec("INSERT INTO vpn_v2_server_presets (id, name, created_at, updated_at) VALUES (9, 'Fixture', NOW(), NOW())");
    $pdo->exec("INSERT INTO vpn_v2_plans (id, name, server_preset_id, created_at, updated_at) VALUES (9, 'Fixture', 9, NOW(), NOW())");
    $pdo->exec("INSERT INTO vpn_v2_subscriptions
        (id, user_id, plan_id, status, starts_at, subscription_token, created_by, created_at, updated_at)
        VALUES (12, 1, 9, 'active', NOW(), 'fixture-token', 1, NOW(), NOW())");

    $pdo->exec("INSERT INTO vpn_v2_servers
        (id, name, code, panel_url, is_enabled, created_at, updated_at)
        VALUES (50, 'Legacy fixture', 'fixture-legacy', 'https://panel.example.test', 0, NOW(), NOW())");
    $pdo->exec("INSERT INTO vpn_v2_inbounds
        (id, server_id, remote_inbound_id, name, protocol, port, network, security,
         settings_json, stream_settings_json, created_at, updated_at)
        VALUES (50, 50, '193', 'Legacy inbound', 'vless', 8443, 'tcp', 'reality', '{}', '{}', NOW(), NOW())");
    $pdo->exec("INSERT INTO vpn_v2_plans (id, name, created_at, updated_at) VALUES (50, 'Legacy plan', NOW(), NOW())");
    $pdo->exec("INSERT INTO vpn_v2_subscriptions
        (id, user_id, plan_id, status, starts_at, expires_at, traffic_limit_bytes, device_limit, subscription_token,
         created_by, created_at, updated_at)
        VALUES (50, 1, 50, 'active', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), 19000, 3,
         'synthetic-legacy-token', 1, NOW(), NOW())");
    db()->query("INSERT INTO vpn_v2_subscription_nodes
        (id, subscription_id, server_id, inbound_id, remote_client_id, client_uuid, encrypted_client_credential,
         client_email, client_sub_id, protocol, network, security, flow, status,
         traffic_used_bytes, created_at, updated_at)
        VALUES (50, 50, 50, 50, 'remote-fixture', '00000000-0000-4000-8000-000000000050', ?,
         'legacy@example.test', 'synthetic-subid', 'vless', 'tcp', 'reality', 'xtls-rprx-vision', 'active', 250,
         NOW(), NOW())", [SecretCipher::encrypt('synthetic-credential')]);
    $legacy = static fn(): array => array_map(static fn(string $table): array =>
        db()->query("SELECT * FROM vpn_v2_{$table} WHERE id = 50")->getOne(),
        ['subscriptions', 'subscription_nodes', 'inbounds', 'servers', 'plans']);
    $legacySnapshot = $legacy();

    $check = static function (bool $valid, string $message): void {
        if (!$valid) {
            throw new RuntimeException($message);
        }
    };
    $upgrade = new \Fireball\VpnManagerV2\Services\VpnV2SchemaUpgradeService();
    $check((int)db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'vpn_v2_external_sources' AND COLUMN_NAME = 'preset_id'")->getColumn() === 0,
        'Fixture starts with the reported missing preset_id.');
    $apply = static fn() => \App\Services\SchemaMigration::run($upgrade->applyAdditiveMigrations(...));
    try {
        db()->query("DELETE FROM plugin_migrations WHERE migration = '026_add_panel_backup_schedules.sql'");
        $apply();
        throw new LogicException('A historical migration should require the normal update path.');
    } catch (\Fireball\VpnManagerV2\Exceptions\ValidationException) {
        db()->query("INSERT INTO plugin_migrations (plugin_slug, migration, executed_at)
            VALUES ('vpn-manager-v2', '026_add_panel_backup_schedules.sql', NOW())");
    }
    $apply();
    $apply();
    $check($legacy() === $legacySnapshot, 'Additive migrations preserve legacy credentials, tokens, inbounds, limits and traffic.');
    $row = db()->query('SELECT subscription_token, plan_id, revision FROM vpn_v2_subscriptions WHERE id = 12')->getOne();
    $check((int)db()->query('SELECT COUNT(*) FROM plugin_migrations')->getColumn() === count(glob($migrations . '*.sql'))
        && $row['subscription_token'] === 'fixture-token' && (int)$row['plan_id'] === 9 && (int)$row['revision'] === 1,
        'Applying pending migrations twice preserves client tokens, plans and revisions.');
    $revision = static fn(): int => (int)db()->query('SELECT revision FROM vpn_v2_subscriptions WHERE id = 12')->getColumn();
    $uri = 'vless://11111111-2222-4333-8444-555555555555@example.test:443?security=tls&type=tcp#Paris • France';
    $url = 'https://example.test/fixture';
    $payload = static fn(string $url): string => base64_encode($uri);
    $sources = [
        [new ExternalVpnSourceService(forPlan: true, fetcher: $payload), new ExternalSourceRepository(forPlan: true)],
        [new ExternalVpnSourceService(forPreset: true, fetcher: $payload), new ExternalSourceRepository(forPreset: true)],
    ];
    foreach ($sources as [$service, $repository]) {
        $connection = $service->attachConnection(9, $uri, 'Original connection', 1);
        $subscription = $service->attachSubscription(9, $url, null, 1);
        $check($service->urisForParent(9) === [$uri, $uri]
            && $repository->source($repository->find(9, $connection)) === $uri
            && $repository->source($repository->find(9, $subscription)) === $url,
            'Adding a connection and a subscription must persist usable, encrypted contents.');

        db()->query("UPDATE vpn_v2_external_sources SET encrypted_source = '', encrypted_snapshot = '' WHERE id = ?", [$connection]);
        $beforeRepair = $revision();
        $check($service->attachConnection(9, $uri, null, 1) === $connection, 'Re-adding the same connection repairs the original record.');
        $items = $service->itemsForParent(9);
        $check(array_map('intval', array_column($items, 'id')) === [$connection, $subscription]
            && $items[0]['name'] === 'Original connection'
            && $service->urisForParent(9) === [$uri, $uri] && $revision() > $beforeRepair,
            'Repair retains the name and order, restores the configuration and invalidates subscriber caches.');

        db()->query("UPDATE vpn_v2_external_sources SET encrypted_snapshot = '' WHERE id = ?", [$subscription]);
        $beforeRefresh = $revision();
        $check($service->sync(9, $subscription, 1) === 1 && $revision() > $beforeRefresh
            && $service->urisForParent(9) === [$uri, $uri],
            'Refreshing an empty snapshot publishes it even if the historical plaintext hash is identical.');

        db()->query("UPDATE vpn_v2_external_sources SET encrypted_snapshot = '', is_enabled = 0, sync_status = 'disabled'
            WHERE id = ?", [$subscription]);
        $check($service->attachSubscription(9, $url, null, 1) === $subscription
            && $repository->find(9, $subscription)['sync_status'] === 'disabled'
            && $service->urisForParent(9) === [$uri], 'Repairing a disabled source must not publish it.');
        try {
            $service->attachConnection(9, $uri, null, 1);
            throw new RuntimeException('The existing healthy source should be recognized as a duplicate.');
        } catch (InvalidArgumentException $exception) {
            $check($exception->getMessage() === 'external_source_duplicate', 'Unexpected duplicate result.');
        }

        $extraLinks = [];
        for ($index = 1; $index <= 4; $index++) {
            $extraLinks[] = str_replace('555555555555', sprintf('%012d', $index), $uri);
        }
        $beforeImport = $revision();
        $check($service->attachConnections(9, implode("\n", [$uri, ...$extraLinks]), 'Same name', 1)
            === ['saved' => 4, 'duplicates' => 1], 'A mixed batch must append only the new links.');
        $afterImportIds = array_map('intval', array_column($service->itemsForParent(9), 'id'));
        $check(count($afterImportIds) === 6 && array_slice($afterImportIds, 0, 2) === [$connection, $subscription]
            && $service->urisForParent(9) === [$uri, ...$extraLinks] && $revision() === $beforeImport + 1,
            'Existing rows remain in place and the complete batch publishes one new revision.');
    }
    $check(!SecretCipher::shouldReplace('xxxxxx') && !SecretCipher::shouldReplace('prefix••••suffix'),
        'The server settings form still recognizes masked credentials.');

    $token = str_repeat('a', 64);
    db()->query('UPDATE vpn_v2_subscriptions SET subscription_token = ?, subscription_token_hash = ?, device_limit = 0 WHERE id = 12',
        [$token, hash('sha256', $token)]);
    $pubkey = rtrim(strtr(base64_encode(str_repeat('b', 32)), '+/', '-_'), '=');
    $node = str_replace('example.test:443?security=tls&type=tcp',
        '192.0.2.15:443?security=reality&type=tcp&sni=cover.example.test&pbk=' . $pubkey, $uri);
    $actualBody = base64_encode($node);
    $presetExternal = new ExternalVpnSourceService(forPreset: true, fetcher: static function () use (&$actualBody): string {
        if ($actualBody === '') {
            throw new RuntimeException('fixture secret that must not be stored');
        }
        return $actualBody;
    });
    $inherited = $presetExternal->attachSubscription(9, 'https://other.example.test/fixture', null, 1);
    $direct = $presetExternal->attachConnection(9, str_replace(':443?', ':8443?', $node));
    db()->query('UPDATE vpn_v2_external_sources SET encrypted_snapshot = ? WHERE id = ?', ['corrupt', $direct]);
    $groups = new \Fireball\VpnManagerV2\Services\BalancerGroupService();
    $groupSettings = ['is_enabled' => '1', 'plans' => [9], 'members' => 'source:' . $inherited];
    $groupA = $groups->change(0, 'save', ['name' => 'Group A'] + $groupSettings);
    $groupB = $groups->change(0, 'save', ['name' => 'Group B'] + $groupSettings);
    $groupPrivateBody = base64_encode(str_replace('192.0.2.15', '192.0.2.31', $node));
    $groupSources = new ExternalVpnSourceService(fetcher: static function () use (&$groupPrivateBody): string {
        return $groupPrivateBody;
    }, forBalancer: true);
    $privateUrl = $groupSources->attachSubscription($groupA, 'https://group.example.test/example-only', 'Group URL');
    $privateNode = $groupSources->attachConnection($groupA, str_replace('192.0.2.15', '192.0.2.32', $node), 'Group Node');
    $groupRecords = new \Fireball\VpnManagerV2\Repositories\BalancerGroupRepository();
    $groupConfig = $groups::unpack($groupRecords->find($groupA));
    $check(array_column($groupConfig['members'], 'id') === [$inherited, $privateUrl, $privateNode],
        'Each new source joins its owner group at the end of the ordered members.');
    $groups->change($groupB, 'save', array_replace($groupSettings, [
        'name' => 'Group B', 'members' => 'source:' . $inherited . "\ngroup_source:" . $privateUrl,
    ]));
    $apply();
    $vpnSettings = ['xray_auto' => ['enabled' => true, 'groups_enabled' => true]];
    cache()->set('vpn-v2:settings:v1', $vpnSettings, 300);
    $endpoint = new \Fireball\VpnManagerV2\Services\VpnSubscriptionEndpointService();
    $export = static fn() => $endpoint->respond($token, 'xray', refreshExternal: false);
    $reply = $export();
    $profiles = json_decode($reply->body, true, 64, JSON_THROW_ON_ERROR);
    $check($reply->status === 200 && count($profiles) === 3 && $reply->configCount === 1
        && $profiles[1]['remarks'] === 'Group A' && $profiles[2]['remarks'] === 'Group B'
        && str_contains($reply->body, '192.0.2.15'),
        'The actual endpoint exports the inherited external source and both groups despite a damaged sibling snapshot. '
            . json_encode(['status' => $reply->status, 'profiles' => array_column($profiles, 'remarks'), 'config_count' => $reply->configCount]));
    $contains = static fn(array $profile, string $address): bool => str_contains(json_encode($profile, JSON_THROW_ON_ERROR), $address);
    foreach (['192.0.2.31', '192.0.2.32'] as $address) {
        $check($contains($profiles[1], $address) && !$contains($profiles[0], $address) && !$contains($profiles[2], $address),
            'A group-only source stays in its own profile, even if another group names its ID.');
        $check(!str_contains($endpoint->respond($token, 'plain', refreshExternal: false)->body, $address)
            && !str_contains(base64_decode($endpoint->respond($token, 'base64', refreshExternal: false)->body), $address),
            'A group-only source is excluded from plain and Base64 subscriptions.');
    }
    db()->query('UPDATE vpn_v2_subscriptions SET device_limit = 1 WHERE id = 12');
    $check($export()->status === 404 && $export()->body === '', 'An HWID-required subscription without HWID exposes no group data.');
    db()->query('UPDATE vpn_v2_subscriptions SET device_limit = 0 WHERE id = 12');
    $groupPrivateBody = base64_encode(str_replace('192.0.2.15', '192.0.2.33', $node));
    db()->query("UPDATE vpn_v2_external_sources SET updated_at = '2000-01-01' WHERE id = ?", [$privateUrl]);
    $dispatch = new ExternalVpnSourceService(fetcher: static fn(): string => $groupPrivateBody);
    $check($dispatch->syncAll()['synced'] === 1 && str_contains($export()->body, '192.0.2.33')
        && !str_contains($export()->body, '192.0.2.31'), 'Scheduled refresh publishes changes only through the group source scope.');
    $groups->change($groupA, 'save', array_replace($groupSettings, [
        'name' => 'Group A', 'members' => "source:$inherited\ngroup_source:$privateUrl\ngroup_source:$privateNode",
        'fallback' => 'specified', 'fallback_member' => 'group_source:' . $privateNode,
    ]));
    $groupRepository = new ExternalSourceRepository(forBalancer: true);
    $lastGood = $groupRepository->find($groupA, $privateUrl);
    $revisionFor = static fn(int $id): int => (int)db()->query(
        'SELECT revision FROM vpn_v2_subscriptions WHERE id = ?', [$id]
    )->getColumn();
    $groupRevision = $revisionFor(12);
    db()->query('UPDATE vpn_v2_external_sources SET updated_at = ? WHERE id = ?', ['2000-01-01', $privateUrl]);
    $check($dispatch->syncAll(2, [12])['synced'] === 0 && $dispatch->syncAll(2, [12], [999])['synced'] === 0,
        'Legacy and unrelated plan requests do not refresh a private group.');
    $check($dispatch->syncAll(2, [12], [9])['synced'] === 1 && $revisionFor(12) === $groupRevision,
        'The assigned plan refreshes its private source and identical contents keep the revision.');
    $inlineTarget = str_replace('192.0.2.15', '192.0.2.39', $node);
    $inlineService = new ExternalVpnSourceService(fetcher: static fn(): string => $inlineTarget);
    $inlineEndpoint = new \Fireball\VpnManagerV2\Services\VpnSubscriptionEndpointService(externalSources: $inlineService);
    db()->query('UPDATE vpn_v2_external_sources SET updated_at = ? WHERE id = ?', ['2000-01-01', $privateUrl]);
    $check(!str_contains($inlineEndpoint->respond($token, 'plain')->body, '192.0.2.39')
        && $groupRepository->find($groupA, $privateUrl)['snapshot_hash'] === $lastGood['snapshot_hash'],
        'Plain refresh does not access private group sources.');
    $inlineProfiles = json_decode($inlineEndpoint->respond($token, 'xray')->body, true);
    $check($contains($inlineProfiles[1], '192.0.2.39') && !$contains($inlineProfiles[0], '192.0.2.39')
        && !$contains($inlineProfiles[2], '192.0.2.39'), 'A real Xray request refreshes only the authorized group.');
    $groupSources->sync($groupA, $privateUrl);
    $groupRevision = $revisionFor(12);
    $groupPrivateBody = '';
    db()->query('UPDATE vpn_v2_external_sources SET updated_at = ? WHERE id = ?', ['2000-01-01', $privateUrl]);
    $failing = new ExternalVpnSourceService(fetcher: static fn(): string => '');
    $check($failing->syncAll(2, [12], [9])['failed'] === 1 && $failing->syncAll(2, [12], [9])['processed'] === 0
        && $groupRepository->find($groupA, $privateUrl)['snapshot_hash'] === $lastGood['snapshot_hash']
        && $revisionFor(12) === $groupRevision && str_contains($export()->body, '192.0.2.33'),
        'Failed refresh leaves the previous group available and schedules a bounded retry.');

    $groupPrivateBody = str_replace('192.0.2.15', '192.0.2.35', $node);
    $candidate = $groupSources->previewGroupEdit($groupA, $privateUrl, 'Updated source', 'https://updated.example.test/synthetic');
    $check($candidate['changes'] === ['added' => 1, 'removed' => 1, 'changed' => 0]
        && !str_contains(json_encode($candidate['changes']), '192.0.2.35')
        && $groupRepository->find($groupA, $privateUrl)['name'] === 'Group URL', 'Preview returns a credential-free diff without writes.');
    $groupBeforeEdit = $groupRecords->find($groupA);
    $groupSources->applyGroupEdit($groupA, $privateUrl, $candidate);
    $updated = $groupRepository->find($groupA, $privateUrl);
    $check($updated['name'] === 'Updated source' && $updated['sort_order'] === $lastGood['sort_order']
        && $groupRecords->find($groupA) === $groupBeforeEdit && str_contains($export()->body, '192.0.2.35'),
        'Replacement retains membership, order, options and identity.');
    try {
        $groupSources->applyGroupEdit($groupA, $privateUrl, $candidate);
        throw new LogicException('A stale preview must not overwrite the source.');
    } catch (\Fireball\VpnManagerV2\Exceptions\ValidationException) {
        $check($groupRepository->find($groupA, $privateUrl)['snapshot_hash'] === $updated['snapshot_hash'],
            'A stale replacement keeps the newer configuration.');
    }
    $second = new PDO('mysql:unix_socket=' . $scratch . '/db.sock;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $second->exec('USE ' . $fixture);
    $second->query("SELECT GET_LOCK('vpn_v2:external_source:" . $privateUrl . "', 0)")->fetchColumn();
    try {
        $groupSources->sync($groupA, $privateUrl);
        throw new LogicException('A second worker must not refresh an already locked source.');
    } catch (\Fireball\VpnManagerV2\Exceptions\ProvisioningException) {
        $check($groupRepository->find($groupA, $privateUrl)['snapshot_hash'] === $updated['snapshot_hash'],
            'The advisory lock excludes a second concurrent refresh.');
    } finally {
        $second->query("SELECT RELEASE_LOCK('vpn_v2:external_source:" . $privateUrl . "')")->fetchColumn();
    }
    $groupSources->restoreGroupConfiguration($groupA, $privateUrl);
    $check($groupRepository->find($groupA, $privateUrl)['source_hash'] === $lastGood['source_hash']
        && str_contains($export()->body, '192.0.2.33'), 'Rollback restores the encrypted snapshot and source URL.');
    $check($groupSources->toggle($groupA, $privateUrl, false) && !str_contains($export()->body, '192.0.2.33')
        && $groupSources->toggle($groupA, $privateUrl, true) && str_contains($export()->body, '192.0.2.33'),
        'The source can be disabled or restored independently of its group.');
    $check(!$groupSources->detach($groupB, $privateNode) && $groupSources->detach($groupA, $privateNode),
        'Only the owner group can remove the source.');
    $groupConfig = $groups::unpack($groupRecords->find($groupA));
    $check(array_column($groupConfig['members'], 'id') === [$inherited, $privateUrl]
        && !isset($groupConfig['options']['fallback_member']) && !str_contains($export()->body, '192.0.2.32'),
        'Removing a group source cleans up its member and fallback in the same transaction.');
    $before = $revision();
    $actualBody = base64_encode(str_replace('192.0.2.15', '192.0.2.16', $node));
    $presetExternal->sync(9, $inherited);
    $check($revision() > $before && str_contains($export()->body, '192.0.2.16'), 'A changed inherited source revises the published JSON.');
    $actualBody = '';
    try {
        $presetExternal->sync(9, $inherited);
        throw new LogicException('Expected an unavailable external source.');
    } catch (RuntimeException) {
        $snapshot = (new ExternalSourceRepository(forPreset: true))->find(9, $inherited);
        $check($snapshot['sync_status'] === 'sync_error' && !str_contains($snapshot['last_error'], 'fixture secret')
            && str_contains($export()->body, '192.0.2.16'), 'A failed source keeps its last snapshot and saves a sanitized error.');
    }
    cache()->set('vpn-v2:settings:v1', ['xray_auto' => ['enabled' => true, 'groups_enabled' => true, 'include_external' => false]], 300);
    $check(!str_contains($export()->body, '192.0.2.16') && !str_contains($export()->body, '192.0.2.33'),
        'include_external applies to inherited and exclusive group sources.');
    cache()->set('vpn-v2:settings:v1', ['xray_auto' => ['enabled' => true]], 300);
    $check(count(json_decode($export()->body, true)) === 1, 'Disabling groups restores the single legacy profile.');
    $pdo->exec("INSERT INTO vpn_v2_plans (id, name, created_at, updated_at) VALUES (10, 'Group only plan', NOW(), NOW())");
    $onlyToken = str_repeat('b', 64);
    db()->query("INSERT INTO vpn_v2_subscriptions
        (id, user_id, plan_id, status, starts_at, subscription_token, subscription_token_hash, device_limit, created_by, created_at, updated_at)
        VALUES (13, 1, 10, 'active', NOW(), ?, ?, 0, 1, NOW(), NOW())", [$onlyToken, hash('sha256', $onlyToken)]);
    cache()->set('vpn-v2:settings:v1', $vpnSettings, 300);
    $onlyGroup = $groups->change(0, 'save', ['is_enabled' => '1', 'plans' => [10], 'name' => 'Group only']);
    $extraSource = $groupSources->attachConnection($onlyGroup, str_replace('192.0.2.15', '192.0.2.34', $node));
    $only = $endpoint->respond($onlyToken, 'xray', refreshExternal: false);
    $check(($only->headers['X-Fireball-VPN-Status'] ?? null) === 'active' && str_contains($only->body, '192.0.2.34')
        && !str_contains($only->body, '192.0.2.33') && !str_contains($export()->body, '192.0.2.34')
        && !str_contains($endpoint->respond($onlyToken, 'plain', refreshExternal: false)->body, '192.0.2.34'),
        'A subscription with no ordinary servers can still use its own group only.');
    $routing = new \Fireball\VpnManagerV2\Services\XrayRoutingProfileService();
    $routeId = $routing->save(0, ['name' => 'Fixture routes', 'rules' => [
        ['target' => 'block', 'domains' => 'blocked.example.test'],
        ['target' => 'group:' . $groupB, 'domains' => 'linked.example.test'],
        ['target' => 'group:' . $onlyGroup, 'domains' => 'unauthorized.example.test'],
    ]]);
    $groups->change($groupA, 'save', array_replace($groupSettings, [
        'name' => 'Group A', 'members' => "source:$inherited\ngroup_source:$privateUrl",
        'group_routing_profile_id' => $routeId,
    ]));
    $routed = json_decode($export()->body, true, 64, JSON_THROW_ON_ERROR);
    $check($contains($routed[1], 'blocked.example.test') && !$contains($routed[0], 'blocked.example.test')
        && !$contains($routed[2], 'blocked.example.test'), 'A routing profile affects only the group referencing it.');
    $linkedRules = $routed[1]['routing']['rules'];
    $check($linkedRules[3]['balancerTag'] === 'vpn-group-' . $groupB && $linkedRules[4]['outboundTag'] === 'vpn-block'
        && !str_contains($export()->body, '192.0.2.34'),
        'Named group routing includes only authorized targets and blocks an inaccessible group.');
    try {
        $routing->save($routeId, ['name' => 'Stale edit', 'revision' => 0]);
        throw new LogicException('Expected to reject a stale route edit.');
    } catch (\Fireball\VpnManagerV2\Exceptions\ValidationException) {
        $check($routing->load($routeId)['rules'][0]['domains'] === ['domain:blocked.example.test'],
            'A stale routing edit does not overwrite active rules.');
    }
    $preserved = db()->query('SELECT subscription_token, plan_id, device_limit FROM vpn_v2_subscriptions WHERE id = 13')->getOne();
    $check($preserved['subscription_token'] === $onlyToken && (int)$preserved['plan_id'] === 10
        && (int)$preserved['device_limit'] === 0, 'Refresh and routing keep the token, plan and device limit.');
    $inventory = (new ExternalSourceRepository())->inventory(['groups', 'presets', 'plans'], 0);
    $inventoryById = array_column($inventory, null, 'id');
    $check($inventoryById[$privateUrl]['owner_type'] === 'groups'
        && $inventoryById[$privateUrl]['owner_name'] === 'Group A'
        && $inventoryById[$inherited]['owner_type'] === 'presets'
        && !array_key_exists('encrypted_source', $inventoryById[$privateUrl])
        && !array_key_exists('encrypted_snapshot', $inventoryById[$privateUrl]),
        'The admin source inventory distinguishes owners and selects only safe metadata.');
    $check(!in_array($privateUrl, array_column((new ExternalSourceRepository())->inventory(['plans', 'presets'], 0), 'id'), true),
        'An inventory query without authorized group scope excludes the group data.');
    $check(in_array(9, $groupRecords->planAssignments()[$groupA], true),
        'The group directory uses the existing tariff relation.');
    $dashboard = (new \Fireball\VpnManagerV2\Repositories\OverviewRepository())->dashboard();
    $check((int)$dashboard['groups']['total'] === 3 && $dashboard['traffic'] !== null && $dashboard['expiring'] !== null,
        'The overview reads the real table counts and traffic without provisioning.');
    $pdo->beginTransaction();
    $pdo->exec("UPDATE users SET name = ' ', login = 'fixture-customer' WHERE id = 1");
    $pdo->exec("INSERT INTO vpn_v2_subscriptions
        (id, user_id, manual_customer_name, client_display_name, plan_id, status, starts_at, expires_at,
         subscription_token, created_by, created_at, updated_at)
        VALUES
        (451, 1, NULL, 'Office VPN', 9, 'active', NOW(), DATE_ADD(NOW(), INTERVAL 1 HOUR), 'expiry-label', 1, NOW(), NOW()),
        (452, NULL, 'Manual customer', ' ', 9, 'active', NOW(), DATE_ADD(NOW(), INTERVAL 2 HOUR), 'expiry-manual', 1, NOW(), NOW()),
        (453, 1, NULL, NULL, 9, 'active', NOW(), DATE_ADD(NOW(), INTERVAL 3 HOUR), 'expiry-owner', 1, NOW(), NOW()),
        (454, 1, NULL, NULL, 9, 'active', NOW(), DATE_ADD(NOW(), INTERVAL 8 DAY), 'expiry-later', 1, NOW(), NOW())");
    $expiring = array_column((new \Fireball\VpnManagerV2\Repositories\OverviewRepository())->dashboard()['expiring'], 'subscription_label', 'id');
    $pdo->rollBack();
    $check(($expiring[451] ?? null) === 'Office VPN'
        && ($expiring[452] ?? null) === 'Manual customer'
        && ($expiring[453] ?? null) === 'fixture-customer'
        && !array_key_exists(454, $expiring), 'The seven-day overview uses subscription labels, manual customer names and account logins.');
    $realFromPanel = $node . '&support-x25519mlkem768=true';
    $hysteria = 'hysteria2://example-auth@192.0.2.90:443/?security=tls&alpn=h3&sni=certificate.example&fp=chrome';
    $mixedReply = base64_encode($realFromPanel . "\n" . $hysteria);
    $mixedService = new ExternalVpnSourceService(fetcher: static function () use (&$mixedReply): string {
        return $mixedReply;
    }, forBalancer: true);
    cache()->set('vpn-v2:settings:v1', $vpnSettings, 300);
    $mixedSource = $mixedService->attachSubscription($onlyGroup, 'https://mixed.example.test/fixture', 'Mixed');
    $check($groupRepository->find($onlyGroup, $mixedSource)['config_count'] === 2,
        'The subscription stores both links even before new protocols are enabled for export.');
    $directHysteria = $mixedService->attachConnection($onlyGroup, str_replace(':443/', ':8443/', $hysteria));
    $check($groupRepository->find($onlyGroup, $directHysteria)['config_count'] === 1,
        'A direct 3X-UI Hysteria link can be saved before it is eligible for the group.');
    $multisettings = ['xray_auto' => array_replace($vpnSettings['xray_auto'], ['multiprotocol' => true])];
    cache()->set('vpn-v2:settings:v1', $multisettings, 300);
    $check($mixedService->sync($onlyGroup, $mixedSource) === 2, 'Existing mixed subscriptions can refresh with the switch on.');
    $onlyMixed = $endpoint->respond($onlyToken, 'xray', refreshExternal: false);
    $check($onlyMixed->status === 200 && str_contains($onlyMixed->body, '192.0.2.34')
        && str_contains($onlyMixed->body, '192.0.2.90') && str_contains($onlyMixed->body, '"protocol":"hysteria"'),
        'Enabling the switch keeps the existing member and publishes both Hysteria nodes from the authorized group.');
    $normalized = \Fireball\VpnManagerV2\Support\XrayAutoSettings::normalize($multisettings['xray_auto']);
    $mixedJson = (new \Fireball\VpnManagerV2\Services\XrayAutoConfigService())->build(
        [$realFromPanel, $hysteria], $normalized, 'Mixed provider'
    )['profile'];
    $mixedReply = json_encode($mixedJson, JSON_THROW_ON_ERROR);
    $check($mixedService->sync($onlyGroup, $mixedSource) === 2,
        'A provider can switch the same subscription to Xray JSON with mixed outbounds.');
    $snapshotHash = $groupRepository->find($onlyGroup, $mixedSource)['snapshot_hash'];
    $mixedReply = base64_encode('hysteria2://example-auth@192.0.2.90:443?security=tls&insecure=1');
    try {
        $mixedService->sync($onlyGroup, $mixedSource);
        throw new LogicException('TLS must be verified.');
    } catch (\Fireball\VpnManagerV2\Exceptions\ValidationException) {
        $check($groupRepository->find($onlyGroup, $mixedSource)['snapshot_hash'] === $snapshotHash,
            'Invalid replacement preserves the previous working source.');
    }
    $groups->change($onlyGroup, 'delete', []);
    $check((int)db()->query('SELECT COUNT(*) FROM vpn_v2_external_sources WHERE id = ?', [$extraSource])->getColumn() === 0,
        'Deleting a group removes its exclusive source records.');
    $check($legacy() === $legacySnapshot, 'Operations in other plans leave legacy records unchanged.');
    echo "PASS: MySQL migrations, source attachment and refresh, inherited Xray JSON, isolated groups and rollback.\n";
} finally {
    $pdo->exec('DROP DATABASE ' . $fixture);
}
