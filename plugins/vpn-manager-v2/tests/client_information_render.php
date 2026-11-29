<?php
// Deterministic visual fixture using the real CMS template. No application bootstrap.
require __DIR__ . '/client_information_unit.php';
function get_csrf_field(): string { return '<input type="hidden" name="needCSRFToken" value="fixture">'; }
function return_translation(string $key): string {
    static $translations;
    $translations ??= require dirname(__DIR__, 3) . '/app/Languages/ru.php';
    return $translations[$key] ?? $key;
}
function print_translation(string $key): void { echo return_translation($key); }
function view(): object {
    return new class {
        public function renderPartial(string $name, array $data = []): string {
            if (in_array($name, ['admin/shell_open', 'admin/shell_close'], true)) return '';
            extract($data);
            ob_start(); require dirname(__DIR__, 3) . '/app/Views/themes/default/' . $name . '.php';
            return ob_get_clean();
        }
    };
}
$subscription = ['id' => 14, 'user_id' => 1, 'user_name' => 'Тестовый клиент', 'user_login' => 'fixture',
    'client_display_name' => 'Новое имя клиента',
    'user_email' => 'fixture@example.test', 'plan_id' => 1, 'plan_name' => 'Тестовый тариф', 'status' => 'active',
    'starts_at' => '2026-10-01 12:00:00', 'expires_at' => '2026-11-01 12:00:00',
    'traffic_used_bytes' => 1024 ** 3 * 8, 'traffic_limit_bytes' => 1024 ** 3 * 10,
    'device_limit' => 2, 'ip_limit' => 1, 'token_preview' => 'demo…demo', 'revision' => 1];
$nodes = [[
    'id' => 7, 'subscription_id' => 14, 'status' => 'active', 'server_id' => 1, 'server_name' => 'Германия',
    'inbound_id' => 2, 'inbound_name' => 'Основной Reality', 'remote_inbound_id' => 42,
    'protocol' => 'vless', 'network' => 'tcp', 'security' => 'reality', 'flow' => 'xtls-rprx-vision',
    'client_email' => 'fixture@example.test', 'remote_client_preview' => '12345678…5678',
    'desired_enabled' => 1, 'sync_status' => 'synced', 'traffic_sync_status' => 'synced',
    'traffic_used_bytes' => 1024 ** 3 * 8, 'traffic_limit_bytes' => 1024 ** 3 * 10,
    'upload_bytes' => 1024 ** 3, 'download_bytes' => 1024 ** 3 * 7,
    'traffic_synced_at' => '2026-10-07 12:00:00', 'last_seen_remote_at' => '2026-10-07 12:00:00',
]];
if (in_array('--multi', $argv, true)) {
    $nodes[] = array_replace($nodes[0], ['id' => 8, 'traffic_used_bytes' => 1024 ** 3 * 2,
        'upload_bytes' => 1024 ** 3, 'download_bytes' => 1024 ** 3]);
    $nodes[] = array_replace($nodes[0], ['id' => 9, 'server_id' => 2, 'server_name' => 'Нидерланды',
        'traffic_used_bytes' => 1024 ** 3 * 3, 'upload_bytes' => 1024 ** 3,
        'download_bytes' => 1024 ** 3 * 2]);
    $subscription['traffic_used_bytes'] = 1024 ** 3 * 13;
}
if (in_array('--unknown', $argv, true)) {
    $subscription['traffic_used_bytes'] = 0;
    $nodes[0]['traffic_synced_at'] = null; $nodes[0]['traffic_sync_status'] = 'failed';
    $nodes[0]['traffic_used_bytes'] = 0;
}
if (in_array('--three-servers', $argv, true) && count($nodes) === 3) {
    $nodes[1]['server_id'] = 2; $nodes[1]['server_name'] = 'Нидерланды';
    $nodes[2]['server_id'] = 3; $nodes[2]['server_name'] = 'Нидерланды 2';
}
if (in_array('--all-unknown', $argv, true)) {
    foreach ($nodes as &$fixtureNode) {
        $fixtureNode['traffic_used_bytes'] = $fixtureNode['upload_bytes'] = $fixtureNode['download_bytes'] = 0;
        $fixtureNode['traffic_synced_at'] = null; $fixtureNode['traffic_sync_status'] = 'pending';
    }
    unset($fixtureNode);
    $subscription['traffic_used_bytes'] = 0;
}
if (in_array('--unlimited', $argv, true)) {
    $subscription['traffic_limit_bytes'] = null;
    $subscription['expires_at'] = null;
}
if (in_array('--stale-total', $argv, true)) { $subscription['traffic_used_bytes'] = 0; }
if (in_array('--large-limit', $argv, true)) { $subscription['traffic_limit_bytes'] = 30 * 1024 ** 3; }
if (in_array('--expired', $argv, true)) { $subscription['expires_at'] = '2026-01-01 00:00:00'; }
if (in_array('--pending-delete', $argv, true) || in_array('--deleted', $argv, true)) {
    $subscription['status'] = in_array('--deleted', $argv, true) ? 'deleted' : 'pending_remote_delete';
    $nodes[0]['status'] = $subscription['status'];
    $nodes[0]['desired_enabled'] = 0;
    $reconciliationSummary = ['plan_count' => 3, 'created_count' => 0, 'missing_count' => 3,
        'obsolete_count' => 0, 'matches' => false, 'checked_at' => '2026-10-09 23:57:01'];
}
if (in_array('--plan-external', $argv, true)) {
    $planExternalSources = [[
        'id' => 3, 'plan_id' => 1, 'name' => 'Общая внешняя подписка', 'source_type' => 'subscription_url',
        'source_preview' => 'https://subscriptions.example.test/…', 'config_count' => 4,
        'is_enabled' => 1, 'sync_status' => 'synced', 'last_sync_at' => '2026-10-07 12:00:00', 'last_error' => null,
    ]];
}
if (in_array('--sync-before', $argv, true) || in_array('--sync-after', $argv, true)) {
    $before = in_array('--sync-before', $argv, true);
    $subscription['expires_at'] = null;
    $subscription['status'] = $before ? 'partial_sync' : 'active';
    $subscription['last_error'] = $before ? 'Не удалось подключиться к 3x-ui.' : null;
    $nodes[] = array_replace($nodes[0], ['id' => 8, 'server_name' => 'Второй сервер', 'server_id' => 2,
        'status' => $before ? 'sync_error' : 'active', 'last_error' => $subscription['last_error']]);
    $nodes[] = array_replace($nodes[0], ['id' => 9, 'server_name' => 'Старый сервер', 'server_id' => 3,
        'status' => 'deleted', 'is_obsolete' => 1]);
    $reconciliationSummary = ['plan_count' => 2, 'created_count' => $before ? 1 : 2,
        'missing_count' => $before ? 1 : 0, 'obsolete_count' => 0, 'matches' => !$before,
        'can_create_missing' => $before];
}
$autoTraffic = in_array('--auto-traffic', $argv, true);
if ($autoTraffic) {
    $subscription['expires_at'] = null;
    $effectiveStatus = ['effective_status' => 'active', 'inactive_reason' => null];
}
ob_start();
if (in_array('--connection', $argv, true)) {
    $connection = array_replace($subscription, $nodes[0], [
        'subscription_status' => $subscription['status'], 'server_code' => 'de',
        'last_sync_at' => '2026-10-07 12:00:00', 'sync_status' => 'synced',
    ]);
    require dirname(__DIR__) . '/views/admin/connection-show.php';
} elseif (in_array('--edit', $argv, true)) {
    $plans = [['id' => 1, 'name' => 'Тестовый тариф', 'duration_days' => 30,
        'traffic_limit_bytes' => 1024 ** 3 * 10, 'device_limit' => 2, 'ip_limit' => 1, 'node_count' => 1]];
    $trafficInput = \Fireball\VpnManagerV2\Support\TrafficFormatter::inputParts($subscription['traffic_limit_bytes']);
    require dirname(__DIR__) . '/views/admin/subscription-edit.php';
} elseif (in_array('--profile-traffic', $argv, true)) {
    $selected = $subscription + ['effective_status' => 'active'];
    $trafficNodes = $nodes;
    require dirname(__DIR__) . '/views/public/traffic.php';
} elseif (in_array('--partial', $argv, true)) {
    $subscriptionId = 14; require dirname(__DIR__) . '/views/admin/partials/subscription-client-info.php';
} else {
    require dirname(__DIR__) . '/views/admin/subscription-show.php';
}
$content = ob_get_clean();
echo '<!doctype html><html lang="ru" data-bs-theme="dark"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/assets/default/icons/cartzilla-icons.min.css"><link rel="stylesheet" href="/assets/default/css/theme.min.css"><link rel="stylesheet" href="/assets/default/css/style.css"><link rel="stylesheet" href="/assets/default/css/admin-ui.css"></head><body class="fb-admin-body"><main class="container py-4">' . $content . '</main><script src="/plugins/vpn-manager-v2/assets/vpn-manager-v2.js"></script></body></html>';
