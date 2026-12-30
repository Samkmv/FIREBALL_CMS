<?php

use Fireball\VpnManagerV2\Controllers\Admin\NativeXrayController;

$router->get('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/xray', [NativeXrayController::class, 'show'])->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/xray/preview', [NativeXrayController::class, 'preview'])->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/xray/adopt', [NativeXrayController::class, 'adopt'])->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/xray/inbound-preview', [NativeXrayController::class, 'inboundPreview'])->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/xray/inbound-apply', [NativeXrayController::class, 'inboundApply'])->middleware(['auth', 'admin']);

use Fireball\VpnManagerV2\Controllers\Admin\ControlCenterController;
use Fireball\VpnManagerV2\Controllers\Admin\OverviewController;
use Fireball\VpnManagerV2\Controllers\Admin\OnlineController;
use Fireball\VpnManagerV2\Controllers\Admin\InboundController;
use Fireball\VpnManagerV2\Controllers\Admin\PlanController;
use Fireball\VpnManagerV2\Controllers\Admin\ServerController;
use Fireball\VpnManagerV2\Controllers\Admin\ServerPresetController;
use Fireball\VpnManagerV2\Controllers\Admin\ServerRecoveryController;
use Fireball\VpnManagerV2\Controllers\Admin\SubscriptionController;
use Fireball\VpnManagerV2\Controllers\Admin\SubscriptionDeviceController;
use Fireball\VpnManagerV2\Controllers\Admin\ConnectionController;
use Fireball\VpnManagerV2\Controllers\Admin\SettingsController;
use Fireball\VpnManagerV2\Controllers\Admin\BalancerGroupController;
use Fireball\VpnManagerV2\Controllers\Admin\RoutingProfileController;
use Fireball\VpnManagerV2\Controllers\Admin\SyncController;

/** @var \FBL\Router $router */

$router->post('/admin/plugins/vpn-manager-v2/monitoring/(?P<id>\d+)/(?P<action>save|check)/?',
    [ControlCenterController::class, 'monitoringAction'])->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/(?P<section>external-sources|native-xray|monitoring|recovery|backups)/?',
    [ControlCenterController::class, 'show'])->middleware(['auth', 'admin']);

$router->get('/admin/plugins/vpn-manager-v2/routing(?:/(?P<id>\d+))?/?', [RoutingProfileController::class, 'index'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/routing(?:/(?P<id>\d+))?/?', [RoutingProfileController::class, 'save'])
    ->middleware(['auth', 'admin']);

$router->get('/admin/plugins/vpn-manager-v2/balancers(?:/(?P<id>\d+))?/?', [BalancerGroupController::class, 'index'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/balancers(?:/(?P<id>\d+))?/?', [BalancerGroupController::class, 'change'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/balancers/(?P<id>\d+)/external/(?P<operation>subscription|connection)/?', [BalancerGroupController::class, 'external'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/balancers/(?P<id>\d+)/external/(?P<source>\d+)/(?P<operation>sync|auto-select|probe|toggle|detach|preview|replace|restore)/?', [BalancerGroupController::class, 'external'])
    ->middleware(['auth', 'admin']);

$router->get('/admin/plugins/vpn-manager-v2/online', [OnlineController::class, 'index'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/online/data', [OnlineController::class, 'data'])
    ->middleware(['auth', 'admin']);

$router->get('/admin/plugins/vpn-manager-v2', static function (): string {
    return (new OverviewController())->index();
})->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/schema/apply', [OverviewController::class, 'applyMigrations'])
    ->middleware(['auth', 'admin']);

$router->get('/admin/plugins/vpn-manager-v2/servers', [ServerController::class, 'index'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/servers/presets', [ServerPresetController::class, 'index'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/servers/presets/create', [ServerPresetController::class, 'form'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/presets/create', [ServerPresetController::class, 'save'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/servers/presets/(?P<id>\d+)', [ServerPresetController::class, 'form'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/presets/(?P<id>\d+)', [ServerPresetController::class, 'save'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/presets/(?P<id>\d+)/delete', [ServerPresetController::class, 'delete'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/presets/(?P<id>\d+)/external/subscription/?', [ServerPresetController::class, 'attachExternalSubscription'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/presets/(?P<id>\d+)/external/connection/?', [ServerPresetController::class, 'attachExternalConnection'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/presets/(?P<id>\d+)/external/order/?', [ServerPresetController::class, 'updateExternalSourceOrder'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/presets/(?P<id>\d+)/external/(?P<source>\d+)/toggle/?', [ServerPresetController::class, 'toggleExternalSource'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/presets/(?P<id>\d+)/external/(?P<source>\d+)/detach/?', [ServerPresetController::class, 'detachExternalSource'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/presets/(?P<id>\d+)/external/(?P<source>\d+)/sync/?', [ServerPresetController::class, 'syncExternalSource'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/presets/(?P<id>\d+)/external/(?P<source>\d+)/auto-select/?', [ServerPresetController::class, 'checkExternalSourceAutoSelect'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/discrepancies', [ServerRecoveryController::class, 'discrepancies'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/recovery/?', [ServerRecoveryController::class, 'index'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/recovery/inspect/?', [ServerRecoveryController::class, 'inspect'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/recovery/preview/?', [ServerRecoveryController::class, 'preview'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/recovery/backup/?', [ServerRecoveryController::class, 'backup'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/recovery/backup/verify/?', [ServerRecoveryController::class, 'verifyBackup'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/recovery/backup/schedule/?', [ServerRecoveryController::class, 'backupSchedule'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/recovery/backup/export/?', [ServerRecoveryController::class, 'exportBackup'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/recovery/apply/?', [ServerRecoveryController::class, 'apply'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/recovery/process/?', [ServerRecoveryController::class, 'process'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/recovery/progress/?', [ServerRecoveryController::class, 'runProgress'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/recovery/stop/?', [ServerRecoveryController::class, 'stopRun'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/servers/create', [ServerController::class, 'create'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/create', [ServerController::class, 'store'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/servers/edit/(?P<id>\d+)/?', [ServerController::class, 'edit'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/edit/(?P<id>\d+)/?', [ServerController::class, 'update'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/test', [ServerController::class, 'test'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/metrics/?', [ServerController::class, 'metrics'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/toggle', [ServerController::class, 'toggle'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/servers/delete', [ServerController::class, 'delete'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/servers/(?P<id>\d+)/delete/?', [ServerController::class, 'deletePreview'])
    ->middleware(['auth', 'admin']);

$router->get('/admin/plugins/vpn-manager-v2/inbounds', [InboundController::class, 'index'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/inbounds/observation/(?P<id>\d+)/?', [InboundController::class, 'observation'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/inbounds/sync', [InboundController::class, 'sync'])
    ->middleware(['auth', 'admin']);

$router->post('/admin/plugins/vpn-manager-v2/inbounds/archive', [InboundController::class, 'archive'])
    ->middleware(['auth', 'admin']);

$router->get('/admin/plugins/vpn-manager-v2/plans', [PlanController::class, 'index'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/plans/create', [PlanController::class, 'create'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/create', [PlanController::class, 'store'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/plans/edit/(?P<id>\d+)/?', [PlanController::class, 'edit'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/edit/(?P<id>\d+)/?', [PlanController::class, 'update'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/toggle', [PlanController::class, 'toggle'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/(?P<id>\d+)/delete/?', [PlanController::class, 'delete'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/(?P<id>\d+)/preview/?', [PlanController::class, 'preview'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/(?P<id>\d+)/reconcile/?', [PlanController::class, 'reconcile'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/(?P<id>\d+)/remove-obsolete/?', [PlanController::class, 'removeObsolete'])
    ->middleware(['auth', 'admin']);

$router->post('/admin/plugins/vpn-manager-v2/plans/(?P<id>\d+)/external/subscription/?', [PlanController::class, 'attachExternalSubscription'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/(?P<id>\d+)/external/connection/?', [PlanController::class, 'attachExternalConnection'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/(?P<id>\d+)/external/order/?', [PlanController::class, 'updateExternalSourceOrder'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/(?P<id>\d+)/external/(?P<source>\d+)/toggle/?', [PlanController::class, 'toggleExternalSource'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/(?P<id>\d+)/external/(?P<source>\d+)/detach/?', [PlanController::class, 'detachExternalSource'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/(?P<id>\d+)/external/(?P<source>\d+)/sync/?', [PlanController::class, 'syncExternalSource'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/plans/(?P<id>\d+)/external/(?P<source>\d+)/auto-select/?', [PlanController::class, 'checkExternalSourceAutoSelect'])
    ->middleware(['auth', 'admin']);

$router->get('/admin/plugins/vpn-manager-v2/subscriptions', [SubscriptionController::class, 'index'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/access-requests/(?P<id>\d+)/dismiss/?', [SubscriptionController::class, 'dismissAccessRequest'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/subscriptions/create', [SubscriptionController::class, 'create'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/create', [SubscriptionController::class, 'store'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/subscriptions/edit/(?P<id>\d+)/?', [SubscriptionController::class, 'edit'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/edit/(?P<id>\d+)/?', [SubscriptionController::class, 'update'])
    ->middleware(['auth', 'admin']);
// FIREBALL_VPN_RENEW_SYNC_PATCH_V1: renew-route
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/renew/?', [SubscriptionController::class, 'renew'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/rename/?', [SubscriptionController::class, 'rename'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/suspend/?', [SubscriptionController::class, 'suspend'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/rotate-link/?', [SubscriptionController::class, 'rotateLink'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/delete/?', [SubscriptionController::class, 'delete'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/create-missing/?', [SubscriptionController::class, 'createMissing'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/connections/order/?', [SubscriptionController::class, 'updateConnectionOrder'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/dependencies/subscription/?', [SubscriptionController::class, 'attachDependencySubscription'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/dependencies/connection/?', [SubscriptionController::class, 'attachDependencyConnection'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/dependencies/order/?', [SubscriptionController::class, 'updateDependencyOrder'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/dependencies/sync/?', [SubscriptionController::class, 'syncDependencies'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/dependencies/(?P<item>\d+)/toggle/?', [SubscriptionController::class, 'toggleDependency'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/dependencies/(?P<item>\d+)/detach/?', [SubscriptionController::class, 'detachDependency'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/external/subscription/?', [SubscriptionController::class, 'attachExternalSubscription'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/external/connection/?', [SubscriptionController::class, 'attachExternalConnection'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/external/order/?', [SubscriptionController::class, 'updateExternalSourceOrder'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/external/(?P<source>\d+)/toggle/?', [SubscriptionController::class, 'toggleExternalSource'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/external/(?P<source>\d+)/sync/?', [SubscriptionController::class, 'syncExternalSource'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/external/(?P<source>\d+)/auto-select/?', [SubscriptionController::class, 'checkExternalSourceAutoSelect'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/external/(?P<source>\d+)/detach/?', [SubscriptionController::class, 'detachExternalSource'])
    ->middleware(['auth', 'admin']);

// FIREBALL_VPN_HWID_RECONCILIATION_FINISH_V1: device-management-routes
$router->get('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/connections/(?P<node>\d+)/client-info/?', [SubscriptionController::class, 'clientInfo'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/devices/?', [SubscriptionDeviceController::class, 'index'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/devices/(?P<node>\d+)/(?P<device>\d+)/delete/?', [SubscriptionDeviceController::class, 'delete'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/devices/(?P<node>\d+)/clear/?', [SubscriptionDeviceController::class, 'clear'])
    ->middleware(['auth', 'admin']);

$router->get('/admin/plugins/vpn-manager-v2/subscriptions/(?P<id>\d+)/?', [SubscriptionController::class, 'show'])
    ->middleware(['auth', 'admin']);

$router->get('/admin/plugins/vpn-manager-v2/connections', [ConnectionController::class, 'index'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/connections/(?P<id>\d+)/?', [ConnectionController::class, 'show'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/connections/(?P<id>\d+)/edit/?', [ConnectionController::class, 'edit'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/connections/(?P<id>\d+)/edit/?', [ConnectionController::class, 'update'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/connections/(?P<id>\d+)/sync/?', [ConnectionController::class, 'sync'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/connections/(?P<id>\d+)/retry/?', [ConnectionController::class, 'retry'])
    ->middleware(['auth', 'admin']);

$router->get('/admin/plugins/vpn-manager-v2/operations', [SyncController::class, 'operations'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/conflicts', [SyncController::class, 'conflicts'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/conflicts/link', [SyncController::class, 'linkRemoteClient'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/sync-logs', [SyncController::class, 'logs'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/sync-logs/clear', [SyncController::class, 'clearLogs'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/sync/server/(?P<id>\d+)/?', [SyncController::class, 'server'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/sync/subscription/(?P<id>\d+)/?', [SyncController::class, 'subscription'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/sync/connection/(?P<id>\d+)/?', [SyncController::class, 'connection'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/sync/connection/(?P<id>\d+)/reset-traffic/?', [SyncController::class, 'resetTraffic'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/sync/full/?', [SyncController::class, 'full'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/operations/retry/?', [SyncController::class, 'retry'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/operations/process/?', [SyncController::class, 'processPending'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/operations/clear/?', [SyncController::class, 'clearOperations'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/operations/(?P<operation>[a-fA-F0-9-]{36})/cancel/?', [SyncController::class, 'cancel'])
    ->middleware(['auth', 'admin']);
$router->get('/admin/plugins/vpn-manager-v2/operations/(?P<operation>[a-fA-F0-9-]{36})/?', [SyncController::class, 'progress'])
    ->middleware(['auth', 'admin']);

$router->get('/admin/plugins/vpn-manager-v2/settings', [SettingsController::class, 'index'])
    ->middleware(['auth', 'admin']);
$router->post('/admin/plugins/vpn-manager-v2/settings', [SettingsController::class, 'update'])
    ->middleware(['auth', 'admin']);
