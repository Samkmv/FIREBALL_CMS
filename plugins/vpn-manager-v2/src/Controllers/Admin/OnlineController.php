<?php

namespace Fireball\VpnManagerV2\Controllers\Admin;

use Fireball\VpnManagerV2\Services\SettingsService;
use Fireball\VpnManagerV2\Services\SubscriptionPresenceService;
use Fireball\VpnManagerV2\Support\Permissions;

final class OnlineController
{
    public function index(): string
    {
        Permissions::authorize(Permissions::VIEW);
        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/online',
            \FireballPluginVpnManagerV2::viewData('online', [
                'statistics' => (new SettingsService())->current(),
                'title' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_tab_online'),
            ]));
    }

    public function data(): never
    {
        Permissions::authorize(Permissions::VIEW);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        try {
            $settings = (new SettingsService())->current();
            $refresh = ($_GET['refresh'] ?? '') === '1'
                || (($settings['statistics_mode'] ?? 'background') !== 'manual' && ($_GET['saved'] ?? '') !== '1');
            $snapshot = (new SubscriptionPresenceService())->snapshot($refresh, $settings['statistics_cache_seconds']);
            $data = ($_GET['view'] ?? '') === 'summary'
                ? ['summary' => $snapshot['summary'], 'updated_at' => $snapshot['updated_at']]
                : ['html' => plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/partials/online-results', ['snapshot' => $snapshot], false)];
        } catch (\Throwable $exception) {
            error_log('VPN online list failed: ' . $exception::class);
            http_response_code(503);
            $data = ['error' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_online_failed')];
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }
}
