<?php

namespace Fireball\VpnManagerV2\Controllers\Admin;

use Fireball\VpnManagerV2\Repositories\ExternalSourceRepository;
use Fireball\VpnManagerV2\Repositories\ServerHealthRepository;
use Fireball\VpnManagerV2\Repositories\ServerRepository;
use Fireball\VpnManagerV2\Services\SettingsService;
use Fireball\VpnManagerV2\Support\Permissions;
use Fireball\VpnManagerV2\Support\ServerHealthPreferences;
use Fireball\VpnManagerV2\Services\ServerHealthMonitorService;
use Fireball\VpnManagerV2\Exceptions\ValidationException;

final class ControlCenterController
{
    public function show(): string
    {
        $section = (string)get_route_param('section');
        [$title, $permission] = match ($section) {
            'external-sources' => ['control_external', Permissions::VIEW],
            'native-xray' => ['control_native', Permissions::MANAGE_SERVERS],
            'monitoring' => ['control_monitoring', Permissions::MANAGE_SETTINGS],
            'recovery' => ['control_recovery', Permissions::VIEW],
            'backups' => ['control_backups', Permissions::MANAGE_BACKUPS],
            default => abort('', 404),
        };
        Permissions::authorize($permission);

        $data = match ($section) {
            'external-sources' => $this->sources(),
            'monitoring' => $this->monitoring(),
            default => ['servers' => (new ServerRepository())->all()],
        };
        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/control-center',
            \FireballPluginVpnManagerV2::viewData($section, $data + [
                'section' => $section, 'title' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $title),
            ]));
    }

    public function monitoringAction(): never
    {
        Permissions::authorize(Permissions::MANAGE_SETTINGS);
        $id = (int)get_route_param('id');
        $server = (new ServerRepository())->find($id);
        if (!$server) {
            abort('', 404);
        }
        try {
            if (get_route_param('action') === 'check') {
                $result = (new ServerHealthMonitorService())->checkNow((new SettingsService())->current(), $id);
                $key = $result['checked'] > 0 ? 'health_checked' : 'health_check_skipped';
            } else {
                (new ServerHealthPreferences())->save($server, request()->getData());
                (new ServerHealthRepository())->reschedule($id);
                $key = 'health_preferences_saved';
            }
            session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key));
        } catch (ValidationException $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            error_log('VPN monitoring settings: ' . $exception::class);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_metrics_unavailable'));
        }
        response()->redirect(base_href('/admin/plugins/vpn-manager-v2/monitoring#vpn-monitor-' . $id));
        exit;
    }

    private function sources(): array
    {
        $owners = ['presets'];
        if (Permissions::allows(Permissions::MANAGE_PLANS)) {
            $owners[] = 'plans';
        }
        if (Permissions::allows(Permissions::MANAGE_SETTINGS)) {
            $owners[] = 'groups';
        }
        $filter = $_GET['owner'] ?? '';
        if (!in_array($filter, $owners, true)) {
            $filter = '';
        }
        $page = max(1, min(100000, (int)($_GET['page'] ?? 1)));
        $sources = [];
        $unavailable = false;
        try {
            $sources = (new ExternalSourceRepository())->inventory($filter !== '' ? [$filter] : $owners, ($page - 1) * 30);
        } catch (\PDOException) {
            $unavailable = true;
        }

        return [
            'owners' => $owners, 'ownerFilter' => $filter, 'page' => $page, 'hasNext' => count($sources) > 30,
            'sources' => array_slice($sources, 0, 30), 'sourcesUnavailable' => $unavailable,
            'groupSourceInterval' => (new SettingsService())->current()['xray_auto']['group_source_interval'],
        ];
    }

    private function monitoring(): array
    {
        $servers = [];
        $ready = true;
        try {
            $servers = (new ServerHealthRepository())->all();
        } catch (\PDOException) {
            $ready = false;
        }

        return ['serverHealth' => $servers, 'healthReady' => $ready, 'settings' => (new SettingsService())->current(),
            'monitoringServers' => (new ServerRepository())->all(), 'monitoringPreferences' => (new ServerHealthPreferences())->all()];
    }
}
