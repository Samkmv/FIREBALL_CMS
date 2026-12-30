<?php

namespace Fireball\VpnManagerV2\Jobs;

use Fireball\VpnManagerV2\Services\SettingsService;
use Fireball\VpnManagerV2\Services\TrafficSyncService;
use Fireball\VpnManagerV2\Support\PollingSnapshot;

final class VpnV2SyncTrafficJob
{
    public function handle(): array
    {
        $settings = (new SettingsService())->current();
        $service = new TrafficSyncService();
        // The limited cursor is independent of the optional unlimited queue.
        $limited = PollingSnapshot::read('scheduled-limited-traffic', 595, fn(): array => $service->syncActiveNodes(true));
        $unlimited = $settings['statistics_mode'] === 'background' && $settings['sync_enabled']
            ? PollingSnapshot::read('scheduled-unlimited-traffic', $settings['statistics_interval_minutes'] * 60 - 5,
                fn(): array => $service->syncActiveNodes(false))
            : null;

        return ['unlimited' => $unlimited['data'] ?? null, 'limited' => $limited['data'] ?? null];
    }
}
