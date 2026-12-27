<?php
$report = json_decode((string)($reportItem['diagnostics_json'] ?? ''), true);
$reportText = static fn(string $key): string => FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key);
?>
<?php if (is_array($report)): ?>
    <div class="small text-body-secondary mt-1 text-break"><?= htmlSC(sprintf($reportText('external_import_report'),
        (int)($report['received'] ?? 0), (int)($report['parsed'] ?? 0), (int)($report['excluded'] ?? 0),
        (int)($report['duplicates'] ?? 0)
    )) ?></div>
    <?php
    $protocols = [];
    foreach (array_intersect_key((array)($report['protocols'] ?? []), array_fill_keys(
        ['vless', 'vmess', 'trojan', 'ss', 'hysteria2', 'hy2', 'other'], true
    )) as $protocol => $count) {
        $protocols[] = $protocol . ' × ' . (int)$count;
    }
    ?>
    <?php if ($protocols !== []): ?>
        <div class="small text-body-secondary"><?= htmlSC(implode(' · ', $protocols)) ?></div>
    <?php endif; ?>
<?php endif; ?>
<?php if (($reportItem['sync_status'] ?? '') === 'sync_error' && (int)($reportItem['config_count'] ?? 0) > 0): ?>
    <div class="small text-body-secondary"><?= htmlSC($reportText('xray_source_old_snapshot')) ?></div>
<?php endif; ?>
