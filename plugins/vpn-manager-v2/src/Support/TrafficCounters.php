<?php

namespace Fireball\VpnManagerV2\Support;

final class TrafficCounters
{
    public static function cumulative(array $node, array $remote): array
    {
        return [
            'total' => self::apply($node['traffic_used_bytes'] ?? 0, $node['traffic_base_bytes'] ?? 0, $remote['total'] ?? 0),
            'upload' => self::apply($node['upload_bytes'] ?? 0, $node['traffic_base_upload'] ?? 0, $remote['upload'] ?? 0),
            'download' => self::apply($node['download_bytes'] ?? 0, $node['traffic_base_download'] ?? 0, $remote['download'] ?? 0),
        ];
    }

    private static function apply(int|string $saved, int|string $base, int|string $observed): int
    {
        $base = max(0, (int)$base);
        $delta = min(PHP_INT_MAX - $base, max(0, (int)$observed));

        return max((int)$saved, $base + $delta);
    }
}
