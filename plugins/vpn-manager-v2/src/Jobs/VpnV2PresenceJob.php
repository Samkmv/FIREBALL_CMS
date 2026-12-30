<?php

namespace Fireball\VpnManagerV2\Jobs;

use Fireball\VpnManagerV2\Services\SettingsService;
use Fireball\VpnManagerV2\Services\SubscriptionPresenceService;

final class VpnV2PresenceJob
{
    public function handle(): array
    {
        $settings = (new SettingsService())->current();
        if ($settings['statistics_mode'] !== 'background') {
            return ['skipped' => true];
        }

        return (new SubscriptionPresenceService())->snapshot(true, max(55, $settings['statistics_cache_seconds']))['summary'];
    }
}
