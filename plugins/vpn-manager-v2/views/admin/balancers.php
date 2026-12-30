<?php
$t = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key));
$base = base_href('/admin/plugins/vpn-manager-v2/balancers');
$id = (int)($group['id'] ?? 0);
$url = $base . ($id ? '/' . $id : '');
$options = array_replace(\Fireball\VpnManagerV2\Support\XrayAutoSettings::defaults(), $group['options'] ?? []);
$fallbackMember = $options['fallback_member'] ?? '';
$reserveMembers = $options['reserve_members'] ?? [];
$fallbackMode = $reserveMembers !== [] ? 'series' : ($fallbackMember !== '' ? 'specified' : $options['fallback']);
$catalog = [];
foreach ($choices as $kind => $rows) {
    foreach ($rows as $item) {
        $catalog[$kind . ':' . (int)$item['id']] = $item;
    }
}
$describeMember = static function (string $kind, array $item): string {
    $labels = [
        isset($item['source_type']) ? \Fireball\VpnManagerV2\Support\LocalizedValue::externalSourceType($item['source_type'])
            . ' · #' . (int)$item['id'] : FireballPluginVpnManagerV2::t('vpn_manager_v2_balancer_kind_' . $kind),
        \Fireball\VpnManagerV2\Support\CountryFlag::emoji($item['country_code'] ?? null),
    ];
    if (isset($item['protocol'], $item['network'], $item['security'])) {
        $labels[] = strtoupper(implode(' / ', [$item['protocol'], $item['network'], $item['security']]));
    }
    $diagnostics = json_decode((string)($item['diagnostics_json'] ?? ''), true);
    if (is_array($diagnostics)) {
        $protocols = array_intersect(['vless', 'vmess', 'trojan', 'ss', 'hysteria2', 'hy2'], array_keys((array)($diagnostics['protocols'] ?? [])));
        if ($protocols !== []) {
            $labels[] = strtoupper(implode(', ', $protocols));
        }
        if (isset($diagnostics['compatible'])) {
            $labels[] = sprintf(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_compatibility_counts'),
                (int)$diagnostics['compatible'], (int)($diagnostics['incompatible'] ?? 0) + (int)($diagnostics['excluded'] ?? 0));
        }
    }
    return implode(' · ', array_filter($labels));
};
$members = [];
$memberLines = [];
foreach ($group['members'] ?? [] as $member) {
    $key = $member['kind'] . ':' . $member['id'];
    $item = $catalog[$key] ?? null;
    $cost = $member['cost'] === null ? '' : (string)$member['cost'];
    $memberLines[] = $key . ($cost === '' ? '' : ':' . $cost);
    $members[] = [
        'key' => $key, 'cost' => $cost, 'reserve' => in_array($key, $reserveMembers, true), 'kind' => htmlSC($describeMember($member['kind'], $item ?? [])),
        'name' => $item ? htmlSC($item['name']) : $t('balancer_missing_member') . ' #' . (int)$member['id'],
    ];
}
$renderMember = static function (array $member, int $position = 0) use ($t, $fallbackMode): void { ?>
    <li class="fb-balancer-member" data-vpn-member-key="<?= htmlSC($member['key']) ?>">
        <span class="fb-balancer-member-position" data-vpn-member-position><?= $position ?: '' ?></span>
        <div class="fb-balancer-member-identity">
            <span class="fb-balancer-member-name" data-vpn-member-name><?= $member['name'] ?></span>
            <span class="fb-balancer-member-kind" data-vpn-member-kind><?= $member['kind'] ?></span>
        </div>
        <label class="form-check mb-0" data-vpn-reserve-check <?= $fallbackMode === 'series' ? '' : 'hidden' ?>>
            <input class="form-check-input" type="checkbox" name="reserve_members[]" value="<?= htmlSC($member['key']) ?>"
                   <?= !empty($member['reserve']) ? 'checked' : '' ?> <?= $fallbackMode === 'series' ? '' : 'disabled' ?>>
            <span class="form-check-label small"><?= $t('balancer_reserve') ?></span>
        </label>
        <label class="fb-balancer-member-cost" data-vpn-member-weight>
            <span><?= $t('balancer_member_cost') ?></span>
            <input class="form-control form-control-sm" type="number" min="0" max="999.99" step="0.01"
                   value="<?= htmlSC($member['cost']) ?>" placeholder="2"
                   title="<?= $t('balancer_cost_help') ?>" data-vpn-member-cost>
        </label>
        <div class="fb-balancer-member-actions" role="group" aria-label="<?= $t('balancer_member_actions') ?>">
            <button type="button" data-vpn-member-move="-1" aria-label="<?= $t('balancer_up') ?>" title="<?= $t('balancer_up') ?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                     stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m5 15 7-7 7 7"/>
                </svg>
            </button>
            <button type="button" data-vpn-member-move="1" aria-label="<?= $t('balancer_down') ?>" title="<?= $t('balancer_down') ?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                     stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m5 9 7 7 7-7"/>
                </svg>
            </button>
            <button type="button" class="fb-balancer-remove" data-vpn-member-remove
                    aria-label="<?= $t('balancer_remove_member') ?>" title="<?= $t('balancer_remove_member') ?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                     stroke-linecap="round" aria-hidden="true">
                    <path d="M6 6l12 12M18 6L6 18"/>
                </svg>
            </button>
        </div>
    </li>
<?php }; ?>
<?= view()->renderPartial('admin/shell_open', ['title' => $title]) ?>
<?php require __DIR__ . '/partials/tabs.php'; ?>
<?php if (!$groupExportEnabled): ?>
    <div class="fb-balancer-notice">
        <span><i class="ci-info" aria-hidden="true"></i><?= $t('balancer_export_off') ?></span>
        <a href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/settings#vpnXrayTitle')) ?>"><?= $t('tab_settings') ?></a>
    </div>
<?php endif; ?>
    <div class="fb-card fb-vpn-roscom-strip mb-3">
        <span class="fw-semibold"><i class="ci-share-2" aria-hidden="true"></i> <?= $t('control_global_routing') ?></span>
        <?php if (($globalSettings['routing'] ?? '') === 'roscomvpn'): ?>
            <?php $roscomAvailable = !empty($globalSettings['enabled']) && !empty($globalSettings['export']); ?>
            <span class="badge rounded-pill text-bg-<?= $roscomAvailable ? 'success' : 'secondary' ?>">
                RoscomVPN · <?= $t($roscomAvailable ? 'balancer_enabled' : 'control_not_applied') ?>
            </span>
        <?php else: ?>
            <span class="text-body-secondary small"><?= $groupStatus['globalProfile'] !== null ? htmlSC($groupStatus['globalProfile']) : $t('route_default') ?></span>
        <?php endif; ?>
    </div>
<div class="fb-balancer-shell">
<?php if (empty($editing)): ?>
    <?php require __DIR__ . '/partials/balancer-directory.php'; ?>
<?php else: ?>
    <div class="fb-balancer-editor" data-vpn-group-editor data-initial-panel="<?= htmlSC($initialPanel ?? 'settings') ?>">
        <?php require __DIR__ . '/partials/balancer-group-toolbar.php'; ?>
        <form id="vpn-balancer-form" method="post" action="<?= htmlSC($url) ?>" data-vpn-balancer-form>
            <?= get_csrf_field() ?>
            <input type="hidden" name="ui_panel" value="<?= htmlSC($initialPanel ?? 'settings') ?>">
            <div class="fb-vpn-group-panel" id="vpn-group-connections" data-vpn-group-panel="connections">
            <section class="fb-card fb-balancer-card" data-vpn-balancer-members aria-labelledby="vpn-balancer-members-title">
                <div class="fb-balancer-heading">
                    <h2 class="h6 mb-0" id="vpn-balancer-members-title"><?= $t('balancer_members') ?></h2>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="fb-balancer-count" data-vpn-member-count hidden aria-live="polite"></span>

                    </div>
                </div>
                <div class="fb-balancer-add" data-vpn-member-tools hidden>
                    <select class="form-select" data-vpn-member-choice aria-label="<?= $t('balancer_choose_member') ?>">
                        <option value=""><?= $t('balancer_choose_member') ?></option>
                        <?php foreach ($choices as $kind => $rows): ?>
                            <?php if ($rows === []) { continue; } ?>
                            <optgroup label="<?= $t('balancer_kind_' . $kind) ?>">
                                <?php foreach ($rows as $item): ?>
                                    <option value="<?= htmlSC($kind . ':' . (int)$item['id']) ?>" data-name="<?= htmlSC($item['name']) ?>"
                                            data-kind="<?= htmlSC($describeMember($kind, $item)) ?>"><?= htmlSC($item['name'] . ' #' . $item['id']) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-outline-primary fb-balancer-button" type="button" data-vpn-member-add disabled>
                        <i class="ci-plus" aria-hidden="true"></i><?= $t('balancer_add_member') ?>
                    </button>
                </div>
                <ol class="fb-balancer-members" data-vpn-member-list hidden>
                    <?php foreach ($members as $index => $member) { $renderMember($member, $index + 1); } ?>
                </ol>
                <p class="fb-balancer-empty" data-vpn-member-empty hidden><?= $t('balancer_empty_members') ?></p>
                <template data-vpn-member-template><?php $renderMember(['key' => '', 'cost' => '', 'name' => '', 'kind' => '']); ?></template>
                <label class="fb-balancer-field" data-vpn-member-raw>
                    <span class="form-label"><?= $t('balancer_order') ?></span>
                    <textarea class="form-control font-monospace" name="members" maxlength="16000" rows="4" placeholder="server:12&#10;source:4:2"
                              aria-describedby="vpn-balancer-raw-help"><?= htmlSC(implode("\n", $memberLines)) ?></textarea>
                    <span class="form-text" id="vpn-balancer-raw-help"><?= $t('balancer_members_help') ?></span>
                </label>
            </section>

            <section class="fb-card fb-balancer-card">
                <h3 class="h6 mb-3"><?= $t('control_fallback') ?></h3>
                <div class="fb-balancer-fields">
                    <label class="fb-balancer-field">
                        <span class="form-label"><?= $t('xray_fallback') ?></span>
                        <select class="form-select" name="fallback" data-vpn-fallback-mode>
                            <?php foreach (['block', 'first'] as $fallback): ?>
                                <option value="<?= $fallback ?>" <?= $fallbackMode === $fallback ? 'selected' : '' ?>><?= $t('xray_' . $fallback) ?></option>
                            <?php endforeach; ?>
                            <option value="specified" <?= $fallbackMode === 'specified' ? 'selected' : '' ?>><?= $t('balancer_fallback_member') ?></option>
                            <option value="series" <?= $fallbackMode === 'series' ? 'selected' : '' ?>><?= $t('balancer_series') ?></option>
                        </select>
                    </label>
                    <p class="form-text mb-0" data-vpn-series-help <?= $fallbackMode === 'series' ? '' : 'hidden' ?>><?= $t('balancer_series_help') ?></p>
                    <label class="fb-balancer-field fb-balancer-wide" data-vpn-fallback-wrap>
                        <span class="form-label"><?= $t('balancer_fallback_member') ?></span>
                        <input class="form-control" name="fallback_member" maxlength="24" placeholder="source:4"
                               data-vpn-fallback-raw value="<?= htmlSC($fallbackMember) ?>">
                        <select class="form-select" data-vpn-fallback-choice data-current="<?= htmlSC($fallbackMember) ?>" hidden disabled>
                            <option value=""><?= $t('balancer_choose_member') ?></option>
                        </select>
                    </label>
                </div>
            </section>
            </div>

            <div class="fb-vpn-group-panel" id="vpn-group-settings" data-vpn-group-panel="settings">
            <section class="fb-card fb-balancer-card" aria-labelledby="vpn-balancer-identity">
                <h3 class="h6 mb-3" id="vpn-balancer-identity"><?= $t('control_group_identity') ?></h3>
                <div class="fb-balancer-fields fb-balancer-identity-fields">
                    <label class="fb-balancer-field fb-balancer-name-field">
                        <span class="form-label"><?= $t('balancer_name') ?></span>
                        <input class="form-control" name="name" maxlength="120" required
                               placeholder="<?= $t('balancer_name_example') ?>" value="<?= htmlSC($group['name'] ?? '') ?>">
                    </label>
                    <label class="fb-balancer-field">
                        <span class="form-label"><?= $t('balancer_icon') ?></span>
                        <input class="form-control" name="icon" maxlength="16" placeholder="🌍" value="<?= htmlSC($group['icon'] ?? '') ?>">
                    </label>
                    <div class="fb-balancer-field">
                        <label class="form-label" for="vpn-balancer-position"><?= $t('balancer_group_position') ?></label>
                        <div class="fb-balancer-position-control" data-vpn-balancer-position>
                            <input class="form-control" id="vpn-balancer-position" name="sort_order" type="number" min="0" max="10000"
                                   title="<?= $t('balancer_position_help') ?>" value="<?= (int)($group['sort_order'] ?? 0) ?>">
                            <div class="fb-balancer-position-buttons" data-vpn-position-buttons hidden>
                                <button type="button" data-vpn-position-step="1" aria-label="<?= $t('balancer_position_increase') ?>">
                                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75"
                                         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 10 5-5 5 5"/></svg>
                                </button>
                                <button type="button" data-vpn-position-step="-1" aria-label="<?= $t('balancer_position_decrease') ?>">
                                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75"
                                         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 6 5 5 5-5"/></svg>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="fb-card fb-balancer-card" aria-labelledby="vpn-balancer-policy-title">
                <div class="fb-balancer-heading">
                    <h2 class="h6 mb-0" id="vpn-balancer-policy-title"><?= $t('balancer_policy') ?></h2>
                </div>
                <div class="fb-balancer-fields">
                    <label class="fb-balancer-field">
                        <span class="form-label"><?= $t('xray_strategy') ?></span>
                        <select class="form-select" name="strategy" data-vpn-balancer-strategy>
                            <?php foreach (\Fireball\VpnManagerV2\Services\BalancerGroupService::STRATEGIES as $strategy): ?>
                                <option value="<?= $strategy ?>" <?= $options['strategy'] === $strategy ? 'selected' : '' ?>><?= $strategy === 'primaryReserve' ? $t('balancer_primary_reserve') : $strategy ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span class="form-text"><?= $t('balancer_primary_reserve_help') ?></span>
                    </label>
                    <label class="fb-balancer-field">
                        <span class="form-label"><?= $t('xray_probe_url') ?></span>
                        <input class="form-control" name="probe_url" type="url" required maxlength="512"
                               placeholder="https://www.google.com/generate_204" value="<?= htmlSC($options['probe_url']) ?>">
                    </label>
                    <label class="fb-balancer-field">
                        <span class="form-label"><?= $t('xray_interval') ?></span>
                        <input class="form-control" name="interval" type="number" min="10" max="300" required value="<?= (int)$options['interval'] ?>">
                    </label>
                </div>
                <div class="form-check form-switch mt-3">
                    <input type="checkbox" class="form-check-input" id="vpn-group-flat-vless"
                           name="flat_vless" value="1" <?= !empty($options['flat_vless']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="vpn-group-flat-vless"><?= $t('xray_flat_vless') ?></label>
                </div>
                <div class="fb-balancer-advanced" data-vpn-balancer-advanced>
                    <p class="form-text mt-0"><?= $t('balancer_strategy_help') ?></p>
                    <div class="fb-balancer-fields fb-balancer-metric-fields">
                        <?php foreach (['timeout' => [1, 15, 5], 'sampling' => [1, 10, 3], 'expected' => [1, 50, 1],
                            'max_rtt' => [0, 30000, 0], 'tolerance_percent' => [0, 100, 34]] as $key => [$min, $max, $default]): ?>
                            <label class="fb-balancer-field">
                                <span class="form-label"><?= $t($key === 'timeout' ? 'xray_timeout' : 'balancer_' . $key) ?></span>
                                <input class="form-control" name="<?= $key ?>" type="number" min="<?= $min ?>" max="<?= $max ?>" required
                                       value="<?= (int)($options[$key] ?? $default) ?>">
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </section>

            </div>

            <div class="fb-vpn-group-panel" id="vpn-group-routing-panel" data-vpn-group-panel="routing">
                <?php require __DIR__ . '/partials/balancer-routing-status.php'; ?>
                <section class="fb-card fb-balancer-card">
                    <h3 class="h6 mb-0"><?= $t('control_group_routing') ?></h3>
                <div class="mt-3">
                    <label for="vpn-group-routing" class="form-label"><?= $t('tab_routing') ?></label>
                    <select id="vpn-group-routing" class="form-select" name="group_routing_profile_id">
                        <option value="0"><?= $t('route_inherit') ?></option>
                        <option value="-1" <?= (int)$options['routing_profile_id'] === -1 ? 'selected' : '' ?>><?= $t('route_default') ?></option>
                        <?php foreach (($routingProfiles ?? []) as $routingProfile): ?>
                            <option value="<?= (int)$routingProfile['id'] ?>" <?= (int)$options['routing_profile_id'] === (int)$routingProfile['id'] ? 'selected' : '' ?>>
                                <?= htmlSC($routingProfile['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <a class="form-text d-inline-block" href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/routing')) ?>"><?= $t('tab_routing') ?></a>
                </div>
                <div class="form-check form-switch mt-3">
                    <input type="checkbox" class="form-check-input" id="vpn-preserve-roscom-balancer"
                           name="preserve_roscom_balancer" value="1" <?= !empty($options['preserve_roscom_balancer']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="vpn-preserve-roscom-balancer"><?= $t('balancer_preserve_roscom') ?></label>
                    <div class="form-text"><?= $t('balancer_preserve_roscom_help') ?></div>
                </div>
                <?php foreach (['roscom_route_only', 'roscom_block_quic', 'roscom_force_ip_check', 'roscom_bootstrap', 'roscom_use_extra_rules'] as $name): ?>
                    <div class="form-check form-switch mt-3">
                        <input type="checkbox" class="form-check-input" id="vpn-group-<?= $name ?>" name="<?= $name ?>"
                               value="1" <?= !empty($options[$name]) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="vpn-group-<?= $name ?>"><?= $t($name) ?></label>
                    </div>
                <?php endforeach; ?>
                </section>
            </div>

            <section class="fb-card fb-balancer-card" id="vpn-group-plans" data-vpn-group-panel="plans" aria-labelledby="vpn-balancer-plans-title">
                <div class="fb-balancer-heading">
                    <h2 class="h6 mb-0" id="vpn-balancer-plans-title"><?= $t('tab_plans') ?></h2>
                </div>
                <?php if ($plans === []): ?>
                    <p class="fb-balancer-empty"><?= $t('balancer_empty_plans') ?></p>
                <?php else: ?>
                    <div class="fb-balancer-plans">
                        <?php foreach ($plans as $plan): ?>
                            <label class="fb-balancer-plan">
                                <input class="form-check-input" type="checkbox" name="plans[]" value="<?= (int)$plan['id'] ?>"
                                       <?= in_array((int)$plan['id'], $selectedPlans, true) ? 'checked' : '' ?>>
                                <span class="fb-balancer-wrap"><?= htmlSC($plan['name']) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </form>

        <?php if ($groupCanManage): ?>
            <div class="fb-balancer-footer" data-vpn-group-save>
                <button class="btn btn-primary fb-balancer-button fb-balancer-save" type="submit" form="vpn-balancer-form" name="action" value="save">
                    <i class="ci-save" aria-hidden="true"></i><?= $t('save') ?>
                </button>
            </div>
        <?php endif; ?>
        <div class="fb-vpn-group-panel" id="vpn-group-external" data-vpn-group-panel="external">
        <?php if ($id): ?>
            <?php
            $externalOwnerId = $id;
            $externalBase = '/admin/plugins/vpn-manager-v2/balancers/' . $id . '/external';
            $externalSectionId = 'balancer-external-sources';
            $externalSectionClass = 'fb-card fb-balancer-card';
            $externalSourceItems = $groupExternalSources ?? [];
            $externalHeading = FireballPluginVpnManagerV2::t('vpn_manager_v2_balancer_group_sources');
            $externalHelp = FireballPluginVpnManagerV2::t('vpn_manager_v2_balancer_group_sources_help');
            $externalCanManage = \Fireball\VpnManagerV2\Support\Permissions::allows(\Fireball\VpnManagerV2\Support\Permissions::MANAGE_PLANS);
            $externalCanReorder = false;
            $externalGroupEditor = true;
            $externalFoldImport = true;
            require __DIR__ . '/partials/external-source-editor.php';
            ?>
        <?php else: ?>
            <p class="fb-card p-3 text-body-secondary mb-0"><?= $t('balancer_group_sources_save_first') ?></p>
        <?php endif; ?>
        </div>
    </div>
<?php endif; ?>
</div>
<?php require __DIR__ . '/partials/tabs-close.php'; ?>
<?= view()->renderPartial('admin/shell_close') ?>
