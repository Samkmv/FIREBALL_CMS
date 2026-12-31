<?php

namespace Fireball\VpnManagerV2\Support;

use Fireball\VpnManagerV2\Exceptions\VpnConfigValidationException;
use Fireball\VpnManagerV2\Services\VpnConfigValidator;

/** Parse only share-link fields that can be represented in a standalone outbound. */
final class XrayLinkOutbound
{
    private const SHADOWSOCKS_METHODS = [
        'aes-128-gcm', 'aes-256-gcm', 'chacha20-poly1305', 'chacha20-ietf-poly1305',
        'xchacha20-poly1305', 'xchacha20-ietf-poly1305',
        '2022-blake3-aes-128-gcm', '2022-blake3-aes-256-gcm', '2022-blake3-chacha20-poly1305',
    ];

    public static function parse(string $uri, string $tag, bool $requiresIp): array|string
    {
        if (strlen($uri) > 16384 || preg_match('/[\x00-\x1f\x7f]/', $uri)) {
            return 'invalid';
        }
        $scheme = strtolower((string)parse_url($uri, PHP_URL_SCHEME));
        $parsed = match ($scheme) {
            'vmess' => self::vmess($uri),
            'trojan' => self::trojan($uri),
            'ss' => self::shadowsocks($uri),
            default => 'protocol',
        };
        if (is_string($parsed)) {
            return $parsed;
        }

        [$peer, $params] = $parsed;
        if ($requiresIp && filter_var($peer['address'], FILTER_VALIDATE_IP) === false) {
            return 'domain';
        }
        $stream = self::stream($params, $peer['address'], $scheme, $requiresIp);
        if (is_string($stream)) {
            return $stream;
        }
        $protocol = $scheme === 'ss' ? 'shadowsocks' : $scheme;
        if ($protocol === 'vmess') {
            $settings = ['vnext' => [[
                'address' => $peer['address'],
                'port' => $peer['port'],
                'users' => [array_diff_key($peer, ['address' => true, 'port' => true])],
            ]]];
        } else {
            $settings = ['servers' => [$peer]];
        }

        return ['tag' => $tag, 'protocol' => $protocol, 'settings' => $settings, 'streamSettings' => $stream];
    }

    private static function vmess(string $uri): array|string
    {
        try {
            (new VpnConfigValidator())->validateUri($uri);
        } catch (VpnConfigValidationException) {
            return 'invalid';
        }
        $payload = json_decode(self::decode(substr($uri, 8)) ?: '', true, 12);
        if (!is_array($payload) || array_filter($payload, static fn(mixed $value): bool => !is_scalar($value))
            || array_diff(array_keys($payload), [
                'v', 'ps', 'add', 'port', 'id', 'aid', 'scy', 'net', 'type', 'host', 'path', 'tls',
                'sni', 'alpn', 'fp', 'allowInsecure', 'pcs', 'vcn', 'serviceName', 'authority', 'mode', 'headers', 'extra',
            ]) !== []) {
            return 'options';
        }
        $port = self::port($payload['port']);
        $security = (string)($payload['scy'] ?? '') ?: 'auto';
        if ($port === false || !in_array((string)($payload['aid'] ?? '0'), ['', '0'], true)
            || !in_array($security, ['auto', 'aes-128-gcm', 'chacha20-poly1305'], true)) {
            return 'encryption';
        }
        $network = (string)($payload['net'] ?? 'tcp');
        $header = (string)($payload['type'] ?? 'none');
        if (!in_array($header, ['', 'none'], true) && !($network === 'grpc' && in_array($header, ['gun', 'multi'], true))) {
            return 'transport';
        }

        $params = ['type' => $network, 'security' => ($payload['tls'] ?? '') === '' ? 'none' : (string)$payload['tls']];
        foreach (['path', 'host', 'sni', 'alpn', 'fp', 'pcs', 'vcn', 'allowInsecure', 'headers', 'extra', 'serviceName', 'authority', 'mode'] as $name) {
            if (isset($payload[$name]) && $payload[$name] !== '') {
                $params[$name] = (string)$payload[$name];
            }
        }
        if ($network === 'grpc') {
            $params['serviceName'] ??= $params['path'] ?? '';
            $params['authority'] ??= $params['host'] ?? '';
            $params['mode'] ??= $header === 'multi' ? 'multi' : 'gun';
            unset($params['path'], $params['host']);
        }

        return [[
            'address' => trim((string)$payload['add'], '[]'),
            'port' => $port,
            'id' => (string)$payload['id'],
            'security' => $security,
        ], $params];
    }

    private static function trojan(string $uri): array|string
    {
        $parts = parse_url($uri);
        $password = rawurldecode((string)($parts['user'] ?? ''));
        if (!$parts || isset($parts['pass']) || !self::password($password)) {
            return 'invalid';
        }
        $params = self::query($parts['query'] ?? '');
        return $params === null ? 'options' : self::peer($parts, ['password' => $password], $params + ['security' => 'tls']);
    }

    private static function shadowsocks(string $uri): array|string
    {
        // SIP002 uses base64url(method:password)@host. Also accept older fully encoded links.
        $link = preg_split('/[?#]/', substr($uri, 5), 2)[0];
        if (!str_contains($link, '@')) {
            $decoded = self::decode(rawurldecode($link));
            if ($decoded === false || !str_contains($decoded, '@')) {
                return 'invalid';
            }
            $at = strrpos($decoded, '@');
            $uri = 'ss://' . rawurlencode(substr($decoded, 0, $at)) . substr($decoded, $at)
                . substr($uri, 5 + strlen($link));
        }
        $parts = parse_url($uri);
        if (!$parts) {
            return 'invalid';
        }
        $credential = rawurldecode((string)($parts['user'] ?? ''));
        if (isset($parts['pass'])) {
            $credential .= ':' . rawurldecode($parts['pass']);
        } elseif (!str_contains($credential, ':')) {
            $credential = self::decode($credential) ?: '';
        }
        [$method, $password] = array_pad(explode(':', $credential, 2), 2, '');
        if (!in_array($method, self::SHADOWSOCKS_METHODS, true) || !self::password($password)) {
            return 'encryption';
        }
        if (str_starts_with($method, '2022-')) {
            $size = $method === '2022-blake3-aes-128-gcm' ? 16 : 32;
            foreach (explode(':', $password) as $key) {
                if (strlen(base64_decode($key, true) ?: '') !== $size) {
                    return 'encryption';
                }
            }
        }
        $params = self::query($parts['query'] ?? '');
        return $params === null ? 'options' : self::peer($parts, ['method' => $method, 'password' => $password], $params);
    }

    private static function stream(array $params, string $address, string $scheme, bool $requiresIp): array|string
    {
        $network = match ($params['type'] ?? 'tcp') {
            'raw', 'tcp' => 'tcp',
            'splithttp', 'xhttp' => 'xhttp',
            'websocket', 'ws' => 'ws',
            default => $params['type'],
        };
        $security = $params['security'] ?? 'none';
        $fields = XrayExtendedTransport::MODERN_FIELDS[$network] ?? null;
        if ($fields === null) {
            return 'transport';
        }
        if (!in_array($security, ['none', 'tls'], true) || ($scheme === 'trojan' && $security !== 'tls')) {
            return 'security';
        }
        if (!in_array($params['headerType'] ?? 'none', ['', 'none'], true)) {
            return 'transport';
        }
        $tlsFields = $security === 'tls' ? ['sni', 'fp', 'alpn', 'allowInsecure', 'pcs', 'vcn'] : [];
        if (array_diff(array_keys($params), ['type', 'security', 'headerType', ...$tlsFields, ...$fields]) !== []) {
            return 'options';
        }
        $stream = ['network' => $network, 'security' => $security];
        if ($network !== 'tcp') {
            $specific = XrayExtendedTransport::settingsFor($network, $params, true, $address, $requiresIp);
            if ($specific === null) {
                return 'transport';
            }
            $stream[$network . 'Settings'] = $specific;
        }
        if ($security === 'tls') {
            $tls = XrayExtendedTransport::tls($params, $address, XrayExtendedTransport::allowedAlpn($network));
            if ($tls === null || (in_array('h3', $tls['alpn'] ?? [], true) && $network !== 'xhttp')) {
                return 'security';
            }
            $stream['tlsSettings'] = $tls;
        }
        return $stream;
    }

    private static function peer(array $parts, array $credential, array $params): array|string
    {
        $address = trim($parts['host'] ?? '', '[]');
        $port = self::port($parts['port'] ?? null);
        if ($port === false || !XrayExtendedTransport::host($address)
            || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            return 'invalid';
        }
        return [['address' => $address, 'port' => $port] + $credential, $params];
    }

    public static function query(string $query): ?array
    {
        if (strlen($query) > 12000 || substr_count($query, '&') > 31) {
            return null;
        }
        $params = [];
        foreach ($query === '' ? [] : explode('&', $query) as $field) {
            [$key, $value] = array_pad(explode('=', $field, 2), 2, '');
            $key = urldecode($key);
            if (preg_match('/\A[a-zA-Z0-9_-]+\z/D', $key) !== 1 || isset($params[$key])) {
                return null;
            }
            $params[$key] = urldecode($value);
        }
        return $params;
    }

    private static function port(mixed $value): int|false
    {
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    }

    private static function decode(string $value): string|false
    {
        return base64_decode(strtr($value, '-_', '+/'), true);
    }

    private static function password(string $value): bool
    {
        return $value !== '' && strlen($value) <= 1024 && !preg_match('/[\x00-\x1f\x7f]/', $value);
    }
}
