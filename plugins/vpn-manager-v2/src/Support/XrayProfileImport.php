<?php

namespace Fireball\VpnManagerV2\Support;

use Fireball\VpnManagerV2\Services\XrayAutoConfigService;

final class XrayProfileImport
{
    /** Project only supported outbound fields into the existing encrypted URI snapshot format. */
    public function uris(array $profile, bool $extended = false): iterable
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
            $stream = $outbound['streamSettings'] ?? null;
            if (!is_array($stream) || isset($stream['sockopt']) || isset($stream['address']) || isset($stream['port'])) {
                continue;
            }
            $settings = $outbound['settings'] ?? [];
            $tag = $outbound['tag'] ?? $profile['remarks'] ?? '';
            $label = is_string($tag) ? mb_substr($tag, 0, 160) : '';
            if ($extended && ($outbound['protocol'] ?? null) === 'hysteria') {
                $uri = $this->hysteria($settings, $stream, $label);
                if ($uri !== null) {
                    yield $uri;
                }
                continue;
            }
            if (($outbound['protocol'] ?? null) !== 'vless') {
                continue;
            }
            $params = $this->vlessParameters($stream, $extended);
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
                if (!filter_var($address, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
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
                    $uri = 'vless://' . rawurlencode($user['id']) . '@' . $address . ':' . $port . '?'
                        . http_build_query($query, '', '&', PHP_QUERY_RFC3986) . '#' . rawurlencode($label);
                    if ($xray->diagnose([$uri], ['extended_transports' => $extended])['compatible'] === 1) {
                        yield $uri;
                    }
                }
            }
        }
    }

    private function vlessParameters(array $stream, bool $extended): ?array
    {
        $type = $stream['method'] ?? $stream['network'] ?? 'tcp';
        $security = $stream['security'] ?? '';
        $params = ['type' => $type, 'security' => $security];
        if (in_array($type, ['raw', 'tcp'], true)) {
            $raw = $stream['rawSettings'] ?? $stream['tcpSettings'] ?? [];
            if (($raw['header']['type'] ?? 'none') !== 'none' || $security !== 'reality') {
                return null;
            }
        } elseif ($extended && $type === 'grpc') {
            $grpc = $stream['grpcSettings'] ?? [];
            $params += ['serviceName' => $grpc['serviceName'] ?? '', 'authority' => $grpc['authority'] ?? '',
                'mode' => !empty($grpc['multiMode']) ? 'multi' : 'gun'];
        } elseif ($extended && in_array($type, ['xhttp', 'splithttp'], true)) {
            $xhttp = $stream['xhttpSettings'] ?? $stream['splithttpSettings'] ?? [];
            if (isset($xhttp['extra']) || isset($xhttp['downloadSettings']) || !empty($xhttp['headers'])) {
                return null;
            }
            $params += ['path' => $xhttp['path'] ?? '/', 'host' => $xhttp['host'] ?? '', 'mode' => $xhttp['mode'] ?? 'auto'];
            if (isset($xhttp['xPaddingBytes'])) {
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
        if (!$extended || $security !== 'tls' || !$this->simpleTls($tls)) {
            return null;
        }
        foreach (['serverName' => 'sni', 'fingerprint' => 'fp'] as $field => $param) {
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

    private function hysteria(mixed $settings, array $stream, string $label): ?string
    {
        $hysteria = $stream['hysteriaSettings'] ?? [];
        $tls = $stream['tlsSettings'] ?? [];
        $address = $settings['address'] ?? null;
        $port = filter_var($settings['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (($settings['version'] ?? null) !== 2 || ($hysteria['version'] ?? null) !== 2
            || ($stream['method'] ?? $stream['network'] ?? '') !== 'hysteria' || ($stream['security'] ?? '') !== 'tls'
            || !is_string($address) || !filter_var($address, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || $port === false || !is_string($hysteria['auth'] ?? null) || !$this->simpleTls($tls)
            || !in_array($tls['alpn'] ?? ['h3'], [['h3'], []], true) || !empty($tls['fingerprint'])) {
            return null;
        }
        $params = ['sni' => $tls['serverName'] ?? $address];
        if (isset($tls['pinnedPeerCertSha256'])) {
            $params['pinSHA256'] = $tls['pinnedPeerCertSha256'];
        }
        if (isset($stream['finalmask'])) {
            $mask = XrayExtendedTransport::finalMask($stream['finalmask']);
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
        $uri = 'hysteria2://' . rawurlencode($hysteria['auth']) . '@' . $address . ':' . $port . '?'
            . http_build_query($params, '', '&', PHP_QUERY_RFC3986) . '#' . rawurlencode($label);
        return is_array(XrayExtendedTransport::hysteria($uri, '', false)) ? $uri : null;
    }

    private function simpleTls(mixed $tls): bool
    {
        return is_array($tls) && empty($tls['allowInsecure'])
            && array_diff(array_keys($tls), ['serverName', 'fingerprint', 'allowInsecure', 'alpn', 'pinnedPeerCertSha256']) === []
            && (!isset($tls['pinnedPeerCertSha256']) || is_string($tls['pinnedPeerCertSha256']))
            && (!isset($tls['serverName']) || is_string($tls['serverName']))
            && (!isset($tls['alpn']) || (is_array($tls['alpn']) && array_filter($tls['alpn'], 'is_string') === $tls['alpn']));
    }
}
