<?php

use Fireball\VpnManagerV2\Repositories\ExternalSourceRepository;
use Fireball\VpnManagerV2\Support\AdminActionDropdown;
use Fireball\VpnManagerV2\Support\LocalizedValue;

$ownerLabels = ['groups' => 'balancer_groups', 'plans' => 'tab_plans', 'presets' => 'presets_title'];
$inventoryPath = $base . '/external-sources';
$pageUrl = static fn(int $number): string => base_href($inventoryPath . '?' . http_build_query(['owner' => $ownerFilter, 'page' => $number]));
$format = static fn(?string $value): string => $value ?: '—';
$rows = $cards = [];
foreach ($sources as $item) {
    $id = (int)$item['id'];
    $ownerId = (int)$item['owner_id'];
    $scope = $item['owner_type'];
    $ownerPath = match ($scope) {
        'groups' => '/balancers/' . $ownerId . '#balancer-external-sources',
        'plans' => '/plans/edit/' . $ownerId . '#external-sources',
        'presets' => '/servers/presets/' . $ownerId . '#external-sources',
    };
    $ownerUrl = base_href($base . $ownerPath);
    $ownerLabel = '<a class="fb-vpn-inventory-label" href="' . htmlSC($ownerUrl) . '">' . htmlSC($item['owner_name']) . '</a>'
        . '<div class="small text-body-secondary">' . $t($ownerLabels[$scope]) . '</div>';
    $title = '<span class="fw-semibold fb-vpn-inventory-label">' . htmlSC($item['name']) . '</span><div class="small text-body-secondary">'
        . htmlSC(LocalizedValue::externalSourceType($item['source_type'])) . '</div>';
    $status = '<span class="badge rounded-pill text-wrap text-start text-bg-' . match ($item['sync_status']) {
        'synced' => 'success', 'sync_error' => 'warning', default => 'secondary',
    } . '">' . htmlSC(LocalizedValue::syncStatus($item['sync_status'])) . '</span>';
    $error = $item['last_error'] ? '<div class="small text-danger mt-1 text-break">' . htmlSC($item['last_error']) . '</div>' : '';
    $next = null;
    if ($item['source_type'] === 'subscription_url' && !empty($item['is_enabled']) && !empty($item['owner_enabled'])) {
        $interval = $scope === 'groups' ? $groupSourceInterval : ExternalSourceRepository::REFRESH_INTERVAL_SECONDS;
        $next = date('Y-m-d H:i:s', max(strtotime($item['updated_at']) + $interval, strtotime((string)$item['sync_retry_at'])));
    }
    $actions = [['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_control_open_owner'),
        'href' => $ownerUrl, 'icon' => 'ci-arrow-up-right']];
    if ($scope === 'groups' && \Fireball\VpnManagerV2\Support\Permissions::allows(\Fireball\VpnManagerV2\Support\Permissions::MANAGE_PLANS)) {
        $actions[] = ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_external_edit'),
            'href' => base_href($base . '/balancers/' . $ownerId . '?edit_source=' . $id . '#balancer-source-edit'), 'icon' => 'ci-edit'];
    }
    $nodes = '<strong>' . (int)$item['config_count'] . '</strong>';
    $report = json_decode((string)($item['diagnostics_json'] ?? ''), true);
    if (isset($report['compatible'])) {
        $nodes .= '<div class="small text-body-secondary mt-1">' . htmlSC(sprintf(
            FireballPluginVpnManagerV2::t('vpn_manager_v2_external_compatibility_counts'),
            (int)$report['compatible'], (int)($report['excluded'] ?? 0) + (int)($report['incompatible'] ?? 0)
        )) . '</div>';
    }
    $timings = '<div class="small">' . htmlSC($format($item['last_sync_at'])) . '</div>'
        . '<div class="small text-body-secondary mt-1">' . $t('control_next_attempt') . '<br>' . htmlSC($format($next)) . '</div>';
    $rows[] = ['cells' => [
        ['html' => $title], ['html' => $ownerLabel], ['html' => $status . $error],
        ['html' => $nodes], ['html' => $timings], ['html' => AdminActionDropdown::render($actions), 'class' => 'text-end'],
    ]];
    $cards[] = [
        'id' => '#' . $id, 'title' => $item['name'], 'actions' => $actions, 'status' => [['html' => $status]],
        'extra_fields' => [
            ['label' => $t('dependency_type'), 'value' => LocalizedValue::externalSourceType($item['source_type'])],
            ['label' => $t('control_owner'), 'html' => $ownerLabel],
            ['label' => $t('external_config_count'), 'html' => $nodes],
            ['label' => $t('col_last_sync'), 'html' => $timings],
            ...($error !== '' ? [['label' => $t('overview_errors'), 'html' => $error]] : []),
        ],
    ];
}
?>
<div class="fb-card p-3 mb-3">
    <form class="d-flex flex-wrap gap-2 align-items-end" action="<?= htmlSC(base_href($inventoryPath)) ?>" method="get">
        <label class="flex-grow-1">
            <span class="form-label"><?= $t('control_owner') ?></span>
            <select class="form-select" name="owner">
                <option value=""><?= $t('control_all_owners') ?></option>
                <?php foreach ($owners as $owner): ?>
                    <option value="<?= htmlSC($owner) ?>" <?= $ownerFilter === $owner ? 'selected' : '' ?>><?= $t($ownerLabels[$owner]) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="btn btn-outline-primary" type="submit"><?= $t('control_filter') ?></button>
    </form>
</div>
<div class="fb-vpn-source-inventory">
<?= view()->renderPartial('admin/partials/table', [
    'columns' => [
        ['label' => $t('external_source')], ['label' => $t('control_owner')], ['label' => $t('col_status')],
        ['label' => $t('external_config_count')], ['label' => $t('col_last_sync')], ['label' => $t('col_actions')],
    ],
    'rows' => $rows, 'mobile_cards' => $cards, 'mobile_breakpoint' => 'xl',
    'empty_text' => FireballPluginVpnManagerV2::t($sourcesUnavailable ? 'vpn_manager_v2_control_unavailable' : 'vpn_manager_v2_external_sources_empty'),
]) ?>
</div>
<?php if ($page > 1 || $hasNext): ?>
    <div class="d-flex flex-wrap gap-2 mt-3">
        <?php if ($page > 1): ?><a class="btn btn-outline-secondary btn-sm" href="<?= htmlSC($pageUrl($page - 1)) ?>"><?= $t('control_previous') ?></a><?php endif; ?>
        <?php if ($hasNext): ?><a class="btn btn-outline-secondary btn-sm" href="<?= htmlSC($pageUrl($page + 1)) ?>"><?= $t('control_next') ?></a><?php endif; ?>
    </div>
<?php endif; ?>
