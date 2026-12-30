<?php

namespace Fireball\VpnManagerV2\Support;

use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Repositories\SettingsRepository;

final class ServerHealthPreferences
{
    public const MODES = ['inherit', 'off', 'manual', 'background', 'agent'];
    public const WARP = ['inherit', 'off', 'system', 'wireguard', 'other'];
    private const PREFIX = 'monitoring_server_';

    public function all(): array
    {
        $preferences = [];
        foreach ((new SettingsRepository())->read([]) as $key => $value) {
            if (str_starts_with($key, self::PREFIX) && is_array($value)) {
                $preferences[(int)substr($key, strlen(self::PREFIX))] = $value;
            }
        }
        return $preferences;
    }

    public function save(array $server, array $input): void
    {
        $preferences = self::validate($server, $input);
        $repository = new SettingsRepository();
        $repository->write([self::PREFIX . (int)$server['id'] => $preferences]);
        $repository->invalidateCache();
    }

    public static function validate(array $server, array $input): array
    {
        $mode = $input['mode'] ?? 'inherit';
        $warp = $input['warp'] ?? 'inherit';
        $rawInterval = $input['minutes'] ?? '';
        $minutes = $rawInterval === '' ? 0 : filter_var($rawInterval, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 1440],
        ]);
        $socket = in_array($warp, ['inherit', 'off'], true) ? 0 : filter_var($input['socks_port'] ?? '', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1024, 'max_range' => 65535],
        ]);
        if (!in_array($mode, self::MODES, true) || !in_array($warp, self::WARP, true)
            || ($mode === 'agent' && ($server['auth_type'] ?? '') !== 'xray') || $minutes === false || $socket === false) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_health_preferences_invalid'));
        }
        return ['mode' => $mode, 'minutes' => $minutes, 'tcp' => !empty($input['tcp']),
            'warp' => $warp, 'socks_port' => $socket];
    }

    public static function warpConfig(int $serverId, array $preference, mixed $environment): array
    {
        $mode = $preference['warp'] ?? 'inherit';
        return match ($mode) {
            'off' => [],
            'inherit' => is_array($environment) ? $environment : [],
            default => [$serverId => ['mode' => $mode, 'socks_port' => $preference['socks_port']]],
        };
    }
}
