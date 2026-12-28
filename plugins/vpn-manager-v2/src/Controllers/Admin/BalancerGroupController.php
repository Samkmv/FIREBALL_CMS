<?php

namespace Fireball\VpnManagerV2\Controllers\Admin;

use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Exceptions\VpnManagerV2Exception;
use Fireball\VpnManagerV2\Repositories\BalancerGroupRepository;
use Fireball\VpnManagerV2\Repositories\ExternalSourceRepository;
use Fireball\VpnManagerV2\Repositories\PlanRepository;
use Fireball\VpnManagerV2\Repositories\ServerPresetRepository;
use Fireball\VpnManagerV2\Services\BalancerGroupService;
use Fireball\VpnManagerV2\Services\ExternalVpnSourceService;
use Fireball\VpnManagerV2\Services\SettingsService;
use Fireball\VpnManagerV2\Support\Permissions;

final class BalancerGroupController
{
    private const PATH = '/admin/plugins/vpn-manager-v2/balancers';

    public function index(): string
    {
        Permissions::authorize(Permissions::MANAGE_SETTINGS);
        $repository = new BalancerGroupRepository();
        $id = (int)get_route_param('id');
        $group = $id > 0 ? $repository->find($id) : null;
        if ($id > 0 && !$group) {
            abort('', 404);
        }
        $plans = new PlanRepository();
        $inbounds = $plans->inboundsForForm();
        foreach ($inbounds as &$inbound) {
            $inbound['name'] = $inbound['server_name'] . ' · ' . $inbound['name'];
        }
        unset($inbound);
        $groupSources = $group ? (new ExternalVpnSourceService(forBalancer: true))->itemsForParent($id) : [];
        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/balancers', \FireballPluginVpnManagerV2::viewData('balancers', [
            'title' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_tab_balancers'),
            'groups' => $repository->all(),
            'group' => $group ? BalancerGroupService::unpack($group) : [],
            'selectedPlans' => $group ? $repository->plans($id) : [],
            'plans' => $plans->choices(),
            'choices' => [
                'server' => $plans->serversForForm(),
                'inbound' => $inbounds,
                'preset' => (new ServerPresetRepository())->all(),
                'source' => (new ExternalSourceRepository())->choices(),
                'group_source' => $groupSources,
            ],
            'groupExternalSources' => $groupSources,
            'groupExportEnabled' => (new SettingsService())->current()['xray_auto']['groups_enabled'],
        ]));
    }

    public function change(): never
    {
        Permissions::authorize(Permissions::MANAGE_SETTINGS);
        Permissions::authorize(Permissions::MANAGE_PLANS);
        $id = (int)get_route_param('id');
        $destination = $id > 0 ? '/' . $id : '';
        try {
            $input = request()->getData();
            $action = is_string($input['action'] ?? null) ? $input['action'] : '';
            $id = (new BalancerGroupService())->change($id, $action, $input);
            $destination = $action === 'delete' ? '' : '/' . $id;
            session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_balancer_saved'));
        } catch (ValidationException $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            error_log('VPN Manager balancer update: ' . $exception::class);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_save_generic'));
        }
        response()->redirect(base_href(self::PATH . $destination));
    }

    public function external(): never
    {
        Permissions::authorize(Permissions::MANAGE_SETTINGS);
        Permissions::authorize(Permissions::MANAGE_PLANS);
        $id = (int)get_route_param('id');
        $sourceId = (int)get_route_param('source');
        $action = (string)get_route_param('operation');
        $adminId = (int)(get_user()['id'] ?? 0);
        $data = request()->getData();
        $field = static fn(string $name): string => is_string($data[$name] ?? null) ? $data[$name] : '';
        $service = new ExternalVpnSourceService(forBalancer: true);
        $t = static fn(string $key): string => \FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key);
        try {
            $result = match ($action) {
                'subscription' => $service->attachSubscription($id, $field('source_url'), $field('name'), $adminId),
                'connection' => $service->attachConnections($id, $field('connection_uri'), $field('name'), $adminId),
                'sync' => $service->sync($id, $sourceId, $adminId),
                'auto-select' => $service->describeAutoSelectCompatibility($id, $sourceId),
                'toggle' => $service->toggle($id, $sourceId, !empty($data['is_enabled']), $adminId),
                'detach' => $service->detach($id, $sourceId, $adminId),
            };
            if ($result === false) {
                throw new \InvalidArgumentException('external_source_missing');
            }
            if ($action === 'connection') {
                session()->setFlash($result['saved'] > 0 ? 'success' : 'info',
                    sprintf($t('flash_external_import'), $result['saved'], $result['duplicates']));
            } elseif ($action === 'auto-select') {
                session()->setFlash('info', $result);
            } else {
                session()->setFlash('success', $t(match ($action) {
                    'subscription' => 'balancer_group_source_attached',
                    'sync' => 'flash_external_synced',
                    'toggle' => 'flash_external_updated',
                    'detach' => 'balancer_group_source_detached',
                }));
            }
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\InvalidArgumentException $exception) {
            session()->setFlash('error', $t($exception->getMessage() === 'external_source_duplicate'
                ? 'error_external_duplicate' : 'error_external_missing'));
        } catch (\Throwable $exception) {
            error_log('VPN Manager balancer sources: ' . $exception::class);
            session()->setFlash('error', $t('error_external_generic'));
        }
        response()->redirect(base_href(self::PATH . '/' . $id . '#balancer-external-sources'));
    }
}
