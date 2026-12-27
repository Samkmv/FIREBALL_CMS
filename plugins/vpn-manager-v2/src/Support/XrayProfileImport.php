<?php

namespace Fireball\VpnManagerV2\Support;

use Fireball\VpnManagerV2\Services\XrayAutoConfigService;

final class XrayProfileImport
{
    /** Project only supported outbound fields into the existing encrypted URI snapshot format. */
    public function uris(array $profile): iterable
    {
        $outbounds = $profile['outbounds'] ?? null;
        if (!is_array($outbounds) || !array_is_list($outbounds)) {
            return;
        }
        $xray = new XrayAutoConfigService();
        foreach ($outbounds as $outbound) {
            if (!is_array($outbound) || ($outbound['protocol'] ?? null) !== 'vless') {
                continue;
            }
            $stream = $outbound['streamSettings'] ?? null;
            $network = $stream['network'] ?? 'tcp';
            $reality = $stream['realitySettings'] ?? null;
            $raw = $stream['rawSettings'] ?? $stream['tcpSettings'] ?? [];
            if (!is_array($stream) || !in_array($network, ['tcp', 'raw'], true) || !is_array($reality)
                || !is_array($raw) || ($raw['header']['type'] ?? 'none') !== 'none'
                || ($stream['security'] ?? null) !== 'reality'
                || isset($stream['sockopt']) || isset($stream['finalmask']) || isset($outbound['proxySettings'])
                || !empty($outbound['mux']['enabled'])) {
                continue;
            }
            $settings = $outbound['settings'] ?? [];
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
                    $params = [
                        'type' => $network,
                        'security' => 'reality',
                        'encryption' => $user['encryption'] ?? 'none',
                        'sni' => $reality['serverName'] ?? '',
                        'fp' => $reality['fingerprint'] ?? 'chrome',
                        'pbk' => $reality['password'] ?? $reality['publicKey'] ?? '',
                        'sid' => $reality['shortId'] ?? '',
                    ];
                    if (isset($user['flow']) && $user['flow'] !== '') {
                        $params['flow'] = $user['flow'];
                    }
                    foreach (['spiderX' => 'spx', 'mldsa65Verify' => 'pqv'] as $field => $param) {
                        if (array_key_exists($field, $reality)) {
                            $params[$param] = $reality[$field];
                        }
                    }
                    if (count(array_filter($params, 'is_string')) !== count($params)) {
                        continue;
                    }
                    $tag = $outbound['tag'] ?? $profile['remarks'] ?? '';
                    $label = is_string($tag) ? mb_substr($tag, 0, 160) : '';
                    $uri = 'vless://' . rawurlencode($user['id']) . '@' . $address . ':' . $port . '?'
                        . http_build_query($params, '', '&', PHP_QUERY_RFC3986) . '#' . rawurlencode($label);
                    if ($xray->diagnose([$uri], [])['compatible'] === 1) {
                        yield $uri;
                    }
                }
            }
        }
    }
}
