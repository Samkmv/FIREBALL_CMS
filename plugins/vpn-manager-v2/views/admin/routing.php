<?php

use Fireball\VpnManagerV2\Services\XrayRoutingProfileService;

$t = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key));
$base = base_href('/admin/plugins/vpn-manager-v2/routing');
$id = (int)($profile['id'] ?? 0);
$url = $id > 0 ? $base . '/' . $id : $base;
$json = static fn(array $value): string => htmlSC(json_encode($value,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$groupTargets = [];
foreach (($balancerChoices ?? []) as $balance) {
    $groupTargets['group:' . (int)$balance['id']] = $balance['name'];
}
$renderRule = static function (array $rule, string $index) use ($t, $groupTargets): void { ?>
    <fieldset class="border rounded-4 p-3" data-vpn-route-row>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <label class="form-check">
                <input type="hidden" name="rules[<?= $index ?>][enabled]" value="0">
                <input class="form-check-input" type="checkbox" name="rules[<?= $index ?>][enabled]"
                       value="1" <?= !empty($rule['enabled']) ? 'checked' : '' ?>>
                <span class="form-check-label"><?= $t('route_rule_active') ?></span>
            </label>
            <div class="btn-group">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-vpn-route-action="up" aria-label="<?= $t('move_external_up') ?>">↑</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-vpn-route-action="down" aria-label="<?= $t('move_external_down') ?>">↓</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-vpn-route-action="remove" aria-label="<?= $t('route_remove_rule') ?>">×</button>
            </div>
        </div>
        <div class="row g-3">
            <?php foreach ([
                'domains' => 'domain:example.org, full:sub.example.org, geosite:category-ads-all',
                'ips' => '192.0.2.0/24, 2001:db8::/32, geoip:private',
                'ports' => '443, 3074-3080', 'protocols' => 'quic, bittorrent',
            ] as $key => $example): ?>
                <label class="col-md-6">
                    <span class="form-label"><?= $t('route_' . $key) ?></span>
                    <input class="form-control" name="rules[<?= $index ?>][<?= $key ?>]" maxlength="2048"
                           placeholder="<?= htmlSC($example) ?>" value="<?= htmlSC(implode(', ', $rule[$key] ?? [])) ?>">
                </label>
            <?php endforeach; ?>
            <label class="col-md-6">
                <span class="form-label"><?= $t('route_network') ?></span>
                <select class="form-select" name="rules[<?= $index ?>][network]">
                    <option value=""><?= $t('route_any') ?></option>
                    <?php foreach (['tcp', 'udp'] as $network): ?>
                        <option value="<?= $network ?>" <?= ($rule['network'] ?? '') === $network ? 'selected' : '' ?>><?= strtoupper($network) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="col-md-6">
                <span class="form-label"><?= $t('route_target') ?></span>
                <select class="form-select" name="rules[<?= $index ?>][target]">
                    <?php foreach (XrayRoutingProfileService::TARGETS as $target): ?>
                        <option value="<?= $target ?>" <?= ($rule['target'] ?? '') === $target ? 'selected' : '' ?>><?= $t('route_target_' . $target) ?></option>
                    <?php endforeach; ?>
                    <?php if ($groupTargets !== []): ?>
                        <optgroup label="<?= $t('tab_balancers') ?>">
                            <?php foreach ($groupTargets as $groupKey => $groupName): ?>
                                <option value="<?= htmlSC($groupKey) ?>" <?= ($rule['target'] ?? '') === $groupKey ? 'selected' : '' ?>><?= htmlSC($groupName) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endif; ?>
                    <?php if (str_starts_with($rule['target'] ?? '', 'group:') && !isset($groupTargets[$rule['target']])): ?>
                        <option selected value="<?= htmlSC($rule['target']) ?>"><?= $t('balancer_missing_member') ?> #<?= (int)substr($rule['target'], 6) ?></option>
                    <?php endif; ?>
                </select>
            </label>
        </div>
    </fieldset>
<?php }; ?>
<?= view()->renderPartial('admin/shell_open', ['title' => $title]) ?>
<?php require __DIR__ . '/partials/tabs.php'; ?>
<div class="fb-balancer-layout">
    <aside class="fb-card fb-balancer-sidebar" aria-label="<?= $t('tab_routing') ?>">
        <div class="fb-balancer-sidebar-header">
            <h2 class="h6 mb-0"><?= $t('tab_routing') ?></h2>
            <a class="btn btn-sm btn-outline-primary" href="<?= htmlSC($base) ?>"><?= $t('route_new') ?></a>
        </div>
        <div class="list-group list-group-flush">
            <?php foreach ($profiles as $item): ?>
                <a class="list-group-item list-group-item-action text-break<?= (int)$item['id'] === $id ? ' active' : '' ?>"
                   <?= (int)$item['id'] === $id ? 'aria-current="page"' : '' ?>
                   href="<?= htmlSC($base . '/' . (int)$item['id']) ?>"><?= htmlSC($item['name']) ?></a>
            <?php endforeach; ?>
        </div>
        <a class="btn btn-sm btn-outline-secondary mt-3" href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/settings#vpnXrayTitle')) ?>"><?= $t('route_global_settings') ?></a>
    </aside>
    <div class="fb-balancer-editor">
        <form class="fb-card fb-balancer-card" method="post" action="<?= htmlSC($url) ?>" data-vpn-route-editor>
            <?= get_csrf_field() ?>
            <input type="hidden" name="revision" value="<?= (int)($profile['revision'] ?? 0) ?>">
            <p class="form-text mt-0"><?= $t('route_help') ?></p>
            <?php if (!$id): ?>
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <?php foreach (['all', 'split', 'custom', 'gaming', 'forced'] as $template): ?>
                        <a class="btn btn-sm btn-outline-secondary" href="<?= htmlSC($base . '?template=' . $template) ?>"><?= $t('route_template_' . $template) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="row g-3 mb-3">
                <label class="col-md-8">
                    <span class="form-label"><?= $t('col_name') ?></span>
                    <input class="form-control" name="name" maxlength="120" required
                           value="<?= htmlSC($profile['name'] ?? '') ?>" placeholder="<?= $t('route_template_custom') ?>">
                </label>
                <label class="col-md-4">
                    <span class="form-label">domainStrategy</span>
                    <select class="form-select" name="domainStrategy">
                        <?php foreach (XrayRoutingProfileService::STRATEGIES as $strategy): ?>
                            <option <?= $strategy === $configuration['domainStrategy'] ? 'selected' : '' ?>><?= $strategy ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <?php foreach ($warnings as [$rule, $earlier]): ?>
                <div class="alert alert-warning py-2"><?= htmlSC(sprintf(FireballPluginVpnManagerV2::t('vpn_manager_v2_route_shadowed'), $rule, $earlier)) ?></div>
            <?php endforeach; ?>
            <div class="d-grid gap-2" data-vpn-route-rules>
                <?php foreach ($configuration['rules'] as $index => $rule) $renderRule($rule, (string)$index); ?>
            </div>
            <template data-vpn-route-template><?php $renderRule([], 'NEW'); ?></template>
            <div class="d-flex flex-wrap gap-2 mt-3">
                <button type="button" class="btn btn-outline-secondary" data-vpn-route-add><?= $t('route_add_rule') ?></button>
                <button type="submit" class="btn btn-primary" name="operation" value="save"><?= $t('save') ?></button>
                <?php if ($id): ?>
                    <button type="submit" class="btn btn-outline-secondary" name="operation" value="copy"><?= $t('route_copy') ?></button>
                <?php endif; ?>
            </div>
        </form>
        <section class="fb-card fb-balancer-card">
            <details>
                <summary class="fw-semibold"><?= $t('route_preview') ?></summary>
                <pre class="small border rounded-4 p-3 mt-2 mb-0 overflow-auto"><?= $json($preview) ?></pre>
            </details>
            <?php if ($id): ?>
                <details class="mt-3">
                    <summary class="fw-semibold"><?= $t('route_export') ?></summary>
                    <textarea aria-label="<?= $t('route_export') ?>" class="form-control font-monospace mt-2" rows="7" readonly><?= $json(['name' => $profile['name']] + $configuration) ?></textarea>
                </details>
            <?php endif; ?>
            <details class="mt-3">
                <summary class="fw-semibold"><?= $t('route_import') ?></summary>
                <form method="post" action="<?= htmlSC($base) ?>" class="mt-2">
                    <?= get_csrf_field() ?>
                    <label class="d-block mb-2">
                        <span class="form-label"><?= $t('route_import') ?></span>
                        <textarea class="form-control font-monospace" name="import" maxlength="131072" rows="5"
                                  placeholder='{"name":"VPN","domainStrategy":"IPIfNonMatch","rules":[]}' required></textarea>
                    </label>
                    <button type="submit" class="btn btn-outline-secondary" name="operation" value="import"><?= $t('route_import') ?></button>
                </form>
            </details>
        </section>
    </div>
</div>
<?php require __DIR__ . '/partials/tabs-close.php'; ?>
<?= view()->renderPartial('admin/shell_close') ?>
