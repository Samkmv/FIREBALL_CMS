<?php
$healthT = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_smart_' . $key));
$warpT = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_warp_' . $key));
?>
<?php if (empty($healthSettingsOnly)): ?>
<section class="border rounded-5 p-3 p-md-4 mb-4" id="server-health">
    <h3 class="h6 mb-3"><?= $healthT('health_title') ?></h3>
<?php endif; ?>
    <?php if (!empty($healthReadOnly)): ?>
        <a class="btn btn-sm btn-outline-secondary" href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/settings#server-health')) ?>">
            <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_tab_settings')) ?>
        </a>
        <?php if (empty($settings['smart_connect_health_enabled'])): ?>
            <p class="form-text"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_control_health_off')) ?></p>
        <?php endif; ?>
    <?php else: ?>
        <?= $switch('smart_connect_health_enabled', FireballPluginVpnManagerV2::t('vpn_manager_v2_smart_health_enabled'), FireballPluginVpnManagerV2::t('vpn_manager_v2_smart_health_help')) ?>
        <div class="mt-3 col-12 col-md-6">
            <label class="form-label" for="vpnV2CheckInterval"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_check_interval')) ?></label>
            <input class="form-control" id="vpnV2CheckInterval" type="number" name="server_check_interval_minutes" min="1" max="1440"
                   value="<?= (int)($settings['server_check_interval_minutes'] ?? 10) ?>">
        </div>
    <?php endif; ?>
    <p class="small text-body-secondary mt-3 mb-0"><?= $healthT('health_scope') ?></p>
    <p class="small text-body-secondary mt-2 mb-0"><?= $warpT('setup') ?></p>
    <?php if (!empty($healthSettingsOnly)): ?>
        <a class="btn btn-sm btn-outline-secondary mt-3" href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/monitoring')) ?>">
            <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_control_monitoring')) ?>
        </a>
    <?php elseif (isset($healthReady) && !$healthReady): ?>
        <div class="alert alert-warning rounded-4 mt-3 mb-0"><?= $healthT('migration_required') ?></div>
    <?php elseif (!empty($serverHealth)): ?>
        <div class="row g-3 mt-1">
            <?php foreach ($serverHealth as $healthRow):
                $snapshot = json_decode((string)($healthRow['snapshot_json'] ?? ''), true);
                $snapshot = is_array($snapshot) ? $snapshot : [];
            ?>
                <div class="col-12 col-lg-6">
                    <div class="border rounded-4 p-3 h-100">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <span class="fw-semibold text-break"><?= htmlSC($healthRow['server_name']) ?></span>
                            <span class="badge text-bg-<?= $healthRow['state'] === 'healthy' ? 'success' : 'warning' ?>"><?= $healthT('health_' . $healthRow['state']) ?></span>
                        </div>
                        <div class="small text-body-secondary mt-2">
                            <?= $healthT('panel') ?>: <?= ($snapshot['panel'] ?? '') === 'not_applicable' ? '—' : (($snapshot['panel'] ?? '') === 'online' ? $healthT('online') : $healthT('unavailable')) ?> ·
                            Xray: <?= htmlSC((string)($snapshot['xray'] ?? 'unknown')) ?>
                            <?php if (is_numeric($snapshot['load']['cpu']['percent'] ?? null)): ?>
                                · CPU: <?= (float)$snapshot['load']['cpu']['percent'] ?>%
                            <?php endif; ?>
                        </div>
                        <?php if (isset($snapshot['admin_channel'])): ?>
                            <div class="small text-body-secondary mt-1">
                                <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_health_admin_channel')) ?>
                                · <?= $snapshot['admin_transport'] === 'agent' ? 'FIREBALL Agent' : '3X-UI' ?>
                                · <?= $snapshot['admin_channel'] === 'online' ? $healthT('online') : $healthT('unavailable') ?>
                            </div>
                        <?php endif; ?>
                        <?php foreach ((array)($snapshot['ports'] ?? []) as $port): ?>
                            <div class="small text-body-secondary text-break mt-1">
                                <?= $healthT('port') ?> <?= (int)($port['port'] ?? 0) ?> · <?= htmlSC((string)($port['transport'] ?? '')) ?> ·
                                TCP: <?= $healthT('tcp_' . (in_array($port['tcp'] ?? '', ['open', 'closed'], true) ? $port['tcp'] : 'unknown')) ?>
                                <?php if (isset($port['latency_ms'])): ?> · <?= (int)$port['latency_ms'] ?> ms<?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        <dl class="small mb-0 mt-2">
                            <dt><?= $healthT('last_check') ?></dt><dd><?= htmlSC((string)$healthRow['last_check_at']) ?></dd>
                            <dt><?= $healthT('last_success') ?></dt><dd><?= htmlSC((string)($healthRow['last_success_at'] ?? '—')) ?></dd>
                            <dt><?= $healthT('failures') ?></dt><dd class="mb-0"><?= (int)$healthRow['consecutive_failures'] ?></dd>
                        </dl>
                        <?php $tunnelState = $snapshot['tunnel']['state'] ?? 'unverified'; ?>
                        <div class="small mt-2">
                            <?= $healthT('tunnel_' . (in_array($tunnelState, ['verified', 'failed'], true) ? $tunnelState : 'unverified')) ?>
                            <?php if (isset($snapshot['tunnel']['latency_ms'])): ?>
                                · <?= (int)$snapshot['tunnel']['latency_ms'] ?> ms
                            <?php endif; ?>
                        </div>
                        <?php $warp = $snapshot['warp'] ?? []; ?>
                        <?php if (in_array($warp['state'] ?? '', ['verified', 'failed'], true)): ?>
                            <div class="border rounded-3 p-2 small mt-3">
                                <strong>Cloudflare WARP</strong> · <?= $warpT($warp['state']) ?>
                                <?php if (in_array($warp['mode'] ?? '', ['system', 'wireguard', 'other'], true)): ?>
                                    · <?= $warpT('mode_' . $warp['mode']) ?>
                                <?php endif; ?>
                                <?php if (isset($warp['latency_ms'])): ?> · <?= (int)$warp['latency_ms'] ?> ms<?php endif; ?>
                                <?php if (in_array($warp['error'] ?? '', ['configuration', 'request', 'exit'], true)): ?>
                                    <div><?= $warpT('error_' . $warp['error']) ?></div>
                                <?php endif; ?>
                                <div class="text-body-secondary"><?= $healthT('last_success') ?> · <?= htmlSC($warp['last_success_at'] ?? '—') ?></div>
                                <div class="text-body-secondary"><?= $healthT('failures') ?> · <?= (int)($warp['failures'] ?? 0) ?></div>
                                <div class="text-body-secondary"><?= $warpT('scope') ?></div>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($healthRow['history'])): ?>
                            <details class="small mt-2">
                                <summary><?= $healthT('history') ?></summary>
                                <p><?= htmlSC(sprintf(FireballPluginVpnManagerV2::t('vpn_manager_v2_smart_health_totals'),
                                    (int)$healthRow['checks']['healthy'], (int)$healthRow['checks']['failed'],
                                    (int)$healthRow['checks']['tunnel_verified'], (int)$healthRow['checks']['tunnel_failed'])) ?></p>
                                <div class="d-flex flex-wrap gap-1 my-2" aria-label="<?= $healthT('history') ?>">
                                    <?php foreach (array_reverse($healthRow['history']) as $entry): ?>
                                        <span class="badge rounded-1 <?= $entry['state'] === 'healthy' ? 'text-bg-success' : 'text-bg-warning' ?>"
                                              title="<?= htmlSC($entry['checked_at']) ?> · <?= $healthT('health_' . $entry['state']) ?>">·</span>
                                    <?php endforeach; ?>
                                </div>
                                <ul class="mb-0">
                                    <?php foreach (array_slice($healthRow['history'], 0, 10) as $entry): ?>
                                        <li><?= htmlSC($entry['checked_at']) ?> · <?= $healthT('health_' . $entry['state']) ?>
                                            · <?= $healthT('tunnel_' . $entry['tunnel']) ?>
                                            <?php if (in_array($entry['warp'] ?? '', ['verified', 'failed'], true)): ?>
                                                · WARP: <?= $warpT($entry['warp']) ?>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </details>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="small text-body-secondary mt-3"><?= $healthT('health_empty') ?></div>
    <?php endif; ?>
<?php if (empty($healthSettingsOnly)): ?></section><?php endif; ?>
