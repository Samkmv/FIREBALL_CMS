<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Exceptions\VpnConfigValidationException;
use Fireball\VpnManagerV2\Support\XrayExtendedTransport;

final class XrayAutoConfigService
{
    private const NODE_PREFIX = 'vpn-node-';
    private const BLOCK = 'vpn-block';
    private const BALANCER = 'vpn-auto';
    private const DNS = 'vpn-dns';
    private const REALITY_LINK_CAPABILITY = 'support-x25519mlkem768';

    /** Each array entry is a complete independently runnable Xray profile. */
    public function buildProfiles(array $uris, array $settings, string $name, array $manualUris = []): array
    {
        $result = $this->build($uris, $settings, $name);
        $result['profiles'] = [$result['profile']];
        $result['manual_count'] = 0;
        $result['manual_skipped'] = 0;
        $names = [$name => true];
        if (empty($settings['manual_servers'])) return $result;
        foreach (array_values(array_unique($manualUris)) as $index => $uri) {
            $label = rawurldecode((string)(parse_url($uri, PHP_URL_FRAGMENT) ?? ''));
            $label = trim(preg_replace('/[\x00-\x1f\x7f]/u', '', $label) ?? '');
            if ($label === '') $label = 'VPN #' . ($index + 1);
            $single = $this->build([$uri], $settings, mb_substr($label, 0, 160));
            if ($single['count'] !== 1) {
                $result['manual_skipped']++;
                continue;
            }
            $profile = $single['profile'];
            if (isset($names[$profile['remarks']])) {
                $address = (string)parse_url($uri, PHP_URL_HOST) . ':' . (int)parse_url($uri, PHP_URL_PORT);
                $profile['remarks'] = mb_substr($profile['remarks'], 0, 100) . ' · ' . $address;
                $base = $profile['remarks'];
                for ($suffix = 2; isset($names[$profile['remarks']]); $suffix++) {
                    $profile['remarks'] = $base . ' #' . $suffix;
                }
            }
            $names[$profile['remarks']] = true;
            // The primary outbound is the selected server, not a placeholder.
            // One-node selector/observatory can never switch to another server.
            $primary = $profile['outbounds'][1];
            $profile['outbounds'] = array_merge([$primary], array_values(array_filter(
                $profile['outbounds'], static fn(array $o): bool => $o['tag'] !== $primary['tag']
            )));
            $result['profiles'][] = $profile;
            $result['manual_count']++;
        }
        return $result;
    }

    public function subscriptionUris(array $subscription, array $nodes, array $settings, VpnSubscriptionBuilder $builder, bool $allowExternal): array
    {
        $nodes = self::eligibleNodes($nodes, $settings);
        return $builder->build($subscription, $nodes, includeExternal: $allowExternal && $settings['include_external']);
    }

    public static function eligibleNodes(array $nodes, array $settings): array
    {
        return array_filter($nodes, static fn(array $node): bool => empty($node['maintenance_mode'])
            && ($settings['servers'] === [] || in_array((int)$node['server_id'], $settings['servers'], true)));
    }

    public function redactedProfiles(array $profiles): array
    {
        array_walk_recursive($profiles, static function (mixed &$value, string|int $key): void {
            if (in_array($key, ['id', 'auth', 'password', 'publicKey', 'shortId', 'mldsa65Verify',
                'spiderX', 'probeUrl', 'destination', 'path', 'serviceName'], true)) {
                $value = '[redacted]';
            }
        });
        return $profiles;
    }

    public function peerIdentity(string $uri, array $settings): ?string
    {
        $outbound = $this->outbound($uri, '', ($settings['routing'] ?? '') === 'roscomvpn', !empty($settings['extended_transports']));
        return is_array($outbound) ? $this->outboundKey($outbound) : null;
    }

    private function outboundKey(array $outbound): string
    {
        return hash('sha256', serialize(array_diff_key($outbound, ['tag' => true])));
    }

    /** Return compatibility counts without returning addresses or credentials. */
    public function diagnose(array $uris, array $settings): array
    {
        $requiresIp = ($settings['routing'] ?? 'none') === 'roscomvpn';
        $compatible = 0;
        $reasons = [];
        $seen = [];
        foreach ($uris as $uri) {
            $result = $this->uniqueOutbound($uri, '', $requiresIp, $seen, !empty($settings['extended_transports']));
            if (is_array($result)) {
                $compatible++;
            } else {
                $reasons[$result] = ($reasons[$result] ?? 0) + 1;
            }
        }

        return ['compatible' => $compatible, 'total' => count($uris), 'reasons' => $reasons];
    }

    /** @param list<string> $uris Already authorized and filtered subscription entries. */
    public function build(array $uris, array $settings, string $name, array $weights = []): array
    {
        $outbounds = [['tag' => self::BLOCK, 'protocol' => 'blackhole']];
        $count = 0;
        $requiresIp = ($settings['routing'] ?? 'none') === 'roscomvpn';
        $legacyRoscom = $requiresIp && empty($settings['preserve_roscom_balancer']);
        $priority = !$legacyRoscom && $settings['strategy'] === 'primaryReserve';
        $primary = array_fill_keys($settings['primary_uris'] ?? [], true);
        $reserve = array_fill_keys($settings['fallback_uris'] ?? [], true);
        $seen = [];
        $costs = [];
        $fallback = self::BLOCK;
        foreach ($uris as $uri) {
            $isPrimary = isset($primary[$uri]);
            $isReserve = !$legacyRoscom && (!$priority || !$isPrimary)
                && $fallback === self::BLOCK && isset($reserve[$uri]);
            if ($priority && !$isPrimary && !$isReserve) {
                continue;
            }
            $outbound = $this->uniqueOutbound(
                $uri, self::NODE_PREFIX . ($count + 1), $requiresIp, $seen, !empty($settings['extended_transports'])
            );
            if (is_array($outbound)) {
                if ($isReserve) {
                    $outbound['tag'] = $fallback = 'vpn-reserve';
                }
                if (!empty($settings['flat_vless']) && $outbound['protocol'] === 'vless') {
                    $peer = $outbound['settings']['vnext'][0];
                    $outbound['settings'] = ['address' => $peer['address'], 'port' => $peer['port']] + $peer['users'][0];
                }
                $outbounds[] = $outbound;
                if ($outbound['tag'] !== 'vpn-reserve' && isset($weights[$uri])) {
                    $costs[] = ['match' => '^' . $outbound['tag'] . '$', 'value' => $weights[$uri], 'regexp' => true];
                }
                $count++;
            }
        }
        $profile = [
            'remarks' => $name,
            'log' => ['access' => 'none', 'loglevel' => 'warning'],
            'inbounds' => [[
                'tag' => 'vpn-socks',
                'listen' => '127.0.0.1',
                'port' => 10808,
                'protocol' => 'socks',
                'settings' => ['auth' => 'noauth', 'udp' => true],
            ]],
            'outbounds' => $outbounds,
            'routing' => ['domainStrategy' => 'AsIs', 'rules' => []],
        ];
        if ($count === 0) {
            return ['profile' => $profile, 'count' => 0, 'skipped' => count($uris)];
        }

        $selector = [self::NODE_PREFIX];
        $leastLoad = $settings['strategy'] === 'leastLoad';
        $strategy = ['type' => $settings['strategy'] === 'primaryReserve' ? 'leastPing' : $settings['strategy']];
        if ($leastLoad) {
            $strategy['settings'] = [
                'expected' => min($settings['expected'] ?? 1, max(1, $count - (int)($fallback !== self::BLOCK))),
                'tolerance' => ($settings['tolerance_percent'] ?? 34) / 100,
            ];
            if (!empty($settings['max_rtt'])) {
                $strategy['settings']['maxRTT'] = $settings['max_rtt'] . 'ms';
            }
            if ($costs !== []) {
                $strategy['settings']['costs'] = $costs;
            }
        }
        $profile['dns'] = ['tag' => self::DNS, 'servers' => ['https://1.1.1.1/dns-query']];
        $profile['outbounds'][] = ['tag' => 'vpn-dns-out', 'protocol' => 'dns'];
        $profile['routing']['rules'] = [
            ['type' => 'field', 'inboundTag' => [self::DNS], 'balancerTag' => self::BALANCER],
            ['type' => 'field', 'inboundTag' => ['vpn-socks'], 'network' => 'tcp,udp', 'port' => '53', 'outboundTag' => 'vpn-dns-out'],
            ['type' => 'field', 'inboundTag' => ['vpn-socks'], 'network' => 'tcp,udp', 'balancerTag' => self::BALANCER],
        ];
        $profile['routing']['balancers'] = [[
            'tag' => self::BALANCER,
            'selector' => $selector,
            'fallbackTag' => $settings['fallback'] === 'first' ? self::NODE_PREFIX . '1' : $fallback,
            'strategy' => $strategy,
        ]];
        if ($leastLoad) {
            $profile['burstObservatory'] = [
                'subjectSelector' => $selector,
                'pingConfig' => [
                    'destination' => $settings['probe_url'],
                    'connectivity' => '',
                    'interval' => $settings['interval'] . 's',
                    'timeout' => $settings['timeout'] . 's',
                    'sampling' => $settings['sampling'] ?? 3,
                    'httpMethod' => 'GET',
                ],
            ];
        } else {
            $profile['observatory'] = [
                'subjectSelector' => $selector,
                'probeUrl' => $settings['probe_url'],
                'probeInterval' => $settings['interval'] . 's',
                'enableConcurrency' => true,
            ];
        }
        if (($settings['routing'] ?? 'none') === 'roscomvpn') {
            $profile = (new RoscomVpnRouting())->apply($profile, $settings);
        } elseif ((int)($settings['routing_profile_id'] ?? 0) > 0) {
            $editor = new XrayRoutingProfileService();
            $configuration = $editor->load((int)$settings['routing_profile_id']);
            if ($configuration !== null) {
                $profile = $editor->apply($profile, $configuration);
            }
        }
        return ['profile' => $profile, 'count' => $count, 'skipped' => count($uris) - $count];
    }

    private function uniqueOutbound(string $uri, string $tag, bool $requiresIp, array &$seen, bool $extended): array|string
    {
        $outbound = $this->outbound($uri, $tag, $requiresIp, $extended);
        if (is_string($outbound)) {
            return $outbound;
        }
        $key = $this->outboundKey($outbound);
        if (isset($seen[$key])) {
            return 'duplicate';
        }
        $seen[$key] = true;
        return $outbound;
    }

    /** @return array|string A usable outbound, or a credential-free rejection reason. */
    private function outbound(string $uri, string $tag, bool $requiresIp, bool $extended): array|string
    {
        if ($extended && in_array(strtolower((string)parse_url($uri, PHP_URL_SCHEME)), ['hysteria2', 'hy2'], true)) {
            return XrayExtendedTransport::hysteria($uri, $tag, $requiresIp);
        }
        if (!str_starts_with(strtolower($uri), 'vless://')) {
            return 'protocol';
        }
        $parts = parse_url($uri);
        if ($parts === false || isset($parts['pass'])) {
            return 'invalid';
        }
        $query = (string)($parts['query'] ?? '');
        if (substr_count($query, '&') > 20) {
            return 'options';
        }
        parse_str($query, $params);
        if (array_filter($params, 'is_array') !== []) {
            return 'invalid';
        }
        $network = $params['type'] ?? 'tcp';
        $network = $network === 'splithttp' ? 'xhttp' : $network;
        $transport = $extended ? (XrayExtendedTransport::VLESS_FIELDS[$network] ?? null) : null;
        $security = $params['security'] ?? '';
        if ($security !== 'reality' && !($transport !== null && $security === 'tls')) {
            return 'security';
        }
        if (($transport === null && !in_array($network, ['tcp', 'raw'], true)) || ($params['headerType'] ?? 'none') !== 'none') {
            return 'transport';
        }
        $supported = ['security', 'type', 'encryption', 'flow', 'sni', 'fp', 'headerType', ...($transport ?? [])];
        if ($security === 'reality') {
            $supported = [...$supported, 'pbk', 'sid', 'spx', 'pqv', self::REALITY_LINK_CAPABILITY];
            if (isset($params['alpn']) || isset($params['allowInsecure'])) {
                return 'options';
            }
        } elseif ($extended) {
            $supported[] = 'pcs';
            if ($network === 'xhttp' && ($params['alpn'] ?? '') === 'h3') {
                $supported[] = 'fm';
            }
        }
        // 3x-ui advertises this capability in share links. Native Xray negotiates it
        // through its REALITY fingerprint, without a separate JSON toggle.
        if (isset($params[self::REALITY_LINK_CAPABILITY])
            && !in_array($params[self::REALITY_LINK_CAPABILITY], ['true', '1'], true)) {
            return 'reality_capability';
        }
        if (($params['encryption'] ?? 'none') !== 'none') {
            return 'encryption';
        }
        if (!in_array($params['flow'] ?? '', $transport === null ? ['', 'xtls-rprx-vision'] : [''], true)) {
            return 'flow';
        }
        if (array_diff(array_keys($params), $supported) !== []) {
            return 'options';
        }
        try {
            (new VpnConfigValidator())->validateUri($uri);
        } catch (VpnConfigValidationException) {
            return 'invalid';
        }
        $address = trim($parts['host'], '[]');
        $stream = ['network' => $transport === null ? 'tcp' : $network, 'security' => $security];
        if ($transport !== null) {
            $specific = $network === 'grpc' ? XrayExtendedTransport::grpc($params) : XrayExtendedTransport::xhttp($params);
            if ($specific === null) {
                return 'transport';
            }
            $stream[$network . 'Settings'] = $specific;
        }
        if ($security === 'reality') {
            $reality = $this->realitySettings($params);
            if ($reality === null) {
                return 'reality';
            }
            $stream['realitySettings'] = $reality;
        } else {
            $tls = XrayExtendedTransport::tls($params, $address, $network === 'grpc' ? ['h2'] : ['h2', 'h3', 'http/1.1']);
            if ($tls === null) {
                return 'security';
            }
            $stream['tlsSettings'] = $tls;
            if (isset($params['fm'])) {
                $mask = XrayExtendedTransport::finalMask(json_decode($params['fm'], true, 12));
                if ($mask === null || ($mask['quicParams']['congestion'] ?? '') === 'brutal') {
                    return 'options';
                }
                $stream['finalmask'] = $mask === [] ? (object)[] : $mask;
            }
        }
        if ($requiresIp && filter_var($address, FILTER_VALIDATE_IP) === false) {
            return 'domain'; // Avoid DNS bootstrap before the VPN becomes available.
        }
        $user = ['id' => rawurldecode($parts['user']), 'encryption' => 'none'];
        if (!empty($params['flow'])) {
            $user['flow'] = $params['flow'];
        }
        return [
            'tag' => $tag,
            'protocol' => 'vless',
            'settings' => ['vnext' => [[
                'address' => $address,
                'port' => $parts['port'],
                'users' => [$user],
            ]]],
            'streamSettings' => $stream,
        ];
    }

    private function realitySettings(array $params): ?array
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $params['pbk'] ?? '') !== 1
            || preg_match('/\A(?:[0-9a-fA-F]{2}){0,8}\z/D', $params['sid'] ?? '') !== 1
            || (($params['pqv'] ?? '') !== '' && preg_match('/\A[A-Za-z0-9_-]{2603}\z/D', $params['pqv']) !== 1)
            || (($params['spx'] ?? '') !== '' && (preg_match('~\A/(?!/)[^\x00-\x20\x7f]*\z~D', $params['spx']) !== 1
                || preg_match('/%(?![0-9a-f]{2})/i', $params['spx']) === 1))
            || filter_var($params['sni'] ?? '', FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || !in_array($params['fp'] ?? 'chrome', ['chrome', 'firefox', 'safari', 'ios', 'android',
                'edge', '360', 'qq', 'random', 'randomized'], true)) {
            return null;
        }
        $reality = [
            'serverName' => $params['sni'],
            'fingerprint' => $params['fp'] ?? 'chrome',
            'publicKey' => $params['pbk'], // Xray also accepts this alias on current cores.
            'shortId' => $params['sid'] ?? '',
        ];
        foreach (['spx' => 'spiderX', 'pqv' => 'mldsa65Verify'] as $uriKey => $configKey) {
            if (isset($params[$uriKey])) {
                $reality[$configKey] = $params[$uriKey];
            }
        }
        return $reality;
    }
}
