<?php

namespace Fireball\VpnManagerV2\Support;

final class XrayExtendedTransport
{
    public const VLESS_FIELDS = [
        'grpc' => ['serviceName', 'authority', 'mode', 'alpn', 'allowInsecure'],
        'xhttp' => ['path', 'host', 'mode', 'x_padding_bytes', 'extra', 'alpn', 'allowInsecure'],
    ];

    public const MODERN_FIELDS = [
        'tcp' => [],
        'raw' => [],
        'grpc' => ['serviceName', 'authority', 'mode'],
        'ws' => ['path', 'host', 'headers'],
        'httpupgrade' => ['path', 'host', 'headers'],
        'xhttp' => ['path', 'host', 'mode', 'x_padding_bytes', 'extra', 'headers', 'downloadSettings'],
    ];

    public static function settingsFor(string $network, array $params, bool $modern, string $address, bool $requiresIp = false): ?array
    {
        return match ($network) {
            'grpc' => self::grpc($params, $modern),
            'ws', 'httpupgrade' => self::http($params),
            'xhttp' => self::xhttp($params, $modern, $address, $requiresIp),
            default => null,
        };
    }

    public static function allowedAlpn(string $network): array
    {
        return match ($network) {
            'grpc' => ['h2'],
            'ws', 'httpupgrade' => ['http/1.1'],
            'xhttp' => ['h2', 'h3', 'http/1.1'],
            default => ['h2', 'http/1.1'],
        };
    }

    public static function grpc(array $query, bool $modern = false): ?array
    {
        $service = $query['serviceName'] ?? '';
        $authority = $query['authority'] ?? '';
        $mode = $query['mode'] ?? '';
        $serviceValid = $modern
            ? preg_match('~\A[A-Za-z0-9._%/-]{0,250}\z~D', $service) && !preg_match('/%(?![0-9a-f]{2})/i', $service)
            : preg_match('~\A/?[A-Za-z0-9._/-]{1,250}\z~D', $service);
        if (!$serviceValid
            || ($authority !== '' && !($modern ? self::authority($authority) : self::host($authority)))
            || !in_array($mode, ['', 'gun', 'multi'], true)) {
            return null;
        }
        return array_filter([
            'serviceName' => $service, 'authority' => $authority, 'multiMode' => $mode === 'multi',
        ], static fn(mixed $value): bool => $value !== '');
    }

    public static function xhttp(array $query, bool $modern = false, string $address = '', bool $requiresIp = false): ?array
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
        $extraFields = $modern
            ? ['xPaddingBytes', 'headers', 'downloadSettings', 'noGRPCHeader', 'scMaxEachPostBytes', 'scMinPostsIntervalMs', 'xmux']
            : ['xPaddingBytes'];
        if (!is_array($extra) || array_diff(array_keys($extra), $extraFields) !== []) {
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
        if (!$modern) {
            return $settings;
        }
        foreach (['headers', 'downloadSettings'] as $name) {
            if (isset($query[$name])) {
                if (array_key_exists($name, $extra)) {
                    return null;
                }
                $extra[$name] = json_decode($query[$name], true, 12);
            }
        }
        if (array_key_exists('headers', $extra)) {
            $headers = self::headers($extra['headers']);
            if ($headers === null) {
                return null;
            }
            if ($headers !== []) {
                $settings['headers'] = $headers;
            }
        }
        if (array_key_exists('downloadSettings', $extra)) {
            $download = self::download($extra['downloadSettings'], $address, $path, $requiresIp);
            if ($download === null || $mode === 'stream-one') {
                return null;
            }
            $settings['downloadSettings'] = $download;
        }
        if (array_key_exists('noGRPCHeader', $extra)) {
            if (!is_bool($extra['noGRPCHeader'])) {
                return null;
            }
            $settings['noGRPCHeader'] = $extra['noGRPCHeader'];
        }
        foreach (['scMaxEachPostBytes' => 10000000, 'scMinPostsIntervalMs' => 60000] as $name => $max) {
            if (array_key_exists($name, $extra)) {
                if (!self::range($extra[$name], $max)) {
                    return null;
                }
                $settings[$name] = $extra[$name];
            }
        }
        if (array_key_exists('xmux', $extra)) {
            $mux = $extra['xmux'];
            if (!is_array($mux) || array_diff(array_keys($mux), [
                'maxConcurrency', 'maxConnections', 'cMaxReuseTimes', 'cMaxLifetimeMs',
                'hMaxRequestTimes', 'hMaxReusableSecs', 'hKeepAlivePeriod',
            ]) !== []) {
                return null;
            }
            foreach ($mux as $value) {
                if (!self::range($value, 3600000)) {
                    return null;
                }
            }
            if ($mux !== []) {
                $settings['xmux'] = $mux;
            }
        }
        return $settings;
    }

    private static function http(array $params): ?array
    {
        $path = $params['path'] ?? '/';
        $host = $params['host'] ?? '';
        $headers = isset($params['headers']) ? self::headers(json_decode($params['headers'], true, 6)) : [];
        if ($headers === null || ($host !== '' && !self::authority($host))
            || preg_match('~\A/(?!/)[^\x00-\x20\x7f]{0,1023}\z~D', $path) !== 1
            || preg_match('/%(?![0-9a-f]{2})/i', $path)) {
            return null;
        }
        return ['path' => $path] + ($host === '' ? [] : ['host' => $host]) + ($headers === [] ? [] : ['headers' => $headers]);
    }

    private static function headers(mixed $headers): ?array
    {
        if (!is_array($headers) || count($headers) > 24) {
            return null;
        }
        foreach ($headers as $name => $value) {
            if (!is_string($name) || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $name)
                || in_array(strtolower($name), ['host', 'connection', 'upgrade', 'content-length', 'transfer-encoding'], true)
                || !is_string($value) || strlen($value) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                return null;
            }
        }
        return $headers;
    }

    private static function download(mixed $input, string $address, string $path, bool $requiresIp): ?array
    {
        if (!is_array($input) || array_diff(array_keys($input), ['address', 'port', 'network', 'security', 'tlsSettings', 'xhttpSettings']) !== []
            || ($input['network'] ?? '') !== 'xhttp' || ($input['security'] ?? '') !== 'tls'
            || !is_string($input['address'] ?? null) || !self::host($input['address'])
            || ($requiresIp && filter_var($input['address'], FILTER_VALIDATE_IP) === false)
            || (filter_var($input['address'], FILTER_VALIDATE_IP) && $input['address'] !== $address
                && !filter_var($input['address'], FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE))) {
            return null;
        }
        $port = filter_var($input['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $tls = $input['tlsSettings'] ?? [];
        $xhttp = $input['xhttpSettings'] ?? [];
        if ($port === false || !is_array($tls) || !is_array($xhttp)
            || array_diff(array_keys($tls), ['serverName', 'fingerprint', 'alpn', 'pinnedPeerCertSha256']) !== []
            || array_diff(array_keys($xhttp), ['path', 'host', 'headers', 'xPaddingBytes', 'mode']) !== []
            || array_key_exists('alpn', $tls) && (!is_array($tls['alpn']) || !array_is_list($tls['alpn'])
                || array_filter($tls['alpn'], static fn($value): bool => !is_string($value)))
            || ($xhttp['path'] ?? $path) !== $path) {
            return null;
        }
        $tlsQuery = [];
        foreach (['serverName' => 'sni', 'fingerprint' => 'fp', 'pinnedPeerCertSha256' => 'pcs'] as $name => $key) {
            if (array_key_exists($name, $tls)) {
                if (!is_string($tls[$name])) {
                    return null;
                }
                $tlsQuery[$key] = $tls[$name];
            }
        }
        if (isset($tls['alpn'])) {
            $tlsQuery['alpn'] = implode(',', $tls['alpn']);
        }
        $tls = self::tls($tlsQuery, $input['address'], self::allowedAlpn('xhttp'));
        $xhttpQuery = ['path' => $path];
        foreach (['host', 'mode', 'xPaddingBytes'] as $key) {
            if (array_key_exists($key, $xhttp)) {
                if (!is_string($xhttp[$key])) {
                    return null;
                }
                $xhttpQuery[$key === 'xPaddingBytes' ? 'x_padding_bytes' : $key] = $xhttp[$key];
            }
        }
        if (array_key_exists('headers', $xhttp)) {
            $xhttpQuery['headers'] = json_encode($xhttp['headers'], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        }
        $transport = self::xhttp($xhttpQuery, true, $input['address']);
        if ($tls === null || $transport === null) {
            return null;
        }
        return ['address' => $input['address'], 'port' => $port, 'network' => 'xhttp', 'security' => 'tls',
            'tlsSettings' => $tls, 'xhttpSettings' => $transport];
    }

    private static function range(mixed $value, int $max): bool
    {
        if (is_int($value)) {
            return $value >= 0 && $value <= $max;
        }
        return is_string($value) && preg_match('/\A([0-9]{1,8})(?:-([0-9]{1,8}))?\z/D', $value, $parts)
            && (int)$parts[1] <= (int)($parts[2] ?? $parts[1]) && (int)($parts[2] ?? $parts[1]) <= $max;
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
        $parts = explode(',', $value);
        if (count($parts) > 4) {
            return null;
        }
        $pins = [];
        foreach ($parts as $part) {
            $part = trim($part);
            $hex = strtolower(str_replace(':', '', $part));
            if (!preg_match('/\A[0-9a-f]{64}\z/D', $hex)) {
                $decoded = base64_decode(strtr($part, '-_', '+/'), true);
                if ($decoded === false || strlen($decoded) !== 32) {
                    return null;
                }
                $hex = bin2hex($decoded);
            }
            $pins[] = $hex;
        }
        return implode(',', array_unique($pins));
    }

    public static function tls(array $query, string $address, array $allowedAlpn): ?array
    {
        $sni = ($query['sni'] ?? '') ?: $address;
        $alpn = !empty($query['alpn']) ? explode(',', $query['alpn']) : [];
        $fingerprint = $query['fp'] ?? '';
        $pins = !empty($query['pcs']) ? self::pin($query['pcs']) : '';
        $verifyNames = empty($query['vcn']) ? [] : explode(',', $query['vcn']);
        if ($pins === null || strcasecmp($sni, 'FromMitM') === 0 || !self::host(trim($sni, '[]')) || array_diff($alpn, $allowedAlpn) !== []
            || !in_array($query['allowInsecure'] ?? '0', ['', '0', 'false'], true)
            || !in_array($fingerprint, ['', 'chrome', 'firefox', 'safari', 'ios', 'android',
                'edge', '360', 'qq', 'random', 'randomized'], true)
            || count($verifyNames) > 4 || array_filter($verifyNames, static fn(string $name): bool =>
                strcasecmp($name, 'FromMitM') === 0 || !self::host(trim($name, '[]')))) {
            return null;
        }
        return ['serverName' => $sni] + ($alpn === [] ? [] : ['alpn' => $alpn])
            + ($fingerprint === '' ? [] : ['fingerprint' => $fingerprint])
            + ($pins === '' ? [] : ['pinnedPeerCertSha256' => $pins])
            + ($verifyNames === [] ? [] : ['verifyPeerCertByName' => implode(',', $verifyNames)]);
    }

    public static function hysteria(string $uri, string $tag, bool $requiresIp): array|string
    {
        $parts = parse_url($uri);
        $address = trim($parts['host'] ?? '', '[]');
        $port = $parts['port'] ?? 443;
        $auth = rawurldecode(($parts['user'] ?? '') . (isset($parts['pass']) ? ':' . $parts['pass'] : ''));
        if (!is_array($parts) || !self::host($address) || $port < 1
            || !in_array($parts['path'] ?? '', ['', '/'], true) || !self::password($auth)) {
            return 'invalid';
        }
        if ($requiresIp && !filter_var($address, FILTER_VALIDATE_IP)) {
            return 'domain';
        }
        $params = XrayLinkOutbound::query((string)($parts['query'] ?? ''));
        if ($params === null || array_diff(array_keys($params), [
            'security', 'type', 'sni', 'alpn', 'fp', 'vcn', 'insecure', 'allowInsecure',
            'obfs', 'obfs-password', 'fm', 'pinSHA256', 'pcs', 'mport',
        ]) !== []) {
            return 'options';
        }
        if (($params['security'] ?? 'tls') !== 'tls'
            || !in_array($params['type'] ?? 'hysteria', ['hysteria', 'hysteria2', 'quic'], true)) {
            return 'security';
        }
        $pin = $params['pinSHA256'] ?? $params['pcs'] ?? '';
        if (!empty($params['pinSHA256']) && !empty($params['pcs'])
            && self::pin($params['pinSHA256']) !== self::pin($params['pcs'])) {
            return 'security';
        }
        foreach (['insecure', 'allowInsecure'] as $name) {
            $value = strtolower($params[$name] ?? '0');
            if (!in_array($value, ['', '0', 'false', '1', 'true'], true)
                || (in_array($value, ['1', 'true'], true) && ($pin === '' || self::pin($pin) === null))) {
                return 'security';
            }
            unset($params[$name]);
        }
        $params['pcs'] = $pin;
        $params['alpn'] = ($params['alpn'] ?? '') ?: 'h3';
        $tls = self::tls($params, $address, ['h3']);
        if ($tls === null) {
            return 'security';
        }
        $stream = [
            'network' => 'hysteria', 'security' => 'tls', 'tlsSettings' => $tls,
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
        if (!empty($params['mport'])) {
            $ports = self::hopPorts($params['mport']);
            if ($ports === null) {
                return 'options';
            }
            $mask['udp'][] = ['type' => 'udphop', 'settings' => [
                'mode' => 'intervallocal,intervalremote', 'remotePorts' => $ports,
            ]];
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

    private static function hopPorts(string $ports): ?string
    {
        $parts = explode(',', $ports);
        if (count($parts) > 16) {
            return null;
        }
        foreach ($parts as $part) {
            if (!preg_match('/\A([1-9][0-9]{0,4})(?:-([1-9][0-9]{0,4}))?\z/D', $part, $range)
                || (int)$range[1] > (int)($range[2] ?? $range[1]) || (int)($range[2] ?? $range[1]) > 65535) {
                return null;
            }
        }
        return $ports;
    }

    public static function host(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private static function authority(string $value): bool
    {
        if (preg_match('/[\x00-\x20\x7f\/?#@]/', $value)) {
            return false;
        }
        $parts = parse_url('https://' . $value);
        return is_array($parts) && self::host(trim($parts['host'] ?? '', '[]'))
            && (!isset($parts['port']) || $parts['port'] > 0);
    }

    private static function password(string $value): bool
    {
        return $value !== '' && strlen($value) <= 1024 && preg_match('/\A[^\x00-\x1f\x7f]+\z/uD', $value) === 1;
    }
}
