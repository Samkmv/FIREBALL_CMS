<?php
use Fireball\VpnManagerV2\Support\AdminActionDropdown;
use Fireball\VpnManagerV2\Support\Permissions;

$groupCanManage = Permissions::allows(Permissions::MANAGE_PLANS);
$panels = ['connections' => 'balancer_members', 'settings' => 'tab_settings', 'external' => 'control_external',
    'routing' => 'tab_routing', 'plans' => 'tab_plans'];
$panelIds = ['routing' => 'vpn-group-routing-panel'];
$actions = [];
if ($id && $groupCanManage) {
    $actions = [
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_balancer_copy'), 'type' => 'form', 'action' => $url,
            'hidden' => ['action' => 'copy'], 'icon' => 'ci-copy'],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_balancer_delete'), 'type' => 'form', 'action' => $url,
            'hidden' => ['action' => 'delete'], 'class' => 'text-danger', 'icon' => 'ci-trash',
            'form_attributes' => ['data-admin-delete-form' => true, 'data-delete-item' => $group['name'],
                'data-confirm-title' => FireballPluginVpnManagerV2::t('vpn_manager_v2_balancer_confirm_delete')]],
    ];
}
?>
<header class="fb-card fb-balancer-card">
    <a class="small d-inline-flex gap-1 align-items-center mb-2" href="<?= htmlSC($base) ?>">
        <i class="ci-arrow-left" aria-hidden="true"></i><?= $t('balancer_groups') ?>
    </a>
    <div class="fb-balancer-heading mb-0">
        <h2 class="h5 mb-0 fb-balancer-wrap" id="vpn-balancer-editor-title"><?= $id ? htmlSC($group['name']) : $t('balancer_add') ?></h2>
        <div class="d-flex align-items-center flex-wrap gap-2">
            <label class="fb-balancer-switch">
                <input type="checkbox" class="visually-hidden" role="switch" name="is_enabled" value="1" form="vpn-balancer-form"
                       <?= !empty($group['is_enabled']) ? 'checked' : '' ?> <?= $groupCanManage ? '' : 'disabled' ?>>
                <span class="fb-balancer-switch-track" aria-hidden="true"></span>
                <span><?= $t('balancer_enable_group') ?></span>
            </label>
            <?php if ($actions !== []): ?>
                <?= AdminActionDropdown::render($actions) ?>
            <?php endif; ?>
        </div>
    </div>
</header>
<div class="fb-card fb-vpn-group-navigation" data-vpn-group-navigation hidden>
    <div class="fb-vpn-group-tabs nav nav-pills" role="tablist" aria-label="<?= $t('control_group_sections') ?>">
        <?php foreach ($panels as $panelKey => $label): ?>
            <button type="button" class="nav-link" role="tab" id="vpn-group-tab-<?= $panelKey ?>" aria-selected="false"
                    aria-controls="<?= $panelIds[$panelKey] ?? 'vpn-group-' . $panelKey ?>" data-vpn-group-tab="<?= $panelKey ?>">
                <?= $t($label) ?>
            </button>
        <?php endforeach; ?>
    </div>
    <label class="fb-vpn-group-picker">
        <span class="visually-hidden"><?= $t('control_group_sections') ?></span>
        <select class="form-select" data-vpn-group-select>
            <?php foreach ($panels as $panelKey => $label): ?>
                <option value="<?= $panelKey ?>"><?= $t($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
</div>
