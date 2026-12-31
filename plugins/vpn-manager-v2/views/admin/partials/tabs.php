<?php
$vpnControlTabs = is_array($tabs ?? null) ? $tabs : [];
if ($vpnControlTabs === []) {
    return;
}

$vpnControlT = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key));
$vpnControlSections = $vpnControlChildren = [];
$vpnControlActive = null;
foreach ($vpnControlTabs as $tab) {
    if ($tab['parent'] ?? null) {
        $vpnControlChildren[$tab['parent']][] = $tab;
    } else {
        $vpnControlSections[$tab['section'] ?? 'management'][] = $tab;
    }
    if (!empty($tab['active'])) {
        $vpnControlActive = $tab;
    }
}
$vpnActiveArea = $vpnControlActive['parent'] ?? $vpnControlActive['key'] ?? '';
$renderVpnControl = static function (bool $mobile) use ($vpnControlSections, $vpnControlChildren, $vpnControlActive, $vpnActiveArea, $vpnControlT): void { ?>
    <nav aria-label="<?= $vpnControlT('navigation_label') ?>">
        <?php foreach ($vpnControlSections as $section => $entries): ?>
            <?php if ($mobile): ?>
                <details class="fb-vpn-control-nav-section" name="vpn-mobile-nav-section"<?= ($vpnControlActive['section'] ?? array_key_first($vpnControlSections)) === $section ? ' open' : '' ?>>
                    <summary class="fb-vpn-control-nav-heading">
                        <?= $vpnControlT('control_' . $section) ?>
                        <i class="ci-chevron-down" aria-hidden="true"></i>
                    </summary>
            <?php else: ?>
                <div class="fb-vpn-control-nav-section">
                    <div class="fb-vpn-control-nav-heading"><?= $vpnControlT('control_' . $section) ?></div>
            <?php endif; ?>
            <ul class="fb-vpn-control-nav-list list-unstyled mb-0">
                <?php foreach ($entries as $entry):
                    $activeArea = $entry['key'] === $vpnActiveArea; ?>
                    <li>
                        <a class="fb-vpn-control-nav-link<?= $activeArea ? ' is-active' : '' ?>" href="<?= htmlSC($entry['href']) ?>"
                           <?= $entry['active'] ? 'aria-current="page"' : '' ?>>
                            <i class="<?= htmlSC($entry['icon']) ?>" aria-hidden="true"></i><span><?= htmlSC($entry['label']) ?></span>
                        </a>
                        <?php if (($mobile || $activeArea) && !empty($vpnControlChildren[$entry['key']])): ?>
                            <ul class="fb-vpn-control-nav-children list-unstyled">
                                <?php foreach ($vpnControlChildren[$entry['key']] as $child): ?>
                                    <li><a href="<?= htmlSC($child['href']) ?>" class="fb-vpn-control-nav-link<?= $child['active'] ? ' is-active' : '' ?>"
                                           <?= $child['active'] ? 'aria-current="page"' : '' ?>><?= htmlSC($child['label']) ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($mobile): ?></details><?php else: ?></div><?php endif; ?>
        <?php endforeach; ?>
    </nav>
<?php }; ?>
<div class="fb-vpn-control">
    <div class="fb-vpn-control-frame">
        <aside class="fb-card fb-vpn-control-side" data-vpn-desktop-nav>
            <?php $renderVpnControl(false); ?>
        </aside>
        <details class="fb-card fb-vpn-control-mobile" data-vpn-mobile-nav>
            <summary>
                <i class="ci-menu" aria-hidden="true"></i>
                <span class="fb-vpn-control-mobile-label">
                    <span><?= $vpnControlT('control_sections') ?></span>
                    <?php if ($vpnControlActive !== null): ?>
                        <span class="text-body-secondary"><?= htmlSC($vpnControlActive['label']) ?></span>
                    <?php endif; ?>
                </span>
                <i class="ci-chevron-down" aria-hidden="true"></i>
            </summary>
            <?php $renderVpnControl(true); ?>
        </details>
        <div class="fb-vpn-control-content">
            <?php if (!empty($vpnControlChildren[$vpnActiveArea])): ?>
                <?php $areaLinks = array_values(array_filter($vpnControlTabs, static fn(array $tab): bool =>
                    $tab['key'] === $vpnActiveArea || ($tab['parent'] ?? null) === $vpnActiveArea)); ?>
                <nav class="fb-vpn-area-nav nav nav-pills flex-wrap mb-3" aria-label="<?= $vpnControlT('control_area_pages') ?>">
                    <?php foreach ($areaLinks as $link): ?>
                        <a class="nav-link<?= $link['active'] ? ' active' : '' ?>" href="<?= htmlSC($link['href']) ?>"
                           <?= $link['active'] ? 'aria-current="page"' : '' ?>><?= htmlSC($link['label']) ?></a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>
