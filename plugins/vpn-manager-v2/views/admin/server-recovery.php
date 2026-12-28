<?php
use Fireball\VpnManagerV2\Support\LocalizedValue;

$id = (int)$server['id'];
$base = '/admin/plugins/vpn-manager-v2/servers/' . $id . '/recovery';
$active = array_values(array_filter($inbounds, static fn(array $row): bool => $row['status'] === 'active' && !empty($row['is_enabled'])));
$existingTargets = array_fill_keys(array_column($targets, 'id'), true);
$activeIds = array_fill_keys(array_column($active, 'id'), true);
$hasOptions = false;
$latest = [];
$currentRun = null;
$pending = [];
$failed = [];
foreach ($recoveryOperations as $operation) {
    $payload = json_decode((string)($operation['payload_json'] ?? ''), true);
    if ((int)($payload['repair_server_id'] ?? 0) === $id
        && ($payload['repair_server_signature'] ?? '') === ($recoverySignature ?? '')) {
        $run = $payload['recovery_run'] ?? '';
        $currentRun ??= $run;
        if ($run !== $currentRun) {
            continue;
        }
        if (in_array($operation['status'], ['pending', 'running'], true)) { $pending[] = $operation['operation_id']; }
        if (in_array($operation['status'], ['failed', 'retry'], true)) { $failed[] = $operation['operation_id']; }
        if ($run === '') {
            $latest[(int)$operation['subscription_id']] ??= $operation;
            continue;
        }
        $result = json_decode((string)($operation['recovery_progress_json'] ?? ''), true)['results'] ?? [];
        foreach (($payload['subscription_plans'] ?? []) as $subscriptionId => $planId) {
            $status = $result[$subscriptionId] ?? [];
            if (($status['status'] ?? '') === 'failed' && in_array($operation['status'], ['pending', 'running', 'retry'], true)) {
                unset($status['status']);
            }
            $latest[$subscriptionId] ??= $status + $operation;
        }
    }
}
$stoppable = array_merge($pending, $failed);
$rows = [];
foreach ($subscriptions as $subscription) {
    $operation = $latest[(int)$subscription['id']] ?? null;
    $rows[] = ['cells' => [
        ['html' => '<a href="' . htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/' . (int)$subscription['id'])) . '">#'
            . (int)$subscription['id'] . ' · ' . htmlSC((string)$subscription['customer_name']) . '</a>'],
        ['value' => $subscription['plan_name']],
        ['html' => '<span data-vpn-recovery-status="' . (int)$subscription['id'] . '">'
            . htmlSC($operation ? LocalizedValue::operationStatus($operation['status']) : FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_not_run')) . '</span>'],
        ['html' => '<span class="text-danger" data-vpn-recovery-error="' . (int)$subscription['id'] . '">'
            . htmlSC((string)(($operation['status'] ?? '') === 'completed' ? ''
                : ($operation['last_error'] ?? $subscription['last_error'] ?? ''))) . '</span>'],
    ]];
}
?>
<?= view()->renderPartial('admin/shell_open', ['title' => $title, 'subtitle' => $subtitle]) ?>
<?php require __DIR__ . '/partials/tabs.php'; ?>
<div data-vpn-recovery data-process-url="<?= htmlSC(base_href($base . '/process')) ?>"
     data-preview-url="<?= htmlSC(base_href($base . '/preview')) ?>"
     data-preview-summary="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_preview_summary')) ?>"
     data-preview-plan-count="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_plan_count')) ?>"
     data-preview-skip="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_skip_target')) ?>"
     data-progress-base="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/operations/')) ?>"
     data-run-progress-url="<?= htmlSC(base_href($base . '/progress')) ?>"
     data-stop-url="<?= htmlSC(base_href($base . '/stop')) ?>"
     data-run="<?= htmlSC($currentRun ?? '') ?>"
     data-completed="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_finished')) ?>"
     data-batch-progress="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_batch_progress')) ?>"
     data-batch-waiting="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_batch_waiting')) ?>"
     data-batch-stalled="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_batch_stalled')) ?>"
     data-batch-rate="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_batch_rate')) ?>"
     data-failed="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_error_operation_generic')) ?>">
    <section class="border rounded-5 p-3 p-md-4 mb-3">
        <h2 class="h5">1. <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_step_check')) ?></h2>
        <p class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_check_help')) ?></p>
        <?php if (!empty($server['last_error'])): ?>
            <div class="alert alert-danger rounded-4"><?= htmlSC((string)$server['last_error']) ?></div>
        <?php endif; ?>
        <div class="d-flex flex-wrap gap-2">
            <form method="post" action="<?= htmlSC(base_href($base . '/inspect')) ?>">
                <?= get_csrf_field() ?>
                <button class="btn <?= $inspected ? 'btn-outline-secondary' : 'btn-dark' ?> rounded-pill" type="submit"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_check')) ?></button>
            </form>
            <a class="btn btn-outline-secondary rounded-pill" href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/servers/edit/' . $id)) ?>"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_action_edit')) ?></a>
        </div>
        <?php if ($inspected): ?><div class="text-success mt-2"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_inspected')) ?></div><?php endif; ?>
    </section>
    <?php if (!empty($canManageBackups)): ?>
        <section id="vpn-panel-backups" class="border rounded-5 p-3 p-md-4 mb-3">
            <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
                <h2 class="h5 mb-0"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_title')) ?></h2>
                <?php if (($server['auth_type'] ?? '') !== 'xray' && !empty($server['is_enabled'])): ?>
                    <form method="post" action="<?= htmlSC(base_href($base . '/backup')) ?>">
                        <?= get_csrf_field() ?>
                        <button class="btn btn-outline-secondary rounded-pill" type="submit">
                            <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_create')) ?>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
            <p class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_help')) ?></p>
            <?php if (($server['auth_type'] ?? '') !== 'xray'): ?>
                <form action="<?= htmlSC(base_href($base . '/backup/schedule')) ?>" method="post" class="row g-2 align-items-end mb-3">
                    <?= get_csrf_field() ?>
                    <div class="col-12 col-sm-auto">
                        <label class="form-label" for="vpnBackupInterval"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_interval')) ?></label>
                        <input class="form-control" id="vpnBackupInterval" name="interval_hours" type="number" min="0" max="168"
                               value="<?= (int)($backupSchedule['interval_hours'] ?? 0) ?>" required>
                    </div>
                    <div class="col-12 col-sm-auto">
                        <label class="form-label" for="vpnBackupRetention"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_retention')) ?></label>
                        <input class="form-control" id="vpnBackupRetention" name="retention_days" type="number" min="1" max="365"
                               value="<?= (int)($backupSchedule['retention_days'] ?? 30) ?>" required>
                    </div>
                    <div class="col-auto">
                        <button class="btn btn-outline-secondary rounded-pill" type="submit"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_schedule_save')) ?></button>
                    </div>
                    <div class="col-12 small text-body-secondary">
                        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_schedule_help')) ?>
                        <?php if (!empty($backupSchedule['next_attempt_at'])): ?>
                            <?= htmlSC(sprintf(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_schedule_status'),
                                $backupSchedule['next_attempt_at'], !empty($backupSchedule['last_status'])
                                    ? LocalizedValue::operationStatus($backupSchedule['last_status']) : '—')) ?>
                        <?php endif; ?>
                    </div>
                </form>
            <?php endif; ?>
            <?php if ($backups === []): ?>
                <p class="mb-0 small text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_empty')) ?></p>
            <?php else: ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($backups as $backup): ?>
                        <li class="list-group-item px-0 d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <div>
                                <strong><?= htmlSC($backup['created_at']) ?></strong>
                                <span class="text-body-secondary">· <?= htmlSC($backup['backup_format']) ?>
                                    <?php if (!empty($backup['panel_version'])): ?> · <?= htmlSC($backup['panel_version']) ?><?php endif; ?>
                                </span>
                                <div class="small text-body-secondary"><?= htmlSC(sprintf(
                                    FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_verified_at'), $backup['verified_at'] ?? '—'
                                )) ?></div>
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                            <form method="post" action="<?= htmlSC(base_href($base . '/backup/verify')) ?>">
                                <?= get_csrf_field() ?>
                                <input type="hidden" name="backup_id" value="<?= htmlSC($backup['id']) ?>">
                                <button class="btn btn-sm btn-outline-secondary rounded-pill" type="submit">
                                    <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_verify')) ?>
                                </button>
                            </form>
                            <?php if (!empty($canExportBackups)): ?>
                                <form method="post" action="<?= htmlSC(base_href($base . '/backup/export')) ?>"
                                      onsubmit="return confirm(this.dataset.confirm)"
                                      data-confirm="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_export_confirm')) ?>">
                                    <?= get_csrf_field() ?>
                                    <input type="hidden" name="backup_id" value="<?= htmlSC($backup['id']) ?>">
                                    <input type="hidden" name="confirmation" value="export_verified_backup">
                                    <button class="btn btn-sm btn-outline-secondary rounded-pill" type="submit">
                                        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_export')) ?>
                                    </button>
                                </form>
                            <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <form method="post" action="<?= htmlSC(base_href($base . '/apply')) ?>" data-vpn-recovery-apply>
        <?= get_csrf_field() ?>
        <input type="hidden" name="confirmation" value="">
        <section class="border rounded-5 p-3 p-md-4 mb-3">
            <h2 class="h5">2. <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_step_map')) ?></h2>
            <p class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_map_help')) ?></p>
            <div class="d-flex flex-wrap gap-3 mb-3">
                <a href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/discrepancies') . '?server=' . $id) ?>"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_discrepancies_title')) ?></a>
                <a href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/inbounds')) ?>"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_discrepancies_cleanup')) ?></a>
            </div>
            <?php if ($targets === []): ?>
                <div class="alert alert-info rounded-4"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_new_server')) ?></div>
                <a class="btn btn-outline-primary rounded-pill" href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/plans')) ?>"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_tab_plans')) ?></a>
            <?php endif; ?>
            <?php foreach ($targets as $target):
                $options = array_values(array_filter($active, static fn(array $row): bool =>
                    strtolower($row['protocol']) === strtolower($target['protocol'])
                    && ((int)$row['id'] === (int)$target['id'] || !isset($existingTargets[(int)$row['id']]))));
                $canSkip = !isset($activeIds[(int)$target['id']]);
                $hasOptions = $hasOptions || $options !== [];
                $selected = (int)($suggestedMapping[(int)$target['id']] ?? 0);
                foreach ($options as $option) { if ((int)$option['id'] === (int)$target['id']) { $selected = (int)$option['id']; } }
                $similar = array_values(array_filter($options, static fn(array $row): bool => (int)$row['port'] === (int)$target['port'] && $row['network'] === $target['network'] && $row['security'] === $target['security']));
                if (!$selected && count($similar) === 1) { $selected = (int)$similar[0]['id']; }
            ?>
                <div class="row align-items-center g-2 mb-3">
                    <label class="col-md-5 form-label mb-0" for="vpnRecoveryMap<?= (int)$target['id'] ?>">
                        <?= htmlSC((string)$target['name']) ?> · <?= htmlSC((string)$target['protocol']) ?>:<?= (int)$target['port'] ?>
                        <?php if ($target['status'] === 'sync_missing'): ?>
                            <span class="badge text-bg-warning"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_discrepancies_missing')) ?></span>
                        <?php endif; ?>
                        <span class="small text-body-secondary d-block"><?= htmlSC(sprintf(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_plan_count'), (int)$target['plan_count'])) ?></span>
                    </label>
                    <div class="col-md-7">
                        <select class="form-select" id="vpnRecoveryMap<?= (int)$target['id'] ?>" name="mapping[<?= (int)$target['id'] ?>]" required <?= !$inspected ? 'disabled' : '' ?>>
                            <?php if ($canSkip): ?>
                                <option value="skip" <?= !$selected ? 'selected' : '' ?>><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_skip_target')) ?></option>
                            <?php else: ?>
                                <option value=""><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_select')) ?></option>
                            <?php endif; ?>
                            <?php foreach ($options as $option): ?>
                                <option value="<?= (int)$option['id'] ?>" <?= $selected === (int)$option['id'] ? 'selected' : '' ?>><?= htmlSC((string)$option['name'] . ' · ' . $option['protocol'] . ':' . $option['port'] . ' · #' . $option['remote_inbound_id']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
        <section class="border rounded-5 p-3 p-md-4 mb-3">
            <h2 class="h5">3. <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_step_apply')) ?></h2>
            <p class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_apply_help')) ?></p>
            <div class="mb-3">
                <label class="form-label" for="vpnRecoveryBatchSize"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_batch_size')) ?></label>
                <select class="form-select w-auto" id="vpnRecoveryBatchSize" name="batch_size">
                    <option value="auto"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_batch_auto')) ?></option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                    <option value="100">100</option>
                </select>
            </div>
            <?php if (!empty($canManageBackups) && ($server['auth_type'] ?? '') !== 'xray'): ?>
                <div class="form-check mb-3">
                    <input type="checkbox" class="form-check-input" id="vpnRecoveryBackup" name="backup_before_recovery" value="1">
                    <label class="form-check-label" for="vpnRecoveryBackup"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_before_recovery')) ?></label>
                </div>
            <?php endif; ?>
            <?php if ($inspected && !$hasOptions && $targets !== []): ?>
                <div class="alert alert-warning"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_no_targets')) ?></div>
            <?php endif; ?>
            <div data-vpn-recovery-preview class="border rounded-4 p-3 mb-3" role="status" aria-live="polite" hidden>
                <p class="fw-semibold mb-2" data-vpn-recovery-preview-summary></p>
                <ul class="mb-2" data-vpn-recovery-preview-rows></ul>
                <p class="small text-body-secondary mb-0"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_preview_effects')) ?></p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-outline-secondary rounded-pill" type="button" data-vpn-recovery-preview-button <?= !$inspected || !$hasOptions ? 'disabled' : '' ?>><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_preview')) ?></button>
                <button class="btn btn-dark rounded-pill" type="submit" disabled><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_apply')) ?></button>
            </div>
        </section>
    </form>
    <section class="border rounded-5 p-3 p-md-4 mb-3">
        <h2 class="h5">4. <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_step_result')) ?></h2>
        <div data-vpn-recovery-progress class="mb-3" role="status" aria-live="polite"></div>
        <form data-vpn-recovery-resume data-operation-ids="<?= htmlSC(json_encode($pending)) ?>" data-retry="0" class="mb-3" method="post" <?= $pending === [] ? 'hidden' : '' ?>>
            <?= get_csrf_field() ?><button type="submit" class="btn btn-outline-primary rounded-pill" <?= $pending === [] ? 'disabled' : '' ?>><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_resume')) ?></button>
        </form>
        <form data-vpn-recovery-resume data-operation-ids="<?= htmlSC(json_encode($failed)) ?>" data-retry="1" class="mb-3" method="post" <?= $failed === [] ? 'hidden' : '' ?>>
            <?= get_csrf_field() ?><button type="submit" class="btn btn-outline-warning rounded-pill" <?= $failed === [] ? 'disabled' : '' ?>><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_retry')) ?></button>
        </form>
        <form data-vpn-recovery-stop data-operation-ids="<?= htmlSC(json_encode($stoppable)) ?>" class="mb-3" method="post" <?= $stoppable === [] ? 'hidden' : '' ?>>
            <?= get_csrf_field() ?><button type="submit" class="btn btn-outline-secondary rounded-pill"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_batch_stop')) ?></button>
        </form>
        <?= view()->renderPartial('admin/partials/table', ['columns' => [
            ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_tab_subscriptions')],
            ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_plan')],
            ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_status')],
            ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_last_error')],
        ], 'rows' => $rows, 'empty_text' => FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_new_server')]) ?>
    </section>
    <section class="border rounded-5 p-3 p-md-4 mb-3">
        <h2 class="h5"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_delete_title')) ?></h2>
        <p class="mb-2"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_delete_help')) ?></p>
        <div class="small text-body-secondary"><?= htmlSC(sprintf(FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_dependencies'), (int)$dependencies['plan_nodes'], (int)$dependencies['subscription_nodes'])) ?></div>
    </section>
</div>
<?php require __DIR__ . '/partials/tabs-close.php'; ?>
<?= view()->renderPartial('admin/shell_close') ?>
