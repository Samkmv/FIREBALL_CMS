<?php
$tabs = is_array($tabs ?? null) ? $tabs : [];
$primaryKeys = ['overview', 'servers', 'plans', 'subscriptions', 'online', 'discrepancies'];
$primaryTabs = array_values(array_filter(
    $tabs,
    static fn(array $tab): bool => in_array((string)($tab['key'] ?? ''), $primaryKeys, true)
));
$secondaryTabs = array_values(array_filter(
    $tabs,
    static fn(array $tab): bool => !in_array((string)($tab['key'] ?? ''), $primaryKeys, true)
));
$activeSecondary = null;
foreach ($secondaryTabs as $tab) {
    if (!empty($tab['active'])) {
        $activeSecondary = $tab;
        break;
    }
}
?>
<?php if ($tabs !== []): ?>
    <nav class="fb-vpn-nav nav nav-underline flex-wrap column-gap-2 column-gap-sm-3 row-gap-0 border-bottom mb-3" aria-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_navigation_label')) ?>">
        <?php foreach ($primaryTabs as $tab): ?>
            <a class="nav-link d-inline-flex align-items-center gap-2<?= !empty($tab['active']) ? ' active' : '' ?>"
               <?= !empty($tab['active']) ? 'aria-current="page"' : '' ?>
               href="<?= htmlSC((string)$tab['href']) ?>">
                <i class="<?= htmlSC((string)$tab['icon']) ?>" aria-hidden="true"></i>
                <span><?= htmlSC((string)$tab['label']) ?></span>
            </a>
        <?php endforeach; ?>
        <?php if ($secondaryTabs !== []): ?>
            <div class="dropdown">
                <button class="nav-link d-inline-flex align-items-center gap-2 dropdown-toggle<?= $activeSecondary !== null ? ' active' : '' ?>"
                        type="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <i class="<?= htmlSC((string)($activeSecondary['icon'] ?? 'ci-menu')) ?>" aria-hidden="true"></i>
                    <span><?= htmlSC((string)($activeSecondary['label'] ?? FireballPluginVpnManagerV2::t('vpn_manager_v2_tab_more'))) ?></span>
                </button>
                <ul class="dropdown-menu dropdown-menu-sm-start dropdown-menu-end shadow-sm rounded-4 p-2">
                    <?php foreach ($secondaryTabs as $tab): ?>
                        <li>
                            <a class="dropdown-item rounded-3 d-flex align-items-center gap-2 <?= !empty($tab['active']) ? 'active' : '' ?>"
                               <?= !empty($tab['active']) ? 'aria-current="page"' : '' ?>
                               href="<?= htmlSC((string)$tab['href']) ?>">
                                <i class="<?= htmlSC((string)$tab['icon']) ?>" aria-hidden="true"></i>
                                <span><?= htmlSC((string)$tab['label']) ?></span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    </nav>
<?php endif; ?>
