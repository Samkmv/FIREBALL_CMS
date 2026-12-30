<?php

namespace Fireball\VpnManagerV2\Controllers\Admin;

use App\Services\SchemaMigration;
use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Repositories\OverviewRepository;
use Fireball\VpnManagerV2\Repositories\ServerRepository;
use Fireball\VpnManagerV2\Repositories\ServerHealthRepository;
use Fireball\VpnManagerV2\Repositories\OperationQueueRepository;
use Fireball\VpnManagerV2\Services\SettingsService;
use Fireball\VpnManagerV2\Services\MigrationStatusService;
use Fireball\VpnManagerV2\Services\VpnV2SchemaUpgradeService;
use Fireball\VpnManagerV2\Support\Permissions;

final class OverviewController
{
    public function applyMigrations(): never
    {
        Permissions::authorize(Permissions::MANAGE_SETTINGS);
        try {
            SchemaMigration::run(static fn() => (new VpnV2SchemaUpgradeService())->applyAdditiveMigrations());
            $state = (new OverviewRepository())->diagnostics();
            $key = $state['is_ready'] ? 'overview_migration_applied' : 'overview_migration_incomplete';
            session()->setFlash($state['is_ready'] ? 'success' : 'error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key));
        } catch (ValidationException $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            log_error_details('VPN Manager additive schema upgrade failed', ['Error Class' => $exception::class]);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_migration_incomplete'));
        }
        response()->redirect(base_href('/admin/plugins/vpn-manager-v2#vpnV2Technical'));
    }

    public function index(): string
    {
        Permissions::authorize(Permissions::VIEW);

        $migrationStatus = (new MigrationStatusService())->status();
        try {
            $overview = (new OverviewRepository())->diagnostics();
        } catch (\Throwable) {
            $overview = OverviewRepository::unavailable();
        }

        $dashboard = (new OverviewRepository())->dashboard();
        $settings = (new SettingsService())->current();
        $dashboard['groups_export'] = $settings['xray_auto']['groups_enabled'];
        $dashboard['warp'] = ['verified' => 0, 'failed' => 0, 'last_check' => null];
        try {
            foreach ((new ServerHealthRepository())->latest() as $health) {
                $sample = json_decode((string)($health['snapshot_json'] ?? ''), true);
                $state = $sample['warp']['state'] ?? '';
                if (in_array($state, ['verified', 'failed'], true)) {
                    $dashboard['warp'][$state]++;
                    $dashboard['warp']['last_check'] = max((string)$dashboard['warp']['last_check'], $health['last_check_at']);
                }
            }
        } catch (\PDOException) {
            // Missing health data is rendered as unavailable.
        }
        try {
            $dashboard['operations'] = (new OperationQueueRepository())->recent(5);
        } catch (\PDOException) {
            $dashboard['operations'] = null;
        }

        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/overview', \FireballPluginVpnManagerV2::viewData('overview', [
            'title' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_title'),
            'subtitle' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_subtitle'),
            'migrationStatus' => $migrationStatus->toArray(),
            'overview' => $overview,
            'dashboard' => $dashboard,
            'statistics' => $settings,
            'servers' => (new ServerRepository())->all(),
            'permissions' => \FireballPluginVpnManagerV2::permissions(),
        ]));
    }
}
