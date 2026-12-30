<?php
$t = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key));
?>
<section class="mb-3" aria-labelledby="vpnV2ServerLoadTitle"
         data-vpn-v2-server-metrics
         data-mode="<?= htmlSC($statistics['statistics_mode'] ?? 'background') ?>"
         data-stale-label="<?= $t('statistics_stale') ?>"
         data-loading-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_loading_metrics')) ?>"
         data-error-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_metrics_unavailable')) ?>"
         data-disabled-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_server_disabled_metrics')) ?>"
         data-online-label="<?= $t('overview_panel_available') ?>"
         data-offline-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_status_offline')) ?>"
         data-unchecked-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_status_unchecked')) ?>"
         data-error-status-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_status_error')) ?>"
         data-disabled-status-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_status_disabled')) ?>"
         data-days-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_days_short')) ?>"
         data-hours-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_hours_short')) ?>"
         data-minutes-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_minutes_short')) ?>"
         data-cores-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_cores')) ?>">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
        <div>
            <h2 class="h5 mb-1" id="vpnV2ServerLoadTitle"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_servers_load_title')) ?></h2>
        </div>
        <?php if ($servers !== []): ?>
            <button class="btn btn-sm btn-outline-secondary d-inline-flex align-items-center gap-1" type="button" data-vpn-v2-refresh-metrics>
                <i class="ci-refresh-cw" aria-hidden="true"></i><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_refresh_metrics')) ?>
            </button>
        <?php endif; ?>
    </div>

    <?php if ($servers === []): ?>
        <div class="text-center text-body-secondary py-4">
            <i class="ci-server fs-3 d-block mb-2" aria-hidden="true"></i>
            <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_no_servers')) ?>
        </div>
    <?php else: ?>
        <div class="fb-card px-3">
            <?php foreach (array_values($servers) as $index => $server): ?>
                <?php
                $serverId = (int)($server['id'] ?? 0);
                $enabled = !empty($server['is_enabled']);
                // A saved status is not evidence that the current metrics request succeeded.
                $serverStatus = $enabled ? 'unchecked' : 'disabled';
                $badgeClass = $enabled ? 'text-bg-light border text-body-secondary' : 'text-bg-secondary';
                ?>
                <details class="<?= $index > 0 ? 'border-top' : '' ?>"
                         data-vpn-v2-server-metric-card
                         data-enabled="<?= $enabled ? '1' : '0' ?>"
                         data-issue-id="vpnV2PanelIssue<?= $serverId ?>"
                         data-url="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/servers/' . $serverId . '/metrics')) ?>">
                    <summary class="fb-vpn-metrics-summary fb-vpn-server-summary d-flex align-items-center gap-2">
                        <span class="flex-grow-1 min-w-0">
                            <span class="d-flex align-items-center gap-2">
                                <strong class="text-truncate" title="<?= htmlSC((string)$server['name']) ?>"><?= htmlSC((string)$server['name']) ?></strong>
                                <span class="fb-vpn-server-status d-flex flex-wrap flex-shrink-0 gap-1">
                                    <span class="badge rounded-pill <?= $badgeClass ?>" data-vpn-v2-server-status aria-live="polite"><?= $t('status_' . $serverStatus) ?></span>
                                    <?php if ($enabled && !empty($server['maintenance_mode'])): ?>
                                        <span class="badge rounded-pill text-bg-warning"><?= $t('subscription_notice_maintenance') ?></span>
                                    <?php endif; ?>
                                </span>
                            </span>
                            <span class="d-flex flex-wrap column-gap-3 row-gap-1 small text-body-secondary mt-1">
                                <span class="text-nowrap"><?= $t('overview_cpu') ?> <strong class="text-body-emphasis" data-vpn-v2-metric="cpu-value">—</strong></span>
                                <span class="text-nowrap"><?= $t('overview_memory') ?> <strong class="text-body-emphasis" data-vpn-v2-metric="memory-value">—</strong></span>
                            </span>
                        </span>
                        <i class="ci-chevron-down fb-vpn-server-chevron flex-shrink-0 text-body-secondary" aria-hidden="true"></i>
                    </summary>
                    <div class="pb-3 pt-1">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                            <span class="small text-body-secondary" data-vpn-v2-metric-state aria-live="polite"><?= $t($enabled ? 'overview_loading_metrics' : 'overview_server_disabled_metrics') ?></span>
                            <a class="btn btn-sm btn-outline-secondary" href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/servers/edit/' . $serverId)) ?>">
                                <?= $t('action_edit') ?>
                            </a>
                        </div>

                        <div class="row g-3">
                            <?php foreach (['cpu' => 'vpn_manager_v2_overview_cpu', 'memory' => 'vpn_manager_v2_overview_memory', 'swap' => 'vpn_manager_v2_overview_swap', 'disk' => 'vpn_manager_v2_overview_disk'] as $metricKey => $labelKey): ?>
                                <div class="col-6">
                                    <div class="d-flex justify-content-between gap-2 small mb-1">
                                        <span class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t($labelKey)) ?></span>
                                        <span class="fw-medium" data-vpn-v2-metric="<?= htmlSC($metricKey) ?>-value">—</span>
                                    </div>
                                    <div class="progress" style="height:.4rem" role="progressbar" aria-valuemin="0" aria-valuemax="100">
                                        <div class="progress-bar" data-vpn-v2-metric="<?= htmlSC($metricKey) ?>-bar" style="width:0"></div>
                                    </div>
                                    <div class="text-body-secondary mt-1" style="font-size:.72rem" data-vpn-v2-metric="<?= htmlSC($metricKey) ?>-details">—</div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="border-top mt-3 pt-3 row g-2 small">
                            <div class="col-6"><span class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_uptime')) ?>:</span> <span data-vpn-v2-metric="uptime">—</span></div>
                            <div class="col-6"><span class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_load_average')) ?>:</span> <span data-vpn-v2-metric="load">—</span></div>
                            <div class="col-6"><span class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_network')) ?>:</span> <span data-vpn-v2-metric="network">—</span></div>
                            <div class="col-6"><span class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_tcp_udp')) ?>:</span> <span data-vpn-v2-metric="connections">—</span></div>
                            <div class="col-12"><span class="text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_overview_xray')) ?>:</span> <span data-vpn-v2-metric="xray">—</span></div>
                        </div>
                    </div>
                </details>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
