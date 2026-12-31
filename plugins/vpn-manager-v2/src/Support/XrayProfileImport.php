<?php

namespace Fireball\VpnManagerV2\Support;

use Fireball\VpnManagerV2\Services\XrayAutoConfigService;

final class XrayProfileImport
{
    /** Project only supported outbound fields into the existing encrypted URI snapshot format. */
    public function uris(array $profile, bool $extended = false, bool $modern = false): iterable
    {
        $outbounds = $profile['outbounds'] ?? null;
        if (!is_array($outbounds) || !array_is_list($outbounds)) {
            return;
        }
        $xray = new XrayAutoConfigService();
        foreach ($outbounds as $outbound) {
            if (!is_array($outbound) || isset($outbound['proxySettings']) || isset($outbound['sendThrough'])
                || !empty($outbound['mux']['enabled'])) {
                continue;
            }
            $stream = $outbound['streamSettings'] ?? ($modern ? [] : null);
            if (!is_array($stream) || isset($stream['sockopt']) || isset($stream['address']) || isset($stream['port'])) {
                continue;
            }
            $settings = $outbound['settings'] ?? [];
            $tag = $outbound['tag'] ?? $profile['remarks'] ?? '';
            $label = is_string($tag) ? mb_substr($tag, 0, 160) : '';
            if (($extended || $modern) && ($outbound['protocol'] ?? null) === 'hysteria') {
                $uri = $this->hysteria($settings, $stream, $label);
                if ($uri !== null) {
                    yield $uri;
                }
                continue;
            }
            $protocol = $outbound['protocol'] ?? null;
            if ($protocol !== 'vless') {
                if ($modern && in_array($protocol, ['vmess', 'trojan', 'shadowsocks'], true) && is_array($settings)) {
                    yield from $this->otherUris($protocol, $settings, $stream, $label);
                }
                continue;
            }
            $params = $this->streamParameters($stream, $extended, $modern);
            if ($params === null || !is_array($settings)) {
                continue;
            }
            if (isset($settings['address'])) {
                $peers = [[
                    'address' => $settings['address'],
                    'port' => $settings['port'] ?? null,
                    'users' => [$settings],
                ]];
            } else {
                $peers = $settings['vnext'] ?? [];
            }
            if (!is_array($peers)) {
                continue;
            }
            foreach ($peers as $peer) {
                if (!is_array($peer)) {
                    continue;
                }
                $address = $peer['address'] ?? null;
                $port = filter_var($peer['port'] ?? null, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1, 'max_range' => 65535],
                ]);
                $users = $peer['users'] ?? null;
                if (!is_string($address) || $port === false || !is_array($users)) {
                    continue;
                }
                if (!XrayExtendedTransport::host(trim($address, '[]'))) {
                    continue;
                }
                foreach ($users as $user) {
                    if (!is_array($user) || !is_string($user['id'] ?? null)) {
                        continue;
                    }
                    $query = $params + ['encryption' => $user['encryption'] ?? 'none'];
                    if (isset($user['flow']) && $user['flow'] !== '') {
                        $query['flow'] = $user['flow'];
                    }
                    if (count(array_filter($query, 'is_string')) !== count($query)) {
                        continue;
                    }
                    $uri = 'vless://' . rawurlencode($user['id']) . '@' . self::uriHost($address) . ':' . $port . '?'
                        . http_build_query($query, '', '&', PHP_QUERY_RFC3986) . '#' . rawurlencode($label);
                    if ($xray->diagnose([$uri], ['extended_transports' => $extended, 'multiprotocol' => $modern])['compatible'] === 1) {
                        yield $uri;
                    }
                }
            }
        }
    }

    private function streamParameters(array $stream, bool $extended, bool $modern): ?array
    {
        $type = $stream['method'] ?? $stream['network'] ?? 'tcp';
        $security = $stream['security'] ?? ($modern ? 'none' : '');
        if ($modern && (!is_string($type) || !is_string($security)
            || array_diff(array_keys($stream), ['method', 'network', 'security', 'rawSettings', 'tcpSettings', 'grpcSettings',
                'wsSettings', 'httpupgradeSettings', 'xhttpSettings', 'splithttpSettings', 'realitySettings', 'tlsSettings', 'finalmask']) !== [])) {
            return null;
        }
        $params = ['type' => $type, 'security' => $security];
        if (in_array($type, ['raw', 'tcp'], true)) {
            $raw = $stream['rawSettings'] ?? $stream['tcpSettings'] ?? [];
            if (($raw['header']['type'] ?? 'none') !== 'none' || (!$modern && $security !== 'reality') || ($modern && array_diff(array_keys((array)$raw), ['header']) !== [])) {
                return null;
            }
        } elseif (($extended || $modern) && $type === 'grpc') {
            $grpc = $stream['grpcSettings'] ?? [];
            if ($modern && (!is_array($grpc) || array_diff(array_keys($grpc), ['serviceName', 'authority', 'multiMode']) !== [])) {
                return null;
            }
            $params += ['serviceName' => $grpc['serviceName'] ?? '', 'authority' => $grpc['authority'] ?? '',
                'mode' => !empty($grpc['multiMode']) ? 'multi' : 'gun'];
        } elseif ($modern && in_array($type, ['ws', 'websocket', 'httpupgrade'], true)) {
            $type = $params['type'] = $type === 'websocket' ? 'ws' : $type;
            $http = $stream[$type . 'Settings'] ?? [];
            if (!is_array($http) || array_diff(array_keys($http), ['path', 'host', 'headers', 'acceptProxyProtocol']) !== []
                || !empty($http['acceptProxyProtocol'])) {
                return null;
            }
            $params += ['path' => $http['path'] ?? '/', 'host' => $http['host'] ?? ''];
            $headers = $http['headers'] ?? [];
            if (is_array($headers)) {
                foreach ($headers as $name => $value) {
                    if (strtolower((string)$name) === 'host') {
                        if ($params['host'] !== '' && $params['host'] !== $value) {
                            return null;
                        }
                        $params['host'] = $value;
                        unset($headers[$name]);
                    }
                }
            }
            if ($headers !== []) {
                $params['headers'] = json_encode($headers, JSON_THROW_ON_ERROR);
            }
        } elseif (($extended || $modern) && in_array($type, ['xhttp', 'splithttp'], true)) {
            $xhttp = $stream['xhttpSettings'] ?? $stream['splithttpSettings'] ?? [];
            if (!is_array($xhttp) || (!$modern && (isset($xhttp['extra']) || isset($xhttp['downloadSettings']) || !empty($xhttp['headers'])))) {
                return null;
            }
            $params += ['path' => $xhttp['path'] ?? '/', 'host' => $xhttp['host'] ?? '', 'mode' => $xhttp['mode'] ?? 'auto'];
            if ($modern) {
                $extra = $xhttp['extra'] ?? [];
                $fields = array_diff_key($xhttp, array_flip(['host', 'path', 'mode', 'extra']));
                if (!is_array($extra) || array_intersect_key($extra, $fields) !== []) {
                    return null;
                }
                $params['extra'] = json_encode((object)($extra + $fields), JSON_THROW_ON_ERROR);
            } elseif (isset($xhttp['xPaddingBytes'])) {
                $params['x_padding_bytes'] = $xhttp['xPaddingBytes'];
            }
        } else {
            return null;
        }
        if ($security === 'reality' && is_array($reality = $stream['realitySettings'] ?? null)) {
            if (isset($stream['finalmask']) || array_diff(array_keys($reality),
                ['serverName', 'fingerprint', 'password', 'publicKey', 'shortId', 'spiderX', 'mldsa65Verify', 'show']) !== []) {
                return null;
            }
            $params += [
                'sni' => $reality['serverName'] ?? '', 'fp' => $reality['fingerprint'] ?? 'chrome',
                'pbk' => $reality['password'] ?? $reality['publicKey'] ?? '', 'sid' => $reality['shortId'] ?? '',
            ];
            foreach (['spiderX' => 'spx', 'mldsa65Verify' => 'pqv'] as $field => $param) {
                if (array_key_exists($field, $reality)) {
                    $params[$param] = $reality[$field];
                }
            }
            return $params;
        }
        $tls = $stream['tlsSettings'] ?? [];
        if ($modern && $security === 'none' && $tls === [] && !isset($stream['finalmask']) && !isset($stream['realitySettings'])) {
            return $params;
        }
        if ((!$extended && !$modern) || $security !== 'tls' || !$this->simpleTls($tls)) {
            return null;
        }
        foreach (['serverName' => 'sni', 'fingerprint' => 'fp', 'verifyPeerCertByName' => 'vcn'] as $field => $param) {
            if (!empty($tls[$field])) {
                $params[$param] = $tls[$field];
            }
        }
        if (!empty($tls['alpn'])) {
            $params['alpn'] = implode(',', $tls['alpn']);
        }
        if (isset($tls['pinnedPeerCertSha256'])) {
            $params['pcs'] = $tls['pinnedPeerCertSha256'];
        }
        if (isset($stream['finalmask'])) {
            if (!in_array($type, ['xhttp', 'splithttp'], true) || ($tls['alpn'] ?? []) !== ['h3']
                || XrayExtendedTransport::finalMask($stream['finalmask']) === null) {
                return null;
            }
            $params['fm'] = json_encode($stream['finalmask'], JSON_THROW_ON_ERROR);
        }
        return $params;
    }

    private function otherUris(string $protocol, array $settings, array $stream, string $label): iterable
    {
        $params = $this->streamParameters($stream, true, true);
        if ($params === null || array_filter($params, static fn(mixed $value): bool => !is_string($value))) {
            return;
        }

        $peers = isset($settings['address'])
            ? [$settings]
            : ($settings[$protocol === 'vmess' ? 'vnext' : 'servers'] ?? []);
        foreach (is_array($peers) ? $peers : [] as $peer) {
            if (!is_array($peer) || !is_string($peer['address'] ?? null)) {
                continue;
            }
            $address = trim($peer['address'], '[]');
            $port = filter_var($peer['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            if ($port === false || !XrayExtendedTransport::host($address)) {
                continue;
            }
            if ($protocol === 'vmess') {
                $users = $peer['users'] ?? [$peer];
                foreach (is_array($users) ? $users : [] as $user) {
                    if (!is_array($user) || !is_string($user['id'] ?? null) || (int)($user['level'] ?? 0) !== 0
                        || !empty($user['experiments'])) {
                        continue;
                    }
                    $data = ['v' => '2', 'ps' => $label, 'add' => $address, 'port' => $port, 'id' => $user['id'],
                        'aid' => $user['alterId'] ?? 0, 'scy' => $user['security'] ?? 'auto',
                        'net' => $params['type'], 'tls' => $params['security']];
                    $uri = 'vmess://' . base64_encode(json_encode(
                        $data + array_diff_key($params, ['type' => true, 'security' => true]), JSON_THROW_ON_ERROR
                    ));
                    if (is_array(XrayLinkOutbound::parse($uri, '', false))) {
                        yield $uri;
                    }
                }
                continue;
            }
            if (!is_string($peer['password'] ?? null) || (int)($peer['level'] ?? 0) !== 0) {
                continue;
            }
            $credential = rawurlencode($peer['password']);
            if ($protocol === 'shadowsocks') {
                if (!is_string($peer['method'] ?? null)) {
                    continue;
                }
                $credential = rtrim(strtr(base64_encode($peer['method'] . ':' . $peer['password']), '+/', '-_'), '=');
            }
            $scheme = $protocol === 'shadowsocks' ? 'ss' : 'trojan';
            $query = $scheme === 'ss' && $params === ['type' => 'tcp', 'security' => 'none'] ? '' : '?'
                . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
            $uri = $scheme . '://' . $credential . '@' . self::uriHost($address) . ':' . $port . $query . '#' . rawurlencode($label);
            if (is_array(XrayLinkOutbound::parse($uri, '', false))) {
                yield $uri;
            }
        }
    }

    private static function uriHost(string $address): string
    {
        $address = trim($address, '[]');
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $address . ']' : $address;
    }

    private function hysteria(mixed $settings, array $stream, string $label): ?string
    {
        $hysteria = $stream['hysteriaSettings'] ?? [];
        $tls = $stream['tlsSettings'] ?? [];
        $address = $settings['address'] ?? null;
        $port = filter_var($settings['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (($settings['version'] ?? null) !== 2 || ($hysteria['version'] ?? null) !== 2
            || ($stream['method'] ?? $stream['network'] ?? '') !== 'hysteria' || ($stream['security'] ?? '') !== 'tls'
            || !is_string($address) || !XrayExtendedTransport::host(trim($address, '[]'))
            || $port === false || !is_string($hysteria['auth'] ?? null) || !$this->simpleTls($tls, true)
            || !in_array($tls['alpn'] ?? ['h3'], [['h3'], []], true)) {
            return null;
        }
        $params = ['sni' => $tls['serverName'] ?? $address];
        foreach (['fingerprint' => 'fp', 'verifyPeerCertByName' => 'vcn'] as $name => $key) {
            if (isset($tls[$name])) {
                $params[$key] = $tls[$name];
            }
        }
        if (isset($tls['pinnedPeerCertSha256'])) {
            $params['pinSHA256'] = $tls['pinnedPeerCertSha256'];
        }
        if (!empty($tls['allowInsecure'])) {
            $params['insecure'] = '1';
        }
        if (isset($stream['finalmask'])) {
            $input = $stream['finalmask'];
            if (is_array($input) && is_array($input['udp'] ?? null) && $input['udp'] !== []) {
                $last = end($input['udp']);
                if (($last['type'] ?? null) === 'udphop') {
                    $hop = $last['settings'] ?? [];
                    if (!is_array($hop) || ($hop['mode'] ?? '') !== 'intervallocal,intervalremote'
                        || array_diff(array_keys($hop), ['mode', 'remotePorts']) !== []
                        || !is_string($hop['remotePorts'] ?? null)) {
                        return null;
                    }
                    $params['mport'] = $hop['remotePorts'];
                    array_pop($input['udp']);
                    if ($input['udp'] === []) {
                        unset($input['udp']);
                    }
                }
            }
            $mask = XrayExtendedTransport::finalMask($input);
            if ($mask === null) {
                return null;
            }
            $udp = $mask['udp'] ?? [];
            if (($udp[0]['type'] ?? null) === 'salamander') {
                $params += ['obfs' => 'salamander', 'obfs-password' => $udp[0]['settings']['password']];
                unset($mask['udp']);
            }
            if ($mask !== []) {
                $params['fm'] = json_encode($mask, JSON_THROW_ON_ERROR);
            }
        }
        $uri = 'hysteria2://' . rawurlencode($hysteria['auth']) . '@' . self::uriHost($address) . ':' . $port . '?'
            . http_build_query($params, '', '&', PHP_QUERY_RFC3986) . '#' . rawurlencode($label);
        return is_array(XrayExtendedTransport::hysteria($uri, '', false)) ? $uri : null;
    }

    private function simpleTls(mixed $tls, bool $allowPinned = false): bool
    {
        return is_array($tls) && (empty($tls['allowInsecure']) || ($allowPinned && !empty($tls['pinnedPeerCertSha256'])))
            && array_diff(array_keys($tls), ['serverName', 'fingerprint', 'allowInsecure', 'alpn', 'pinnedPeerCertSha256', 'verifyPeerCertByName']) === []
            && (!isset($tls['pinnedPeerCertSha256']) || is_string($tls['pinnedPeerCertSha256']))
            && (!isset($tls['serverName']) || is_string($tls['serverName']))
            && (!isset($tls['verifyPeerCertByName']) || is_string($tls['verifyPeerCertByName']))
            && (!isset($tls['alpn']) || (is_array($tls['alpn']) && array_filter($tls['alpn'], 'is_string') === $tls['alpn']));
    }
}
