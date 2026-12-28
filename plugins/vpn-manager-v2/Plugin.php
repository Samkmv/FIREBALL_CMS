<?php

use FBL\Plugins\PluginInterface;
use Fireball\VpnManagerV2\Repositories\OverviewRepository;
use Fireball\VpnManagerV2\Jobs\VpnV2CheckExpirationsJob;
use Fireball\VpnManagerV2\Jobs\VpnV2CheckTrafficLimitsJob;
use Fireball\VpnManagerV2\Jobs\VpnV2RetryFailedOperationsJob;
use Fireball\VpnManagerV2\Jobs\VpnV2ReconcilePlanSubscriptionsJob;
use Fireball\VpnManagerV2\Jobs\VpnV2SendExpirationNotificationsJob;
use Fireball\VpnManagerV2\Jobs\VpnV2SyncTrafficJob;
use Fireball\VpnManagerV2\Jobs\VpnV2SyncConfigurationJob;
use Fireball\VpnManagerV2\Jobs\VpnV2SyncExternalSourcesJob;
use Fireball\VpnManagerV2\Jobs\VpnV2FullReconcileJob;
use Fireball\VpnManagerV2\Jobs\VpnV2ProvisionMissingClientsJob;
use Fireball\VpnManagerV2\Services\SettingsService;
use Fireball\VpnManagerV2\Services\NotificationMaintenanceService;
use Fireball\VpnManagerV2\Services\VpnV2SchemaUpgradeService;
use Fireball\VpnManagerV2\Support\Permissions;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Fireball\\VpnManagerV2\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/src/' . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

final class FireballPluginVpnManagerV2 implements PluginInterface, \FBL\Plugins\PluginMigrationInterface
{
    public const SLUG = 'vpn-manager-v2';

    public function install(): void
    {
        (new VpnV2SchemaUpgradeService())->ensureCurrent();
        (new SettingsService())->ensureDefaults();
        fireball_event('vpn_manager_v2.installed', [
            'slug' => self::SLUG,
            'permissions' => array_keys(self::permissions()),
        ]);
    }

    public function uninstall(): void
    {
        // V2 data is retained intentionally. Destructive uninstall belongs to a later explicit workflow.
    }

    public function activate(): void
    {
        (new VpnV2SchemaUpgradeService())->ensureCurrent();
        (new SettingsService())->ensureDefaults();
        fireball_event('vpn_manager_v2.activated', ['slug' => self::SLUG]);
    }

    public function deactivate(): void
    {
        fireball_event('vpn_manager_v2.deactivated', ['slug' => self::SLUG]);
    }

    public function migrateSchema(): void
    {
        (new VpnV2SchemaUpgradeService())->ensureCurrent();
    }

    public function boot(): void
    {

        add_filter('admin_user_delete_blockers', [self::class, 'userDeleteBlockers']);
        add_action('admin_user_deleting', [self::class, 'deleteUserData']);

        add_filter('admin_menu', static function (array $menu): array {
            $menu[] = [
                'group' => 'applications',
                'label' => self::t('vpn_manager_v2_menu'),
                'href' => base_href('/admin/plugins/vpn-manager-v2'),
                'icon' => 'ci-server',
                'plugin_menu' => true,
                'order' => 81,
            ];

            return $menu;
        });

        add_filter('vpn_manager_v2_permissions', static function (array $permissions): array {
            return array_replace($permissions, Permissions::definitions());
        });

        // Keep the plugin-specific hook for backwards compatibility and also
        // publish every job to the CMS-wide scheduler contract.
        add_filter('vpn_manager_v2_jobs', [self::class, 'registerJobs']);
        add_filter('fireball_scheduled_jobs', [self::class, 'registerJobs']);

        add_filter('admin_dashboard_widgets', [self::class, 'dashboardWidgets'], 10);

        add_filter('profile_menu', static function (array $items, array $user = []): array {
            $userId = (int)($user['id'] ?? 0);
            try {
                $settings = (new SettingsService())->current();
                if ($userId <= 0 || empty($settings['public_account_enabled'])) {
                    return $items;
                }
                $items[] = [
                    'key' => 'vpn-v2',
                    'label' => self::t('vpn_manager_v2_profile_menu'),
                    'href' => base_href('/profile/vpn-v2'),
                    'icon' => 'ci-server',
                    'order' => 81,
                    'plugin' => self::SLUG,
                ];
            } catch (\Throwable $exception) {
                error_log('VPN Manager V2 profile menu failed: ' . get_class($exception));
            }

            return $items;
        }, 10);

        add_filter('profile_subscriptions_available', static fn(bool $available): bool => true);

        add_filter('profile_subscriptions', static function (array $items, array $user = []): array {
            $userId = (int)($user['id'] ?? 0);
            try {
                if ($userId <= 0 || empty((new SettingsService())->current()['public_account_enabled'])) {
                    return $items;
                }
                return array_merge($items, (new \Fireball\VpnManagerV2\Services\ProfileVpnService())->profileSubscriptions($userId));
            } catch (\Throwable $exception) {
                error_log('VPN Manager V2 profile subscriptions failed: ' . get_class($exception));
                return $items;
            }
        }, 10);

        // FIREBALL_VPN_NOTIFICATION_DELIVERY_V2
        self::registerNotificationMaintenanceFallback();
    }

    private static function registerNotificationMaintenanceFallback(): void
    {
        static $registered = false;

        if ($registered || PHP_SAPI === 'cli') {
            return;
        }
        $registered = true;

        register_shutdown_function(static function (): void {
            try {
                if (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                }

                if (session_status() === PHP_SESSION_ACTIVE) {
                    @session_write_close();
                }

                @ignore_user_abort(true);
                @set_time_limit(30);

                // Reuse the persisted reconciliation queue; one subscription per web fallback.
                // The registered scheduler/CLI worker drains larger batches without web traffic.
                try {
                    (new VpnV2ReconcilePlanSubscriptionsJob())->handle(null, 1);
                } catch (\Throwable $exception) {
                    error_log('VPN Manager V2 reconciliation worker: ' . get_class($exception));
                }

                (new NotificationMaintenanceService())->runDue();
            } catch (\Throwable $exception) {
                log_error_details(
                    'VPN Manager V2 web notification maintenance failed',
                    ['Error Class' => get_class($exception)],
                    $exception
                );
            }
        });
    }

    public static function dashboardWidgets(array $widgets, array $context = []): array
    {
        try {
            $overview = (new OverviewRepository())->diagnostics();
            $data = is_array($overview['data'] ?? null) ? $overview['data'] : [];
            $servers = is_array($data['servers'] ?? null) ? $data['servers'] : [];
            $subscriptions = is_array($data['subscriptions'] ?? null) ? $data['subscriptions'] : [];
            $errors = (int)($servers['errors'] ?? 0) + (int)($subscriptions['errors'] ?? 0);

            $widgets[] = [
                'plugin' => self::SLUG,
                'title' => self::t('vpn_manager_v2_overview_title'),
                'subtitle' => self::t('vpn_manager_v2_overview_subtitle'),
                'icon' => 'ci-server',
                'href' => base_href('/admin/plugins/vpn-manager-v2'),
                'metrics' => [
                    [
                        'label' => self::t('vpn_manager_v2_overview_servers'),
                        'value' => (int)($servers['active'] ?? 0) . ' / ' . (int)($servers['total'] ?? 0),
                        'tone' => (int)($servers['errors'] ?? 0) > 0 ? 'warning' : 'success',
                    ],
                    [
                        'label' => self::t('vpn_manager_v2_overview_subscriptions'),
                        'value' => (int)($subscriptions['active'] ?? 0) . ' / ' . (int)($subscriptions['total'] ?? 0),
                        'tone' => 'info',
                    ],
                    [
                        'label' => self::t('vpn_manager_v2_overview_errors'),
                        'value' => $errors,
                        'tone' => $errors > 0 ? 'danger' : 'success',
                    ],
                ],
            ];
        } catch (\Throwable $exception) {
            log_error_details('VPN Manager V2 dashboard widget failed', [], $exception);
        }

        return $widgets;
    }

    public static function t(string $key): string
    {
        return return_translation($key);
    }

    public static function userDeleteBlockers(array $blockers, int $userId, array $user = []): array
    {
        if ($userId <= 0) {
            return $blockers;
        }

        $activeSubscriptions = (int)db()->query(
            "SELECT COUNT(*) FROM vpn_v2_subscriptions
             WHERE user_id = ? AND status <> 'deleted'",
            [$userId]
        )->getColumn();

        if ($activeSubscriptions > 0) {
            $blockers[] = ['code' => self::SLUG];
        }

        return $blockers;
    }

    /**
     * Очищает только уже удалённые VPN-подписки и обезличивает аудит.
     * Активные подключения предварительно блокируются userDeleteBlockers().
     */
    public static function deleteUserData(int $userId, array $user = []): void
    {
        if ($userId <= 0) {
            return;
        }

        $activeSubscriptions = (int)db()->query(
            "SELECT COUNT(*) FROM vpn_v2_subscriptions
             WHERE user_id = ? AND status <> 'deleted'",
            [$userId]
        )->getColumn();
        if ($activeSubscriptions > 0) {
            return;
        }

        db()->query(
            'DELETE FROM vpn_v2_subscription_items
             WHERE parent_subscription_id IN (SELECT id FROM vpn_v2_subscriptions WHERE user_id = ?)
                OR child_subscription_id IN (SELECT id FROM vpn_v2_subscriptions WHERE user_id = ?)
                OR connection_id IN (
                    SELECT n.id FROM vpn_v2_subscription_nodes n
                    INNER JOIN vpn_v2_subscriptions s ON s.id = n.subscription_id
                    WHERE s.user_id = ?
                )',
            [$userId, $userId, $userId]
        );
        db()->query(
            'DELETE FROM vpn_v2_external_sources
             WHERE parent_subscription_id IN (SELECT id FROM vpn_v2_subscriptions WHERE user_id = ?)',
            [$userId]
        );
        db()->query('UPDATE vpn_v2_external_sources SET created_by = NULL WHERE created_by = ?', [$userId]);
        db()->query('UPDATE vpn_v2_sync_logs SET user_id = NULL WHERE user_id = ?', [$userId]);
        db()->query('DELETE FROM vpn_v2_notifications WHERE user_id = ?', [$userId]);
        db()->query('DELETE FROM vpn_v2_subscriptions WHERE user_id = ?', [$userId]);

        $currentUser = get_user();
        $replacementUserId = is_array($currentUser) ? (int)($currentUser['id'] ?? 0) : 0;
        if ($replacementUserId > 0 && $replacementUserId !== $userId) {
            db()->query(
                'UPDATE vpn_v2_subscriptions SET created_by = ? WHERE created_by = ?',
                [$replacementUserId, $userId]
            );
        }

        db()->query('DELETE FROM vpn_v2_profiles WHERE cms_user_id = ?', [$userId]);
    }

    public static function permissions(): array
    {
        return Permissions::definitions();
    }

    public static function jobs(): array
    {
        return [
            'vpn_v2_server_health' => [
                'class' => \Fireball\VpnManagerV2\Jobs\VpnV2ServerHealthJob::class,
                'schedule' => '* * * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_presence' => [
                'class' => \Fireball\VpnManagerV2\Jobs\VpnV2PresenceJob::class,
                'schedule' => '* * * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_sync_configuration' => [
                'class' => VpnV2SyncConfigurationJob::class,
                'schedule' => '*/10 * * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_recover_servers' => [
                'class' => \Fireball\VpnManagerV2\Jobs\VpnV2RecoveryJob::class,
                'schedule' => '* * * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_panel_backups' => [
                'class' => \Fireball\VpnManagerV2\Jobs\VpnV2PanelBackupsJob::class,
                'schedule' => '* * * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_sync_traffic' => [
                'class' => VpnV2SyncTrafficJob::class,
                'schedule' => '*/10 * * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_check_traffic_limits' => [
                'class' => VpnV2CheckTrafficLimitsJob::class,
                'schedule' => '5-59/10 * * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_check_expirations' => [
                'class' => VpnV2CheckExpirationsJob::class,
                'schedule' => '15 * * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_send_expiration_notifications' => [
                'class' => VpnV2SendExpirationNotificationsJob::class,
                'schedule' => '10 9 * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_retry_failed_operations' => [
                'class' => VpnV2RetryFailedOperationsJob::class,
                'schedule' => '*/10 * * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_reconcile_plan_subscriptions' => [
                'class' => VpnV2ReconcilePlanSubscriptionsJob::class,
                'schedule' => '* * * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_provision_missing_clients' => [
                'class' => VpnV2ProvisionMissingClientsJob::class,
                'schedule' => '5-59/10 * * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_sync_external_sources' => [
                'class' => VpnV2SyncExternalSourcesJob::class,
                'schedule' => '* * * * *',
                'plugin' => self::SLUG,
            ],
            'vpn_v2_full_reconcile' => [
                'class' => VpnV2FullReconcileJob::class,
                'schedule' => '25 3 * * *',
                'plugin' => self::SLUG,
            ],
        ];
    }

    public static function registerJobs(array $jobs): array
    {
        return array_replace($jobs, self::jobs());
    }

    public static function tabs(string $active): array
    {
        $items = [
            'management' => [
                'overview' => ['tab_overview', '', 'ci-layout'],
                'servers' => ['control_servers', '/servers', 'ci-server'],
                'inbounds' => ['tab_inbounds', '/inbounds', 'ci-log-in', 'servers'],
                'subscriptions' => ['control_subscriptions', '/subscriptions', 'ci-link'],
                'connections' => ['tab_connections', '/connections', 'ci-share-2', 'subscriptions'],
                'plans' => ['control_plans', '/plans', 'ci-package'],
                'presets' => ['presets_title', '/servers/presets', 'ci-layers', 'plans'],
                'online' => ['tab_online', '/online', 'ci-activity'],
            ],
            'network' => [
                'balancers' => ['tab_balancers', '/balancers', 'ci-sliders', null, Permissions::MANAGE_SETTINGS],
                'routing' => ['tab_routing', '/routing', 'ci-share-2', null, Permissions::MANAGE_SETTINGS],
                'external-sources' => ['control_external', '/external-sources', 'ci-link'],
                'native-xray' => ['control_native', '/native-xray', 'ci-terminal', null, Permissions::MANAGE_SERVERS],
            ],
            'maintenance' => [
                'monitoring' => ['control_monitoring', '/monitoring', 'ci-activity', null, Permissions::MANAGE_SETTINGS],
                'recovery' => ['control_recovery', '/recovery', 'ci-refresh-cw'],
                'discrepancies' => ['discrepancies_title', '/discrepancies', 'ci-alert-triangle', 'recovery'],
                'backups' => ['control_backups', '/backups', 'ci-archive', null, Permissions::MANAGE_BACKUPS],
                'operations' => ['control_operations', '/operations', 'ci-list'],
                'conflicts' => ['tab_conflicts', '/conflicts', 'ci-alert-triangle', 'operations'],
                'sync-logs' => ['tab_sync_logs', '/sync-logs', 'ci-list', 'operations', Permissions::VIEW_EVENTS],
                'settings' => ['tab_settings', '/settings', 'ci-settings', null, Permissions::MANAGE_SETTINGS],
            ],
        ];
        $tabs = [];
        foreach ($items as $section => $entries) {
            foreach ($entries as $key => $item) {
                [$label, $path, $icon] = $item;
                if (!Permissions::allows($item[4] ?? Permissions::VIEW)) {
                    continue;
                }
                $tabs[] = [
                    'key' => $key, 'section' => $section, 'parent' => $item[3] ?? null,
                    'label' => self::t('vpn_manager_v2_' . $label),
                    'href' => base_href('/admin/plugins/vpn-manager-v2' . $path),
                    'icon' => $icon, 'active' => $active === $key,
                ];
            }
        }

        return $tabs;
    }

    public static function viewData(string $active, array $data = []): array
    {
        $assetPath = __DIR__ . '/assets/vpn-manager-v2.js';
        $assetUrl = base_href('/plugins/vpn-manager-v2/assets/vpn-manager-v2.js');
        $assetVersion = is_file($assetPath) ? (string)filemtime($assetPath) : (string)time();

        return array_merge([
            'tabs' => self::tabs($active),
            'styles' => [base_href('/plugins/vpn-manager-v2/assets/admin-vpn.css') . '?v='
                . filemtime(__DIR__ . '/assets/admin-vpn.css')],
            'footer_scripts' => [$assetUrl . '?v=' . $assetVersion],
        ], $data);
    }

    public static function publicViewData(array $data = []): array
    {
        $assetPath = __DIR__ . '/assets/vpn-manager-v2.js';
        $assetUrl = base_href('/plugins/vpn-manager-v2/assets/vpn-manager-v2.js');
        $assetVersion = is_file($assetPath) ? (string)filemtime($assetPath) : (string)time();
        $styleVersion = (string)filemtime(__DIR__ . '/assets/profile-vpn.css');

        return array_merge([
            'styles' => [base_href('/plugins/vpn-manager-v2/assets/profile-vpn.css') . '?v=' . $styleVersion],
            'footer_scripts' => [$assetUrl . '?v=' . $assetVersion],
        ], $data);
    }
}
