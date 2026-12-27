<?php

namespace Fireball\VpnManagerV2\Controllers\Admin;

use Fireball\VpnManagerV2\Exceptions\VpnManagerV2Exception;
use Fireball\VpnManagerV2\Repositories\PlanRepository;
use Fireball\VpnManagerV2\Repositories\ServerPresetRepository;
use Fireball\VpnManagerV2\Services\ServerPresetService;
use Fireball\VpnManagerV2\Services\ExternalVpnSourceService;
use Fireball\VpnManagerV2\Support\Permissions;

final class ServerPresetController
{
    private const PATH = '/admin/plugins/vpn-manager-v2/servers/presets';

    public function index(): string
    {
        Permissions::authorize(Permissions::VIEW);
        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/server-presets', \FireballPluginVpnManagerV2::viewData('servers', [
            'title' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_presets_title'),
            'presets' => (new ServerPresetRepository())->all(),
        ]));
    }

    public function form(): string
    {
        $this->authorizeChanges();
        $id = (int)get_route_param('id');
        $presets = new ServerPresetRepository();
        $preset = $id > 0 ? $presets->find($id) : null;
        if ($id > 0 && !$preset) {
            abort('', 404);
        }
        $plans = new PlanRepository();
        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/server-preset-form', \FireballPluginVpnManagerV2::viewData('servers', [
            'title' => \FireballPluginVpnManagerV2::t($preset ? 'vpn_manager_v2_preset_edit' : 'vpn_manager_v2_preset_add'),
            'preset' => $preset,
            'selectedNodes' => $preset ? $presets->nodes($id) : [],
            'linkedPlans' => $preset ? $presets->plans($id) : [],
            'servers' => $plans->serversForForm(),
            'inbounds' => $plans->inboundsForForm(),
            'externalSources' => $preset ? (new ExternalVpnSourceService(forPreset: true))->itemsForParent($id) : [],
        ]));
    }

    public function save(): never
    {
        $this->authorizeChanges();
        $id = (int)get_route_param('id');
        $destination = self::PATH . ($id > 0 ? '/' . $id : '/create');
        try {
            $result = (new ServerPresetService())->save($id, request()->getData(), $this->adminId());
            $destination = self::PATH . '/' . $result['id'];
            $message = \FireballPluginVpnManagerV2::t('vpn_manager_v2_preset_saved');
            if ($result['plans'] > 0) {
                $message .= ' ' . sprintf(\FireballPluginVpnManagerV2::t('vpn_manager_v2_preset_applied'), $result['plans'], $result['queued']);
            }
            session()->setFlash('success', $message);
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            log_error_details('VPN server preset save failed', ['Preset' => $id], $exception);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_save_generic'));
        }
        response()->redirect(base_href($destination));
    }

    public function delete(): never
    {
        $this->authorizeChanges();
        $id = (int)get_route_param('id');
        try {
            (new ServerPresetService())->delete($id, $this->adminId());
            session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_preset_deleted'));
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            log_error_details('VPN server preset removal failed', ['Preset' => $id], $exception);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_preset_delete_error'));
        }
        response()->redirect(base_href(self::PATH));
    }

    public function attachExternalSubscription(): void { $this->externalAction('subscription', 'vpn_manager_v2_flash_external_attached'); }
    public function attachExternalConnection(): void { $this->externalAction('connection', 'vpn_manager_v2_flash_external_import'); }
    public function toggleExternalSource(): void { $this->externalAction('toggle', 'vpn_manager_v2_flash_external_updated'); }
    public function detachExternalSource(): void { $this->externalAction('detach', 'vpn_manager_v2_flash_external_detached'); }
    public function syncExternalSource(): void { $this->externalAction('sync', 'vpn_manager_v2_flash_external_synced'); }
    public function checkExternalSourceAutoSelect(): void { $this->externalAction('auto-select', ''); }
    public function updateExternalSourceOrder(): void { $this->externalAction('order', 'vpn_manager_v2_flash_external_order_saved'); }

    private function externalAction(string $action, string $successKey): never
    {
        $this->authorizeChanges();
        $id = (int)get_route_param('id');
        $sourceId = (int)get_route_param('source');
        $data = request()->getData();
        try {
            if (!(new ServerPresetRepository())->find($id)) {
                throw new VpnManagerV2Exception(\FireballPluginVpnManagerV2::t('vpn_manager_v2_preset_missing'));
            }
            $service = new ExternalVpnSourceService(forPreset: true);
            $result = match ($action) {
                'subscription' => $service->attachSubscription($id, (string)($data['source_url'] ?? ''), (string)($data['name'] ?? ''), $this->adminId()),
                'connection' => $service->attachConnections($id, (string)($data['connection_uri'] ?? ''), (string)($data['name'] ?? ''), $this->adminId()),
                'toggle' => $service->toggle($id, $sourceId, !empty($data['is_enabled']), $this->adminId()),
                'detach' => $service->detach($id, $sourceId, $this->adminId()),
                'sync' => $service->sync($id, $sourceId, $this->adminId()),
                'auto-select' => $service->describeAutoSelectCompatibility($id, $sourceId),
                'order' => $service->reorder($id, is_array($data['external_source_order'] ?? null) ? $data['external_source_order'] : [], $this->adminId()),
            };
            if (in_array($action, ['toggle', 'detach'], true) && !$result) {
                throw new \InvalidArgumentException('external_source_missing');
            }
            if ($action === 'connection') {
                session()->setFlash($result['saved'] > 0 ? 'success' : 'info', sprintf(
                    \FireballPluginVpnManagerV2::t($successKey),
                    $result['saved'], $result['duplicates']
                ));
            } elseif ($action === 'auto-select') {
                session()->setFlash('info', $result);
            } else {
                session()->setFlash($action === 'order' && !$result ? 'info' : 'success', \FireballPluginVpnManagerV2::t(
                    $action === 'order' && !$result ? 'vpn_manager_v2_flash_no_changes' : $successKey
                ));
            }
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\InvalidArgumentException $exception) {
            session()->setFlash('error', \FireballPluginVpnManagerV2::t(match ($exception->getMessage()) {
                'external_source_duplicate' => 'vpn_manager_v2_error_external_duplicate',
                'external_source_order_invalid' => 'vpn_manager_v2_error_external_order_invalid',
                default => 'vpn_manager_v2_error_external_missing',
            }));
        } catch (\Throwable $exception) {
            log_error_details('VPN server preset external source action failed', ['Preset' => $id, 'Error Class' => $exception::class]);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_external_generic'));
        }
        response()->redirect(base_href(self::PATH . '/' . $id . '#external-sources'));
    }

    private function authorizeChanges(): void
    {
        Permissions::authorize(Permissions::MANAGE_SERVERS);
        Permissions::authorize(Permissions::MANAGE_PLANS);
    }

    private function adminId(): int
    {
        return (int)(get_user()['id'] ?? 0);
    }
}
