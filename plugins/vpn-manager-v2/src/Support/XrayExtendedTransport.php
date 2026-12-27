<?php

namespace Fireball\VpnManagerV2\Support;

final class XrayExtendedTransport
{
    public const VLESS_FIELDS = [
        'grpc' => ['serviceName', 'authority', 'mode', 'alpn', 'allowInsecure'],
        'xhttp' => ['path', 'host', 'mode', 'x_padding_bytes', 'extra', 'alpn', 'allowInsecure'],
    ];

    public static function grpc(array $query): ?array
    {
        $service = $query['serviceName'] ?? '';
        $authority = $query['authority'] ?? '';
        $mode = $query['mode'] ?? '';
        if (!preg_match('~\A/?[A-Za-z0-9._/-]{1,250}\z~D', $service)
            || ($authority !== '' && !self::host($authority))
            || !in_array($mode, ['', 'gun', 'multi'], true)) {
            return null;
        }
        return array_filter([
            'serviceName' => $service, 'authority' => $authority, 'multiMode' => $mode === 'multi',
        ], static fn(mixed $value): bool => $value !== '');
    }

    public static function xhttp(array $query): ?array
    {
        $path = $query['path'] ?? '/';
        $host = $query['host'] ?? '';
        $mode = $query['mode'] ?? 'auto';
        if (!preg_match('~\A/(?!/)[^\x00-\x20\x7f]{0,1023}\z~D', $path)
            || preg_match('/%(?![0-9a-f]{2})/i', $path)
            || ($host !== '' && !self::host($host))
            || !in_array($mode, ['auto', 'packet-up', 'stream-up', 'stream-one'], true)) {
            return null;
        }
        $settings = ['path' => $path, 'mode' => $mode];
        if ($host !== '') {
            $settings['host'] = $host;
        }
        $extra = isset($query['extra']) ? json_decode($query['extra'], true, 8) : [];
        if (!is_array($extra) || array_diff(array_keys($extra), ['xPaddingBytes']) !== []) {
            return null;
        }
        $padding = $extra['xPaddingBytes'] ?? $query['x_padding_bytes'] ?? null;
        if ($padding !== null) {
            if (!is_string($padding) || !preg_match('/\A([0-9]{1,4})(?:-([0-9]{1,4}))?\z/D', $padding, $range)
                || (isset($range[2]) && (int)$range[1] > (int)$range[2])
                || (isset($query['x_padding_bytes']) && $query['x_padding_bytes'] !== $padding)) {
                return null;
            }
            $settings['xPaddingBytes'] = $padding;
        }
        return $settings;
    }

    public static function tls(array $query, string $address, array $allowedAlpn): ?array
    {
        $sni = $query['sni'] ?? $address;
        $alpn = isset($query['alpn']) ? explode(',', $query['alpn']) : [];
        $fingerprint = $query['fp'] ?? '';
        if (!self::host($sni) || array_diff($alpn, $allowedAlpn) !== []
            || !in_array($query['allowInsecure'] ?? '0', ['0', 'false'], true)
            || !in_array($fingerprint, ['', 'chrome', 'firefox', 'safari', 'ios', 'android',
                'edge', '360', 'qq', 'random', 'randomized'], true)) {
            return null;
        }
        return ['serverName' => $sni] + ($alpn === [] ? [] : ['alpn' => $alpn])
            + ($fingerprint === '' ? [] : ['fingerprint' => $fingerprint]);
    }

    public static function hysteria(string $uri, string $tag, bool $requiresIp): array|string
    {
        $parts = parse_url($uri);
        $address = $parts['host'] ?? '';
        $port = $parts['port'] ?? 443;
        $auth = rawurldecode(($parts['user'] ?? '') . (isset($parts['pass']) ? ':' . $parts['pass'] : ''));
        if (!is_array($parts) || !self::host($address) || $port < 1
            || !in_array($parts['path'] ?? '', ['', '/'], true) || !self::password($auth)) {
            return 'invalid';
        }
        if ($requiresIp && !filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return 'domain';
        }
        $query = (string)($parts['query'] ?? '');
        parse_str($query, $params);
        if (substr_count($query, '&') > 10 || array_filter($params, 'is_array') !== []
            || array_diff(array_keys($params), ['sni', 'insecure', 'obfs', 'obfs-password']) !== []) {
            return 'options';
        }
        $sni = $params['sni'] ?? $address;
        if (!self::host($sni) || !in_array($params['insecure'] ?? '0', ['0', 'false'], true)) {
            return 'security';
        }
        $stream = [
            'network' => 'hysteria', 'security' => 'tls',
            'tlsSettings' => ['serverName' => $sni, 'alpn' => ['h3']],
            'hysteriaSettings' => ['version' => 2, 'auth' => $auth],
        ];
        if (isset($params['obfs']) || isset($params['obfs-password'])) {
            $password = $params['obfs-password'] ?? '';
            if (($params['obfs'] ?? '') !== 'salamander' || !self::password($password)) {
                return 'transport';
            }
            $stream['finalmask'] = ['udp' => [['type' => 'salamander', 'settings' => ['password' => $password]]]];
        }
        return [
            'tag' => $tag, 'protocol' => 'hysteria',
            'settings' => ['version' => 2, 'address' => strtolower($address), 'port' => $port],
            'streamSettings' => $stream,
        ];
    }

    private static function host(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private static function password(string $value): bool
    {
        return $value !== '' && strlen($value) <= 1024 && preg_match('/\A[^\x00-\x1f\x7f]+\z/uD', $value) === 1;
    }
}
