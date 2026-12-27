<?php
$xrayAccess = $smartConnectSettings['xray_auto'] ?? [];
if (empty($xrayAccess['enabled']) || empty($xrayAccess['export'])
    || (empty($xrayAdmin) && empty($xrayAccess['visible']))
    || strtolower((string)parse_url((string)$subscriptionUrl, PHP_URL_SCHEME)) !== 'https') {
    return;
}
$xrayLink = $subscriptionUrl . '?format=xray';
$xrayText = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_xray_' . $key));
?>
<div class="border rounded-4 p-3 mb-3" data-vpn-v2-access>
    <div class="fw-semibold"><?= $xrayText('name') ?></div>
    <p class="small text-body-secondary mb-2"><?= $xrayText('access_help') ?></p>
    <?php if (($xrayAccess['routing'] ?? 'none') === 'roscomvpn'): ?>
        <div class="small mb-2"><span class="badge rounded-pill text-bg-info">RoscomVPN</span>
            <span class="text-body-secondary"><?= $xrayText('routing_active') ?></span></div>
    <?php endif; ?>
    <?php if (!empty($xrayAdmin) && is_array($xrayDiagnostics ?? null)): ?>
        <p class="small text-body-secondary mb-2">
            <?= !empty($xrayDiagnostics['error']) ? $xrayText('diagnostic_error') : htmlSC(sprintf(
                FireballPluginVpnManagerV2::t('vpn_manager_v2_xray_diagnostic'),
                $xrayDiagnostics['count'], $xrayDiagnostics['skipped']
            )) ?>
        </p>
        <?php if (!empty($xrayAccess['manual_servers']) && empty($xrayDiagnostics['error'])): ?>
            <p class="small text-body-secondary mb-2"><?= htmlSC(sprintf(
                FireballPluginVpnManagerV2::t('vpn_manager_v2_xray_manual_diagnostic'),
                (int)($xrayDiagnostics['manual_count'] ?? 0), (int)($xrayDiagnostics['manual_skipped'] ?? 0)
            )) ?></p>
        <?php endif; ?>
        <?php if (!empty($xrayDiagnostics['preview'])): ?>
            <details class="mb-2">
                <summary><?= $xrayText('preview') ?></summary>
                <pre class="small overflow-auto mb-0" style="max-height: 28rem"><?= htmlSC(json_encode(
                    $xrayDiagnostics['preview'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                )) ?></pre>
            </details>
        <?php endif; ?>
    <?php endif; ?>
    <button class="btn btn-outline-secondary rounded-pill d-inline-flex align-items-center gap-2" type="button"
            data-vpn-v2-copy-value="<?= htmlSC($xrayLink) ?>"
            data-vpn-v2-copy-done="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_profile_link_copied')) ?>"
            data-vpn-v2-copy-failed="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_profile_link_copy_failed')) ?>">
        <i class="ci-copy flex-shrink-0" aria-hidden="true"></i>
        <span data-vpn-v2-copy-label><?= $xrayText('copy') ?></span>
    </button>
    <div class="small text-body-secondary mt-2" data-vpn-v2-copy-status aria-live="polite"></div>
    <div class="d-none mt-2" data-vpn-v2-manual-copy>
        <input class="form-control font-monospace" aria-label="<?= $xrayText('copy') ?>" readonly value="<?= htmlSC($xrayLink) ?>" data-vpn-v2-copy-input>
    </div>
</div>
