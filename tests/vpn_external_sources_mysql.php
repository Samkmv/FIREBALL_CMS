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
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED PRIMARY KEY, name TEXT, email TEXT) ENGINE=InnoDB');
    $pdo->exec('INSERT INTO users (id) VALUES (1)');
    $migrations = $project . '/plugins/vpn-manager-v2/migrations/';
    $pdo->exec('CREATE TABLE plugin_migrations (id INT AUTO_INCREMENT PRIMARY KEY, plugin_slug VARCHAR(191),
        migration VARCHAR(255), executed_at DATETIME, UNIQUE (plugin_slug, migration)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE plugins (slug VARCHAR(191) PRIMARY KEY, version VARCHAR(30), updated_at DATETIME) ENGINE=InnoDB');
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
        'The actual endpoint exports the inherited external source and both groups despite a damaged sibling snapshot.');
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
    $groups->change($onlyGroup, 'delete', []);
    $check((int)db()->query('SELECT COUNT(*) FROM vpn_v2_external_sources WHERE id = ?', [$extraSource])->getColumn() === 0,
        'Deleting a group removes its exclusive source records.');
    echo "PASS: MySQL migrations, source attachment and refresh, inherited Xray JSON, isolated groups and rollback.\n";
} finally {
    $pdo->exec('DROP DATABASE ' . $fixture);
}
