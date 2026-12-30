<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Clients\ServerClientFactory;
use Fireball\VpnManagerV2\Repositories\ServerHealthRepository;
use Fireball\VpnManagerV2\Repositories\ServerRepository;
use Fireball\VpnManagerV2\Support\NetworkTargetGuard;
use Fireball\VpnManagerV2\Support\ServerHealthPreferences;
use Fireball\VpnManagerV2\Support\VpnTunnelProbe;

/** Infrastructure diagnostics only. Never changes remote clients or subscription membership. */
final class ServerHealthMonitorService
{
    public function __construct(private readonly ?\Closure $panelProbe = null, private readonly ?\Closure $portProbe = null) {}

    public function runDue(array $settings): array
    {
        if (empty($settings['smart_connect_health_enabled'])) {
            return ['checked' => 0, 'disabled' => true];
        }
        return $this->run($settings);
    }

    public function checkNow(array $settings, int $serverId): array
    {
        return $this->run($settings, $serverId);
    }

    private function run(array $settings, ?int $serverId = null): array
    {
        // One bounded server per invocation, including manual checks.
        $lock = 'vpn-v2:global-health';
        if ((int)db()->query('SELECT GET_LOCK(?, 0)', [$lock])->getColumn() !== 1) {
            return ['checked' => 0, 'busy' => true];
        }
        try {
            $preferences = (new ServerHealthPreferences())->all();
            $repository = new ServerHealthRepository();
            if ($serverId === null) {
                $excluded = array_keys(array_filter($preferences, static fn(array $p): bool =>
                    in_array($p['mode'] ?? '', ['off', 'manual'], true)));
                $agents = array_keys(array_filter($preferences, static fn(array $p): bool => ($p['mode'] ?? '') === 'agent'));
                $due = $repository->nextDue($excluded, $agents);
                if (!$due) {
                    return ['checked' => 0];
                }
                $serverId = (int)$due['id'];
            } else {
                $due = $repository->find($serverId);
            }
            $server = (new ServerRepository())->findWithSecrets($serverId);
            $preference = $preferences[$serverId] ?? [];
            $mode = $preference['mode'] ?? 'inherit';
            if (!$server || empty($server['is_enabled']) || !empty($server['maintenance_mode']) || $mode === 'off'
                || ($mode === 'agent' && ($server['auth_type'] ?? '') !== 'xray')) {
                return ['checked' => 0, 'disabled' => true];
            }
            $tcpEnabled = ($preference['tcp'] ?? true) && $mode !== 'agent';
            $snapshot = $this->inspect($server, $tcpEnabled ? $repository->inbounds($serverId) : [], $tcpEnabled);
            $probe = new VpnTunnelProbe();
            $snapshot['tunnel'] = $probe->check($serverId, $this->environment('FIREBALL_VPN_HEALTH_PROBES'));
            $warp = $probe->checkWarp($serverId, ServerHealthPreferences::warpConfig(
                $serverId, $preference, $this->environment('FIREBALL_VPN_WARP_PROBES')
            ));
            $previous = json_decode((string)($due['snapshot_json'] ?? ''), true);
            $previousFailures = (int)($previous['warp']['failures'] ?? 0);
            $warp['failures'] = $warp['state'] === 'failed' ? min(20, $previousFailures + 1) : 0;
            $warp['last_success_at'] = $warp['state'] === 'verified'
                ? $snapshot['checked_at'] : ($previous['warp']['last_success_at'] ?? null);
            $snapshot['warp'] = $warp;
            $failures = $snapshot['state'] === 'healthy' ? 0 : min(20, (int)($due['consecutive_failures'] ?? 0) + 1);
            $minutes = ($preference['minutes'] ?? 0) ?: (int)($settings['server_check_interval_minutes'] ?? 10);
            $base = max(60, min(86400, $minutes * 60));
            $repository->save($serverId, $snapshot, $failures, $this->retryDelay($base, $failures));
            if (!empty($settings['notify_critical_errors'])) {
                if ($warp['failures'] === 2) {
                    $this->notify('warp_alert', 'Cloudflare WARP', $serverId);
                } elseif ($warp['state'] === 'verified' && $previousFailures >= 2) {
                    $this->notify('warp_recovered', 'Cloudflare WARP', $serverId);
                }
                if ($failures === 2 && $snapshot['admin_channel'] === 'unavailable') {
                    $this->notify('health_panel_alert', 'VPN', $serverId);
                }
            }
            return ['checked' => 1, 'server_id' => $serverId, 'state' => $snapshot['state'], 'warp' => $warp['state']];
        } finally {
            db()->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function environment(string $key): mixed
    {
        $value = getenv($key);
        return is_string($value) && strlen($value) <= 32768 ? json_decode($value, true, 12) : null;
    }

    private function notify(string $key, string $title, int $serverId): void
    {
        try {
            \App\Services\NotificationService::createForAdmins([
                'title' => $title,
                'message' => sprintf(\FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key), $serverId),
                'action_url' => '/admin/plugins/vpn-manager-v2/monitoring',
                'source' => 'vpn-manager-v2',
            ]);
        } catch (\Throwable $exception) {
            error_log('VPN health notification: ' . $exception::class);
        }
    }

    public function inspect(array $server, array $inbounds, bool $tcpEnabled = true): array
    {
        $isAgent = ($server['auth_type'] ?? '') === 'xray';
        $snapshot = ['state' => 'unknown', 'scope' => 'infrastructure', 'panel' => $isAgent ? 'not_applicable' : 'unavailable',
            'admin_channel' => 'unavailable', 'admin_transport' => $isAgent ? 'agent' : 'panel',
            'xray' => 'unknown', 'ports' => [], 'load' => [], 'error' => '', 'checked_at' => date('Y-m-d H:i:s')];
        try {
            $raw = $this->panelProbe !== null ? ($this->panelProbe)($server)
                : (ServerClientFactory::create((new ServerSecretService())->clientConfig($server, 2, 4)))->serverStatus();
            $metrics = (new ServerMetricsService())->normalize((array)$raw);
            $snapshot['panel'] = $isAgent ? 'not_applicable' : 'online';
            $snapshot['admin_channel'] = 'online';
            $snapshot['xray'] = in_array(strtolower($metrics['xray']['state']), ['running', 'stopped', 'error'], true)
                ? strtolower($metrics['xray']['state']) : 'unknown';
            $snapshot['load'] = array_intersect_key($metrics, array_flip(['cpu', 'memory', 'load', 'network']));
        } catch (\Throwable) {
            // Exception messages may contain remote paths or credentials; save a fixed code only.
            $snapshot['error'] = 'panel_probe_failed';
        }
        $host = trim((string)parse_url((string)($server['panel_url'] ?? ''), PHP_URL_HOST), '[]');
        foreach (array_slice($inbounds, 0, 8) as $inbound) {
            $network = strtolower((string)($inbound['network'] ?? 'tcp'));
            $port = (int)($inbound['port'] ?? 0);
            $state = 'unknown';
            $latencyMs = null;
            // UDP and transport handshakes cannot be established by a TCP socket test.
            if ($port > 0 && $port <= 65535 && in_array($network, ['tcp', 'raw', 'ws', 'grpc', 'httpupgrade', 'xhttp', 'splithttp'], true)) {
                try {
                    $started = hrtime(true);
                    $open = $this->portProbe !== null ? ($this->portProbe)($host, $port, $server)
                        : $this->tcp($host, $port, !empty($server['allow_private_network']));
                    $state = $open ? 'open' : 'closed';
                    $latencyMs = $open ? (int)round((hrtime(true) - $started) / 1_000_000) : null;
                } catch (\Throwable) {
                    $state = 'unknown';
                }
            }
            $snapshot['ports'][] = ['inbound_id' => (int)($inbound['id'] ?? 0), 'port' => $port,
                'transport' => $network, 'tcp' => $state, 'tunnel' => 'unverified', 'latency_ms' => $latencyMs];
        }
        $states = array_column($snapshot['ports'], 'tcp');
        $snapshot['state'] = $snapshot['admin_channel'] !== 'online' ? 'unavailable'
            : ($snapshot['xray'] === 'running' && (!$tcpEnabled || ($states !== []
                && count(array_filter($states, static fn(string $s): bool => $s !== 'open')) === 0))
                ? 'healthy' : 'degraded');
        return $snapshot;
    }

    public function retryDelay(int $baseSeconds, int $failures): int
    {
        $baseSeconds = max(60, min(86400, $baseSeconds));
        return (int)min(max(3600, $baseSeconds), $baseSeconds * (2 ** min(6, max(0, $failures - 1))));
    }

    private function tcp(string $host, int $port, bool $allowPrivate): bool
    {
        $addresses = (new NetworkTargetGuard())->validatedRequestAddresses('https://' . (str_contains($host, ':') ? '[' . $host . ']' : $host), $allowPrivate);
        // Pin the validated IP; a second DNS lookup cannot bypass the guard.
        $ip = $addresses[0];
        $target = 'tcp://' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port;
        $socket = @stream_socket_client($target, $errno, $error, 1, STREAM_CLIENT_CONNECT);
        if ($socket === false) {
            return false;
        }
        fclose($socket);
        return true;
    }
}
