<?php

use Fireball\VpnManagerV2\Support\ProvisioningStatus;
use Fireball\VpnManagerV2\Support\Permissions;
use Fireball\VpnManagerV2\Services\VpnV2SchemaUpgradeService;

$migrationStatus = is_array($migrationStatus ?? null) ? $migrationStatus : [];
$expectedTables = is_array($migrationStatus['expected_tables'] ?? null) ? $migrationStatus['expected_tables'] : [];
$presentTables = is_array($migrationStatus['present_tables'] ?? null) ? $migrationStatus['present_tables'] : [];
$missingTables = is_array($migrationStatus['missing_tables'] ?? null) ? $migrationStatus['missing_tables'] : [];
$migrations = is_array($migrationStatus['migrations'] ?? null) ? $migrationStatus['migrations'] : [];
$permissions = is_array($permissions ?? null) ? $permissions : [];
$overview = is_array($overview ?? null) ? $overview : [];
$servers = is_array($servers ?? null) ? $servers : [];
$overviewSchema = is_array($overview['schema'] ?? null) ? $overview['schema'] : [];
$overviewMigrations = is_array($overview['migrations'] ?? null) ? $overview['migrations'] : [];
$overviewData = is_array($overview['data'] ?? null) ? $overview['data'] : [];
$requiredColumns = is_array($overviewSchema['required_columns'] ?? null) ? $overviewSchema['required_columns'] : [];
$presentColumns = is_array($overviewSchema['present_columns'] ?? null) ? $overviewSchema['present_columns'] : [];
$missingColumns = is_array($overviewSchema['missing_columns'] ?? null) ? $overviewSchema['missing_columns'] : [];
$missingSchemaTables = is_array($overviewSchema['missing_tables'] ?? null) ? $overviewSchema['missing_tables'] : [];
$pendingMigrations = is_array($overviewMigrations['pending'] ?? null) ? $overviewMigrations['pending'] : [];
$diagnosticsAvailable = !empty($overview['available']);
$canApplyMigrations = $diagnosticsAvailable && $missingTables === []
    && array_diff($pendingMigrations, VpnV2SchemaUpgradeService::ADDITIVE_MIGRATIONS) === []
    && ($pendingMigrations !== [] || array_intersect($missingSchemaTables, ['vpn_v2_balancer_groups', 'vpn_v2_balancer_group_plans', 'vpn_v2_routing_profiles'])
        || array_intersect($missingColumns, ['vpn_v2_external_sources.preset_id', 'vpn_v2_external_sources.diagnostics_json',
            'vpn_v2_external_sources.balancer_group_id', 'vpn_v2_external_sources.sync_retry_at',
            'vpn_v2_external_sources.sync_failures', 'vpn_v2_external_sources.previous_configuration']))
    && Permissions::allows(Permissions::MANAGE_SETTINGS);
$isReady = !empty($migrationStatus['is_ready']) && !empty($overview['is_ready']);
$t = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key));
$actions = '<a class="btn btn-outline-secondary d-inline-flex align-items-center gap-2" href="'
    . htmlSC(base_href('/admin/plugins/vpn-manager-v2/sync-logs')) . '"><i class="ci-list" aria-hidden="true"></i>'
    . $t('tab_sync_logs') . '</a>';
$actions .= '<a class="btn btn-primary d-inline-flex align-items-center gap-2" href="'
    . htmlSC(base_href('/admin/plugins/vpn-manager-v2/subscriptions/create')) . '"><i class="ci-plus" aria-hidden="true"></i>'
    . $t('add_subscription') . '</a>';
?>

<?= view()->renderPartial('admin/shell_open', [
    'title' => $title ?? FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_title'),
    'actions' => $actions,
]) ?>

<?php require __DIR__ . '/partials/tabs.php'; ?>

<?php if (!$isReady): ?>
    <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3" role="alert">
        <span><strong><?= $t('overview_attention') ?></strong> · <?= $t('schema_incomplete') ?></span>
        <a class="alert-link" href="#vpnV2Technical"><?= $t('overview_technical_title') ?></a>
    </div>
<?php endif; ?>

<section class="alert alert-warning mb-3" data-vpn-v2-metrics-attention hidden aria-labelledby="vpnV2AttentionTitle">
    <h2 class="h6 mb-1" id="vpnV2AttentionTitle"><?= $t('overview_attention') ?></h2>
    <ul class="list-unstyled mb-0">
        <?php foreach ($servers as $server): ?>
            <?php $serverId = (int)$server['id']; ?>
            <li id="vpnV2PanelIssue<?= $serverId ?>" class="py-1" hidden>
                <strong><?= htmlSC((string)$server['name']) ?></strong>
                <span class="small" data-vpn-v2-panel-issue-message></span>
                <a class="alert-link ms-1" href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/servers/' . $serverId . '/recovery')) ?>"><?= $t('recovery_action') ?></a>
            </li>
        <?php endforeach; ?>
    </ul>
</section>

<?php require __DIR__ . '/partials/infrastructure-dashboard.php'; ?>

<?php require __DIR__ . '/partials/server-metrics.php'; ?>

<details id="vpnV2Technical" class="fb-card p-3" <?= !$isReady ? 'open' : '' ?>>
    <summary class="fb-vpn-metrics-summary d-flex align-items-center gap-2">
        <i class="ci-chevron-down" aria-hidden="true"></i>
        <span class="flex-grow-1"><span class="h5 d-block mb-1"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_technical_title')) ?></span><span class="small text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_technical_help')) ?></span></span>
        <span class="badge rounded-pill <?= $isReady ? 'text-bg-success' : 'text-bg-warning' ?>"><?= htmlSC(FireballPluginVpnManagerV2::t($isReady ? 'vpn_manager_v2_overview_ready' : 'vpn_manager_v2_overview_attention')) ?></span>
    </summary>

    <div class="pt-3">
        <div class="row g-3 mb-4">
            <div class="col-6 col-xl-3"><div class="bg-body-tertiary rounded-4 p-3 h-100"><div class="small text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_version')) ?></div><div class="h4 mb-0 mt-2"><?= htmlSC((string)($overview['version'] ?? '—')) ?></div></div></div>
            <div class="col-6 col-xl-3"><div class="bg-body-tertiary rounded-4 p-3 h-100"><div class="small text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_migrations')) ?></div><div class="h4 mb-0 mt-2"><?= (int)($overviewMigrations['applied_count'] ?? 0) ?> / <?= (int)($overviewMigrations['files_count'] ?? 0) ?></div></div></div>
            <div class="col-6 col-xl-3"><div class="bg-body-tertiary rounded-4 p-3 h-100"><div class="small text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_required_columns')) ?></div><div class="h4 mb-0 mt-2"><?= count($presentColumns) ?> / <?= count($requiredColumns) ?></div></div></div>
            <div class="col-6 col-xl-3"><div class="bg-body-tertiary rounded-4 p-3 h-100"><div class="small text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_jobs')) ?></div><div class="h4 mb-0 mt-2"><?= (int)($overview['jobs_count'] ?? 0) ?></div><div class="small text-body-secondary mt-1"><?= htmlSC(ProvisioningStatus::label((string)($overview['plugin_status'] ?? ''))) ?></div></div></div>
        </div>

        <?php if (!$diagnosticsAvailable || $pendingMigrations !== [] || $missingColumns !== [] || $missingSchemaTables !== [] || $missingTables !== []): ?>
            <div class="alert alert-warning rounded-4">
                <div class="fw-semibold"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_diagnostics_warning')) ?></div>
                <?php if ($pendingMigrations !== []): ?><div class="small mt-2"><strong><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_pending')) ?>:</strong> <?= htmlSC(implode(', ', $pendingMigrations)) ?></div><?php endif; ?>
                <?php if ($missingColumns !== []): ?><div class="small mt-1"><strong><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_missing_columns')) ?>:</strong> <?= htmlSC(implode(', ', $missingColumns)) ?></div><?php endif; ?>
                <?php if ($missingSchemaTables !== [] || $missingTables !== []): ?><div class="small mt-1"><strong><?= $t('missing_tables') ?>:</strong> <?= htmlSC(implode(', ', array_unique([...$missingTables, ...$missingSchemaTables]))) ?></div><?php endif; ?>
                <?php if ($canApplyMigrations): ?>
                    <form class="mt-3" method="post" action="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/schema/apply')) ?>">
                        <?= get_csrf_field() ?>
                        <button class="btn btn-warning" type="submit"><?= $t('overview_migration_apply') ?></button>
                        <p class="form-text mb-0"><?= $t('overview_migration_help') ?></p>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="row g-3 mb-4">
            <div class="col-12 col-lg-6">
                <h3 class="h6 mb-3"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_tables_title')) ?></h3>
                <?= view()->renderPartial('admin/partials/table', [
                    'columns' => [['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_table')], ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_status')]],
                    'rows' => array_map(static function (string $table) use ($presentTables): array {
                        $present = in_array($table, $presentTables, true);
                        return ['cells' => [['value' => $table], ['html' => '<span class="badge rounded-pill ' . ($present ? 'text-bg-success' : 'text-bg-warning') . '">' . htmlSC(FireballPluginVpnManagerV2::t($present ? 'vpn_manager_v2_status_present' : 'vpn_manager_v2_status_missing')) . '</span>']]];
                    }, $expectedTables),
                    'empty_text' => FireballPluginVpnManagerV2::t('vpn_manager_v2_tables_empty'),
                ]) ?>
            </div>
            <div class="col-12 col-lg-6">
                <h3 class="h6 mb-3"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_migrations_title')) ?></h3>
                <?= view()->renderPartial('admin/partials/table', [
                    'columns' => [['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_migration')], ['label' => FireballPluginVpnManagerV2::t('vpn_manager_v2_col_executed_at')]],
                    'rows' => array_map(static fn(array $migration): array => ['cells' => [['value' => (string)($migration['migration'] ?? '')], ['value' => (string)($migration['executed_at'] ?? '')]]], $migrations),
                    'empty_text' => FireballPluginVpnManagerV2::t('vpn_manager_v2_migrations_empty'),
                ]) ?>
            </div>
        </div>

        <div class="small text-body-secondary">
            <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_installed_version')) ?>: <?= htmlSC((string)($overview['installed_version'] ?? '—')) ?> ·
            <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_last_migration')) ?>: <?= htmlSC((string)($overviewMigrations['last_executed_at'] ?? FireballPluginVpnManagerV2::t('vpn_manager_v2_never'))) ?> ·
            <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_permissions_title')) ?>: <?= count($permissions) ?>
        </div>
    </div>
</details>

<?php require __DIR__ . '/partials/tabs-close.php'; ?>
<?= view()->renderPartial('admin/shell_close') ?>
