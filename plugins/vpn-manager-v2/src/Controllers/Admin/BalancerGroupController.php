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
    private const SOURCE_PREVIEW = 'vpn_v2_group_source_preview';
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
        $settings = (new SettingsService())->current()['xray_auto'];
        $editId = (int)($_GET['edit_source'] ?? 0);
        $editSource = null;
        $preview = null;
        if ($editId > 0 && Permissions::allows(Permissions::MANAGE_PLANS)) {
            foreach ($groupSources as $source) {
                if ((int)$source['id'] === $editId) {
                    $editSource = $source;
                    break;
                }
            }
            $pending = session()->get(self::SOURCE_PREVIEW);
            if ($editSource && !empty($_GET['preview']) && $this->matchesPreview($pending, $id, $editId)) {
                $preview = ['nonce' => $pending['nonce'], 'changes' => $pending['data']['changes']];
            }
        }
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
            'routingProfiles' => (new \Fireball\VpnManagerV2\Repositories\RoutingProfileRepository())->choices(),
            'groupExportEnabled' => $settings['groups_enabled'],
            'groupSourceInterval' => $settings['group_source_interval'],
            'groupSourceEdit' => $editSource,
            'groupSourcePreview' => $preview,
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
        $destination = self::PATH . '/' . $id;
        $editUrl = $destination . '?edit_source=' . $sourceId;
        if (in_array($action, ['preview', 'replace'], true)) {
            $destination = $editUrl;
        }
        try {
            $result = match ($action) {
                'subscription' => $service->attachSubscription($id, $field('source_url'), $field('name'), $adminId),
                'connection' => $service->attachConnections($id, $field('connection_uri'), $field('name'), $adminId),
                'preview' => $this->previewEdit($service, $id, $sourceId, $field('name'), $field('source')),
                'replace' => $this->confirmEdit($service, $id, $sourceId, $field('nonce'), $adminId),
                'restore' => $service->restoreGroupConfiguration($id, $sourceId, $adminId),
                'sync' => $service->sync($id, $sourceId, $adminId),
                'auto-select' => $service->describeAutoSelectCompatibility($id, $sourceId),
                'probe' => $service->checkGroupConnection($id, $sourceId),
                'toggle' => $service->toggle($id, $sourceId, !empty($data['is_enabled']), $adminId),
                'detach' => $service->detach($id, $sourceId, $adminId),
            };
            if ($result === false) {
                throw new \InvalidArgumentException('external_source_missing');
            }
            if ($action === 'connection') {
                session()->setFlash($result['saved'] > 0 ? 'success' : 'info',
                    sprintf($t('flash_external_import'), $result['saved'], $result['duplicates']));
            } elseif (in_array($action, ['auto-select', 'probe'], true)) {
                session()->setFlash('info', $result);
            } elseif ($action === 'preview') {
                $destination = $editUrl . '&preview=1';
            } else {
                $destination = self::PATH . '/' . $id;
                session()->setFlash('success', $t(match ($action) {
                    'subscription' => 'balancer_group_source_attached',
                    'sync' => 'flash_external_synced',
                    'toggle' => 'flash_external_updated',
                    'detach' => 'balancer_group_source_detached',
                    'replace' => 'external_edit_applied',
                    'restore' => 'external_edit_restored',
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
        response()->redirect(base_href($destination . (str_starts_with($destination, $editUrl) ? '#balancer-source-edit' : '#balancer-external-sources')));
    }

    private function matchesPreview(mixed $preview, int $groupId, int $sourceId): bool
    {
        return is_array($preview) && $preview['group'] === $groupId && $preview['source'] === $sourceId
            && $preview['expires'] >= time();
    }

    private function previewEdit(ExternalVpnSourceService $service, int $groupId, int $id, string $name, string $source): void
    {
        session()->remove(self::SOURCE_PREVIEW);
        $data = $service->previewGroupEdit($groupId, $id, $name, $source);
        session()->set(self::SOURCE_PREVIEW, [
            'group' => $groupId, 'source' => $id,
            'nonce' => bin2hex(random_bytes(24)), 'expires' => time() + 600, 'data' => $data,
        ]);
    }

    private function confirmEdit(ExternalVpnSourceService $service, int $groupId, int $id, string $nonce, int $adminId): void
    {
        $preview = session()->get(self::SOURCE_PREVIEW);
        if (!$this->matchesPreview($preview, $groupId, $id) || !hash_equals($preview['nonce'], $nonce)) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_external_edit_stale'));
        }
        $service->applyGroupEdit($groupId, $id, $preview['data'], $adminId);
        session()->remove(self::SOURCE_PREVIEW);
    }
}
