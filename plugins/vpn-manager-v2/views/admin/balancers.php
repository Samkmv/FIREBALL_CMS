<?php
$t = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key));
$base = base_href('/admin/plugins/vpn-manager-v2/balancers');
$id = (int)($group['id'] ?? 0);
$url = $base . ($id ? '/' . $id : '');
$options = array_replace(\Fireball\VpnManagerV2\Support\XrayAutoSettings::defaults(), $group['options'] ?? []);
$memberLines = array_map(static fn(array $member): string => $member['kind'] . ':' . $member['id']
    . ($member['cost'] === null ? '' : ':' . $member['cost']), $group['members'] ?? []);
?>
<?= view()->renderPartial('admin/shell_open', ['title' => $title]) ?>
<?php require __DIR__ . '/partials/tabs.php'; ?>
<?php if (!$groupExportEnabled): ?>
    <p class="alert alert-info"><?= $t('balancer_export_off') ?>
        <a href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/settings#vpnXrayTitle')) ?>"><?= $t('tab_settings') ?></a>
    </p>
<?php endif; ?>
<div class="row g-4">
    <aside class="col-12 col-xl-4">
        <a class="btn btn-primary mb-3" href="<?= htmlSC($base) ?>"><?= $t('balancer_add') ?></a>
        <div class="list-group">
            <?php foreach ($groups as $item): ?>
                <a class="list-group-item list-group-item-action<?= (int)$item['id'] === $id ? ' active' : '' ?>"
                   href="<?= htmlSC($base . '/' . (int)$item['id']) ?>">
                    <span class="text-break"><?= htmlSC(trim($item['icon'] . ' ' . $item['name'])) ?></span>
                    <span class="badge text-bg-secondary"><?= $t(empty($item['is_enabled']) ? 'balancer_disabled' : 'balancer_enabled') ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </aside>
    <section class="col-12 col-xl-8">
        <form method="post" action="<?= htmlSC($url) ?>" class="border rounded-4 p-3 p-md-4">
            <?= get_csrf_field() ?>
            <div class="row g-3">
                <label class="col-12 col-md-8"><?= $t('balancer_name') ?>
                    <input class="form-control" name="name" maxlength="120" required value="<?= htmlSC($group['name'] ?? '') ?>">
                </label>
                <label class="col-6 col-md-2"><?= $t('balancer_icon') ?>
                    <input class="form-control" name="icon" maxlength="16" value="<?= htmlSC($group['icon'] ?? '') ?>">
                </label>
                <label class="col-6 col-md-2"><?= $t('balancer_order') ?>
                    <input class="form-control" name="sort_order" type="number" min="0" max="10000" value="<?= (int)($group['sort_order'] ?? 0) ?>">
                </label>
                <label class="col-12"><input type="checkbox" class="form-check-input" name="is_enabled" value="1"
                    <?= !empty($group['is_enabled']) ? 'checked' : '' ?>> <?= $t('balancer_enabled') ?></label>
                <label class="col-12 col-md-6"><?= $t('xray_strategy') ?>
                    <select class="form-select" name="strategy">
                        <?php foreach (['leastPing', 'leastLoad'] as $strategy): ?>
                            <option <?= $options['strategy'] === $strategy ? 'selected' : '' ?>><?= $strategy ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="col-12 col-md-6"><?= $t('xray_fallback') ?>
                    <?php $fallbackMode = empty($options['fallback_member']) ? $options['fallback'] : 'specified'; ?>
                    <select class="form-select" name="fallback" data-vpn-fallback-mode>
                        <?php foreach (['block', 'first'] as $fallback): ?>
                            <option value="<?= $fallback ?>" <?= $fallbackMode === $fallback ? 'selected' : '' ?>><?= $t('xray_' . $fallback) ?></option>
                        <?php endforeach; ?>
                        <option value="specified" <?= $fallbackMode === 'specified' ? 'selected' : '' ?>><?= $t('balancer_fallback_member') ?></option>
                    </select>
                </label>
                <label class="col-12 col-md-6" data-vpn-fallback-member><?= $t('balancer_fallback_member') ?>
                    <input class="form-control" name="fallback_member" maxlength="24" placeholder="server:12"
                           value="<?= htmlSC($options['fallback_member'] ?? '') ?>">
                    <span class="form-text"><?= $t('balancer_fallback_help') ?></span>
                </label>
                <label class="col-12"><?= $t('xray_probe_url') ?>
                    <input class="form-control" name="probe_url" type="url" required maxlength="512" value="<?= htmlSC($options['probe_url']) ?>">
                </label>
                <p class="form-text mb-0"><?= $t('balancer_strategy_help') ?></p>
                <?php foreach (['interval' => [10, 300, 30], 'timeout' => [1, 15, 5], 'sampling' => [1, 10, 3],
                    'expected' => [1, 50, 1], 'max_rtt' => [0, 30000, 0], 'tolerance_percent' => [0, 100, 34]] as $key => [$min, $max, $default]): ?>
                    <label class="col-6 col-md-4"><?= $t(in_array($key, ['interval', 'timeout'], true) ? 'xray_' . $key : 'balancer_' . $key) ?>
                        <input class="form-control" name="<?= $key ?>" type="number" min="<?= $min ?>" max="<?= $max ?>" required
                               value="<?= (int)($options[$key] ?? $default) ?>">
                    </label>
                <?php endforeach; ?>
                <fieldset class="col-12" data-vpn-balancer-members>
                    <legend class="fs-6"><?= $t('balancer_members') ?></legend>
                    <div class="input-group">
                        <select class="form-select" data-vpn-member-choice aria-label="<?= $t('balancer_members') ?>">
                            <?php foreach ($choices as $kind => $rows): ?>
                                <optgroup label="<?= $t('balancer_kind_' . $kind) ?>">
                                    <?php foreach ($rows as $item): ?>
                                        <option value="<?= $kind . ':' . (int)$item['id'] ?>"><?= htmlSC($item['name'] . ' #' . $item['id']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <button class="btn btn-outline-secondary" type="button" data-vpn-member-add><?= $t('balancer_add_member') ?></button>
                    </div>
                    <label class="d-block mt-2"><?= $t('balancer_order') ?>
                        <textarea class="form-control font-monospace" name="members" maxlength="16000" rows="5"
                                  aria-describedby="vpn-balancer-order-help"><?= htmlSC(implode("\n", $memberLines)) ?></textarea>
                    </label>
                    <div class="btn-group mt-2">
                        <button class="btn btn-outline-secondary" type="button" data-vpn-member-move="-1" aria-label="<?= $t('balancer_up') ?>">↑</button>
                        <button class="btn btn-outline-secondary" type="button" data-vpn-member-move="1" aria-label="<?= $t('balancer_down') ?>">↓</button>
                    </div>
                    <p class="form-text" id="vpn-balancer-order-help"><?= $t('balancer_members_help') ?></p>
                </fieldset>
                <fieldset class="col-12">
                    <legend class="fs-6"><?= $t('tab_plans') ?></legend>
                    <div class="d-flex flex-wrap gap-3">
                        <?php foreach ($plans as $plan): ?>
                            <label><input class="form-check-input" type="checkbox" name="plans[]" value="<?= (int)$plan['id'] ?>"
                                <?= in_array((int)$plan['id'], $selectedPlans, true) ? 'checked' : '' ?>> <?= htmlSC($plan['name']) ?></label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit" name="action" value="save"><?= $t('save') ?></button>
                </div>
            </div>
        </form>
        <?php if ($id): ?>
            <div class="d-flex flex-wrap gap-2 mt-3">
                <form method="post" action="<?= htmlSC($url) ?>">
                    <?= get_csrf_field() ?>
                    <button class="btn btn-outline-secondary" type="submit" name="action" value="copy"><?= $t('balancer_copy') ?></button>
                </form>
                <details>
                    <summary class="btn btn-outline-danger"><?= $t('balancer_delete') ?></summary>
                    <form method="post" class="mt-2" action="<?= htmlSC($url) ?>">
                        <?= get_csrf_field() ?>
                        <button class="btn btn-danger" type="submit" name="action" value="delete"><?= $t('balancer_confirm_delete') ?></button>
                    </form>
                </details>
            </div>
        <?php endif; ?>
    </section>
</div>
<?= view()->renderPartial('admin/shell_close') ?>
