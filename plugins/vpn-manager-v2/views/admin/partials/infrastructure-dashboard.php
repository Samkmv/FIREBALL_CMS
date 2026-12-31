<?php

use Fireball\VpnManagerV2\Support\LocalizedValue;
use Fireball\VpnManagerV2\Support\Permissions;
use Fireball\VpnManagerV2\Support\TrafficFormatter;

$base = '/admin/plugins/vpn-manager-v2';
$dashboard = $dashboard ?? [];
$unavailable = FireballPluginVpnManagerV2::t('vpn_manager_v2_control_unavailable');
$ratio = static fn(mixed $value, mixed $total): ?string => $value === null || $total === null ? null : (int)$value . ' / ' . (int)$total;
$cards = [
    ['subscriptions', 'control_active_subscriptions', 'ci-link', 'is-purple', $ratio($overviewData['subscriptions']['active'] ?? null, $overviewData['subscriptions']['total'] ?? null), ''],
    ['online', 'control_clients_online', 'ci-activity', 'is-green', null, $t('overview_loading_metrics')],
    ['servers', 'control_servers_available', 'ci-server', 'is-blue', $ratio($overviewData['servers']['active'] ?? null, $overviewData['servers']['total'] ?? null), $t('control_last_status')],
    ['balancers', 'control_groups_active', 'ci-sliders', 'is-primary', $ratio($dashboard['groups']['enabled'] ?? null, $dashboard['groups']['total'] ?? null),
        isset($dashboard['groups_export']) && !$dashboard['groups_export'] ? $t('balancer_export_off') : ''],
    ['subscriptions', 'control_traffic', 'ci-bar-chart', 'is-blue', isset($dashboard['traffic']) ? TrafficFormatter::bytes($dashboard['traffic']) : null, ''],
    ['monitoring', 'control_warp_metric', 'ci-globe', 'is-green',
        !empty($dashboard['warp']['last_check']) ? $ratio($dashboard['warp']['verified'], $dashboard['warp']['verified'] + $dashboard['warp']['failed']) : null,
        !empty($dashboard['warp']['last_check']) ? htmlSC($dashboard['warp']['last_check']) : ''],
    ['external-sources', 'control_sync_errors', 'ci-alert-triangle', 'is-primary', $dashboard['external_errors'] ?? null, $t('control_external')],
    ['operations', 'control_operation_errors', 'ci-list', 'is-purple', $dashboard['operation_errors'] ?? null, ''],
];
?>
<section class="fb-vpn-dashboard-grid mb-3" aria-label="<?= $t('overview_primary_title') ?>">
    <?php foreach ($cards as [$path, $label, $icon, $color, $value, $hint]):
        $link = !in_array($path, ['balancers', 'monitoring'], true) || Permissions::allows(Permissions::MANAGE_SETTINGS);
        $url = htmlSC(base_href($base . '/' . $path));
        $online = $path === 'online';
        $tag = $link ? 'a' : 'article';
        ?>
        <<?= $tag ?> class="fb-card fb-stat-card fb-vpn-dashboard-card <?= $color ?>" <?= $link ? 'href="' . $url . '"' : '' ?>
            <?php if ($online): ?>data-vpn-dashboard-online data-mode="<?= htmlSC($statistics['statistics_mode'] ?? 'background') ?>" data-url="<?= htmlSC(base_href($base . '/online/data?view=summary')) ?>"
                data-unavailable="<?= htmlSC($unavailable) ?>" data-partial="<?= $t('control_partial_online') ?>"<?php endif; ?>>
            <span class="fb-stat-icon"><i class="<?= $icon ?>" aria-hidden="true"></i></span>
            <span class="fb-stat-copy">
                <span class="small text-body-secondary"><?= $t($label) ?></span>
                <strong class="fb-stat-value<?= $value === null ? ' is-unavailable' : '' ?>" <?= $online ? 'data-vpn-online-value aria-live="polite"' : '' ?>>
                    <?= htmlSC($value === null ? ($online ? '—' : $unavailable) : (string)$value) ?>
                </strong>
                <?php if ($hint !== ''): ?><span class="small text-body-secondary" <?= $online ? 'data-vpn-online-hint' : '' ?>><?= $hint ?></span><?php endif; ?>
            </span>
        </<?= $tag ?>>
    <?php endforeach; ?>
</section>

<div class="fb-vpn-control-card-grid mb-3">
    <section class="fb-card p-3" aria-labelledby="vpn-dashboard-expirations">
        <h2 class="h6 mb-3" id="vpn-dashboard-expirations"><?= $t('control_expiring') ?></h2>
        <?php if (empty($dashboard['expiring'])): ?>
            <p class="small text-body-secondary mb-0"><?= isset($dashboard['expiring']) ? $t('control_no_expiring') : htmlSC($unavailable) ?></p>
        <?php else: ?>
            <ul class="list-unstyled mb-0 fb-vpn-dashboard-list">
                <?php foreach ($dashboard['expiring'] as $entry):
                    $name = $entry['subscription_label'] ?? FireballPluginVpnManagerV2::t('vpn_manager_v2_control_unnamed_subscription'); ?>
                    <li>
                        <a class="fw-medium" href="<?= htmlSC(base_href($base . '/subscriptions/' . (int)$entry['id'])) ?>"><?= htmlSC($name) ?></a>
                        <time class="small text-body-secondary text-nowrap" datetime="<?= htmlSC(str_replace(' ', 'T', $entry['expires_at'])) ?>"><?= htmlSC($entry['expires_at']) ?></time>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <section class="fb-card p-3" aria-labelledby="vpn-dashboard-operations">
        <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2 mb-3">
            <h2 class="h6 mb-0" id="vpn-dashboard-operations"><?= $t('control_recent_operations') ?></h2>
            <a class="small" href="<?= htmlSC(base_href($base . '/operations')) ?>"><?= $t('tab_operations') ?></a>
        </div>
        <?php if (empty($dashboard['operations'])): ?>
            <p class="small text-body-secondary mb-0"><?= isset($dashboard['operations']) ? $t('control_no_operations') : htmlSC($unavailable) ?></p>
        <?php else: ?>
            <ul class="list-unstyled mb-0 fb-vpn-dashboard-list">
                <?php foreach ($dashboard['operations'] as $entry): ?>
                    <li>
                        <span class="text-break"><strong><?= htmlSC(LocalizedValue::operationType($entry['operation_type'])) ?></strong>
                            <time class="small text-body-secondary d-block" datetime="<?= htmlSC(str_replace(' ', 'T', $entry['created_at'])) ?>"><?= htmlSC($entry['created_at']) ?></time>
                        </span>
                        <span class="badge rounded-pill text-bg-secondary text-wrap"><?= htmlSC(LocalizedValue::operationStatus($entry['status'])) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>
