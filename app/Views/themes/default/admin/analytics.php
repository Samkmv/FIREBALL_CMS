<?php
$analytics = (array)($analytics ?? []);
$filters = (array)($analytics['filters'] ?? []);
$filterOptions = (array)($analytics['filter_options'] ?? []);
$pages = (array)($analytics['pages'] ?? []);
$visits = (array)($analytics['visits'] ?? []);
$periodLabels = [
    '7' => 'admin_analytics_range_7',
    '30' => 'admin_analytics_range_30',
    '90' => 'admin_analytics_range_90',
    'all' => 'admin_analytics_range_all',
];
$period = (string)($filters['period'] ?? '30');
$dateFrom = !empty($filters['from']) ? date('d.m.Y', strtotime($filters['from'])) : '';
$dateTo = !empty($filters['to']) ? date('d.m.Y', strtotime($filters['to'])) : '';
$visitTotal = (int)($visits['total'] ?? 0);
$pageTotal = (int)($pages['total'] ?? 0);
$metrics = [
    ['ci-eye', 'admin_analytics_col_views', $visitTotal],
    ['ci-activity', 'admin_analytics_sessions', (int)($visits['sessions'] ?? 0)],
    ['ci-file-text', 'admin_analytics_viewed_pages', $pageTotal],
];
$query = $_GET ?? [];
$canResetAnalytics = !empty($can_reset_analytics);
$geoIpStatus = (array)($geoip_status ?? []);
$geoIpState = (string)($geoIpStatus['state'] ?? 'error');
$geoIpStatusKey = match ($geoIpState) {
    'enabled' => 'admin_geoip_status_enabled',
    'disabled' => 'admin_geoip_status_disabled',
    'missing_reader' => 'admin_geoip_status_missing_reader',
    'missing_database' => 'admin_geoip_status_missing_database',
    default => 'admin_geoip_status_error',
};
$unknownCountryLabel = return_translation('admin_analytics_country_unknown');

$urlFor = static function (array $overrides = []) use ($query): string {
    $params = array_merge($query, $overrides);
    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            unset($params[$key]);
        }
    }

    return base_href('/admin/analytics') . (!empty($params) ? '?' . http_build_query($params) : '');
};

$sortIndicator = static function (string $currentSort, string $currentDirection, string $column): string {
    if ($currentSort !== $column) {
        return '';
    }

    return strtolower($currentDirection) === 'asc' ? ' ↑' : ' ↓';
};

$pagesSortUrl = static function (string $column) use ($pages, $urlFor): string {
    $currentSort = (string)($pages['sort'] ?? 'views');
    $currentDirection = (string)($pages['direction'] ?? 'desc');
    $nextDirection = $currentSort === $column && $currentDirection === 'asc' ? 'desc' : 'asc';

    return $urlFor([
        'pages_sort' => $column,
        'pages_direction' => $nextDirection,
        'pages_page' => 1,
    ]);
};

$visitsSortUrl = static function (string $column) use ($visits, $urlFor): string {
    $currentSort = (string)($visits['sort'] ?? 'created_at');
    $currentDirection = (string)($visits['direction'] ?? 'desc');
    $nextDirection = $currentSort === $column && $currentDirection === 'asc' ? 'desc' : 'asc';

    return $urlFor([
        'visits_sort' => $column,
        'visits_direction' => $nextDirection,
        'visits_page' => 1,
    ]);
};

$pageColumns = ['page' => 'admin_analytics_col_page', 'views' => 'admin_analytics_col_views'];
$visitColumns = [
    ['created_at' => 'admin_analytics_col_time', 'country' => 'admin_analytics_col_country'],
    ['device' => 'admin_analytics_col_device', 'browser' => 'admin_analytics_col_browser'],
    ['page' => 'admin_analytics_col_page', 'source' => 'admin_analytics_col_source'],
];
$mobileSort = static function (array $columns, array $table, string $defaultSort, callable $sortUrl) use ($sortIndicator): void {
    $sort = (string)($table['sort'] ?? $defaultSort);
    $direction = (string)($table['direction'] ?? 'desc');
    ?>
    <details class="fb-analytics-mobile-sort d-md-none">
        <summary>
            <i class="ci-chevron-down" aria-hidden="true"></i>
            <?= print_translation('admin_analytics_sort_by') ?>
            <strong><?= print_translation($columns[$sort] ?? $columns[$defaultSort]) ?><?= $sortIndicator($sort, $direction, $sort) ?></strong>
        </summary>
        <ul class="list-unstyled mb-0">
            <?php foreach ($columns as $column => $labelKey): ?>
                <li><a href="<?= htmlSC($sortUrl($column)) ?>" data-admin-table-sort<?= $sort === $column ? ' aria-current="true"' : '' ?>><?= print_translation($labelKey) ?><?= $sortIndicator($sort, $direction, $column) ?></a></li>
            <?php endforeach; ?>
        </ul>
    </details>
    <?php
};
?>
<?php ob_start(); ?>
<a class="btn btn-outline-secondary rounded-pill d-inline-flex align-items-center gap-2" href="<?= base_href('/admin/analytics/utm') ?>">
    <i class="ci-bar-chart" aria-hidden="true"></i><?= print_translation('admin_utm_title') ?>
</a>
<a class="btn btn-outline-secondary rounded-pill d-inline-flex align-items-center gap-2" href="<?= base_href('/admin') ?>">
    <i class="ci-arrow-left"></i><?= print_translation('admin_analytics_back_to_dashboard') ?>
</a>
<form method="post" action="<?= base_href('/admin/analytics/refresh') ?>">
    <?= get_csrf_field() ?>
    <button class="btn btn-outline-secondary rounded-pill d-inline-flex align-items-center gap-2" type="submit">
        <i class="ci-refresh-cw"></i><?= print_translation('admin_analytics_refresh_button') ?>
    </button>
</form>
<?php if ($canResetAnalytics): ?>
    <form
        method="post"
        action="<?= base_href('/admin/analytics/reset') ?>"
        data-admin-delete-form
        data-delete-message="<?= htmlSC(return_translation('admin_analytics_reset_confirm')) ?>"
        data-delete-confirm-label="<?= htmlSC(return_translation('admin_analytics_reset_confirm_button')) ?>"
    >
        <?= get_csrf_field() ?>
        <button class="btn btn-outline-danger rounded-pill d-inline-flex align-items-center gap-2" type="submit">
            <i class="ci-trash"></i><?= print_translation('admin_analytics_reset_button') ?>
        </button>
    </form>
<?php endif; ?>
<?php $adminPageActions = ob_get_clean(); ?>
<?= view()->renderPartial('admin/shell_open', [
    'title' => return_translation('admin_analytics_full_heading'),
    'subtitle' => return_translation('admin_analytics_full_subtitle'),
    'actions' => $adminPageActions,
    'container_class' => 'fb-analytics-page',
    'content_class' => 'fb-analytics-content',
]) ?>

    <section class="fb-analytics-overview" aria-labelledby="analytics-overview-title" aria-live="polite" data-ajax-table="analytics-overview">
        <div class="fb-analytics-table-heading">
            <h2 class="h5 mb-0" id="analytics-overview-title"><?= print_translation('admin_analytics_overview_title') ?></h2>
            <span class="fb-analytics-period">
                <?= print_translation($periodLabels[$period] ?? $periodLabels['30']) ?>
                <?php if ($dateFrom !== '' && $dateTo !== ''): ?>
                    <span class="text-body-secondary"><?= htmlSC($dateFrom . ' – ' . $dateTo) ?></span>
                <?php endif; ?>
            </span>
        </div>
        <div class="fb-analytics-metrics">
            <?php foreach ($metrics as [$icon, $labelKey, $value]): ?>
                <div class="fb-card fb-analytics-metric">
                    <span class="fb-stat-icon" aria-hidden="true"><i class="<?= htmlSC($icon) ?>"></i></span>
                    <div class="fb-stat-copy">
                        <span class="fb-analytics-metric-label"><?= print_translation($labelKey) ?></span>
                        <strong class="fb-stat-value"><?= number_format($value, 0, '.', ' ') ?></strong>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <form class="fb-card fb-analytics-panel" method="get" aria-labelledby="analytics-filters-title" data-admin-table-form data-admin-table-sync-missing>
        <h2 class="h5 mb-3" id="analytics-filters-title"><?= print_translation('admin_analytics_filters_title') ?></h2>
        <input type="hidden" name="pages_sort" value="<?= htmlSC((string)($pages['sort'] ?? 'views')) ?>">
        <input type="hidden" name="pages_direction" value="<?= htmlSC((string)($pages['direction'] ?? 'desc')) ?>">
        <input type="hidden" name="visits_sort" value="<?= htmlSC((string)($visits['sort'] ?? 'created_at')) ?>">
        <input type="hidden" name="visits_direction" value="<?= htmlSC((string)($visits['direction'] ?? 'desc')) ?>">
        <input type="hidden" name="pages_page" value="1" data-admin-table-page>
        <input type="hidden" name="visits_page" value="1" data-admin-table-page>

        <div class="fb-analytics-filters">
            <div class="fb-analytics-filter-search">
                <label class="form-label" for="analytics-search"><?= print_translation('admin_analytics_filter_search') ?></label>
                <input id="analytics-search" class="form-control" type="search" name="search" value="<?= htmlSC((string)($filters['search'] ?? '')) ?>" placeholder="<?= print_translation('admin_table_search_placeholder') ?>" autocomplete="off" data-admin-table-search>
            </div>
            <div>
                <label class="form-label" for="analytics-period"><?= print_translation('admin_analytics_filter_period') ?></label>
                <select id="analytics-period" class="form-select" name="period" data-admin-table-default="30">
                    <?php foreach ($periodLabels as $value => $labelKey): ?>
                        <option value="<?= htmlSC($value) ?>" <?= $period === (string)$value ? 'selected' : '' ?>><?= print_translation($labelKey) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="analytics-country"><?= print_translation('admin_analytics_col_country') ?></label>
                <select id="analytics-country" class="form-select" name="country">
                    <option value=""><?= print_translation('admin_analytics_filter_all') ?></option>
                    <?php foreach (($filterOptions['countries'] ?? []) as $option): ?>
                        <?php $value = (string)($option['value'] ?? ''); ?>
                        <option value="<?= htmlSC($value) ?>" <?= (string)($filters['country'] ?? '') === $value ? 'selected' : '' ?>><?= htmlSC($value) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="analytics-device"><?= print_translation('admin_analytics_col_device') ?></label>
                <select id="analytics-device" class="form-select" name="device_type">
                    <option value=""><?= print_translation('admin_analytics_filter_all') ?></option>
                    <?php foreach (($filterOptions['devices'] ?? []) as $option): ?>
                        <?php $value = (string)($option['value'] ?? ''); ?>
                        <option value="<?= htmlSC($value) ?>" <?= (string)($filters['device_type'] ?? '') === $value ? 'selected' : '' ?>><?= htmlSC($value) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="analytics-browser"><?= print_translation('admin_analytics_col_browser') ?></label>
                <select id="analytics-browser" class="form-select" name="browser">
                    <option value=""><?= print_translation('admin_analytics_filter_all') ?></option>
                    <?php foreach (($filterOptions['browsers'] ?? []) as $option): ?>
                        <?php $value = (string)($option['value'] ?? ''); ?>
                        <option value="<?= htmlSC($value) ?>" <?= (string)($filters['browser'] ?? '') === $value ? 'selected' : '' ?>><?= htmlSC($value) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="analytics-source"><?= print_translation('admin_analytics_col_source') ?></label>
                <select id="analytics-source" class="form-select" name="source">
                    <option value=""><?= print_translation('admin_analytics_filter_all') ?></option>
                    <?php foreach (($filterOptions['sources'] ?? []) as $option): ?>
                        <?php $value = (string)($option['value'] ?? ''); ?>
                        <option value="<?= htmlSC($value) ?>" <?= (string)($filters['source'] ?? '') === $value ? 'selected' : '' ?>><?= htmlSC($value) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fb-analytics-filter-actions d-flex flex-wrap gap-2">
                <button class="btn btn-dark rounded-pill" type="submit"><?= print_translation('admin_analytics_filter_apply') ?></button>
                <a class="btn btn-outline-secondary rounded-pill" href="<?= base_href('/admin/analytics') ?>"><?= print_translation('admin_analytics_filter_reset') ?></a>
            </div>
        </div>
    </form>

    <div class="fb-analytics-tables">
            <section class="fb-card fb-analytics-panel admin-table-card fb-analytics-table-card" aria-labelledby="analytics-pages-title" data-admin-table data-ajax-table="analytics-pages">
                <div class="fb-analytics-table-heading">
                    <div>
                        <h2 class="h5 mb-1" id="analytics-pages-title"><?= print_translation('admin_analytics_pages_title') ?></h2>
                        <p class="fb-card-subtitle"><?= print_translation('admin_analytics_pages_hint') ?></p>
                    </div>
                </div>
                <?php $mobileSort($pageColumns, $pages, 'views', $pagesSortUrl); ?>
                <?php $pagesMobileCards = []; ?>
                <?php ob_start(); ?>
                    <thead class="position-sticky top-0">
                        <tr>
                            <?php foreach ($pageColumns as $column => $labelKey): ?>
                                <th scope="col"<?= $column === 'views' ? ' class="text-end"' : '' ?>><a class="btn fs-base fw-semibold text-body-emphasis text-decoration-none p-0" href="<?= htmlSC($pagesSortUrl($column)) ?>"><?= print_translation($labelKey) ?><?= $sortIndicator((string)($pages['sort'] ?? 'views'), (string)($pages['direction'] ?? 'desc'), $column) ?></a></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (($pages['items'] ?? []) as $row): ?>
                            <?php
                            $pageViews = (int)($row['views'] ?? $row['total'] ?? 0);
                            $pageShare = $visitTotal > 0 ? max(0, min(100, $pageViews / $visitTotal * 100)) : 0;
                            $pagesMobileCards[] = [
                                'title' => (string)($row['label'] ?? '/'),
                                'views' => $pageViews,
                                'views_label' => return_translation('admin_analytics_col_views'),
                            ];
                            ?>
                            <tr>
                                <td class="text-break admin-analytics-page-path"><?= htmlSC((string)($row['label'] ?? '/')) ?></td>
                                <td class="text-end admin-analytics-page-views">
                                    <strong><?= number_format($pageViews, 0, '.', ' ') ?></strong>
                                    <span class="fb-analytics-share" aria-hidden="true"><span style="width: <?= round($pageShare, 2) ?>%"></span></span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($pages['items'])): ?>
                            <tr><td colspan="2" class="text-center text-body-secondary py-5"><?= print_translation('admin_table_empty') ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                <?php $adminTableContent = ob_get_clean(); ?>
                <?= view()->renderPartial('admin/partials/table', [
                    'content' => $adminTableContent,
                    'table_class' => 'admin-analytics-table admin-analytics-table--pages-full',
                    'mobile_cards' => $pagesMobileCards,
                    'caption' => return_translation('admin_analytics_pages_title'),
                ]) ?>
                <?= view()->renderPartial('admin/partials/table_footer', [
                    'visible' => count((array)($pages['items'] ?? [])),
                    'total' => (int)($pages['total'] ?? 0),
                    'pagination' => $pages['pagination'] ?? null,
                    'show_results_label' => false,
                ]) ?>
            </section>

            <section class="fb-card fb-analytics-panel admin-table-card fb-analytics-table-card" aria-labelledby="analytics-visits-title" data-admin-table data-ajax-table="analytics-visits">
                <div class="fb-analytics-table-heading">
                    <div>
                        <h2 class="h5 mb-1" id="analytics-visits-title"><?= print_translation('admin_analytics_view_log') ?></h2>
                        <p class="fb-card-subtitle"><?= print_translation('admin_analytics_view_log_hint') ?></p>
                    </div>
                </div>
                <?php $mobileSort(array_merge(...$visitColumns), $visits, 'created_at', $visitsSortUrl); ?>
                <?php $visitsMobileCards = []; ?>
                <?php ob_start(); ?>
                    <thead class="position-sticky top-0">
                        <tr>
                            <?php foreach ($visitColumns as $columns): ?>
                                <th scope="col">
                                    <?php foreach ($columns as $column => $labelKey): ?>
                                        <a class="fb-analytics-sort" href="<?= htmlSC($visitsSortUrl($column)) ?>"><?= print_translation($labelKey) ?><?= $sortIndicator((string)($visits['sort'] ?? 'created_at'), (string)($visits['direction'] ?? 'desc'), $column) ?></a>
                                    <?php endforeach; ?>
                                </th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (($visits['items'] ?? []) as $row): ?>
                            <?php
                            $visitTime = date('d.m.Y H:i', strtotime((string)($row['created_at'] ?? 'now')));
                            $visitsMobileCards[] = [
                                'title' => (string)($row['current_page'] ?? '/'),
                                'category' => (string)($row['country'] ?? $unknownCountryLabel),
                                'category_label' => return_translation('admin_analytics_col_country'),
                                'published_at' => $visitTime,
                                'published_at_label' => return_translation('admin_analytics_col_time'),
                                'extra_fields' => [
                                    [
                                        'label' => return_translation('admin_analytics_col_device'),
                                        'value' => trim((string)($row['device_type'] ?? '') . ' / ' . (string)($row['os'] ?? ''), ' /'),
                                    ],
                                    [
                                        'label' => return_translation('admin_analytics_col_browser'),
                                        'value' => (string)($row['browser'] ?? ''),
                                    ],
                                    [
                                        'label' => return_translation('admin_analytics_col_source'),
                                        'value' => (string)($row['source'] ?? ''),
                                    ],
                                ],
                            ];
                            ?>
                            <tr>
                                <td>
                                    <time class="fb-analytics-visit-time" datetime="<?= htmlSC(date('c', strtotime((string)($row['created_at'] ?? 'now')))) ?>"><?= htmlSC($visitTime) ?></time>
                                    <span class="fb-analytics-cell-detail"><?= htmlSC((string)($row['country'] ?? $unknownCountryLabel)) ?></span>
                                </td>
                                <td>
                                    <span><?= htmlSC(trim((string)($row['device_type'] ?? '') . ' / ' . (string)($row['os'] ?? ''), ' /')) ?></span>
                                    <span class="fb-analytics-cell-detail"><?= htmlSC((string)($row['browser'] ?? '')) ?></span>
                                </td>
                                <td class="text-break admin-analytics-page-path">
                                    <span><?= htmlSC((string)($row['current_page'] ?? '/')) ?></span>
                                    <span class="fb-analytics-cell-detail"><?= print_translation('admin_analytics_col_source') ?>: <?= htmlSC((string)($row['source'] ?? '')) ?></span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($visits['items'])): ?>
                            <tr><td colspan="3" class="text-center text-body-secondary py-5"><?= print_translation('admin_table_empty') ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                <?php $adminTableContent = ob_get_clean(); ?>
                <?= view()->renderPartial('admin/partials/table', [
                    'content' => $adminTableContent,
                    'table_class' => 'admin-analytics-table admin-analytics-table--visits-full',
                    'mobile_cards' => $visitsMobileCards,
                    'caption' => return_translation('admin_analytics_view_log'),
                ]) ?>
                <?= view()->renderPartial('admin/partials/table_footer', [
                    'visible' => count((array)($visits['items'] ?? [])),
                    'total' => (int)($visits['total'] ?? 0),
                    'pagination' => $visits['pagination'] ?? null,
                    'show_results_label' => false,
                ]) ?>
            </section>
    </div>

    <details class="fb-card fb-analytics-geo" data-geoip-status="<?= htmlSC($geoIpState) ?>">
        <summary><i class="ci-info" aria-hidden="true"></i> <?= print_translation('admin_analytics_geo_title') ?> · GeoIP</summary>
        <p class="mb-0"><?= print_translation($geoIpStatusKey) ?></p>
        <?php if ($geoIpState === 'enabled'): ?>
            <a href="https://db-ip.com" target="_blank" rel="noopener noreferrer">IP Geolocation by DB-IP</a>
        <?php endif; ?>
    </details>

<?= view()->renderPartial('admin/shell_close') ?>
