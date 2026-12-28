<?php

namespace Fireball\VpnManagerV2\Support;

final class VpnTunnelProbe
{
    /** The operator assigns one dedicated local SOCKS5 test tunnel to a managed server. */
    public function __construct(private readonly ?\Closure $request = null)
    {
    }

    public function check(int $serverId, mixed $config): array
    {
        $probe = is_array($config) ? ($config[$serverId] ?? null) : null;
        if ($probe === null) {
            return ['state' => 'unverified'];
        }
        $url = $probe['url'] ?? '';
        $exit = $probe['exit_ip'] ?? '';
        $port = filter_var($probe['socks_port'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1024, 'max_range' => 65535],
        ]);
        if (!is_string($url) || strlen($url) > 512 || !filter_var($url, FILTER_VALIDATE_URL) || $port === false
            || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_USER) !== null
            || parse_url($url, PHP_URL_FRAGMENT) !== null || !filter_var($exit, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return ['state' => 'failed', 'error' => 'probe_config_invalid'];
        }
        $start = hrtime(true);
        try {
            $guard = new NetworkTargetGuard();
            $addresses = $guard->validatedRequestAddresses($url, false);
            $reply = ($this->request ?? $this->request(...))($url, $port, $guard->curlResolveEntries($url, $addresses));
            if (!is_string($reply) || trim($reply) !== $exit) {
                return ['state' => 'failed', 'error' => 'probe_exit_unverified'];
            }
            return ['state' => 'verified', 'latency_ms' => (int)round((hrtime(true) - $start) / 1_000_000)];
        } catch (\Throwable) {
            return ['state' => 'failed', 'error' => 'probe_request_failed'];
        }
    }

    public function checkWarp(int $serverId, mixed $config): array
    {
        $probe = is_array($config) ? ($config[$serverId] ?? null) : null;
        if ($probe === null) {
            return ['state' => 'unverified'];
        }
        $mode = $probe['mode'] ?? '';
        $port = filter_var($probe['socks_port'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1024, 'max_range' => 65535],
        ]);
        if (!is_array($probe) || !in_array($mode, ['system', 'wireguard', 'other'], true) || $port === false) {
            return ['state' => 'failed', 'error' => 'configuration'];
        }

        $url = 'https://www.cloudflare.com/cdn-cgi/trace';
        $start = hrtime(true);
        try {
            $pinned = [];
            if ($this->request === null) {
                $guard = new NetworkTargetGuard();
                $pinned = $guard->curlResolveEntries($url, $guard->validatedRequestAddresses($url, false));
            }
            $reply = ($this->request ?? $this->request(...))($url, $port, $pinned, 4096);
            $result = ['mode' => $mode, 'latency_ms' => (int)round((hrtime(true) - $start) / 1_000_000)];
            if (!is_string($reply) || strlen($reply) > 4096 || !preg_match('/^warp=(on|plus)\r?$/m', $reply)) {
                return $result + ['state' => 'failed', 'error' => 'exit'];
            }
            return $result + ['state' => 'verified'];
        } catch (\Throwable) {
            return ['mode' => $mode, 'state' => 'failed', 'error' => 'request'];
        }
    }

    private function request(string $url, int $port, array $resolve, int $maximumBytes = 128): string
    {
        $body = new BoundedResponseBody($maximumBytes);
        $curl = curl_init($url);
        $options = [
            CURLOPT_PROXY => '127.0.0.1:' . $port,
            CURLOPT_PROXYTYPE => CURLPROXY_SOCKS5,
            CURLOPT_NOPROXY => '',
            CURLOPT_RESOLVE => $resolve,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => 1800,
            CURLOPT_TIMEOUT_MS => 4000,
            CURLOPT_WRITEFUNCTION => $body->append(...),
        ];
        if ($curl === false || !curl_setopt_array($curl, $options) || curl_exec($curl) === false
            || (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new \RuntimeException('tunnel_probe_failed');
        }
        return $body->body;
    }
}
