<?php

declare(strict_types=1);

use Fireball\VpnManagerV2\Services\ServerHealthMonitorService;
use Fireball\VpnManagerV2\Services\SettingsService;
use Fireball\VpnManagerV2\Support\ServerHealthPreferences;
use Fireball\VpnManagerV2\Support\VpnTunnelProbe;
use Fireball\VpnManagerV2\Services\TrafficSyncService;
use Fireball\VpnManagerV2\Support\PollingSnapshot;
use Fireball\VpnManagerV2\Validators\SettingsValidator;

require dirname(__DIR__) . '/core/Plugins/PluginInterface.php';
require dirname(__DIR__) . '/core/Plugins/PluginMigrationInterface.php';
require dirname(__DIR__) . '/plugins/vpn-manager-v2/Plugin.php';

function cache(): object
{
    static $cache;
    return $cache ??= new class {
        public array $values = [];
        public function get(string $key): mixed { return $this->values[$key] ?? null; }
        public function set(string $key, mixed $value, int $ttl): void { $this->values[$key] = $value; }
    };
}

function db(): object
{
    static $database;
    return $database ??= new class {
        public bool $busy = false;
        public function query(string $query, array $parameters): object
        {
            return new class(str_contains($query, 'GET_LOCK') && $this->busy ? 0 : 1) {
                public function __construct(private int $result) {}
                public function getColumn(): int { return $this->result; }
            };
        }
    };
}

function return_translation(string $key): string { return $key; }

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$defaults = SettingsService::defaults();
$legacy = (new SettingsValidator())->validateStored(array_diff_key($defaults, array_flip([
    'statistics_mode', 'statistics_interval_minutes', 'statistics_cache_seconds',
])))->toArray();
verify($legacy['statistics_mode'] === 'background' && $legacy['statistics_interval_minutes'] === 10,
    'Legacy installations keep background statistics and the prior traffic interval.');
$settings = (new SettingsValidator())->validate([
    'statistics_mode' => 'manual', 'statistics_interval_minutes' => '25', 'statistics_cache_seconds' => '30',
], $defaults)->toArray();
verify($settings['statistics_mode'] === 'manual' && $settings['statistics_cache_seconds'] === 30,
    'The main settings form persists the mode and cache TTL.');

verify(PollingSnapshot::read('server-test', 10)['data'] === null, 'A saved read is available before the first poll.');
$polls = 0;
$read = static function () use (&$polls): array { $polls++; return ['up' => 80]; };
db()->busy = true;
verify(PollingSnapshot::read('server-test', 10, $read)['data'] === null && $polls === 0,
    'A second worker does not make a duplicate request.');
db()->busy = false;
$saved = PollingSnapshot::read('server-test', 10, $read);
verify(PollingSnapshot::read('server-test', 10, $read) === $saved && $polls === 1,
    'A fresh sample is returned without another panel call.');
$failing = static function () use (&$polls): never { $polls++; throw new RuntimeException('fixture'); };
$failed = PollingSnapshot::read('server-test', 0, $failing);
verify($failed['data'] === $saved['data'] && $failed['at'] === $saved['at'] && $failed['failures'] === 1,
    'Failure preserves the sample and measurement time.');
verify(PollingSnapshot::read('server-test', 0, $failing) === $failed && $polls === 2,
    'Backoff suppresses repeated panel failures.');

$counters = TrafficSyncService::indexInboundTraffic([
    ['id' => 5, 'clientStats' => [
        ['email' => 'first', 'up' => 7, 'down' => 11],
        ['email' => 'duplicate', 'up' => 14],
        ['email' => 'duplicate', 'up' => 15],
        ['email' => 'invalid', 'up' => 'bad'],
    ]],
    ['id' => 6, 'clientStats' => [['email' => 'first', 'up' => 19, 'down' => 23]]],
]);
verify($counters[5]['first']['total'] === 18 && $counters[6]['first']['total'] === 42,
    'Batch counters are scoped by inbound and matching email.');
verify($counters[5]['duplicate'] === null && $counters[5]['invalid'] === null,
    'Ambiguous or invalid counters are never treated as zero.');
$preferences = ServerHealthPreferences::validate(['auth_type' => 'xray'], [
    'mode' => 'agent', 'minutes' => '8', 'warp' => 'wireguard', 'socks_port' => '10880',
]);
$localProbe = new VpnTunnelProbe(static fn(string $url, int $port): string =>
    $url === 'https://www.cloudflare.com/cdn-cgi/trace' && $port === 10880 ? "warp=on\n" : "warp=off\n");
$warp = $localProbe->checkWarp(12, ServerHealthPreferences::warpConfig(12, $preferences, []));
verify($warp['state'] === 'verified' && $warp['mode'] === 'wireguard' && isset($warp['latency_ms']),
    'WARP is confirmed by the exit response through the configured SOCKS5 port.');
verify(ServerHealthPreferences::warpConfig(12, ['warp' => 'off'], [12 => $preferences]) === [],
    'Per-server WARP off disables even a legacy environment probe.');
$health = new ServerHealthMonitorService(
    panelProbe: static fn(): array => ['xray' => ['state' => 'running']],
    portProbe: static function (): never { throw new RuntimeException('Agent mode must not run a TCP probe.'); },
);
$agent = $health->inspect(['auth_type' => 'xray'], [], false);
verify($agent['admin_transport'] === 'agent' && $agent['panel'] === 'not_applicable'
    && $agent['admin_channel'] === 'online' && $agent['ports'] === [],
    'Agent health does not imply a functioning panel or TCP tunnel.');
echo "PASS: VPN statistics modes, sample coalescing, backoff and batch counters.\n";
