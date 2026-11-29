<?php

use Fireball\VpnManagerV2\Support\SubscriptionUsageSummary;
use Fireball\VpnManagerV2\Support\TrafficFormatter;

$trafficNodes = $trafficNodes ?? [];
$usage = SubscriptionUsageSummary::from($selected, $trafficNodes);
$serverTraffic = SubscriptionUsageSummary::byServer($selected, $trafficNodes);
$sources = in_array($selected['effective_status'], ['active', 'partial_sync', 'sync_error'], true)
    ? array_filter($trafficNodes, static fn(array $node): bool =>
        in_array($node['status'], ['active', 'disabled'], true) && empty($node['is_obsolete']))
    : [];
$t = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key));
$percent = $usage['percent'];
?>
<section class="vpn-traffic" data-vpn-v2-traffic data-vpn-v2-client-information
         data-subscription-id="<?= (int)$selected['id'] ?>" data-traffic-limit="<?= $usage['limit'] ?>"
         data-unlimited-label="<?= $t('unlimited') ?>" data-not-checked-label="<?= $t('client_not_checked') ?>"
         data-partial-traffic-label="<?= $t('client_traffic_partial') ?>" data-failed-traffic-label="<?= $t('client_traffic_unavailable_saved') ?>"
         <?php require __DIR__ . '/../partials/traffic-refresh-data.php'; ?>>
    <?php foreach ($sources as $node): ?>
        <span hidden data-connection-id="<?= (int)$node['id'] ?>" data-server-id="<?= (int)$node['server_id'] ?>"
              data-vpn-v2-traffic-source="<?= htmlSC(base_href('/profile/vpn-v2/' . (int)$selected['id'] . '/traffic/' . (int)$node['id'])) ?>"></span>
    <?php endforeach; ?>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h3 class="h6 mb-0"><?= $t('profile_traffic_title') ?></h3>
        <?php if ($sources !== []): ?>
            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill d-inline-flex align-items-center gap-2"
                    data-vpn-v2-client-traffic-refresh data-loading="<?= $t('client_traffic_loading') ?>">
                <i class="ci-refresh-cw" aria-hidden="true"></i><span><?= $t('client_refresh_traffic') ?></span>
            </button>
        <?php endif; ?>
    </div>
    <div class="row g-3">
        <div class="col-12 col-sm-4 vpn-traffic-primary">
            <div class="small text-body-secondary mb-1"><?= $t('profile_traffic_used') ?></div>
            <div class="vpn-traffic-value" data-vpn-v2-traffic-used data-vpn-v2-usage-value="used"><?= $usage['known'] ? htmlSC(TrafficFormatter::bytes($usage['used'])) : '—' ?></div>
            <div class="small text-body-secondary mt-1">
                ↑ <span data-vpn-v2-usage-value="upload"><?= $usage['checked_at'] ? htmlSC(TrafficFormatter::bytes($usage['upload'])) : '—' ?></span>
                · ↓ <span data-vpn-v2-usage-value="download"><?= $usage['checked_at'] ? htmlSC(TrafficFormatter::bytes($usage['download'])) : '—' ?></span>
            </div>
        </div>
        <div class="col-12 col-sm-4">
            <div class="small text-body-secondary mb-1"><?= $t('profile_traffic_remaining') ?></div>
            <div class="fs-5 fw-semibold" data-vpn-v2-traffic-remaining data-vpn-v2-usage-value="remaining"><?= $usage['remaining'] === null
                ? $t('unlimited') : ($usage['remaining_known'] ? htmlSC(TrafficFormatter::bytes($usage['remaining'])) : '—') ?></div>
        </div>
        <div class="col-12 col-sm-4">
            <div class="small text-body-secondary mb-1"><?= $t('profile_traffic_limit') ?></div>
            <div class="fs-5 fw-semibold"><?= htmlSC(TrafficFormatter::localizedLimit($usage['limit'])) ?></div>
        </div>
    </div>
    <div class="progress mt-3<?= $percent === null ? ' d-none' : '' ?>" data-vpn-v2-usage-progress <?= $percent === null ? 'hidden' : '' ?> role="progressbar"
         aria-label="<?= $t('profile_traffic_title') ?>" aria-valuenow="<?= $percent ?? 0 ?>" aria-valuemin="0" aria-valuemax="100">
        <div class="progress-bar <?= $percent >= 100 ? 'bg-danger' : ($percent >= 80 ? 'bg-warning' : '') ?>" style="width: <?= $percent ?? 0 ?>%"></div>
    </div>
    <div class="small text-body-secondary mt-2" data-vpn-v2-usage-percent="<?= $t('profile_traffic_percent_used') ?>" <?= $percent === null ? 'hidden' : '' ?>>
        <?= htmlSC(sprintf(FireballPluginVpnManagerV2::t('vpn_manager_v2_profile_traffic_percent_used'), (int)round($percent ?? 0))) ?>
    </div>
    <div class="small text-body-secondary mt-2" data-vpn-v2-usage-checked><?= $usage['checked_at'] !== null
        ? $t('client_traffic_saved') . ' · ' . htmlSC($usage['checked_at']) : $t('client_not_checked') ?></div>
    <div class="small text-warning-emphasis" data-vpn-v2-usage-warning <?= !$usage['partial'] ? 'hidden' : '' ?>><?= $t($usage['failed']
        ? 'client_traffic_unavailable_saved' : 'client_traffic_partial') ?></div>
    <div class="small" data-vpn-v2-server-traffic-result role="status" aria-live="polite"></div>
</section>
