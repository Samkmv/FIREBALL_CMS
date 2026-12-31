<?php

declare(strict_types=1);

use Fireball\VpnManagerV2\Controllers\Admin\ControlCenterController;
use Fireball\VpnManagerV2\Services\RoscomVpnRouting;
use Fireball\VpnManagerV2\Support\BalancerAdminStatus;
use Fireball\VpnManagerV2\Support\XrayAutoSettings;

$project = dirname(__DIR__);
require $project . '/vendor/autoload.php';
require $project . '/plugins/vpn-manager-v2/Plugin.php';

function htmlSC(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function base_href(string $path): string { return $path; }
function return_translation(string $key): string
{
    static $language;
    $language ??= require dirname(__DIR__) . '/plugins/vpn-manager-v2/lang/ru.php';
    $shell = ['admin_nav_dashboard' => 'Обзор', 'admin_nav_group_content' => 'Контент',
        'admin_ui_actions' => 'Действия', 'tpl_auth_chat' => 'Сообщения', 'tpl_auth_profile' => 'Профиль'];
    return $language[$key] ?? $shell[$key] ?? $key;
}
function print_translation(string $key): string { return return_translation($key); }
function get_alerts(): void {}
function get_csrf_field(): string { return '<input type="hidden" name="csrf" value="fixture">'; }
function get_user(): array { return ['id' => 1, 'role' => $GLOBALS['fixtureRole'] ?? 'admin']; }
function get_route_param(string $key): string { return $GLOBALS['fixtureParams'][$key] ?? ''; }
function abort(string $message, int $status): never { throw new RuntimeException($message, $status); }
function view(): object
{
    return new class {
        public function renderPartial(string $name, array $data = []): string
        {
            if ($name === 'admin/sidebar') {
                return '<strong class="px-3 py-4">FIREBALL CMS</strong>';
            }
            if (in_array($name, ['admin/topbar', 'admin/command_palette'], true)) {
                return '';
            }
            if (!in_array($name, ['admin/shell_open', 'admin/shell_close', 'admin/partials/table',
                'admin/partials/responsive_table_cards', 'admin/mobile_bottom_nav'], true)) {
                return '';
            }
            extract($data, EXTR_SKIP);
            ob_start();
            require dirname(__DIR__) . '/app/views/themes/default/' . $name . '.php';
            return (string)ob_get_clean();
        }
    };
}

$fixturePage = $argv[1] ?? '';
if ($fixturePage === 'permissions') {
    $paths = array_column(FireballPluginVpnManagerV2::tabs('balancers'), 'key');
    foreach (['monitoring', 'recovery', 'backups', 'native-xray', 'external-sources', 'sync-logs'] as $entry) {
        if (!in_array($entry, $paths, true)) {
            throw new RuntimeException('Navigation entry missing: ' . $entry);
        }
    }
    $GLOBALS['fixtureRole'] = 'user';
    if (FireballPluginVpnManagerV2::tabs('overview') !== []) {
        throw new RuntimeException('A client can see admin links.');
    }
    foreach (['monitoring', 'recovery', 'backups', 'native-xray', 'external-sources'] as $entry) {
        $GLOBALS['fixtureParams']['section'] = $entry;
        try {
            (new ControlCenterController())->show();
            throw new RuntimeException('Read-only admin page grants access to a client.');
        } catch (RuntimeException $exception) {
            if ($exception->getCode() !== 403) {
                throw $exception;
            }
        }
    }
    $global = array_replace(XrayAutoSettings::defaults(), ['routing' => 'roscomvpn', 'routing_profile_id' => 11]);
    $saved = ['strategy' => 'leastLoad', 'fallback_member' => 'server:2', 'routing_profile_id' => -1];
    $legacy = BalancerAdminStatus::effective($saved, $global, [11 => 'Global fixture']);
    $compatible = BalancerAdminStatus::effective($saved + ['preserve_roscom_balancer' => true], $global, [11 => 'Global fixture']);
    if ($legacy['strategy'] !== 'leastPing' || $legacy['fallback'] !== 'block' || $legacy['profileName'] !== 'RoscomVPN'
        || $compatible['strategy'] !== 'leastLoad' || $compatible['fallbackMember'] !== 'server:2'
        || $compatible['globalProfile'] !== 'Global fixture') {
        throw new RuntimeException('Admin policy does not reflect the saved RoscomVPN mode.');
    }
    echo "PASS: navigation permissions and saved RoscomVPN policy\n";
    return;
}

$theme = ($argv[2] ?? '') === 'light' ? 'light' : 'dark';
echo '<!DOCTYPE html><html lang="ru" data-bs-theme="' . $theme . '"><meta charset="UTF-8">';
echo '<meta name="viewport" content="width=device-width, initial-scale=1"><title>VPN admin test</title><style>';
foreach (['plugins/vpn-manager-v2/assets/admin-vpn.css', 'public/assets/default/css/theme.min.css',
    'public/assets/default/css/style.css', 'public/assets/default/css/admin-ui.css'] as $asset) {
    readfile($project . '/' . $asset);
}
echo '</style><link rel="stylesheet" href="file://' . htmlSC($project . '/public/assets/default/icons/cartzilla-icons.min.css') . '"><body class="fb-admin-body">';
$theViews = $project . '/plugins/vpn-manager-v2/views/admin/';
$settings = XrayAutoSettings::defaults();
$globalSettings = array_replace($settings, ['enabled' => true, 'groups_enabled' => true, 'routing' => 'roscomvpn', 'routing_profile_id' => 7]);
$plans = [['id' => 2, 'name' => 'Премиум'], ['id' => 3, 'name' => 'Стандарт']];
$routingProfiles = [['id' => 7, 'name' => 'Общие правила'], ['id' => 8, 'name' => 'Тест группы']];
$groupA = ['id' => 1, 'name' => 'Европа', 'icon' => '🌍', 'is_enabled' => 1, 'sort_order' => 0,
    'options' => ['strategy' => 'leastLoad', 'fallback_member' => 'server:2'], 'members' => [
        ['kind' => 'server', 'id' => 1, 'cost' => 2], ['kind' => 'server', 'id' => 2, 'cost' => 3],
    ]];
$groupB = ['id' => 2, 'name' => 'Резервная группа', 'icon' => '🛰️', 'is_enabled' => 0,
    'options' => ['strategy' => 'roundRobin', 'preserve_roscom_balancer' => true], 'members' => []];
$source = ['id' => 5, 'name' => 'Проверочный источник', 'source_type' => 'subscription_url', 'source_preview' => 'https://redacted.example/…',
    'source_hash' => 'masked', 'is_enabled' => 1, 'sync_status' => 'synced', 'config_count' => 2, 'diagnostics_json' => '{"compatible":2}',
    'has_previous' => true, 'last_error' => null, 'last_sync_at' => '2026-12-29 12:00:00', 'updated_at' => '2026-12-29 12:00:00',
    'sync_retry_at' => null, 'owner_id' => 1, 'owner_type' => 'groups', 'owner_name' => 'Европа', 'owner_enabled' => 1];
$groupSourceInterval = 300;
if (in_array($fixturePage, ['group', 'directory', 'new', 'edit', 'preview'], true)) {
    $tabs = FireballPluginVpnManagerV2::tabs('balancers');
    $title = return_translation('vpn_manager_v2_tab_balancers');
    $groupExportEnabled = true;
    $editing = $fixturePage !== 'directory';
    $initialPanel = $fixturePage === 'new' ? 'settings' : 'connections';
    $group = $fixturePage === 'new' ? [] : $groupA;
    $groupStatus = BalancerAdminStatus::effective($group['options'] ?? [], $globalSettings, array_column($routingProfiles, 'name', 'id'));
    $groups = [$groupA + ['status' => $groupStatus, 'planNames' => ['Премиум']],
        $groupB + ['status' => BalancerAdminStatus::effective($groupB['options'], $globalSettings, []), 'planNames' => []]];
    $selectedPlans = $group ? [2] : [];
    $choices = ['server' => [['id' => 1, 'name' => '🇩🇪 Германия'], ['id' => 2, 'name' => '🇫🇮 Финляндия'], ['id' => 3, 'name' => '🇪🇪 Эстония']]];
    $groupExternalSources = [$source];
    $routingPolicy = (new RoscomVpnRouting())->source();
    $groupSourceEdit = in_array($fixturePage, ['edit', 'preview'], true) ? $source : null;
    $groupSourcePreview = $fixturePage === 'preview' ? ['nonce' => 'preview-fixture', 'changes' => ['added' => 1, 'removed' => 0, 'changed' => 0]] : null;
    require $theViews . 'balancers.php';
} elseif ($fixturePage === 'inventory') {
    $tabs = FireballPluginVpnManagerV2::tabs('external-sources');
    $title = return_translation('vpn_manager_v2_control_external');
    $section = 'external-sources';
    $sources = [$source];
    $owners = ['groups', 'plans', 'presets'];
    $ownerFilter = '';
    $page = 1;
    $hasNext = false;
    $sourcesUnavailable = false;
    require $theViews . 'control-center.php';
} elseif ($fixturePage === 'inbounds') {
    $tabs = FireballPluginVpnManagerV2::tabs('inbounds');
    require $theViews . 'inbounds.php';
} elseif ($fixturePage === 'servers') {
    $tabs = FireballPluginVpnManagerV2::tabs('servers');
    $servers = [['id' => 1, 'name' => 'Германия', 'is_enabled' => 1, 'status' => 'online']];
    require $theViews . 'servers.php';
} elseif (in_array($fixturePage, ['overview', 'overview-manual'], true)) {
    $statistics = ['statistics_mode' => $fixturePage === 'overview-manual' ? 'manual' : 'on_demand'];
    $tabs = FireballPluginVpnManagerV2::tabs('overview');
    $title = return_translation('vpn_manager_v2_overview_title');
    $migrationStatus = ['is_ready' => true];
    $overview = ['is_ready' => true, 'available' => true, 'data' => [
        'subscriptions' => ['active' => 29, 'total' => 31], 'servers' => ['active' => 3, 'total' => 4],
    ]];
    $dashboard = ['traffic' => 34 * 1024 ** 3, 'groups' => ['enabled' => 3, 'total' => 4], 'groups_export' => true,
        'warp' => ['last_check' => '2026-12-29 12:00:00', 'verified' => 1, 'failed' => 1],
        'external_errors' => 1, 'operation_errors' => 2,
        'expiring' => [
            ['id' => 11, 'subscription_label' => 'Тестовая подписка', 'expires_at' => '2027-01-03 14:25:00'],
            ['id' => 12, 'subscription_label' => null, 'expires_at' => '2027-01-04 10:00:00'],
        ],
        'operations' => [['operation_type' => 'sync_client', 'status' => 'completed', 'created_at' => '2026-12-29 12:01:00']]];
    $servers = [
        ['id' => 1, 'name' => 'Германия', 'is_enabled' => 1], ['id' => 2, 'name' => 'Финляндия', 'is_enabled' => 1],
        ['id' => 3, 'name' => 'Эстония', 'is_enabled' => 1], ['id' => 4, 'name' => 'Резерв', 'is_enabled' => 0],
    ];
    require $theViews . 'overview.php';
} elseif ($fixturePage === 'settings') {
    $tabs = FireballPluginVpnManagerV2::tabs('settings');
    $title = return_translation('vpn_manager_v2_tab_settings');
    $settings = Fireball\VpnManagerV2\Services\SettingsService::defaults();
    $templateVariables = [];
    $mailEnabled = false;
    require $theViews . 'settings.php';
} elseif ($fixturePage === 'monitoring') {
    $tabs = FireballPluginVpnManagerV2::tabs('monitoring');
    $title = return_translation('vpn_manager_v2_control_monitoring');
    $section = 'monitoring';
    $healthReady = true;
    $settings = ['smart_connect_health_enabled' => true];
    $monitoringServers = [['id' => 17, 'name' => 'FIREBALL Agent', 'auth_type' => 'xray', 'is_enabled' => true]];
    $monitoringPreferences = [17 => ['mode' => 'agent', 'minutes' => 8, 'warp' => 'wireguard', 'socks_port' => 10880]];
    $serverHealth = [['server_name' => 'Выделенный стенд', 'state' => 'healthy', 'last_check_at' => '2026-12-29 12:00:00',
        'last_success_at' => '2026-12-29 12:00:00', 'consecutive_failures' => 0,
        'snapshot_json' => '{"panel":"online","warp":{"state":"verified","mode":"wireguard","latency_ms":34}}']];
    require $theViews . 'control-center.php';
} else {
    throw new InvalidArgumentException('Unknown fixture page');
}
echo '<script>';
readfile($project . '/public/assets/default/bootstrap/js/bootstrap.bundle.min.js');
echo '</script><script>';
echo <<<'JS'
window.vpnFixtureRequests = [];
window.fetch = async (url) => {
    window.vpnFixtureRequests.push(String(url));
    return {ok:true,json:async() => String(url).includes('/online/data') ?
    {summary:{users:12,unavailable:1,checked:3,total_servers:4},updated_at:'2026-12-29 12:05:00'} :
    {cpu:{percent:13,cores:4},memory:{percent:43},checked_at:'2026-12-29 12:05:00'}};
};
JS;

readfile($project . '/plugins/vpn-manager-v2/assets/vpn-manager-v2.js');
echo '</script></body></html>';
