<?php

declare(strict_types=1);

use Fireball\VpnManagerV2\Support\RoscomGeoBundle;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/src/Services/RoscomVpnRouting.php';
require __DIR__ . '/src/Support/RoscomGeoBundle.php';

try {
    [, $action, $store, $xray] = array_pad($argv, 4, '');
    $bundle = new RoscomGeoBundle(realpath($store) ?: '', realpath($xray) ?: '');
    $result = match ($action) {
        'install' => $bundle->install(
            ['geoip.dat' => $argv[4] ?? '', 'geosite.dat' => $argv[6] ?? ''],
            ['geoip.dat' => $argv[5] ?? '', 'geosite.dat' => $argv[7] ?? '']
        ),
        'rollback' => $bundle->rollback(),
        'status' => $bundle->status(),
        default => throw new InvalidArgumentException('Use install, status, or rollback.'),
    };
    echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL
        . 'Usage: php geo-assets.php {install|status|rollback} <store> <xray> [geoip.dat sha256 geosite.dat sha256]' . PHP_EOL);
    exit(1);
}
