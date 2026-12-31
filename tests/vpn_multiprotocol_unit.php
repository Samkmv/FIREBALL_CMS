<?php

declare(strict_types=1);

use Fireball\VpnManagerV2\Services\BalancerGroupService;
use Fireball\VpnManagerV2\Services\XrayAutoConfigService;
use Fireball\VpnManagerV2\Support\XrayAutoSettings;
use Fireball\VpnManagerV2\Support\XrayProfileImport;

require dirname(__DIR__) . '/core/Plugins/PluginInterface.php';
require dirname(__DIR__) . '/core/Plugins/PluginMigrationInterface.php';
require dirname(__DIR__) . '/plugins/vpn-manager-v2/Plugin.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$id = '838eb885-f062-4e8d-893f-eabcfb7d72f3';
$address = '198.51.100.10';
$ch = 'fixture-password';
$link = static fn(string $scheme, string $peer, array $query): string => $scheme . '://' . $peer . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
$down = ['address' => $address, 'port' => 8443, 'network' => 'xhttp', 'security' => 'tls',
    'tlsSettings' => ['serverName' => 'node.example', 'alpn' => ['h2']], 'xhttpSettings' => ['path' => '/vpn']];
$uris = [
    $link('vless', "$id@$address:443", ['type' => 'xhttp', 'security' => 'tls', 'path' => '/vpn', 'sni' => 'node.example',
        'extra' => json_encode(['headers' => ['Authorization' => 'fixture-header'], 'downloadSettings' => $down,
            'scMaxEachPostBytes' => 1000000, 'xmux' => ['maxConcurrency' => '2-8']], JSON_THROW_ON_ERROR)]),
    'vmess://' . base64_encode(json_encode(['v' => '2', 'add' => $address, 'port' => '444', 'id' => $id,
        'aid' => '0', 'net' => 'ws', 'type' => 'none', 'tls' => 'tls', 'host' => 'node.example',
        'path' => '/vmess', 'sni' => 'node.example'], JSON_THROW_ON_ERROR)),
    $link('trojan', "$ch@$address:445", ['type' => 'httpupgrade', 'security' => 'tls', 'path' => '/trojan',
        'host' => 'node.example', 'sni' => 'node.example']),
    'ss://' . rtrim(strtr(base64_encode("aes-128-gcm:$ch"), '+/', '-_'), '=') . "@$address:446",
    $link('hysteria2', "$ch@$address:447", ['sni' => 'node.example', 'obfs' => 'salamander', 'obfs-password' => $ch]),
    $link('vless', "$id@$address:448", ['type' => 'grpc', 'security' => 'tls', 'serviceName' => 'service%2Fname',
        'authority' => 'node.example:8443', 'mode' => 'multi', 'sni' => 'node.example']),
];
$xray = new XrayAutoConfigService();
$legacy = XrayAutoSettings::defaults();
$options = array_replace($legacy, ['multiprotocol' => true, 'flat_vless' => true]);
check($xray->diagnose($uris, $legacy)['compatible'] === 0, 'The upgrade does not add members to existing profiles.');
$result = $xray->build($uris, $options, 'Mixed transports');
check($result['count'] === count($uris), 'All validated protocols enter the same profile: ' . json_encode($xray->diagnose($uris, $options)));
$profile = $result['profile'];
$outbounds = array_column($profile['outbounds'], null, 'tag');
check($outbounds['vpn-node-1']['streamSettings']['xhttpSettings']['downloadSettings']['port'] === 8443,
    'XHTTP download TLS and parameters survive link parsing.');
check($outbounds['vpn-node-2']['streamSettings']['wsSettings']['path'] === '/vmess'
    && $outbounds['vpn-node-3']['streamSettings']['httpupgradeSettings']['path'] === '/trojan',
    'WebSocket and HTTPUpgrade keep their paths.');
check($outbounds['vpn-node-6']['streamSettings']['grpcSettings']['authority'] === 'node.example:8443',
    'A gRPC authority may include a port.');
$roundTrip = iterator_to_array((new XrayProfileImport())->uris($profile, true, true), false);
check(count($roundTrip) === count($uris), 'Multiple outbounds round trip through encrypted share-link snapshots: ' . implode(', ', array_map(static fn(string $uri): string => parse_url($uri, PHP_URL_SCHEME) . ':' . (parse_url($uri, PHP_URL_FRAGMENT) ?? ''), $roundTrip)));
$redacted = json_encode($xray->redactedProfiles([$profile]), JSON_THROW_ON_ERROR);
check(!str_contains($redacted, $ch) && !str_contains($redacted, $id) && !str_contains($redacted, 'fixture-header'),
    'Credentials and HTTP headers are not shown in previews.');
check($xray->diagnose([$uris[2] . '&allowInsecure=1'], $options)['compatible'] === 0, 'An insecure TLS override is rejected.');

$realityFromPanel = $link('vless', "$id@$address:449", [
    'type' => 'tcp', 'security' => 'reality', 'encryption' => 'none', 'flow' => 'xtls-rprx-vision',
    'sni' => 'node.example', 'fp' => 'chrome', 'pbk' => str_repeat('A', 43),
    'sid' => '12ab', 'support-x25519mlkem768' => 'true',
]);
check($xray->peerIdentity($realityFromPanel, $legacy) === $xray->peerIdentity($realityFromPanel, $options)
    && $xray->peerIdentity($realityFromPanel, $options) !== null, 'Existing 3X-UI REALITY shares survive the switch.');
check($xray->diagnose([$realityFromPanel . '&security=none'], $options)['compatible'] === 0,
    'Duplicated security parameters remain invalid.');

$hysteriaFromPanel = $link('hysteria2', "$ch@$address:447/", [
    'security' => 'tls', 'alpn' => 'h3', 'fp' => 'chrome', 'sni' => 'node.example', 'vcn' => 'cert.example',
    'obfs' => 'salamander', 'obfs-password' => $ch, 'insecure' => '1',
    'pinSHA256' => base64_encode(str_repeat('b', 32)), 'mport' => '3478,20000-20010',
]);
$panelProfile = $xray->build([$realityFromPanel, $hysteriaFromPanel], $options, 'Panel fixtures');
check($panelProfile['count'] === 2, 'The same group accepts legacy REALITY and the current Hysteria2 link format.');
$hysteriaTls = $panelProfile['profile']['outbounds'][2]['streamSettings']['tlsSettings'];
check($hysteriaTls['verifyPeerCertByName'] === 'cert.example'
    && $hysteriaTls['pinnedPeerCertSha256'] === str_repeat('62', 32) && !isset($hysteriaTls['allowInsecure']),
    'Pin verification remains enforced and the certificate name is kept.');
check(count(iterator_to_array((new XrayProfileImport())->uris($panelProfile['profile'], true, true), false)) === 2,
    'Hysteria2 with its pin and hopping ports survives JSON subscription import.');
check($xray->diagnose([$link('hysteria2', "$ch@$address:447", [
    'security' => 'tls', 'alpn' => 'h3', 'insecure' => '1',
])], $options)['reasons'] === ['security' => 1], 'A Hysteria link without TLS verification or a pin is rejected.');

$group = (new BalancerGroupService())->normalize([
    'name' => 'Priorities', 'strategy' => 'primaryReserve', 'fallback' => 'series',
    'members' => "server:1\nserver:2\nserver:3", 'reserve_members' => ['server:3', 'server:2'],
]);
check($group['name'] === 'Priorities', 'Saving routing options preserves the group name.');
check($group['options']['reserve_members'] === ['server:2', 'server:3'], 'Reserve priority follows the saved member order.');
$chain = $xray->build($uris, array_replace($options, [
    'strategy' => 'primaryReserve', 'primary_uris' => [$uris[0]],
    'reserve_levels' => [[$uris[1]], [$uris[2], $uris[3]]],
]), 'Chain')['profile'];
$balancers = $chain['routing']['balancers'];
check(count($balancers) === 3 && $balancers[0]['fallbackTag'] === 'vpn-reserve'
    && $balancers[1]['fallbackTag'] === 'vpn-reserve-2' && $balancers[2]['fallbackTag'] === 'vpn-block',
    'Each real loopback stage has a single fallback, with blocking at the end.');
check($chain['routing']['rules'][0]['inboundTag'] === ['vpn-reserve-in-1']
    && count($chain['observatory']['subjectSelector']) === 3, 'The chain is routed and all eligible outbounds are observed.');

$roscom = $xray->build($uris, array_replace($options, [
    'routing' => 'roscomvpn', 'roscom_route_only' => true, 'roscom_block_quic' => true, 'roscom_force_ip_check' => true,
]), 'RoscomVPN')['profile'];
check($roscom['inbounds'][0]['sniffing']['routeOnly'] === true && $roscom['routing']['rules'][4]['network'] === 'udp',
    'Optional RoscomVPN rules match user traffic without rewriting the outbound network.');
check($roscom['outbounds'][5]['streamSettings']['network'] === 'hysteria', 'Client QUIC filtering leaves Hysteria transport in place.');

if (isset($argv[1])) {
    $directory = realpath($argv[1]);
    $root = realpath(__DIR__ . '/.tmp');
    check($directory && $root && str_starts_with($directory, $root . '/'), 'Fixture directory must be under tests/.tmp.');
    $targets = [];
    foreach ([1443, 2443, 3443] as $port) {
        $targets[] = $link('vless', "$id@$address:$port", ['type' => 'tcp', 'security' => 'reality',
            'flow' => 'xtls-rprx-vision', 'sni' => 'node.example', 'pbk' => str_repeat('A', 43), 'sid' => '12ab']);
    }
    $chainReality = $xray->build($targets, array_replace($options, [
        'strategy' => 'primaryReserve', 'primary_uris' => [$targets[0]],
        'reserve_levels' => [[$targets[1]], [$targets[2]]],
    ]), 'Reserve runtime')['profile'];
    $bootstrap = $xray->build([str_replace($address, 'gateway.example', $uris[2])], array_replace($options, [
        'routing' => 'roscomvpn', 'roscom_bootstrap' => true,
    ]), 'Bootstrap')['profile'];
    check($bootstrap['outbounds'][1]['streamSettings']['sockopt']['domainStrategy'] === 'ForceIP'
        && $bootstrap['dns']['servers'][0]['domains'] === ['full:gateway.example']
        && $bootstrap['dns']['servers'][0]['finalQuery'] === true,
        'Only the outbound hostname uses explicit fail-closed bootstrap.');
    $hyBootstrap = $xray->build([str_replace($address, 'hy-lab.example', $uris[4])], array_replace($options, [
        'routing' => 'roscomvpn', 'roscom_bootstrap' => true,
    ]), 'Hysteria bootstrap')['profile'];
    check($hyBootstrap['outbounds'][1]['streamSettings']['sockopt']['domainStrategy'] === 'ForceIP'
        && $hyBootstrap['dns']['servers'][0]['domains'] === ['full:hy-lab.example'],
        'Hysteria resolves only its explicitly listed server hostname.');
    foreach (['mixed' => $profile, 'chain' => $chain, 'chain-reality' => $chainReality, 'bootstrap' => $bootstrap,
        'panel-mixed' => $panelProfile['profile'], 'hysteria-bootstrap' => $hyBootstrap] as $name => $config) {
        file_put_contents($directory . '/' . $name . '.json', json_encode($config, JSON_THROW_ON_ERROR));
    }
}
echo "PASS: mixed Xray protocols, full profile import, secret masking, reserve chain and RoscomVPN opt-ins.\n";
