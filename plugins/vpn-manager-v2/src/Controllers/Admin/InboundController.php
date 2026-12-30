<?php

namespace Fireball\VpnManagerV2\Controllers\Admin;

use Fireball\VpnManagerV2\Clients\ServerClientFactory;
use Fireball\VpnManagerV2\Exceptions\VpnManagerV2Exception;
use Fireball\VpnManagerV2\Repositories\InboundRepository;
use Fireball\VpnManagerV2\Repositories\ServerRepository;
use Fireball\VpnManagerV2\Services\InboundSyncService;
use Fireball\VpnManagerV2\Services\ServerSecretService;
use Fireball\VpnManagerV2\Services\SettingsService;
use Fireball\VpnManagerV2\Support\Permissions;
use Fireball\VpnManagerV2\Support\PollingSnapshot;
use Fireball\VpnManagerV2\Support\ServerConfigurationSignature;

final class InboundController
{
    public function index(): string
    {
        Permissions::authorize(Permissions::VIEW);

        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/inbounds', \FireballPluginVpnManagerV2::viewData('inbounds', [
            'title' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_inbounds_title'),
            'subtitle' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_inbounds_subtitle'),
            'statistics' => (new SettingsService())->current(),
            'inbounds' => (new InboundRepository())->all(),
            'servers' => (new ServerRepository())->all(),
        ]));
    }

    public function observation(): never
    {
        Permissions::authorize(Permissions::VIEW);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        try {
            $server = (new ServerRepository())->findWithSecrets((int)get_route_param('id'));
            if (!$server || empty($server['is_enabled'])) {
                http_response_code(404);
                echo '{}';
                exit;
            }
            $settings = (new SettingsService())->current();
            $refresh = ($_GET['refresh'] ?? '') === '1' || $settings['statistics_mode'] === 'on_demand';
            $scope = 'inbound-observation:' . $server['id'] . ':' . ServerConfigurationSignature::hash($server);
            $state = PollingSnapshot::read($scope, $settings['statistics_cache_seconds'], $refresh
                ? static function () use ($server): array {
                    $client = ServerClientFactory::create((new ServerSecretService())->clientConfig($server, 3, 5));
                    $rows = [];
                    foreach ($client->listInbounds() as $inbound) {
                        $rows[] = [
                            'id' => (int)($inbound['id'] ?? 0),
                            'port' => (int)($inbound['port'] ?? 0),
                            'protocol' => mb_substr((string)($inbound['protocol'] ?? ''), 0, 24),
                            'enabled' => filter_var($inbound['enable'] ?? false, FILTER_VALIDATE_BOOLEAN),
                        ];
                    }
                    return $rows;
                }
                : null);
            echo json_encode([
                'rows' => $state['data'],
                'checked_at' => $state['at'] ? date('Y-m-d H:i:s', $state['at']) : null,
                'stale' => $state['failures'] > 0,
            ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Throwable $exception) {
            error_log('VPN inbound observation failed: ' . $exception::class);
            http_response_code(503);
            echo '{}';
        }
        exit;
    }

    public function archive(): void
    {
        Permissions::authorize(Permissions::MANAGE_INBOUNDS);
        try {
            (new InboundRepository())->archiveMissing((int)request()->post('id'));
            session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_inbound_archived'));
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            log_error_details('VPN inbound archive failed', [], $exception);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_inbound_sync_generic'));
        }

        response()->redirect(base_href('/admin/plugins/vpn-manager-v2/inbounds'));
    }

    public function sync(): void
    {
        Permissions::authorize(Permissions::MANAGE_INBOUNDS);

        $serverId = (int)request()->post('server_id');
        try {
            $result = (new InboundSyncService())->sync($serverId);
            session()->setFlash('success', sprintf(
                \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_inbounds_synced'),
                $result->received,
                $result->created,
                $result->updated,
                $result->missing,
            ));
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            log_error_details('VPN Manager V2 inbound sync failed', ['Server' => $serverId], $exception);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_inbound_sync_generic'));
        }

        response()->redirect(base_href('/admin/plugins/vpn-manager-v2/inbounds'));
    }
}
