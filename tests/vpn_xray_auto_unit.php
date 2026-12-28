<?php

declare(strict_types=1);

use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Services\XrayAutoConfigService;
use Fireball\VpnManagerV2\Support\XrayAutoSettings;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Fireball\\VpnManagerV2\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__) . '/plugins/vpn-manager-v2/src/'
            . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
final class FireballPluginVpnManagerV2
{
    public static function t(string $key): string { return $key; }
}

$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$settings = XrayAutoSettings::defaults();
$builder = new XrayAutoConfigService();
$uris = [];
for ($i = 1; $i <= 3; $i++) {
    $key = rtrim(strtr(base64_encode(str_repeat(chr($i), 32)), '+/', '-_'), '=');
    $uris[] = sprintf('vless://00000000-0000-4000-8000-%012d@node%d.example:%d?security=reality&type=raw'
        . '&encryption=none&flow=xtls-rprx-vision&fp=chrome&sni=cover%d.example&pbk=%s&sid=0%d&spx=%%2F#Fixture',
        $i, $i, 443 + $i, $i, $key, $i);
}
$export = static function (string $strategy) use ($builder, $settings, $uris): array {
    return $builder->build($uris, array_replace($settings, ['strategy' => $strategy]), '⚡ Автовыбор');
};
$extendedUris = [
    str_replace('type=raw&encryption=none&flow=xtls-rprx-vision', 'type=grpc&serviceName=fixture', $uris[0]),
    'vless://00000000-0000-4000-8000-000000000011@node.example:443?security=tls&type=xhttp&path=%2Fedge&mode=stream-up&sni=cover.example',
    'hysteria2://fixture-user%3Afixture-pass@node.example:443?sni=cover.example',
    'hy2://fixture-auth@node.example:8443?sni=cover.example&obfs=salamander&obfs-password=fixture-mask',
];
$extendedSettings = array_replace($settings, ['extended_transports' => true, 'strategy' => 'leastLoad',
    'max_rtt' => 500, 'expected' => 2, 'sampling' => 4]);
$extended = $builder->build($extendedUris, $extendedSettings, 'Extended transports', [$extendedUris[0] => 4]);
if (($argv[1] ?? '') === 'extended') {
    echo json_encode($extended['profile'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
    return;
}
$check($builder->diagnose($extendedUris, $settings)['compatible'] === 0 && $extended['count'] === 4,
    'New transports are opt-in.');
$extendedOutbounds = $extended['profile']['outbounds'];
$check($extendedOutbounds[1]['streamSettings']['grpcSettings']['serviceName'] === 'fixture'
    && $extendedOutbounds[2]['streamSettings']['xhttpSettings']['mode'] === 'stream-up'
    && $extendedOutbounds[3]['streamSettings']['hysteriaSettings']['auth'] === 'fixture-user:fixture-pass'
    && $extendedOutbounds[4]['streamSettings']['finalmask']['udp'][0]['type'] === 'salamander',
    'Extended protocols produce distinct native Xray transport settings.');
$projected = iterator_to_array((new \Fireball\VpnManagerV2\Support\XrayProfileImport())->uris($extended['profile'], true));
$check(count($projected) === 4 && $builder->build($projected, $extendedSettings, 'Round trip')['count'] === 4,
    'Checked native Xray transports round-trip through the encrypted URI representation.');
$mask = ['quicParams' => ['keepAlivePeriod' => 12, 'maxIdleTimeout' => 45, 'congestion' => 'bbr', 'bbrProfile' => 'conservative'],
    'udp' => [['type' => 'xicmp', 'settings' => ['dgram' => true]]]];
$pin = str_repeat('ba', 32);
$modernUris = [
    $extendedUris[1] . '&alpn=h3&pcs=' . $pin . '&fm=' . rawurlencode(json_encode($mask)),
    $extendedUris[2] . '&pinSHA256=' . $pin . '&fm=' . rawurlencode(json_encode($mask)),
];
$modernSettings = array_replace($extendedSettings, ['flat_vless' => true]);
$modern = $builder->build($modernUris, $modernSettings, 'Pinned transports');
$modernOutbounds = $modern['profile']['outbounds'];
$check($modern['count'] === 2 && $modernOutbounds[1]['streamSettings']['tlsSettings']['pinnedPeerCertSha256'] === $pin
    && $modernOutbounds[2]['streamSettings']['finalmask'] === $mask
    && $modernOutbounds[1]['settings']['id'] === '00000000-0000-4000-8000-000000000011'
    && !isset($modernOutbounds[1]['settings']['vnext']), 'Modern wire format, pinning and guarded QUIC settings.');
$modernImport = iterator_to_array((new \Fireball\VpnManagerV2\Support\XrayProfileImport())->uris($modern['profile'], true));
$check($builder->build($modernImport, $modernSettings, 'Pinned transports')['profile'] === $modern['profile'],
    'Pinning and selected QUIC and XICMP settings survive a JSON import and export.');
$invalidMask = $mask;
$invalidMask['udp'][0]['settings']['ips'] = ['127.0.0.1'];
$check($builder->diagnose([$modernUris[0] . '&allowInsecure=true', $extendedUris[2] . '&fm='
    . rawurlencode(json_encode($invalidMask))], $modernSettings)['compatible'] === 0,
    'Private XICMP destinations and disabled TLS checks are rejected.');
if (($argv[1] ?? '') === 'modern') {
    echo json_encode($modern['profile'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
    return;
}
$incompatible = $builder->diagnose([
    str_replace('serviceName=fixture', 'serviceName=%0A', $extendedUris[0]),
    str_replace('mode=stream-up', 'mode=invalid', $extendedUris[1]),
    $extendedUris[2] . '&insecure=1',
    str_replace('obfs=salamander', 'obfs=unknown', $extendedUris[3]),
], $extendedSettings);
$check($incompatible['compatible'] === 0 && $incompatible['reasons'] === ['transport' => 3, 'security' => 1],
    'Invalid transports and insecure TLS are skipped individually.');
$preview = json_encode($builder->redactedProfiles([$extended['profile']]), JSON_THROW_ON_ERROR);
$check(!str_contains($preview, 'fixture-mask') && !str_contains($preview, 'fixture-auth')
    && !str_contains($preview, '00000000-0000') && str_contains($preview, '[redacted]'),
    'Administrative preview masks identity, authentication and transport passwords.');
$priority = $builder->build($uris, array_replace($settings, [
    'strategy' => 'primaryReserve', 'primary_uris' => [$uris[0]], 'fallback_uris' => [$uris[1]],
]), 'Priority')['profile'];
$check(array_column($priority['outbounds'], 'tag') === ['vpn-block', 'vpn-node-1', 'vpn-reserve', 'vpn-dns-out']
    && $priority['routing']['balancers'][0]['fallbackTag'] === 'vpn-reserve', 'Primary and single reserve use separate Xray targets');
foreach (['random', 'roundRobin'] as $name) {
    $strategyProfile = $export($name)['profile'];
    $check($strategyProfile['routing']['balancers'][0]['strategy'] === ['type' => $name]
        && isset($strategyProfile['observatory']) && $strategyProfile['routing']['balancers'][0]['fallbackTag'] === 'vpn-block',
        'Native Xray strategy uses observation and blocks on failure');
}
$routeEditor = new \Fireball\VpnManagerV2\Services\XrayRoutingProfileService();
$customRoute = $routeEditor->normalize(['rules' => [
    ['target' => 'block', 'domains' => 'bad.example'],
    ['target' => 'direct', 'domains' => 'bad.example'],
    ['target' => 'vpn', 'ips' => '192.0.2.0/24'],
    ['target' => 'direct', 'protocols' => 'quic', 'enabled' => false],
]]);
$routedFixture = $routeEditor->apply($export('leastPing')['profile'], $customRoute);
$check($routeEditor->shadowed($customRoute) === [[2, 1]]
    && $routedFixture['routing']['rules'][1]['outboundTag'] === 'vpn-dns-out'
    && $routedFixture['routing']['rules'][2]['domain'] === ['domain:bad.example']
    && $routedFixture['routing']['rules'][5]['ip'] === ['0.0.0.0/0', '::/0'], 'Rules preserve DNS and leave domain resolution for GeoIP');
$roscomFixture = $builder->build(array_map(static fn(string $uri): string => preg_replace('/@node[0-9]\.example:/', '@192.0.2.10:', $uri), $uris),
    array_replace($settings, ['routing' => 'roscomvpn', 'strategy' => 'leastLoad', 'preserve_roscom_balancer' => true,
        'interval' => 42, 'max_rtt' => 600]), 'RoscomVPN')['profile'];
$check($roscomFixture['routing']['balancers'][0]['strategy']['type'] === 'leastLoad'
    && $roscomFixture['routing']['balancers'][0]['strategy']['settings']['maxRTT'] === '600ms'
    && $roscomFixture['burstObservatory']['pingConfig']['interval'] === '42s'
    && $roscomFixture['routing']['rules'][1]['balancerTag'] === 'vpn-auto', 'Opt-in RoscomVPN leaves balance and health checking intact');

$linkedRoute = $routeEditor->normalize(['rules' => [
    ['target' => 'group:9', 'domains' => 'linked.example'],
    ['target' => 'group:10', 'domains' => 'missing.example'],
]]);
$linkedFixture = static function (bool $flat) use ($routeEditor, $builder, $settings, $uris, $linkedRoute): array {
    $base = array_replace($settings, ['flat_vless' => $flat, 'strategy' => 'leastLoad']);
    return $routeEditor->apply(
        $builder->build([$uris[0]], $base, 'Primary group')['profile'],
        $linkedRoute,
        [9 => $builder->build([$uris[1]], $base, 'Other group', [$uris[1] => 4])['profile']],
        7
    );
};
$linked = $linkedFixture(false);
$check($linked['routing']['rules'][2]['balancerTag'] === 'vpn-group-9'
    && $linked['routing']['rules'][3]['outboundTag'] === 'vpn-block'
    && $linked['routing']['balancers'][1]['selector'] === ['vpn-group-9-vpn-node-']
    && $linked['routing']['balancers'][1]['strategy']['settings']['costs'][0]['match'] === '^vpn-group-9-vpn-node-1$'
    && in_array('vpn-group-9-vpn-node-', $linked['burstObservatory']['subjectSelector'], true),
    'Named routes preserve observer isolation, remap costs and block missing groups.');
$variant = $argv[1] ?? '';
$flat = ($argv[2] ?? '') === 'flat';
if ($flat) {
    $export = static fn(string $strategy): array => $builder->build($uris,
        array_replace($settings, ['strategy' => $strategy, 'flat_vless' => true]), 'Flat fixture');
}

if (in_array($variant, ['leastPing', 'leastLoad', 'blocked', 'roundRobin', 'random', 'priority', 'routing', 'roscom', 'linked'], true)) {
    $fixtureProfile = match ($variant) {
        'blocked' => $builder->build([], $settings, 'Unavailable')['profile'],
        'priority' => $priority,
        'routing' => $routedFixture,
        'roscom' => $roscomFixture,
        'linked' => $linkedFixture($flat),
        default => $export($variant)['profile'],
    };
    if ($flat && in_array($variant, ['priority', 'routing', 'roscom'], true)) {
        // Recreate these combined fixtures with the selected wire format via the production builder.
        $flatSettings = array_replace($settings, ['flat_vless' => true]);
        $fixtureProfile = match ($variant) {
            'priority' => $builder->build($uris, array_replace($flatSettings, ['strategy' => 'primaryReserve', 'primary_uris' => [$uris[0]],
                'fallback_uris' => [$uris[1]]]), 'Priority')['profile'],
            'routing' => $routeEditor->apply($export('leastPing')['profile'], $customRoute),
            'roscom' => $builder->build(array_map(static fn(string $uri): string => preg_replace('/@node[0-9]\.example:/',
                '@192.0.2.10:', $uri), $uris), array_replace($flatSettings,
                ['routing' => 'roscomvpn', 'strategy' => 'leastLoad', 'preserve_roscom_balancer' => true]), 'RoscomVPN')['profile'],
        };
    }
    echo json_encode($fixtureProfile, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    return;
}
$result = $export('leastPing');
$profile = $result['profile'];
$check($result['count'] === 3 && $result['skipped'] === 0 && $profile['observatory']['probeInterval'] === '30s', 'Default export');
$check(!isset($profile['routing']['observatory']) && $profile['routing']['balancers'][0]['fallbackTag'] === 'vpn-block', 'Fail-closed balance');
$check(array_column($profile['outbounds'], 'protocol') === ['blackhole', 'vless', 'vless', 'vless', 'dns'], 'No direct fallback');
$check($profile['dns']['servers'] === ['https://1.1.1.1/dns-query'] && $profile['routing']['rules'][0]['balancerTag'] === 'vpn-auto', 'DoH is routed into VPN');
$check($profile['inbounds'][0]['protocol'] === 'socks' && $profile['inbounds'][0]['listen'] === '127.0.0.1'
    && $profile['inbounds'][0]['settings']['udp'], 'Local SOCKS with UDP');
for ($i = 1; $i <= 3; $i++) {
    $node = $profile['outbounds'][$i];
    $remote = $node['settings']['vnext'][0];
    $reality = $node['streamSettings']['realitySettings'];
    $check($remote['address'] === "node{$i}.example" && $remote['port'] === 443 + $i
        && $remote['users'][0]['id'] === sprintf('00000000-0000-4000-8000-%012d', $i)
        && $remote['users'][0]['flow'] === 'xtls-rprx-vision'
        && $reality['shortId'] === '0' . $i && $reality['serverName'] === "cover{$i}.example"
        && $reality['publicKey'] === rtrim(strtr(base64_encode(str_repeat(chr($i), 32)), '+/', '-_'), '=')
        && $reality['spiderX'] === '/', 'Each outbound retains its own parameters');
}
$load = $export('leastLoad')['profile'];
$check(!isset($load['observatory']) && $load['burstObservatory']['pingConfig']['timeout'] === '5s'
    && $load['burstObservatory']['pingConfig']['sampling'] === 3, 'leastLoad uses only burstObservatory');
$mixed = $builder->build([$uris[0], str_replace('type=raw', 'type=xhttp', $uris[1]), 'ss://invalid',
    str_replace('fp=chrome', 'fp[]=chrome', $uris[2])], array_replace($settings, ['fallback' => 'first']), 'fixture');
$check($mixed['count'] === 1 && $mixed['skipped'] === 3
    && $mixed['profile']['routing']['balancers'][0]['fallbackTag'] === 'vpn-node-1', 'One node and unsupported transports');
$diagnosticUris = [
    str_replace('node1.example', '192.0.2.20', $uris[0]),
    $uris[0],
    str_replace('type=raw', 'type=xhttp', $uris[1]),
    str_replace('security=reality', 'security=tls', $uris[1]),
    str_replace('type=raw', 'type=tcp&provider_option=fixture', $uris[2]),
    str_replace('sid=03', 'sid=wrong', $uris[2]),
    'ss://fixture',
];
$roscom = array_replace($settings, ['routing' => 'roscomvpn']);
$diagnostic = $builder->diagnose($diagnosticUris, $roscom);
$check($diagnostic['compatible'] === $builder->build($diagnosticUris, $roscom, 'fixture')['count']
    && $diagnostic === ['compatible' => 1, 'total' => 7, 'reasons' => [
        'domain' => 1, 'transport' => 1, 'security' => 1, 'options' => 1, 'reality' => 1, 'protocol' => 1,
    ]], 'The source diagnostics explain the same exclusions as the export.');
$nativeUri = $diagnosticUris[0];
$acceptHint = str_replace('#Fixture', '&support-x25519mlkem768=true#Fixture', $nativeUri);
$check($builder->build([$acceptHint], $roscom, 'fixture') === $builder->build([$nativeUri], $roscom, 'fixture'),
    'The 3x-ui capability marker is accepted without changing the native REALITY profile.');
$rejectedOptions = $builder->diagnose([
    str_replace('=true#Fixture', '=false#Fixture', $acceptHint),
    str_replace('encryption=none', 'encryption=unsupported', $nativeUri),
    str_replace('flow=xtls-rprx-vision', 'flow=unsupported', $nativeUri),
    str_replace('#Fixture', '&unrecognized=value#Fixture', $acceptHint),
], $roscom);
$check($rejectedOptions['compatible'] === 0 && $rejectedOptions['reasons'] === [
    'reality_capability' => 1, 'encryption' => 1, 'flow' => 1, 'options' => 1,
], 'An explicit opt-out, unsupported modes, and unknown fields still fail with specific reasons.');
$empty = $builder->build([], $settings, 'Unavailable');
$check($empty['count'] === 0 && array_column($empty['profile']['outbounds'], 'protocol') === ['blackhole'], 'Empty profile has no credentials');
$more = array_merge($uris, [str_replace(':444?', ':1444?', $uris[0]), str_replace(':445?', ':1445?', $uris[1])]);
$check($builder->build($more, $settings, 'Fixture')['count'] === 5, 'The export must not cap the number of peers at three.');
$check(!XrayAutoSettings::normalize(['enabled' => true, 'servers' => ['invalid']])['enabled'], 'Invalid stored allowlist must not broaden access');
try {
    XrayAutoSettings::normalize(['probe_url' => 'http://example.com/probe'], true);
    throw new RuntimeException('Unsafe probe URL accepted');
} catch (ValidationException) {
}

function db(): object { return $GLOBALS['xrayTestDb']; }
function cache(): object
{
    static $cache;
    return $cache ??= new class {
        private array $values = [];
        public function get(string $key): mixed { return $this->values[$key] ?? null; }
        public function set(string $key, mixed $value, int $ttl): void { $this->values[$key] = $value; }
    };
}
$fixtureDb = $GLOBALS['xrayTestDb'] = new class {
    public array $subscription = [];
    public array $nodes = [];
    private array $rows = [];
    public function query(string $sql, array $params = []): self
    {
        $this->rows = match (true) {
            str_contains($sql, 'WHERE subscription_token_hash') => [$this->subscription],
            str_contains($sql, 'INNER JOIN vpn_v2_servers s ON s.id = n.server_id') => $this->nodes,
            default => [],
        };
        return $this;
    }
    public function get(): array { return $this->rows; }
    public function getOne(): ?array { return $this->rows[0] ?? null; }
    public function getColumn(): mixed { return $this->rows[0] ?? null; }
};
$token = str_repeat('a', 64);
$fixtureDb->subscription = ['id' => 1, 'status' => 'active', 'subscription_token' => $token,
    'expires_at' => null, 'device_limit' => 0, 'revision' => 1];
$key = rtrim(strtr(base64_encode(str_repeat('A', 32)), '+/', '-_'), '=');
$fixtureDb->nodes = [[
    'node_id' => 1, 'server_id' => 2, 'panel_url' => 'https://healthy.example', 'protocol' => 'vless',
    'network' => 'tcp', 'security' => 'reality', 'port' => 443,
    'client_uuid' => '70cc48c5-b2f4-4fc7-a4dd-123456789abc',
    'stream_settings_json' => json_encode(['network' => 'tcp', 'security' => 'reality',
        'realitySettings' => ['serverNames' => ['cover.example'], 'shortIds' => ['01'], 'settings' => ['publicKey' => $key]]]),
]];
$endpoint = new \Fireball\VpnManagerV2\Services\VpnSubscriptionEndpointService();
$legacySettings = \Fireball\VpnManagerV2\Services\SettingsService::defaults();
$validator = new \Fireball\VpnManagerV2\Validators\SettingsValidator();
$custom = $validator->validate(['xray_auto' => ['enabled' => '1', 'interval' => '45', 'servers' => ['8']]], $legacySettings)->toArray();
$check($custom['xray_auto']['enabled'] && $custom['xray_auto']['interval'] === 45
    && $custom['xray_auto']['servers'] === [8], 'Xray form values are persisted as typed settings.');
$check($validator->validate([], $custom)->toArray()['xray_auto'] === $custom['xray_auto'],
    'An older settings form must preserve Xray settings.');
$namedSettings = array_replace($legacySettings, [
    'subscription_name' => 'Моя подписка',
    'service_name' => 'Название сервиса',
]);
cache()->set('vpn-v2:settings:v1', $namedSettings, 300);
$check($endpoint->respond($token, 'xray')->status === 404, 'Xray export is disabled by default.');
$ordinary = $endpoint->respond($token);
$xraySettings = array_replace($namedSettings, ['xray_auto' => ['enabled' => true]]);
cache()->set('vpn-v2:settings:v1', $xraySettings, 300);
$xray = $endpoint->respond($token, 'xray', '*');
$profiles = json_decode($xray->body, true, 512, JSON_THROW_ON_ERROR);
$xrayProfile = $profiles[0];
$check($xray->status === 200 && $xray->configCount === 1 && !isset($xray->headers['ETag'])
    && str_contains($xray->headers['Cache-Control'], 'no-store') && !isset($xray->headers['routing']) && !isset($xray->headers['providerid'])
    && count($profiles) === 1 && $xrayProfile['remarks'] === 'vpn_manager_v2_xray_name'
    && $xray->headers['profile-title'] === 'base64:' . base64_encode('Моя подписка')
    && $xrayProfile['outbounds'][1]['settings']['vnext'][0]['address'] === 'healthy.example',
    'Separate export must use the authorized node without cache or legacy Happ headers.');
$plain = $endpoint->respond($token, 'plain');
$check($plain->headers['profile-title'] === $xray->headers['profile-title'],
    'Both formats must send exactly the configured subscription name.');
$check($endpoint->respond($token)->body === $ordinary->body, 'Enabling the Xray profile must preserve the original base64 payload.');
$check(str_starts_with($plain->body, 'vless://') && $plain->headers['Content-Type'] === 'text/plain; charset=utf-8',
    'Enabling Xray changed the legacy response format.');
$fixtureDb->nodes[] = array_replace($fixtureDb->nodes[0], ['server_id' => 8, 'panel_url' => 'https://added.example']);
$updated = $endpoint->respond($token, 'xray');
$check($updated->configCount === 2 && count(json_decode($updated->body, true, 512, JSON_THROW_ON_ERROR)) === 1,
    'An assigned server must enter the balancer without becoming a separate JSON profile.');
cache()->set('vpn-v2:settings:v1', array_replace($xraySettings, ['xray_auto' => ['enabled' => true, 'servers' => [8]]]), 300);
$limited = $endpoint->respond($token, 'xray');
$check($limited->configCount === 1 && !str_contains($limited->body, 'healthy.example'), 'Xray ignored its server allowlist.');
cache()->set('vpn-v2:settings:v1', $xraySettings, 300);
$fixtureDb->nodes = [$fixtureDb->nodes[1]];
$removed = $endpoint->respond($token, 'xray');
$check($removed->configCount === 1 && !str_contains($removed->body, 'healthy.example'), 'Removed server was retained.');
$fixtureDb->subscription['expires_at'] = '2000-01-01 00:00:00';
$xrayExpired = $endpoint->respond($token, 'xray');
$check($xrayExpired->configCount === 0 && $xrayExpired->headers['X-Fireball-VPN-Status'] === 'expired'
    && !str_contains($xrayExpired->body, $key), 'Expired Xray export revealed credentials.');
$check($endpoint->respond(str_repeat('b', 64), 'xray')->status === 404, 'Another token must not expose this profile.');
$fixtureDb->subscription['expires_at'] = null;
$fixtureDb->subscription['device_limit'] = 1;
$check($endpoint->respond($token, 'xray')->status === 404, 'Xray export must not bypass the device requirement.');
function request_is_secure(): bool { return false; }
function request(): object
{
    return new class {
        public function get(string $name, mixed $default = null): mixed { return $name === 'format' ? ' XRay ' : $default; }
    };
}
$insecure = (new \Fireball\VpnManagerV2\Controllers\Public\SubscriptionController())->show();
$check($insecure === '' && http_response_code() === 403, 'The public controller must reject Xray over HTTP before looking up the token.');

echo "PASS Xray generation, settings, access, compatibility, DNS routing, removal, expiry and HTTPS\n";
