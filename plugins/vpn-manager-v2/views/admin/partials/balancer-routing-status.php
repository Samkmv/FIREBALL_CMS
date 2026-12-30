<?php
$effective = $groupStatus;
$fallback = $effective['fallbackMember'] !== ''
    ? ($catalog[$effective['fallbackMember']]['name'] ?? $effective['fallbackMember'])
    : FireballPluginVpnManagerV2::t('vpn_manager_v2_' . ($effective['fallback'] === 'series' ? 'balancer_series' : 'xray_' . $effective['fallback']));
$strategy = $effective['strategy'] === 'primaryReserve' ? $t('balancer_primary_reserve') . ' · leastPing' : htmlSC($effective['strategy']);
?>
<section class="fb-card fb-balancer-card" aria-labelledby="vpn-balancer-effective-policy">
    <h3 class="h6 mb-3" id="vpn-balancer-effective-policy"><?= $t('control_effective_routing') ?></h3>
    <dl class="fb-vpn-group-facts mb-0">
        <div><dt><?= $t('control_global_routing') ?></dt><dd><?= $effective['roscom'] ? 'RoscomVPN' : $t('xray_routing_none') ?></dd></div>
        <div><dt><?= $t('control_inherited_profile') ?></dt><dd><?= $effective['globalProfile'] !== null ? htmlSC($effective['globalProfile']) : $t('route_default') ?></dd></div>
        <div><dt><?= $t('control_applied_profile') ?></dt><dd><?= $effective['profileName'] !== null ? htmlSC($effective['profileName']) : $t($effective['profileId'] > 0 ? 'control_unavailable' : 'route_default') ?></dd></div>
        <div><dt><?= $t('control_effective_strategy') ?></dt><dd><?= $strategy ?></dd></div>
        <div><dt><?= $t('control_fallback') ?></dt><dd><?= htmlSC($fallback) ?></dd></div>
        <div><dt><?= $t('balancer_preserve_roscom') ?></dt><dd><?= $t(!$effective['roscom'] ? 'control_not_applied' : ($effective['compatible'] ? 'balancer_enabled' : 'balancer_disabled')) ?></dd></div>
    </dl>
    <?php if ($id && empty($group['is_enabled'])): ?>
        <p class="form-text mb-0"><?= $t('control_group_inactive_policy') ?></p>
    <?php endif; ?>
    <?php if ($effective['roscom'] && $routingPolicy): ?>
        <details class="border-top mt-3 pt-3">
            <summary class="fw-semibold"><?= $t('control_active_rules') ?></summary>
            <p class="small text-body-secondary mt-2"><?= $t('control_roscom_dns') ?></p>
            <ol class="small ps-4 mb-0">
                <?php foreach (['Block' => 'block', 'Proxy' => 'vpn', 'Direct' => 'direct'] as $prefix => $action):
                    $conditions = [...($routingPolicy[$prefix . 'Sites'] ?? []), ...($routingPolicy[$prefix . 'Ip'] ?? [])];
                    if ($conditions === []) { continue; } ?>
                    <li class="mb-1"><strong><?= $t('route_target_' . $action) ?></strong>
                        <div class="text-break text-body-secondary"><?= htmlSC(implode(', ', $conditions)) ?></div>
                    </li>
                <?php endforeach; ?>
                <li><?= $t('control_remaining_vpn') ?></li>
            </ol>
        </details>
    <?php elseif (!empty($routingPolicy['rules'])): ?>
        <details class="border-top mt-3 pt-3">
            <summary class="fw-semibold"><?= $t('control_active_rules') ?></summary>
            <ol class="small ps-4 mt-2 mb-0">
                <?php foreach ($routingPolicy['rules'] as $rule):
                    if (empty($rule['enabled'])) { continue; }
                    $target = $rule['target'];
                    $targetLabel = str_starts_with($target, 'group:') ? $t('balancer_groups') . ' #' . (int)substr($target, 6) : $t('route_target_' . $target);
                    $conditions = [...$rule['domains'], ...$rule['ips'], ...$rule['ports'], ...$rule['protocols'], $rule['network']];
                    ?>
                    <li class="mb-1"><strong><?= $targetLabel ?></strong>
                        <div class="text-break text-body-secondary"><?= htmlSC(implode(', ', array_filter($conditions))) ?></div>
                    </li>
                <?php endforeach; ?>
            </ol>
        </details>
    <?php endif; ?>
</section>
