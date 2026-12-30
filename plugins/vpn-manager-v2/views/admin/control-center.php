<?php

use Fireball\VpnManagerV2\Support\ProvisioningStatus;

$t = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key));
$base = '/admin/plugins/vpn-manager-v2';
?>
<?= view()->renderPartial('admin/shell_open', ['title' => $title]) ?>
<?php require __DIR__ . '/partials/tabs.php'; ?>
<?php if ($section === 'external-sources'): ?>
    <?php require __DIR__ . '/partials/source-inventory.php'; ?>
<?php elseif ($section === 'monitoring'): ?>
    <?php require __DIR__ . '/partials/server-health-controls.php'; ?>
    <?php $healthReadOnly = true; require __DIR__ . '/partials/server-health-settings.php'; ?>
<?php else: ?>
    <?php if ($section === 'recovery'): ?>
        <div class="mb-3">
            <a class="btn btn-outline-secondary btn-sm" href="<?= htmlSC(base_href($base . '/discrepancies')) ?>"><?= $t('discrepancies_title') ?></a>
        </div>
    <?php endif; ?>
    <div class="fb-vpn-control-card-grid">
        <?php foreach ($servers as $server):
            $serverBase = $base . '/servers/' . (int)$server['id'];
            $path = match ($section) {
                'native-xray' => $serverBase . '/xray',
                'backups' => $serverBase . '/recovery?section=backups#vpn-panel-backups',
                default => $serverBase . '/recovery',
            };
            ?>
            <a class="fb-card fb-vpn-control-target" href="<?= htmlSC(base_href($path)) ?>">
                <i class="ci-server fb-vpn-control-target-icon" aria-hidden="true"></i>
                <span class="min-w-0 text-break">
                    <strong class="d-block"><?= htmlSC($server['name']) ?></strong>
                    <span class="text-body-secondary small"><?= htmlSC(ProvisioningStatus::label(empty($server['is_enabled']) ? 'disabled' : $server['status'])) ?></span>
                </span>
                <i class="ci-chevron-right text-body-secondary" aria-hidden="true"></i>
            </a>
        <?php endforeach; ?>
    </div>
    <?php if ($servers === []): ?>
        <p class="fb-card p-3 text-body-secondary mb-0"><?= $t('overview_no_servers') ?></p>
    <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/partials/tabs-close.php'; ?>
<?= view()->renderPartial('admin/shell_close') ?>
