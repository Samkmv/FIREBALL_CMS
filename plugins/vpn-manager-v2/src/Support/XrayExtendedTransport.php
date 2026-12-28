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

    public static function finalMask(mixed $mask): ?array
    {
        if (!is_array($mask) || array_diff(array_keys($mask), ['udp', 'quicParams']) !== []) {
            return null;
        }
        $normalized = [];
        if (array_key_exists('quicParams', $mask)) {
            $quic = $mask['quicParams'];
            if (!is_array($quic) || array_diff(array_keys($quic),
                ['keepAlivePeriod', 'maxIdleTimeout', 'congestion', 'bbrProfile']) !== []) {
                return null;
            }
            if (array_key_exists('congestion', $quic) && !in_array($quic['congestion'], ['reno', 'bbr', 'brutal'], true)) {
                return null;
            }
            if (array_key_exists('bbrProfile', $quic) && !in_array($quic['bbrProfile'], ['conservative', 'standard', 'aggressive'], true)) {
                return null;
            }
            foreach (['keepAlivePeriod' => 0, 'maxIdleTimeout' => 1] as $key => $minimum) {
                if (array_key_exists($key, $quic) && (!is_int($quic[$key]) || $quic[$key] < $minimum || $quic[$key] > 600)) {
                    return null;
                }
            }
            if ($quic !== []) {
                $normalized['quicParams'] = $quic;
            }
        }
        if (array_key_exists('udp', $mask)) {
            if (!is_array($mask['udp']) || !array_is_list($mask['udp']) || count($mask['udp']) > 1) {
                return null;
            }
            foreach ($mask['udp'] as $entry) {
                if (is_object($entry['settings'] ?? null) && (array)$entry['settings'] === []) {
                    $entry['settings'] = [];
                }
                if (!is_array($entry) || array_diff(array_keys($entry), ['type', 'settings']) !== []
                    || !is_array($settings = $entry['settings'] ?? [])) {
                    return null;
                }
                if (($entry['type'] ?? '') === 'salamander') {
                    if (array_keys($settings) !== ['password'] || !is_string($settings['password'])
                        || !self::password($settings['password'])) {
                        return null;
                    }
                } elseif (($entry['type'] ?? '') === 'xicmp') {
                    $addresses = $settings['ips'] ?? [];
                    if (array_diff(array_keys($settings), ['dgram', 'ips']) !== []
                        || (array_key_exists('dgram', $settings) && !is_bool($settings['dgram']))
                        || !is_array($addresses) || !array_is_list($addresses) || count($addresses) > 16) {
                        return null;
                    }
                    foreach ($addresses as $address) {
                        if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                            return null;
                        }
                    }
                } else {
                    return null;
                }
                // Encode empty settings as an object, as required by the Xray config loader.
                $normalized['udp'] = [['type' => $entry['type'], 'settings' => $settings === [] ? (object)[] : $settings]];
            }
        }
        return $normalized;
    }

    private static function pin(string $value): ?string
    {
        $pin = strtolower(str_replace(':', '', $value));
        return preg_match('/\A[0-9a-f]{64}(?:,[0-9a-f]{64}){0,3}\z/D', $pin) ? $pin : null;
    }

    public static function tls(array $query, string $address, array $allowedAlpn): ?array
    {
        $sni = $query['sni'] ?? $address;
        $alpn = isset($query['alpn']) ? explode(',', $query['alpn']) : [];
        $fingerprint = $query['fp'] ?? '';
        $pins = isset($query['pcs']) ? self::pin($query['pcs']) : '';
        if ($pins === null || !self::host($sni) || array_diff($alpn, $allowedAlpn) !== []
            || !in_array($query['allowInsecure'] ?? '0', ['0', 'false'], true)
            || !in_array($fingerprint, ['', 'chrome', 'firefox', 'safari', 'ios', 'android',
                'edge', '360', 'qq', 'random', 'randomized'], true)) {
            return null;
        }
        return ['serverName' => $sni] + ($alpn === [] ? [] : ['alpn' => $alpn])
            + ($fingerprint === '' ? [] : ['fingerprint' => $fingerprint])
            + ($pins === '' ? [] : ['pinnedPeerCertSha256' => $pins]);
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
        if (substr_count($query, '&') > 12 || array_filter($params, 'is_array') !== []
            || array_diff(array_keys($params), ['sni', 'insecure', 'obfs', 'obfs-password', 'fm', 'pinSHA256']) !== []) {
            return 'options';
        }
        $sni = $params['sni'] ?? $address;
        $pins = isset($params['pinSHA256']) ? self::pin($params['pinSHA256']) : '';
        if ($pins === null || !self::host($sni) || !in_array($params['insecure'] ?? '0', ['0', 'false'], true)) {
            return 'security';
        }
        $stream = [
            'network' => 'hysteria', 'security' => 'tls',
            'tlsSettings' => ['serverName' => $sni, 'alpn' => ['h3']] + ($pins === '' ? [] : ['pinnedPeerCertSha256' => $pins]),
            'hysteriaSettings' => ['version' => 2, 'auth' => $auth],
        ];
        $mask = isset($params['fm']) ? self::finalMask(json_decode($params['fm'], true, 12)) : [];
        if ($mask === null) {
            return 'options';
        }
        if (isset($params['obfs']) || isset($params['obfs-password'])) {
            $password = $params['obfs-password'] ?? '';
            if (isset($mask['udp']) || ($params['obfs'] ?? '') !== 'salamander' || !self::password($password)) {
                return 'transport';
            }
            $mask['udp'] = [['type' => 'salamander', 'settings' => ['password' => $password]]];
        }
        if ($mask !== []) {
            $stream['finalmask'] = $mask;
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
