<?php

namespace Fireball\VpnManagerV2\Support;

/** Store the last successful observation independently of the retry deadline. */
final class PollingSnapshot
{
    public static function read(string $scope, int $ttl, ?callable $fetch = null): array
    {
        $key = 'vpn-v2:polling:' . $scope;
        if ($fetch === null) {
            return self::state($key);
        }

        $lock = 'vpn-v2:poll:' . substr(hash('sha256', (defined('ROOT') ? ROOT : __DIR__) . ':' . $scope), 0, 40);
        if ((int)db()->query('SELECT GET_LOCK(?, 0)', [$lock])->getColumn() !== 1) {
            return self::state($key);
        }

        try {
            $state = self::state($key);
            $now = time();
            if ($state['at'] + $ttl > $now || $state['retry_at'] > $now) {
                return $state;
            }

            try {
                $state = ['data' => $fetch(), 'at' => $now, 'failures' => 0, 'retry_at' => 0];
            } catch (\Throwable $exception) {
                $state['failures'] = min(7, $state['failures'] + 1);
                $state['retry_at'] = time() + min(900, 10 * (2 ** $state['failures']));
                error_log('VPN statistics refresh failed: ' . $exception::class);
            }
            cache()->set($key, $state, 86400 * 2);
            return $state;
        } finally {
            db()->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private static function state(string $key): array
    {
        return cache()->get($key) ?? ['data' => null, 'at' => 0, 'failures' => 0, 'retry_at' => 0];
    }
}
