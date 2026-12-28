<?php

use Fireball\VpnManagerV2\Support\ProvisioningStatus;
use Fireball\VpnManagerV2\Support\TrafficFormatter;
use Fireball\VpnManagerV2\Support\AdminTableState;
use Fireball\VpnManagerV2\Support\Permissions;
use Fireball\VpnManagerV2\Support\AdminActionDropdown;
use Fireball\VpnManagerV2\Support\LocalizedValue;

$subscription = is_array($subscription ?? null) ? $subscription : [];
$nodes = is_array($nodes ?? null) ? $nodes : [];
$subscriptionId = (int)($subscription['id'] ?? 0);
$subscriptionUrl = trim((string)($subscriptionUrl ?? ''));
$subscriptionQr = (string)($subscriptionQr ?? '');
$effectiveStatus = is_array($effectiveStatus ?? null) ? $effectiveStatus : [
    'own_status' => (string)($subscription['status'] ?? 'missing'),
    'parent_status' => null,
    'effective_status' => 'inactive',
    'inactive_reason' => 'subscription_inactive',
];
$dependencyItems = is_array($dependencyItems ?? null) ? $dependencyItems : [];
$dependencySubscriptionCandidates = is_array($dependencySubscriptionCandidates ?? null)
    ? $dependencySubscriptionCandidates : [];
$dependencyConnectionCandidates = is_array($dependencyConnectionCandidates ?? null)
    ? $dependencyConnectionCandidates : [];
$externalSources = is_array($externalSources ?? null) ? $externalSources : [];
$returnQuery = AdminTableState::sanitize($returnQuery ?? '');
$reconciliationSummary = is_array($reconciliationSummary ?? null) ? $reconciliationSummary : [
    'plan_count' => 0,
    'created_count' => 0,
    'missing_count' => 0,
    'obsolete_count' => 0,
    'matches' => true,
    'can_create_missing' => false,
];
$deletionStarted = ProvisioningStatus::deletionStarted((string)($subscription['status'] ?? ''));
$deleteRetry = in_array((string)($subscription['status'] ?? ''), ['delete_failed', 'pending_remote_delete'], true);
$deleteLabel = FireballPluginVpnManagerV2::t($deleteRetry
    ? 'vpn_manager_v2_action_retry_delete'
    : 'vpn_manager_v2_action_delete_forever');
$deleteConfirm = sprintf(FireballPluginVpnManagerV2::t('vpn_manager_v2_confirm_delete_subscription'), $subscriptionId);
$displayStatus = ProvisioningStatus::subscriptionStatus($subscription);
$readyNodes = 0;
$pendingServers = [];
if ($displayStatus === 'partial_sync') {
    foreach ($nodes as $node) {
        if (!empty($node['is_obsolete'])) {
            continue;
        }
        if ($node['status'] === 'active') {
            $readyNodes++;
        } elseif (in_array($node['status'], ['creating', 'create_failed', 'sync_error', 'missing_remote', 'invalid_snapshot'], true)) {
            $pendingServers[(int)$node['server_id']] = (string)$node['server_name'];
        }
    }
}
$connectionTables = [
    'current' => ['rows' => [], 'mobile_cards' => []],
    'deleted' => ['rows' => [], 'mobile_cards' => []],
];
$reorderableNodes = $deletionStarted ? [] : array_values(array_filter($nodes, static fn(array $node): bool =>
    !in_array((string)($node['status'] ?? ''), ['deleted', 'deleting'], true)
));
foreach ($nodes as $node) {
    $nodeId = (int)$node['id'];
    $showUrl = base_href('/admin/plugins/vpn-manager-v2/connections/' . $nodeId);
    $editUrl = base_href('/admin/plugins/vpn-manager-v2/connections/' . $nodeId . '/edit');
    $badge = ProvisioningStatus::badge((string)$node['status']);
    $flow = trim((string)($node['flow'] ?? '')) ?: FireballPluginVpnManagerV2::t('vpn_manager_v2_flow_none');
    $actionItems = [[
        'label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_action_view'),
        'href' => $showUrl,
        'icon' => 'ci-eye',
    ], [
        'label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_action_edit'),
        'href' => $editUrl,
        'icon' => 'ci-edit-2',
    ]];
    if ($deletionStarted || $node['status'] === 'deleted') {
        $actionItems = array_slice($actionItems, 0, 1);
    }
    if (!$deletionStarted && ProvisioningStatus::canRetry((string)$node['status'])) {
        $retryUrl = base_href('/admin/plugins/vpn-manager-v2/connections/' . $nodeId . '/retry');
        $actionItems[] = [
            'label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_action_retry_creation'),
            'type' => 'form',
            'action' => $retryUrl,
            'icon' => 'ci-refresh-cw',
        ];
    }
    $desktop = AdminActionDropdown::render($actionItems);
    $tableKey = $node['status'] === 'deleted' ? 'deleted' : 'current';
    $position = count($connectionTables[$tableKey]['rows']) + 1;
    $nodeError = trim((string)($node['last_error'] ?? ''));

    $connectionTables[$tableKey]['rows'][] = ['cells' => [
        ['value' => (string)$position],
        ['value' => '#' . $nodeId],
        ['html' => htmlSC((string)$node['server_name']) . '<div class="small text-body-secondary">#' . (int)$node['server_id'] . '</div>'],
        ['html' => htmlSC((string)$node['inbound_name']) . '<div class="small text-body-secondary">3x-ui #' . htmlSC((string)$node['remote_inbound_id']) . '</div>'],
        ['value' => strtoupper((string)$node['protocol'])],
        ['value' => strtoupper((string)($node['network'] ?: '—'))],
        ['value' => strtoupper((string)($node['security'] ?: 'none'))],
        ['value' => $flow],
        ['html' => $badge . ($nodeError !== '' ? '<div class="small text-danger mt-1">' . htmlSC($nodeError) . '</div>' : '')],
        ['html' => '<div class="text-end">' . $desktop . '</div>'],
    ]];
    $extraFields = [
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_field_sort_order'), 'value' => (string)$position],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_protocol'), 'value' => strtoupper((string)$node['protocol'])],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_network'), 'value' => strtoupper((string)($node['network'] ?: '—'))],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_security'), 'value' => strtoupper((string)($node['security'] ?: 'none'))],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_flow'), 'value' => $flow],
    ];
    if ($nodeError !== '') {
        $extraFields[] = ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_last_error'), 'value' => $nodeError];
    }
    $connectionTables[$tableKey]['mobile_cards'][] = [
        'id' => (string)$nodeId,
        'title' => (string)$node['server_name'] . ' → ' . (string)$node['inbound_name'],
        'icon' => 'ci-share-2',
        'status' => [['html' => $badge]],
        'actions' => $actionItems,
        'extra_fields' => $extraFields,
    ];
}
?>

<?= view()->renderPartial('admin/shell_open', ['title' => $title ?? '', 'subtitle' => $subtitle ?? '']) ?>
<?php require __DIR__ . '/partials/tabs.php'; ?>

<style>
.vpn-v2-subscription-show {
    width: 100%;
    max-width: 100%;
    min-width: 0;
}

.vpn-v2-subscription-show,
.vpn-v2-subscription-show > *,
.vpn-v2-subscription-show .row,
.vpn-v2-subscription-show .row > [class*="col-"] {
    min-width: 0;
}

.vpn-v2-subscription-show .table-responsive {
    width: 100%;
    max-width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}

.vpn-v2-subscription-show input,
.vpn-v2-subscription-show select,
.vpn-v2-subscription-show textarea,
.vpn-v2-subscription-show .form-control,
.vpn-v2-subscription-show .form-select {
    max-width: 100%;
    min-width: 0;
}

.vpn-v2-subscription-show .vpn-v2-min-w-0 {
    min-width: 0 !important;
}

@media (max-width: 767.98px) {
    .vpn-v2-subscription-show {
        overflow-x: clip;
    }

    .vpn-v2-subscription-show .vpn-v2-subscription-actions > a,
    .vpn-v2-subscription-show .vpn-v2-subscription-actions > form {
        max-width: 100%;
        min-width: 0;
    }

    .vpn-v2-subscription-show .vpn-v2-subscription-actions .btn {
        max-width: 100%;
        white-space: normal;
        text-align: left;
    }

    .vpn-v2-subscription-show .vpn-v2-dependency-controls {
        flex-direction: column !important;
        align-items: stretch !important;
    }

    .vpn-v2-subscription-show .vpn-v2-dependency-controls > .form-select,
    .vpn-v2-subscription-show .vpn-v2-dependency-controls > .btn {
        width: 100%;
        max-width: 100%;
        min-width: 0;
    }

    .vpn-v2-subscription-show .vpn-v2-dependency-controls > .btn {
        white-space: normal !important;
    }

    .vpn-v2-subscription-show .vpn-v2-order-heading {
        flex-wrap: wrap !important;
        align-items: flex-start !important;
    }

    .vpn-v2-subscription-show .vpn-v2-order-heading > * {
        min-width: 0;
        max-width: 100%;
    }

    .vpn-v2-subscription-show .vpn-v2-order-heading .btn {
        white-space: normal;
    }

    .vpn-v2-subscription-show [data-vpn-v2-connection-order-item] {
        min-width: 0;
        max-width: 100%;
    }

    .vpn-v2-subscription-show [data-vpn-v2-connection-order-item] .flex-grow-1,
    .vpn-v2-subscription-show [data-vpn-v2-connection-order-item] .text-truncate {
        min-width: 0;
    }

    .vpn-v2-subscription-show dd,
    .vpn-v2-subscription-show .form-text,
    .vpn-v2-subscription-show .small,
    .vpn-v2-subscription-show code {
        overflow-wrap: anywhere;
        word-break: break-word;
    }

    .vpn-v2-subscription-show .table-responsive > .table {
        margin-bottom: 0;
    }
}
</style>

<div class="vpn-v2-subscription-show" data-vpn-v2-subscription-show>

<div class="d-flex flex-wrap align-items-center gap-2 mb-3 vpn-v2-subscription-actions" data-vpn-v2-subscription-refresh="actions">
    <a class="btn btn-outline-secondary rounded-pill d-inline-flex align-items-center gap-2" href="<?= htmlSC(AdminTableState::append('/admin/plugins/vpn-manager-v2/subscriptions', $returnQuery)) ?>">
        <i class="ci-arrow-left" aria-hidden="true"></i> <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_back_to_subscriptions')) ?>
    </a>
    <?php if (!$deletionStarted): ?>
    <a class="btn btn-dark rounded-pill d-inline-flex align-items-center gap-2" href="<?= htmlSC(AdminTableState::asParameter('/admin/plugins/vpn-manager-v2/subscriptions/edit/' . $subscriptionId, $returnQuery)) ?>">
        <i class="ci-edit-2" aria-hidden="true"></i> <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_action_edit')) ?>
    </a>
    <a class="btn btn-outline-secondary rounded-pill d-inline-flex align-items-center gap-2"
       href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/devices')) ?>">
        <i class="ci-smartphone" aria-hidden="true"></i>
        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_devices_action')) ?>
    </a>
    <!-- FIREBALL_VPN_RENEW_SYNC_PATCH_V1: renew-button -->
    <form method="post" action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/renew')) ?>">
        <?= get_csrf_field() ?>
        <input type="hidden" name="return_query" value="<?= htmlSC($returnQuery) ?>">
        <button class="btn btn-outline-secondary rounded-pill d-inline-flex align-items-center gap-2" type="submit">
            <i class="ci-calendar" aria-hidden="true"></i>
            <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_action_renew_by_plan')) ?>
        </button>
    </form>
    <form method="post" action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/sync/subscription/' . $subscriptionId)) ?>" data-vpn-v2-async-operation data-vpn-v2-sync-subscription>
        <?= get_csrf_field() ?>
        <button class="btn btn-outline-secondary rounded-pill d-inline-flex align-items-center gap-2" type="submit">
            <i class="ci-refresh-cw" aria-hidden="true"></i> <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_action_sync_subscription')) ?>
        </button>
    </form>
    <?php endif; ?>
    <?php
    $managementActions = [];
    if (in_array($displayStatus, ['active', 'partial_sync'], true)) {
        $managementActions[] = [
            'type' => 'form',
            'action' => base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/suspend'),
            'label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_action_suspend'),
            'icon' => 'ci-pause-circle',
            'hidden' => ['return_query' => $returnQuery],
        ];
    }
    if (!in_array($displayStatus, ['deleting', 'deleted'], true)) {
        $managementActions[] = [
            'type' => 'form',
            'action' => base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/delete'),
            'label' => $deleteLabel,
            'icon' => $deleteRetry ? 'ci-refresh-cw' : 'ci-trash',
            'class' => 'text-danger',
            'hidden' => ['return_query' => $returnQuery],
            'form_attributes' => [
                'data-admin-delete-form' => true,
                'data-delete-message' => $deleteConfirm,
                'data-delete-item' => '#' . $subscriptionId,
                'data-delete-confirm-label' => $deleteLabel,
            ],
        ];
    }
    if ($managementActions !== []) {
        echo AdminActionDropdown::render($managementActions);
    }
    ?>
</div>

<?php require __DIR__ . '/partials/operation-alert.php'; ?>

<div data-vpn-v2-subscription-refresh="status">
<?php if ($deletionStarted): ?>
    <div class="alert <?= (string)$subscription['status'] === 'deleted' ? 'alert-success' : 'alert-warning' ?> rounded-4 mb-4" role="status">
        <?= htmlSC(FireballPluginVpnManagerV2::t((string)$subscription['status'] === 'deleted'
            ? 'vpn_manager_v2_subscription_deleted_note' : 'vpn_manager_v2_subscription_deletion_pending_note')) ?>
    </div>
<?php else: ?>
<?php if ($readyNodes > 0 && $pendingServers !== []): ?>
    <div class="alert alert-warning rounded-4 mb-3" role="status">
        <strong><?= htmlSC(sprintf(FireballPluginVpnManagerV2::t('vpn_manager_v2_partial_ready_count'), $readyNodes)) ?></strong>
        <div class="mt-1">
            <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_partial_waiting_servers')) ?>
            <?= htmlSC(implode(', ', $pendingServers)) ?>
        </div>
        <div class="small mt-1"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_partial_recovery_help')) ?></div>
    </div>
<?php endif; ?>
<div class="border rounded-4 p-3 mb-3">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
        <div>
            <h2 class="h5 mb-2"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_plan_comparison')) ?></h2>
            <div class="d-flex flex-wrap gap-3 small">
                <span><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_by_plan')) ?>:
                    <strong><?= (int)$reconciliationSummary['plan_count'] ?></strong></span>
                <span><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_active_in_cms')) ?>:
                    <strong><?= (int)$reconciliationSummary['created_count'] ?></strong></span>
                <span><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_missing_connections')) ?>:
                    <strong><?= (int)$reconciliationSummary['missing_count'] ?></strong></span>
                <span><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_obsolete_connections')) ?>:
                    <strong><?= (int)$reconciliationSummary['obsolete_count'] ?></strong></span>
            </div>
        </div>
        <?php if ((int)$reconciliationSummary['missing_count'] > 0
            && !empty($reconciliationSummary['can_create_missing'])
            && Permissions::allows(Permissions::CREATE_CONNECTIONS)
            && Permissions::allows(Permissions::RECONCILE)): ?>
            <form method="post" action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/create-missing')) ?>">
                <?= get_csrf_field() ?>
                <button class="btn btn-dark rounded-pill d-inline-flex align-items-center gap-2" type="submit">
                    <i class="ci-plus" aria-hidden="true"></i>
                    <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_action_create_missing')) ?>
                </button>
            </form>
        <?php elseif (!empty($reconciliationSummary['matches'])): ?>
            <span class="badge rounded-pill text-bg-success">
                <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_reconciliation_matches')) ?>
            </span>
        <?php else: ?>
            <span class="badge rounded-pill text-bg-warning">
                <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_reconciliation_has_differences')) ?>
            </span>
        <?php endif; ?>
    </div>
</div>

<?php endif; ?>
<div class="border rounded-4 p-3 mb-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2 vpn-v2-order-heading">
        <div><span class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_id')) ?></span> <strong>#<?= $subscriptionId ?></strong></div>
        <?= ProvisioningStatus::badge($displayStatus) ?>
    </div>
    <dl class="row g-2 mb-0 small">
        <div class="col-12 col-md-6 col-xl-3 text-break">
            <dt class="text-body-secondary fw-normal mb-1"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_user')) ?></dt>
            <dd class="mb-0 fw-semibold">
                <?php if ((int)($subscription['user_id'] ?? 0) > 0): ?>
                    #<?= (int)$subscription['user_id'] ?> ·
                    <?= htmlSC((string)$subscription['user_name']) ?> ·
                    <?= htmlSC((string)$subscription['user_login']) ?> ·
                    <?= htmlSC((string)$subscription['user_email']) ?>
                <?php else: ?>
                    <?= htmlSC((string)$subscription['user_name']) ?> ·
                    <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_manual_customer_label')) ?>
                <?php endif; ?>
            </dd>
        </div>
        <div class="col-12 col-md-6 col-xl-3 text-break">
            <dt class="text-body-secondary fw-normal mb-1"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_plan')) ?></dt>
            <dd class="mb-0 fw-semibold">#<?= (int)$subscription['plan_id'] ?> · <?= htmlSC((string)$subscription['plan_name']) ?></dd>
        </div>
        <div class="col-12 col-md-6 col-xl-3 text-break">
            <dt class="text-body-secondary fw-normal mb-1"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_period')) ?></dt>
            <dd class="mb-0 fw-semibold"><?= htmlSC((string)$subscription['starts_at']) ?> — <?= htmlSC((string)($subscription['expires_at'] ?: FireballPluginVpnManagerV2::t('vpn_manager_v2_lifetime_short'))) ?></dd>
        </div>
        <div class="col-12 col-md-6 col-xl-3 text-break">
            <dt class="text-body-secondary fw-normal mb-1"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_limits')) ?></dt>
            <dd class="mb-0 fw-semibold">
                <?= htmlSC(TrafficFormatter::limit(isset($subscription['traffic_limit_bytes']) ? (int)$subscription['traffic_limit_bytes'] : null)) ?> ·
                <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_field_device_limit')) ?>: <?= (int)$subscription['device_limit'] ?> ·
                <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_field_ip_limit')) ?>: <?= (int)($subscription['ip_limit'] ?? 0) ?>
            </dd>
        </div>
    </dl>
    <?php if ((string)$effectiveStatus['effective_status'] !== ProvisioningStatus::subscriptionStatus($subscription)
        || !empty($effectiveStatus['inactive_reason'])): ?>
        <div class="small mt-2">
            <span class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_effective_status')) ?></span>
            <?= ProvisioningStatus::badge((string)$effectiveStatus['effective_status']) ?>
            <?php if (!empty($effectiveStatus['inactive_reason'])): ?>
                <span class="text-body-secondary"><?= htmlSC(LocalizedValue::inactiveReason($effectiveStatus['inactive_reason'])) ?></span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (trim((string)($subscription['internal_comment'] ?? '')) !== ''): ?>
        <div class="small text-break mt-2">
            <strong><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_field_internal_comment')) ?></strong>
            <?= nl2br(htmlSC((string)$subscription['internal_comment'])) ?>
        </div>
    <?php endif; ?>
    <?php if (!empty($subscription['last_error'])): ?>
        <div class="alert <?= $displayStatus === 'partial_sync' ? 'alert-warning' : 'alert-danger' ?> py-2 px-3 small mt-2 mb-0">
            <strong><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_last_error')) ?></strong>
            <?= htmlSC((string)$subscription['last_error']) ?>
        </div>
    <?php endif; ?>
    <details class="border-top small mt-2 pt-2" id="vpnV2TechnicalDetails" data-vpn-v2-keep-open>
        <summary class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_technical')) ?></summary>
        <dl class="d-flex flex-wrap column-gap-3 row-gap-1 mt-2 mb-0">
            <div class="d-flex gap-2">
                <dt><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_token_preview')) ?></dt>
                <dd class="mb-0"><code><?= htmlSC((string)$subscription['token_preview']) ?></code></dd>
            </div>
            <div class="d-flex gap-2">
                <dt><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_revision')) ?></dt>
                <dd class="mb-0"><?= (int)$subscription['revision'] ?></dd>
            </div>
        </dl>
    </details>
</div>
</div>

<div data-vpn-v2-subscription-refresh="usage">
<?php require __DIR__ . '/partials/subscription-client-info.php'; ?>
</div>

<div data-vpn-v2-subscription-refresh="access">
<?php if (!$deletionStarted): ?>
<div class="border rounded-5 p-3 p-md-4 mb-4">
    <h2 class="h5 mb-3"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_access_title')) ?></h2>
    <?php if ($subscriptionUrl !== ''): ?>
        <?php require __DIR__ . '/../partials/smart-connect-access.php'; ?>
        <?php $xrayAdmin = true; require __DIR__ . '/../partials/xray-auto-access.php'; ?>
        <div class="row g-4 align-items-start">
            <div class="col-lg-7">
                <label class="form-label" for="vpnV2SubscriptionUrl"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_public_url')) ?></label>
                <div data-vpn-v2-admin-copy-safe>
                    <input class="form-control font-monospace"
                           id="vpnV2SubscriptionUrl"
                           type="url"
                           readonly
                           value="<?= htmlSC($subscriptionUrl) ?>">
                    <div class="mt-2">
                        <button class="btn btn-outline-secondary rounded-pill d-inline-flex align-items-center justify-content-center gap-2 mw-100"
                                type="button"
                                data-vpn-v2-copy-value="<?= htmlSC($subscriptionUrl) ?>"
                                data-vpn-v2-copy-done="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_profile_link_copied')) ?>"
                                data-vpn-v2-copy-failed="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_profile_link_copy_failed')) ?>">
                            <i class="ci-copy flex-shrink-0" aria-hidden="true"></i>
                            <span class="text-wrap" data-vpn-v2-copy-label><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_profile_copy_link')) ?></span>
                        </button>
                        <div class="small text-body-secondary mt-1"
                             data-vpn-v2-copy-status
                             aria-live="polite"></div>
                    </div>
                </div>
                <div class="form-text"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_url_help')) ?></div>
                <?php if (Permissions::allows(Permissions::MANAGE_SUBSCRIPTIONS) && !empty($linkFingerprint)): ?>
                    <details class="mt-3 small">
                        <summary><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_link_rotate')) ?></summary>
                        <p class="text-body-secondary my-2"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_link_rotate_help')) ?></p>
                        <form method="post" action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/rotate-link')) ?>">
                            <?= get_csrf_field() ?>
                            <input type="hidden" name="return_query" value="<?= htmlSC($returnQuery) ?>">
                            <input type="hidden" name="link_fingerprint" value="<?= htmlSC($linkFingerprint) ?>">
                            <button class="btn btn-outline-warning rounded-pill d-inline-flex align-items-center gap-2" type="submit">
                                <i class="ci-refresh-cw" aria-hidden="true"></i>
                                <span><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_link_rotate')) ?></span>
                            </button>
                        </form>
                    </details>
                <?php endif; ?>
            </div>
            <div class="col-lg-5 text-lg-center">
                <?= $subscriptionQr ?>
                <div class="small text-body-secondary mt-2"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_qr_help')) ?></div>
            </div>
        </div>
    <?php else: ?>
        <div class="alert alert-info mb-0"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_access_pending')) ?></div>
    <?php endif; ?>
</div>
<?php endif; ?>
</div>

<?php if (!$deletionStarted): ?>
<section class="border rounded-5 p-3 p-md-4 mb-4" id="vpnV2Dependencies">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3 vpn-v2-order-heading">
        <div>
            <h2 class="h5 mb-1"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_dependencies_title')) ?></h2>
            <div class="small text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_dependencies_help')) ?></div>
        </div>
        <?php if (Permissions::allows(Permissions::MANAGE_SUBSCRIPTIONS)): ?>
            <form method="post" action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/dependencies/sync')) ?>">
                <?= get_csrf_field() ?>
                <input type="hidden" name="return_query" value="<?= htmlSC($returnQuery) ?>">
                <button class="btn btn-outline-primary rounded-pill d-inline-flex align-items-center gap-2" type="submit">
                    <i class="ci-refresh-cw" aria-hidden="true"></i>
                    <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_dependency_sync')) ?>
                </button>
            </form>
        <?php endif; ?>
    </div>

    <?php if (Permissions::allows(Permissions::MANAGE_SUBSCRIPTIONS)): ?>
        <div class="row g-3 mb-4">
            <div class="col-xl-6">
                <form class="border rounded-4 p-3 h-100" method="post"
                      action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/dependencies/subscription')) ?>">
                    <?= get_csrf_field() ?>
                    <input type="hidden" name="return_query" value="<?= htmlSC($returnQuery) ?>">
                    <label class="form-label fw-semibold" for="vpnV2ChildSubscription">
                        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_add_child_subscription')) ?>
                    </label>
                    <select class="form-select mb-2" id="vpnV2ChildSubscription" name="child_subscription_id" required
                            <?= $dependencySubscriptionCandidates === [] ? 'disabled' : '' ?>>
                        <option value=""><?= htmlSC(FireballPluginVpnManagerV2::t(
                            $dependencySubscriptionCandidates === []
                                ? 'vpn_manager_v2_dependency_no_subscription_candidates'
                                : 'vpn_manager_v2_select_item'
                        )) ?></option>
                        <?php foreach ($dependencySubscriptionCandidates as $candidate): ?>
                            <option value="<?= (int)$candidate['id'] ?>">
                                #<?= (int)$candidate['id'] ?> · <?= htmlSC((string)$candidate['plan_name']) ?> · <?= htmlSC(ProvisioningStatus::label((string)$candidate['status'])) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="d-flex flex-column flex-sm-row gap-2 vpn-v2-dependency-controls">
                        <select class="form-select flex-grow-1 vpn-v2-min-w-0" name="ownership_type" aria-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_ownership_type')) ?>">
                            <option value="shared"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_ownership_shared')) ?></option>
                            <option value="exclusive"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_ownership_exclusive')) ?></option>
                        </select>
                        <button class="btn btn-dark rounded-pill text-nowrap" type="submit" <?= $dependencySubscriptionCandidates === [] ? 'disabled' : '' ?>>
                            <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_add')) ?>
                        </button>
                    </div>
                </form>
            </div>
            <div class="col-xl-6">
                <form class="border rounded-4 p-3 h-100" method="post"
                      action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/dependencies/connection')) ?>">
                    <?= get_csrf_field() ?>
                    <input type="hidden" name="return_query" value="<?= htmlSC($returnQuery) ?>">
                    <label class="form-label fw-semibold" for="vpnV2ChildConnection">
                        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_add_child_connection')) ?>
                    </label>
                    <select class="form-select mb-2" id="vpnV2ChildConnection" name="connection_id" required
                            <?= $dependencyConnectionCandidates === [] ? 'disabled' : '' ?>>
                        <option value=""><?= htmlSC(FireballPluginVpnManagerV2::t(
                            $dependencyConnectionCandidates === []
                                ? 'vpn_manager_v2_dependency_no_connection_candidates'
                                : 'vpn_manager_v2_select_item'
                        )) ?></option>
                        <?php foreach ($dependencyConnectionCandidates as $candidate): ?>
                            <option value="<?= (int)$candidate['id'] ?>">
                                #<?= (int)$candidate['id'] ?> · <?= htmlSC((string)$candidate['server_name']) ?> → <?= htmlSC((string)$candidate['inbound_name']) ?> · <?= htmlSC(strtoupper((string)$candidate['protocol'])) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="d-flex flex-column flex-sm-row gap-2 vpn-v2-dependency-controls">
                        <select class="form-select flex-grow-1 vpn-v2-min-w-0" name="ownership_type" aria-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_ownership_type')) ?>">
                            <option value="shared"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_ownership_shared')) ?></option>
                            <option value="exclusive"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_ownership_exclusive')) ?></option>
                        </select>
                        <button class="btn btn-dark rounded-pill text-nowrap" type="submit" <?= $dependencyConnectionCandidates === [] ? 'disabled' : '' ?>>
                            <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_add')) ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($dependencyItems === []): ?>
        <div class="alert alert-info mb-0"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_dependencies_empty')) ?></div>
    <?php else: ?>
        <?php if (count($dependencyItems) > 1 && Permissions::allows(Permissions::MANAGE_SUBSCRIPTIONS)): ?>
            <form class="mb-4" method="post"
                  action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/dependencies/order')) ?>"
                  data-vpn-v2-connection-order>
                <?= get_csrf_field() ?>
                <input type="hidden" name="return_query" value="<?= htmlSC($returnQuery) ?>">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-2 vpn-v2-order-heading">
                    <div class="small text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_dependency_order_help')) ?></div>
                    <button class="btn btn-sm btn-outline-secondary rounded-pill" type="submit">
                        <i class="ci-save" aria-hidden="true"></i>
                        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_save_dependency_order')) ?>
                    </button>
                </div>
                <div class="list-group border rounded-4 overflow-hidden" data-vpn-v2-connection-order-list>
                    <?php foreach ($dependencyItems as $item): ?>
                        <?php
                        $itemId = (int)$item['id'];
                        $itemLabel = (string)$item['item_type'] === 'subscription'
                            ? '#' . (int)$item['child_subscription_id'] . ' · ' . (string)($item['child_plan_name'] ?? '')
                            : '#' . (int)$item['connection_id'] . ' · ' . (string)($item['connection_server_name'] ?? '') . ' → ' . (string)($item['connection_inbound_name'] ?? '');
                        ?>
                        <div class="list-group-item d-flex align-items-center gap-3" draggable="true" data-vpn-v2-connection-order-item>
                            <input type="hidden" name="dependency_order[]" value="<?= $itemId ?>">
                            <i class="ci-menu text-body-tertiary" aria-hidden="true"></i>
                            <span class="flex-grow-1 text-truncate vpn-v2-min-w-0"><?= htmlSC($itemLabel) ?></span>
                            <div class="btn-group">
                                <button class="btn btn-sm btn-outline-secondary btn-icon" type="button" data-vpn-v2-order-move="up" aria-label="↑"><i class="ci-chevron-up"></i></button>
                                <button class="btn btn-sm btn-outline-secondary btn-icon" type="button" data-vpn-v2-order-move="down" aria-label="↓"><i class="ci-chevron-down"></i></button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </form>
        <?php endif; ?>

        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                <tr>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_dependency_type')) ?></th>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_name')) ?></th>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_user')) ?></th>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_own_status')) ?></th>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_parent_status')) ?></th>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_effective_status')) ?></th>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_inactive_reason')) ?></th>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_period')) ?></th>
                    <th class="text-end"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_actions')) ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($dependencyItems as $item): ?>
                    <?php
                    $isSubscription = (string)$item['item_type'] === 'subscription';
                    $ownStatus = (string)($isSubscription ? ($item['child_status'] ?? 'missing') : ($item['connection_status'] ?? 'missing'));
                    $name = $isSubscription
                        ? '#' . (int)$item['child_subscription_id'] . ' · ' . (string)($item['child_plan_name'] ?? '') . ' · ' . (int)($item['child_connection_count'] ?? 0)
                        : '#' . (int)$item['connection_id'] . ' · ' . (string)($item['connection_server_name'] ?? '') . ' → ' . (string)($item['connection_inbound_name'] ?? '') . ' · ' . strtoupper((string)($item['connection_protocol'] ?? ''));
                    $user = $isSubscription ? (string)($item['child_user_name'] ?? '') : (string)($item['connection_user_name'] ?? '');
                    $expires = $isSubscription ? (string)($item['child_expires_at'] ?? '') : (string)($item['connection_expires_at'] ?? '');
                    $active = (string)$item['effective_status'] === 'active';
                    $dependencyActions = Permissions::allows(Permissions::MANAGE_SUBSCRIPTIONS) ? [[
                        'label' => FireballPluginVpnManagerV2::t(!empty($item['is_enabled'])
                            ? 'vpn_manager_v2_action_disable' : 'vpn_manager_v2_action_enable'),
                        'type' => 'form',
                        'action' => base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId
                            . '/dependencies/' . (int)$item['id'] . '/toggle'),
                        'hidden' => [
                            'return_query' => $returnQuery,
                            'is_enabled' => !empty($item['is_enabled']) ? '0' : '1',
                        ],
                        'icon' => !empty($item['is_enabled']) ? 'ci-pause-circle' : 'ci-play-circle',
                    ], [
                        'label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_dependency_detach'),
                        'type' => 'form',
                        'action' => base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId
                            . '/dependencies/' . (int)$item['id'] . '/detach'),
                        'hidden' => ['return_query' => $returnQuery],
                        'icon' => 'ci-trash',
                        'class' => 'text-danger',
                    ]] : [];
                    ?>
                    <tr>
                        <td><span class="badge text-bg-light"><?= htmlSC(LocalizedValue::dependencyType($item['item_type'])) ?></span><div class="small text-body-secondary"><?= htmlSC(LocalizedValue::ownershipType($item['ownership_type'])) ?></div></td>
                        <td><?= htmlSC($name) ?></td>
                        <td><?= htmlSC($user) ?></td>
                        <td><?= htmlSC(ProvisioningStatus::label($ownStatus)) ?></td>
                        <td><?= htmlSC(ProvisioningStatus::label(ProvisioningStatus::subscriptionStatus($subscription))) ?></td>
                        <td><span class="badge rounded-pill text-bg-<?= $active ? 'success' : 'secondary' ?>"><?= htmlSC(ProvisioningStatus::label((string)$item['effective_status'])) ?></span></td>
                        <td class="small text-body-secondary"><?= htmlSC(LocalizedValue::inactiveReason($item['inactive_reason'] ?? '')) ?></td>
                        <td class="text-nowrap"><?= htmlSC($expires !== '' ? $expires : '—') ?></td>
                        <td class="text-end"><?= AdminActionDropdown::render($dependencyActions) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php
$externalCanManage = false;
foreach ([
    [
        'id' => (int)($presetExternalId ?? 0),
        'items' => $presetExternalSources ?? [],
        'section' => 'preset-external-sources',
        'path' => '/admin/plugins/vpn-manager-v2/servers/presets/',
        'heading' => 'vpn_manager_v2_preset_external_title',
        'help' => 'vpn_manager_v2_plan_preset_external_notice',
        'edit' => 'vpn_manager_v2_preset_edit',
        'can_edit' => Permissions::allows(Permissions::MANAGE_SERVERS) && Permissions::allows(Permissions::MANAGE_PLANS),
    ],
    [
        'id' => (int)($subscription['plan_id'] ?? 0),
        'items' => $planExternalSources ?? [],
        'section' => 'plan-external-sources',
        'path' => '/admin/plugins/vpn-manager-v2/plans/edit/',
        'heading' => 'vpn_manager_v2_plan_external_inherited_title',
        'help' => 'vpn_manager_v2_plan_external_inherited_help',
        'edit' => 'vpn_manager_v2_plan_edit_title',
        'can_edit' => Permissions::allows(Permissions::MANAGE_PLANS),
    ],
] as $inheritedSources) {
    if ($inheritedSources['items'] === []) {
        continue;
    }
    $externalSourceItems = $inheritedSources['items'];
    $externalOwnerId = $inheritedSources['id'];
    $externalSectionId = $inheritedSources['section'];
    $externalHeading = FireballPluginVpnManagerV2::t($inheritedSources['heading']);
    $externalHelp = FireballPluginVpnManagerV2::t($inheritedSources['help']);
    $externalEditLabel = $inheritedSources['edit'];
    $externalEditUrl = $inheritedSources['can_edit'] && $externalOwnerId > 0
        ? base_href($inheritedSources['path'] . $externalOwnerId . '#external-sources') : '';
    require __DIR__ . '/partials/external-source-editor.php';
}
?>
<section class="border rounded-5 p-3 p-md-4 mb-4" id="vpnV2ExternalSources">
    <div class="mb-3">
        <h2 class="h5 mb-1"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_sources_title')) ?></h2>
        <div class="small text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_sources_help')) ?></div>
    </div>

    <?php if (Permissions::allows(Permissions::MANAGE_SUBSCRIPTIONS)): ?>
        <div class="row g-3 mb-4">
            <div class="col-xl-6">
                <form class="border rounded-4 p-3 h-100" method="post"
                      action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/external/subscription')) ?>">
                    <?= get_csrf_field() ?>
                    <input type="hidden" name="return_query" value="<?= htmlSC($returnQuery) ?>">
                    <label class="form-label fw-semibold" for="vpnV2ExternalSubscriptionUrl">
                        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_add_external_subscription')) ?>
                    </label>
                    <input class="form-control mb-2" id="vpnV2ExternalSubscriptionName" name="name" maxlength="160"
                           placeholder="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_name_placeholder')) ?>">
                    <input class="form-control font-monospace" id="vpnV2ExternalSubscriptionUrl" name="source_url"
                           type="url" inputmode="url" maxlength="2048" required
                           placeholder="https://example.com/subscription/token">
                    <div class="form-text mb-3"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_subscription_help')) ?></div>
                    <button class="btn btn-dark rounded-pill d-inline-flex align-items-center gap-2" type="submit">
                        <i class="ci-link" aria-hidden="true"></i>
                        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_add')) ?>
                    </button>
                </form>
            </div>
            <div class="col-xl-6">
                <form class="border rounded-4 p-3 h-100" method="post"
                      action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/external/connection')) ?>">
                    <?= get_csrf_field() ?>
                    <input type="hidden" name="return_query" value="<?= htmlSC($returnQuery) ?>">
                    <label class="form-label fw-semibold" for="vpnV2ExternalConnectionUri">
                        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_add_external_connection')) ?>
                    </label>
                    <input class="form-control mb-2" id="vpnV2ExternalConnectionName" name="name" maxlength="160"
                           placeholder="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_name_placeholder')) ?>">
                    <textarea class="form-control font-monospace" id="vpnV2ExternalConnectionUri" name="connection_uri"
                              rows="3" maxlength="16384" required
                              placeholder="vless://…  vmess://…  trojan://…  ss://…"></textarea>
                    <div class="form-text mb-3"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_connection_help')) ?></div>
                    <button class="btn btn-dark rounded-pill d-inline-flex align-items-center gap-2" type="submit">
                        <i class="ci-plus" aria-hidden="true"></i>
                        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_add')) ?>
                    </button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($externalSources === []): ?>
        <div class="alert alert-info mb-0"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_sources_empty')) ?></div>
    <?php else: ?>
        <?php if (count($externalSources) > 1 && Permissions::allows(Permissions::MANAGE_SUBSCRIPTIONS)): ?>
            <form class="border rounded-4 p-3 mb-4"
                  method="post"
                  action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/external/order')) ?>"
                  data-vpn-v2-connection-order>
                <?= get_csrf_field() ?>
                <input type="hidden" name="return_query" value="<?= htmlSC($returnQuery) ?>">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3 vpn-v2-order-heading">
                    <div>
                        <h3 class="h6 mb-1"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_order_title')) ?></h3>
                        <div class="small text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_order_help')) ?></div>
                    </div>
                    <button class="btn btn-dark rounded-pill d-inline-flex align-items-center gap-2" type="submit">
                        <i class="ci-save" aria-hidden="true"></i>
                        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_save_external_order')) ?>
                    </button>
                </div>
                <div class="list-group list-group-flush border rounded-4 overflow-hidden" data-vpn-v2-connection-order-list>
                    <?php foreach ($externalSources as $source): ?>
                        <div class="list-group-item d-flex align-items-center gap-3 py-3"
                             draggable="true" data-vpn-v2-connection-order-item>
                            <input type="hidden" name="external_source_order[]" value="<?= (int)$source['id'] ?>">
                            <i class="ci-menu text-body-tertiary" aria-hidden="true"></i>
                            <div class="flex-grow-1 min-w-0">
                                <div class="fw-semibold text-truncate"><?= htmlSC((string)$source['name']) ?></div>
                                <div class="small text-body-secondary">
                                    <?= htmlSC(LocalizedValue::externalSourceType($source['source_type'])) ?>
                                    · <?= (int)$source['config_count'] ?>
                                </div>
                            </div>
                            <div class="btn-group" role="group"
                                 aria-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_order_actions')) ?>">
                                <button class="btn btn-sm btn-outline-secondary btn-icon" type="button"
                                        data-vpn-v2-order-move="up"
                                        title="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_move_external_up')) ?>"
                                        aria-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_move_external_up')) ?>">
                                    <i class="ci-chevron-up" aria-hidden="true"></i>
                                </button>
                                <button class="btn btn-sm btn-outline-secondary btn-icon" type="button"
                                        data-vpn-v2-order-move="down"
                                        title="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_move_external_down')) ?>"
                                        aria-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_move_external_down')) ?>">
                                    <i class="ci-chevron-down" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </form>
        <?php endif; ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                <tr>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_dependency_type')) ?></th>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_name')) ?></th>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_source')) ?></th>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_status')) ?></th>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_external_config_count')) ?></th>
                    <th><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_last_sync')) ?></th>
                    <th class="text-end"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_col_actions')) ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($externalSources as $source): ?>
                    <?php
                    $sourceId = (int)$source['id'];
                    $sourceActive = !empty($source['is_enabled']) && in_array(
                        (string)$source['sync_status'],
                        ['synced', 'sync_error'],
                        true
                    );
                    $sourceActions = Permissions::allows(Permissions::MANAGE_SUBSCRIPTIONS) ? [[
                        'label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_dependency_sync'),
                        'type' => 'form',
                        'action' => base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId
                            . '/external/' . $sourceId . '/sync'),
                        'hidden' => ['return_query' => $returnQuery],
                        'icon' => 'ci-refresh-cw',
                    ], [
                        'label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_xray_source_check'),
                        'type' => 'form',
                        'action' => base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId
                            . '/external/' . $sourceId . '/auto-select'),
                        'hidden' => ['return_query' => $returnQuery],
                        'icon' => 'ci-search',
                    ], [
                        'label' => FireballPluginVpnManagerV2::t(!empty($source['is_enabled'])
                            ? 'vpn_manager_v2_action_disable' : 'vpn_manager_v2_action_enable'),
                        'type' => 'form',
                        'action' => base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId
                            . '/external/' . $sourceId . '/toggle'),
                        'hidden' => [
                            'return_query' => $returnQuery,
                            'is_enabled' => !empty($source['is_enabled']) ? '0' : '1',
                        ],
                        'icon' => !empty($source['is_enabled']) ? 'ci-pause-circle' : 'ci-play-circle',
                    ], [
                        'type' => 'divider',
                    ], [
                        'label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_dependency_detach'),
                        'type' => 'form',
                        'action' => base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId
                            . '/external/' . $sourceId . '/detach'),
                        'hidden' => ['return_query' => $returnQuery],
                        'icon' => 'ci-trash',
                        'class' => 'text-danger',
                    ]] : [];
                    ?>
                    <tr>
                        <td><span class="badge text-bg-light"><?= htmlSC(LocalizedValue::externalSourceType($source['source_type'])) ?></span></td>
                        <td class="fw-medium"><?= htmlSC((string)$source['name']) ?></td>
                        <td><code class="small text-break"><?= htmlSC((string)$source['source_preview']) ?></code></td>
                        <td>
                            <span class="badge rounded-pill text-bg-<?= $sourceActive ? 'success' : (!empty($source['is_enabled']) ? 'warning' : 'secondary') ?>">
                                <?= htmlSC(LocalizedValue::syncStatus($source['sync_status'])) ?>
                            </span>
                            <?php if (!empty($source['last_error'])): ?>
                                <div class="small text-danger mt-1"><?= htmlSC((string)$source['last_error']) ?></div>
                            <?php endif; ?>
                            <?php $reportItem = $source; require __DIR__ . '/partials/external-source-report.php'; ?>
                        </td>
                        <td><?= (int)$source['config_count'] ?></td>
                        <td class="text-nowrap"><?= htmlSC((string)($source['last_sync_at'] ?: '—')) ?></td>
                        <td class="text-end"><?= AdminActionDropdown::render($sourceActions) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php endif; ?>
<div data-vpn-v2-subscription-refresh="connections">
<?php if (count($reorderableNodes) > 1 && Permissions::allows(Permissions::MANAGE_SUBSCRIPTIONS)): ?>
    <details class="border rounded-4 p-3 mb-3" id="vpnV2ConnectionOrder" data-vpn-v2-keep-open>
    <summary class="fw-semibold"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_connection_order_title')) ?></summary>
    <form class="mt-3"
          method="post"
          action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId . '/connections/order')) ?>"
          data-vpn-v2-connection-order>
        <?= get_csrf_field() ?>
        <input type="hidden" name="return_query" value="<?= htmlSC($returnQuery) ?>">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3 vpn-v2-order-heading">
            <div>
                <div class="small text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_connection_order_help')) ?></div>
            </div>
            <button class="btn btn-dark rounded-pill d-inline-flex align-items-center gap-2" type="submit">
                <i class="ci-save" aria-hidden="true"></i>
                <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_save_connection_order')) ?>
            </button>
        </div>
        <div class="list-group list-group-flush border rounded-4 overflow-hidden" data-vpn-v2-connection-order-list>
            <?php foreach ($reorderableNodes as $node): ?>
                <?php $nodeId = (int)$node['id']; ?>
                <div class="list-group-item d-flex align-items-center gap-3 py-3"
                     draggable="true" data-vpn-v2-connection-order-item>
                    <input type="hidden" name="connection_order[]" value="<?= $nodeId ?>">
                    <i class="ci-menu text-body-tertiary" aria-hidden="true"></i>
                    <div class="flex-grow-1 min-w-0">
                        <div class="fw-semibold text-truncate">
                            <?= htmlSC((string)$node['server_name']) ?> → <?= htmlSC((string)$node['inbound_name']) ?>
                        </div>
                        <div class="small text-body-secondary">
                            #<?= $nodeId ?> · <?= htmlSC(strtoupper((string)$node['protocol'])) ?>
                        </div>
                    </div>
                    <div class="btn-group" role="group" aria-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_connection_order_actions')) ?>">
                        <button class="btn btn-sm btn-outline-secondary btn-icon" type="button"
                                data-vpn-v2-order-move="up"
                                title="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_move_connection_up')) ?>"
                                aria-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_move_connection_up')) ?>">
                            <i class="ci-chevron-up" aria-hidden="true"></i>
                        </button>
                        <button class="btn btn-sm btn-outline-secondary btn-icon" type="button"
                                data-vpn-v2-order-move="down"
                                title="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_move_connection_down')) ?>"
                                aria-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_move_connection_down')) ?>">
                            <i class="ci-chevron-down" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </form>
    </details>
<?php endif; ?>

<?php
$connectionTable = [
    'columns' => [
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_field_sort_order')],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_id')],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_server')],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_inbound')],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_protocol')],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_network')],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_security')],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_flow')],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_status')],
        ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_actions'), 'class' => 'text-end'],
    ],
    'empty_text' => FireballPluginVpnManagerV2::t('vpn_manager_v2_empty_connections'),
];
?>
<div class="border rounded-5 p-3 p-md-4">
    <h2 class="h5 mb-3"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_nodes_title')) ?></h2>
    <?= view()->renderPartial('admin/partials/table', $connectionTable + $connectionTables['current']) ?>
    <?php if ($connectionTables['deleted']['rows'] !== []): ?>
        <details class="border-top mt-3 pt-3" id="vpnV2ConnectionHistory" data-vpn-v2-keep-open>
            <summary class="text-body-secondary small fw-semibold">
                <?= htmlSC(sprintf(FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_connection_history'), count($connectionTables['deleted']['rows']))) ?>
            </summary>
            <div class="mt-3">
                <?= view()->renderPartial('admin/partials/table', $connectionTable + $connectionTables['deleted']) ?>
            </div>
        </details>
    <?php endif; ?>
</div>
</div>
</div>

<?php require __DIR__ . '/partials/tabs-close.php'; ?>
<?= view()->renderPartial('admin/shell_close') ?>
