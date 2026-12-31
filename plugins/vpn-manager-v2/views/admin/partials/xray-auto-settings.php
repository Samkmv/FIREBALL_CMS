<?php
$xray = $settings['xray_auto'] ?? \Fireball\VpnManagerV2\Support\XrayAutoSettings::defaults();
$xrayT = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_xray_' . $key));
?>
<style>
    .vpn-xray-switch-card {
        min-height: 3.5rem;
    }

    .vpn-xray-switch-card .form-check-input {
        float: none;
        margin: .125rem 0 0;
    }
</style>
<details class="fb-card fb-vpn-settings-panel" aria-labelledby="vpnXrayTitle">
    <summary><i class="ci-sliders text-body-secondary" aria-hidden="true"></i>
        <span class="fw-semibold" id="vpnXrayTitle"><?= $xrayT('settings') ?></span><i class="ci-chevron-down" aria-hidden="true"></i></summary>
    <div class="fb-vpn-settings-panel-body">
    <p class="text-body-secondary"><?= $xrayT('settings_help') ?></p>
    <div class="row g-3">
        <?php foreach (['enabled', 'export', 'visible', 'include_external', 'manual_servers', 'import_profiles',
            'groups_enabled', 'extended_transports', 'multiprotocol', 'flat_vless'] as $key): ?>
            <div class="col-12 col-lg-6">
                <div class="vpn-xray-switch-card border rounded-4 p-3 d-flex align-items-start justify-content-between gap-3">
                    <div class="flex-grow-1">
                        <label class="form-check-label fw-semibold d-block" for="vpnXray-<?= $key ?>"><?= $xrayT($key) ?></label>
                        <?php if (in_array($key, ['manual_servers', 'multiprotocol'], true)): ?><div class="form-text mt-1"><?= $xrayT($key . '_help') ?></div><?php endif; ?>
                    </div>
                    <div class="form-check form-switch flex-shrink-0 p-0 m-0">
                        <input type="hidden" name="xray_auto[<?= $key ?>]" value="0">
                        <input class="form-check-input" type="checkbox" id="vpnXray-<?= $key ?>"
                               name="xray_auto[<?= $key ?>]" value="1" <?= !empty($xray[$key]) ? 'checked' : '' ?>>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
        <div class="col-md-4">
            <label for="vpnXrayGroupSourceInterval" class="form-label"><?= $xrayT('group_source_interval') ?></label>
            <input id="vpnXrayGroupSourceInterval" name="xray_auto[group_source_interval]" class="form-control"
                   type="number" min="60" max="86400" value="<?= (int)($xray['group_source_interval'] ?? 300) ?>">
        </div>
        <div class="col-12">
            <label for="vpnXrayRouting" class="form-label"><?= $xrayT('routing') ?></label>
            <select id="vpnXrayRouting" name="xray_auto[routing]" class="form-select">
                <option value="none" <?= ($xray['routing'] ?? 'none') === 'none' ? 'selected' : '' ?>><?= $xrayT('routing_none') ?></option>
                <option value="roscomvpn" <?= ($xray['routing'] ?? '') === 'roscomvpn' ? 'selected' : '' ?>>RoscomVPN</option>
            </select>
            <div class="form-text"><?= $xrayT('routing_help') ?></div>
        </div>
        <div class="col-md-6">
            <label for="vpn-routing-profile" class="form-label"><?= $xrayT('route_profile') ?></label>
            <select id="vpn-routing-profile" class="form-select" name="xray_auto[routing_profile_id]">
                <option value="0"><?= $xrayT('routing_none') ?></option>
                <?php foreach (($routingProfiles ?? []) as $routingProfile): ?>
                    <option value="<?= (int)$routingProfile['id'] ?>" <?= (int)($xray['routing_profile_id'] ?? 0) === (int)$routingProfile['id'] ? 'selected' : '' ?>>
                        <?= htmlSC($routingProfile['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <a class="form-text d-inline-block" href="<?= htmlSC(base_href('/admin/plugins/vpn-manager-v2/routing')) ?>"><?= $xrayT('route_profile') ?></a>
        </div>
        <div class="col-12 col-md-6">
            <label for="vpnXrayStrategy" class="form-label"><?= $xrayT('strategy') ?></label>
            <select id="vpnXrayStrategy" name="xray_auto[strategy]" class="form-select">
                <option value="leastPing" <?= $xray['strategy'] === 'leastPing' ? 'selected' : '' ?>>leastPing</option>
                <option value="leastLoad" <?= $xray['strategy'] === 'leastLoad' ? 'selected' : '' ?>>leastLoad</option>
            </select>
        </div>
        <div class="col-12 col-md-6">
            <label for="vpnXrayFallback" class="form-label"><?= $xrayT('fallback') ?></label>
            <select id="vpnXrayFallback" name="xray_auto[fallback]" class="form-select">
                <option value="block" <?= $xray['fallback'] === 'block' ? 'selected' : '' ?>><?= $xrayT('block') ?></option>
                <option value="first" <?= $xray['fallback'] === 'first' ? 'selected' : '' ?>><?= $xrayT('first') ?></option>
            </select>
        </div>
        <?php foreach (['interval' => [10, 300], 'timeout' => [1, 15]] as $key => [$min, $max]): ?>
            <div class="col-12 col-md-6">
                <label for="vpnXray-<?= $key ?>" class="form-label"><?= $xrayT($key) ?></label>
                <input id="vpnXray-<?= $key ?>" name="xray_auto[<?= $key ?>]" class="form-control" type="number"
                       min="<?= $min ?>" max="<?= $max ?>" value="<?= (int)$xray[$key] ?>" required>
                <?php if ($key === 'timeout'): ?><div class="form-text"><?= $xrayT('timeout_help') ?></div><?php endif; ?>
            </div>
        <?php endforeach; ?>
        <div class="col-12">
            <label for="vpnXrayProbe" class="form-label"><?= $xrayT('probe_url') ?></label>
            <input id="vpnXrayProbe" name="xray_auto[probe_url]" class="form-control" type="url" maxlength="512"
                   value="<?= htmlSC($xray['probe_url']) ?>" required>
        </div>
        <fieldset class="col-12">
            <legend class="form-label fs-6"><?= $xrayT('servers') ?></legend>
            <p class="form-text mt-0"><?= $xrayT('servers_help') ?></p>
            <div class="d-flex flex-wrap gap-3">
                <?php
                $xrayOptions = array_column($xrayServers ?? [], 'name', 'id');
                foreach ($xray['servers'] as $serverId) { $xrayOptions[$serverId] ??= '#' . $serverId; }
                ?>
                <?php foreach ($xrayOptions as $serverId => $serverName): ?>
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" name="xray_auto[servers][]" value="<?= (int)$serverId ?>"
                            <?= in_array((int)$serverId, $xray['servers'], true) ? 'checked' : '' ?>>
                        <span class="form-check-label"><?= htmlSC((string)$serverName) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
    </div>
    </div>
</details>
