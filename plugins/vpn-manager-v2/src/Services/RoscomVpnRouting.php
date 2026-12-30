<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Support\HappRoutingProfile;

final class RoscomVpnRouting
{
    public function source(): array
    {
        return json_decode(file_get_contents(dirname(__DIR__, 2) . '/resources/roscomvpn-routing.json'), true, 32, JSON_THROW_ON_ERROR);
    }

    public function headers(bool $incy): array
    {
        $source = $this->source();
        // Full JSON loads original assets. Keep profile rules for Geo discovery.
        $source['UseChunkFiles'] = 'false';
        $link = (new HappRoutingProfile())->normalize(json_encode($source, JSON_THROW_ON_ERROR), $incy);
        return $incy ? ['routing' => $link]
            : ['routing' => $link, 'routing-enable' => 'true', 'dns-from-json-enable' => 'true'];
    }

    public function apply(array $profile, array $settings): array
    {
        $source = $this->source();
        $preserve = !empty($settings['preserve_roscom_balancer']);
        $balancers = $profile['routing']['balancers'];
        $profile['outbounds'][] = ['tag' => 'direct', 'protocol' => 'freedom',
            'settings' => ['domainStrategy' => 'UseIP', 'finalRules' => [[
                'action' => 'block', 'ip' => [$source['RemoteDNSIP']], 'port' => '443',
            ]]]];
        // Even a client that injects a Direct rule for Google DNS cannot leak
        // it through freedom. The supported path remains the auto balancer.
        $auto = ['balancerTag' => $preserve ? $balancers[0]['tag'] : 'auto'];
        $direct = ['outboundTag' => 'direct'];
        $block = ['outboundTag' => 'vpn-block'];
        $rule = static fn(array $target, array $conditions): array => ['type' => 'field'] + $conditions + $target;
        $rules = [
            $rule($direct, ['inboundTag' => ['dns-domestic'], 'ip' => [$source['DomesticDNSIP']], 'port' => '443', 'network' => 'tcp']),
            $rule($auto, ['inboundTag' => ['dns-remote'], 'ip' => [$source['RemoteDNSIP']], 'port' => '443', 'network' => 'tcp']),
            $rule($block, ['inboundTag' => ['dns-domestic', 'dns-remote']]),
            $rule(['outboundTag' => 'vpn-dns-out'], ['inboundTag' => ['vpn-socks'], 'network' => 'tcp,udp', 'port' => '53']),
        ];
        if (!empty($settings['roscom_block_quic'])) {
            $rules[] = $rule($block, ['inboundTag' => ['vpn-socks'], 'network' => 'udp', 'port' => '443']);
        }
        foreach (['Block' => $block, 'Proxy' => $auto, 'Direct' => $direct] as $group => $target) {
            if ($group === 'Proxy' && !empty($settings['roscom_extra_configuration'])) {
                $rules = [...$rules, ...(new XrayRoutingProfileService())->roscomRules($settings['roscom_extra_configuration'], $auto)];
            }
            if ($group === 'Proxy' && !empty($settings['roscom_force_ip_check'])) {
                $rules[] = $rule($auto, ['inboundTag' => ['vpn-socks'], 'domain' => [
                    'domain:2ip.ru', 'domain:ipinfo.io', 'domain:ifconfig.me', 'domain:icanhazip.com', 'domain:api.ipify.org',
                ]]);
            }
            foreach (['Sites' => 'domain', 'Ip' => 'ip'] as $suffix => $field) {
                if ($source[$group . $suffix] !== []) $rules[] = $rule($target, [$field => $source[$group . $suffix]]);
            }
        }
        $rules[] = $rule($auto, ['ip' => ['0.0.0.0/0', '::/0']]);
        $profile['routing'] = ['domainStrategy' => 'IPIfNonMatch', 'rules' => $rules, 'balancers' => $preserve ? $balancers : [[
            'tag' => 'auto', 'selector' => ['vpn-node-'], 'fallbackTag' => 'vpn-block', 'strategy' => ['type' => 'leastPing'],
        ]]];
        if (!empty($settings['roscom_route_only'])) {
            $profile['inbounds'][0]['sniffing'] = ['enabled' => true, 'destOverride' => ['http', 'tls', 'quic'], 'routeOnly' => true];
        }
        $profile['dns'] = ['hosts' => $source['DnsHosts'], 'queryStrategy' => 'UseIP', 'disableFallbackIfMatch' => true, 'servers' => [
            ['address' => $source['RemoteDNSDomain'], 'tag' => 'dns-remote',
                'domains' => array_values(array_unique(array_merge($source['BlockSites'], $source['ProxySites']))), 'finalQuery' => true],
            ['address' => $source['DomesticDNSDomain'], 'tag' => 'dns-domestic', 'domains' => $source['DirectSites'], 'skipFallback' => true],
        ]];
        if (!empty($settings['roscom_bootstrap'])) {
            $profile = $this->bootstrap($profile, $source);
        }
        foreach ($profile['outbounds'] as &$outbound) {
            if ($outbound['protocol'] === 'dns') $outbound['settings'] = ['nonIPQuery' => 'drop'];
        }
        unset($outbound);
        if (!$preserve) {
            unset($profile['burstObservatory']);
            $profile['observatory'] = ['subjectSelector' => ['vpn-node-'], 'probeUrl' => $settings['probe_url'],
                'probeInterval' => $settings['interval'] . 's', 'enableConcurrency' => true];
        }
        return $profile;
    }

    public static function bootstrapHost(string $address): bool
    {
        return str_contains($address, '.') && !str_ends_with($address, '.')
            && filter_var($address, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && !preg_match('/\.(localhost|local|internal|onion|invalid|test)$/i', $address);
    }

    private function bootstrap(array $profile, array $source): array
    {
        $domains = [];
        foreach ($profile['outbounds'] as $outbound) {
            $peer = $outbound['settings']['vnext'][0] ?? $outbound['settings']['servers'][0] ?? $outbound['settings'] ?? [];
            $stream = $outbound['streamSettings'] ?? [];
            if (($stream['sockopt']['domainStrategy'] ?? '') === 'ForceIP') {
                $domains[] = 'full:' . strtolower($peer['address']);
            }
            $download = $stream['xhttpSettings']['downloadSettings'] ?? [];
            if (($download['sockopt']['domainStrategy'] ?? '') === 'ForceIP') {
                $domains[] = 'full:' . strtolower($download['address']);
            }
        }
        if ($domains === []) {
            return $profile;
        }
        array_unshift($profile['dns']['servers'], [
            'address' => $source['DomesticDNSDomain'], 'tag' => 'dns-bootstrap',
            'domains' => array_values(array_unique($domains)), 'skipFallback' => true, 'finalQuery' => true,
            'unexpectedIPs' => ['geoip:private'],
        ]);
        array_unshift($profile['routing']['rules'],
            ['type' => 'field', 'inboundTag' => ['dns-bootstrap'], 'ip' => [$source['DomesticDNSIP']], 'port' => '443',
                'network' => 'tcp', 'outboundTag' => 'direct'],
            ['type' => 'field', 'inboundTag' => ['dns-bootstrap'], 'outboundTag' => 'vpn-block']
        );
        return $profile;
    }
}
