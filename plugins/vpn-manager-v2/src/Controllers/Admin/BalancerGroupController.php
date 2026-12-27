<?php

namespace Fireball\VpnManagerV2\Controllers\Admin;

use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Repositories\BalancerGroupRepository;
use Fireball\VpnManagerV2\Repositories\ExternalSourceRepository;
use Fireball\VpnManagerV2\Repositories\PlanRepository;
use Fireball\VpnManagerV2\Repositories\ServerPresetRepository;
use Fireball\VpnManagerV2\Services\BalancerGroupService;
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
            ],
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
}
