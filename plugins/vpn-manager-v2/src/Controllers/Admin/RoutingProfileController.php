<?php

namespace Fireball\VpnManagerV2\Controllers\Admin;

use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Repositories\RoutingProfileRepository;
use Fireball\VpnManagerV2\Repositories\BalancerGroupRepository;
use Fireball\VpnManagerV2\Services\XrayRoutingProfileService;
use Fireball\VpnManagerV2\Support\Permissions;

final class RoutingProfileController
{
    private const PATH = '/admin/plugins/vpn-manager-v2/routing';

    public function index(): string
    {
        Permissions::authorize(Permissions::MANAGE_SETTINGS);
        $id = (int)get_route_param('id');
        $repository = new RoutingProfileRepository();
        $editor = new XrayRoutingProfileService($repository);
        $profile = $id > 0 ? $repository->find($id) : null;
        if ($id > 0 && !$profile) {
            abort('', 404);
        }
        $template = $_GET['template'] ?? '';
        $configuration = $editor->load($id) ?? $editor->template(is_string($template) ? $template : '');
        $preview = [
            'outbounds' => [['tag' => 'vpn-block', 'protocol' => 'blackhole']],
            'inbounds' => [['tag' => 'vpn-socks']],
            'routing' => [
                'balancers' => [['tag' => 'vpn-auto']],
                'domainStrategy' => 'AsIs',
                'rules' => [
                    ['type' => 'field', 'inboundTag' => ['vpn-dns'], 'balancerTag' => 'vpn-auto'],
                    ['type' => 'field', 'inboundTag' => ['vpn-socks'], 'network' => 'tcp,udp', 'port' => '53', 'outboundTag' => 'vpn-dns-out'],
                    ['type' => 'field', 'inboundTag' => ['vpn-socks'], 'network' => 'tcp,udp', 'balancerTag' => 'vpn-auto'],
                ],
            ],
        ];

        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/routing', \FireballPluginVpnManagerV2::viewData('routing', [
            'title' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_tab_routing'),
            'profiles' => $repository->choices(), 'balancerChoices' => (new BalancerGroupRepository())->all(), 'profile' => $profile, 'configuration' => $configuration,
            'warnings' => $editor->shadowed($configuration),
            'preview' => $editor->apply($preview, $configuration)['routing'],
        ]));
    }

    public function save(): never
    {
        Permissions::authorize(Permissions::MANAGE_SETTINGS);
        $id = (int)get_route_param('id');
        $input = request()->getData();
        $editor = new XrayRoutingProfileService();
        try {
            $operation = $input['operation'] ?? 'save';
            if (!in_array($operation, ['save', 'copy', 'import'], true)) {
                throw new \JsonException();
            }
            if ($operation === 'copy' && is_string($input['name'] ?? null)) {
                $suffix = ' ' . \FireballPluginVpnManagerV2::t('vpn_manager_v2_balancer_copy_suffix');
                if (trim($input['name']) !== '') {
                    $input['name'] = mb_substr(trim($input['name']), 0, 120 - mb_strlen($suffix)) . $suffix;
                }
            }
            if ($operation === 'import') {
                $json = $input['import'] ?? '';
                if (!is_string($json) || strlen($json) > 131072) {
                    throw new \JsonException();
                }
                $input = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($input) || !isset($input['name'], $input['domainStrategy'], $input['rules'])) {
                    throw new \JsonException();
                }
            }
            $id = $editor->save($operation === 'save' ? $id : 0, $input);
            session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_route_saved'));
        } catch (ValidationException $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\JsonException) {
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_route_invalid'));
        } catch (\Throwable $exception) {
            error_log('VPN Manager routing profile: ' . $exception::class);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_save_generic'));
        }
        response()->redirect(base_href(self::PATH . ($id > 0 ? '/' . $id : '')));
    }
}
