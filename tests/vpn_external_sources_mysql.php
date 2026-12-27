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
    return new class {
        public function remove(string $key): void {}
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
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    $pdo->exec('INSERT INTO users VALUES (1)');
    $migrations = $project . '/plugins/vpn-manager-v2/migrations/';
    foreach (glob($migrations . '*.sql') as $file) {
        (new SqlFileRunner())->executeDatabase((string)file_get_contents($file));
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
    echo "PASS: MySQL migrations, VPN source attachment, re-add repair, refresh and batch append for plans and presets.\n";
} finally {
    $pdo->exec('DROP DATABASE ' . $fixture);
}
