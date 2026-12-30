<?php

use Fireball\VpnManagerV2\Support\ServerHealthPreferences;

$healthPanelT = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_health_' . $key));
$monitoringServers ??= [];
?>
<?php if (!empty($healthReady) && $monitoringServers !== []): ?>
    <section class="fb-card rounded-5 p-3 p-md-4 mb-3" aria-labelledby="vpnHealthPreferences">
        <h2 class="h6 mb-2" id="vpnHealthPreferences"><?= $healthPanelT('preferences') ?></h2>
        <p class="form-text mt-0"><?= $healthPanelT('preferences_help') ?></p>
        <div class="vstack gap-2">
            <?php foreach ($monitoringServers as $server):
                $id = (int)$server['id'];
                $preferences = $monitoringPreferences[$id] ?? [];
                $mode = $preferences['mode'] ?? 'inherit';
                $warp = $preferences['warp'] ?? 'inherit';
                $url = '/admin/plugins/vpn-manager-v2/monitoring/' . $id;
                ?>
                <details class="border rounded-3 p-3" id="vpn-monitor-<?= $id ?>">
                    <summary class="fw-semibold text-break">
                        <?= htmlSC($server['name']) ?> · <span class="small text-body-secondary"><?= $healthPanelT('mode_' . $mode) ?></span>
                    </summary>
                    <form class="mt-3" action="<?= htmlSC(base_href($url . '/save')) ?>" method="post">
                        <?= get_csrf_field() ?>
                        <div class="row g-3">
                            <label class="col-12 col-md-6">
                                <span class="form-label"><?= $healthPanelT('mode') ?></span>
                                <select class="form-select" name="mode">
                                    <?php foreach (ServerHealthPreferences::MODES as $choice): ?>
                                        <?php if ($choice === 'agent' && ($server['auth_type'] ?? '') !== 'xray') continue; ?>
                                        <option value="<?= $choice ?>" <?= $mode === $choice ? 'selected' : '' ?>><?= $healthPanelT('mode_' . $choice) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="col-12 col-md-6">
                                <span class="form-label"><?= $healthPanelT('interval') ?></span>
                                <input name="minutes" type="number" min="1" max="1440" class="form-control"
                                       value="<?= ($preferences['minutes'] ?? 0) ?: '' ?>" placeholder="<?= (int)($settings['server_check_interval_minutes'] ?? 10) ?>">
                            </label>
                            <label class="col-12 col-md-6">
                                <span class="form-label">Cloudflare WARP</span>
                                <select class="form-select" name="warp">
                                    <?php foreach (ServerHealthPreferences::WARP as $choice): ?>
                                        <option value="<?= $choice ?>" <?= $warp === $choice ? 'selected' : '' ?>><?= $choice === 'inherit' || $choice === 'off'
                                                ? $healthPanelT('mode_' . $choice)
                                                : htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_warp_mode_' . $choice)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="col-12 col-md-6">
                                <span class="form-label"><?= $healthPanelT('socks_port') ?></span>
                                <input name="socks_port" type="number" min="1024" max="65535" class="form-control"
                                       value="<?= ($preferences['socks_port'] ?? 0) ?: '' ?>" placeholder="10880">
                            </label>
                            <div class="col-12">
                                <label class="form-check">
                                    <input type="checkbox" class="form-check-input" name="tcp" value="1" <?= ($preferences['tcp'] ?? true) ? 'checked' : '' ?>>
                                    <span class="form-check-label"><?= $healthPanelT('tcp') ?></span>
                                </label>
                            </div>
                        </div>
                        <button class="btn btn-sm btn-primary mt-2" type="submit"><?= $healthPanelT('save') ?></button>
                    </form>
                    <?php if ($mode !== 'off' && !empty($server['is_enabled']) && empty($server['maintenance_mode'])): ?>
                        <form class="mt-2" action="<?= htmlSC(base_href($url . '/check')) ?>" method="post">
                            <?= get_csrf_field() ?>
                            <button class="btn btn-sm btn-outline-secondary" type="submit"><?= $healthPanelT('check') ?></button>
                        </form>
                    <?php endif; ?>
                </details>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
