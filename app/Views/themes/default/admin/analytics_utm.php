<?php

use App\Repositories\UtmAnalyticsRepository;
use App\Services\UtmAnalyticsService;
use App\Services\UtmAttribution;

$scope = $report['scope'];
$fields = [...UtmAttribution::FIELDS, 'landing'];
$base = base_href('/admin/analytics/utm');
$parameters = UtmAnalyticsService::queryParameters($report);
$queryUrl = static function (array $changes = [], string $suffix = '') use ($parameters, $base): string {
    return $base . $suffix . '?' . http_build_query(array_replace($parameters, $changes), '', '&', PHP_QUERY_RFC3986);
};
$label = UtmAnalyticsService::label(...);
$drillUrl = static function (array $values) use ($scope, $queryUrl): string {
    $changes = $values;
    $missing = array_diff($scope['missing'], array_keys($values));
    foreach ($values as $field => $value) {
        if ($value === '') {
            $missing[] = $field;
            $changes[$field] = null;
        }
    }
    return $queryUrl($changes + ['missing' => array_values($missing)]);
};
$chartData = ['utm' => [$report['period'] => $report['series']]];
$chartLabels = ['utmEntries' => $label('entries'), 'utmFollowups' => $label('followups'),
    'unavailable' => return_translation('admin_analytics_chart_unavailable')];

ob_start();
?>
<a href="#utm-generator" class="btn btn-outline-secondary rounded-pill"><?= print_translation('admin_utm_generator') ?></a>
<a href="<?= htmlSC($queryUrl([], '/export')) ?>" class="btn btn-outline-secondary rounded-pill">
    <i class="ci-download" aria-hidden="true"></i> <?= print_translation('admin_utm_export') ?>
</a>
<a href="<?= base_href('/admin/analytics') ?>" class="btn btn-outline-secondary rounded-pill"><?= print_translation('admin_analytics_full_heading') ?></a>
<?php
echo view()->renderPartial('admin/shell_open', [
    'title' => $label('title'),
    'subtitle' => $label('subtitle'),
    'actions' => ob_get_clean(),
    'container_class' => 'fb-analytics-page fb-utm-report',
    'content_class' => 'fb-analytics-content fb-utm-content',
]);
?>

<section class="fb-utm-kpis" aria-label="<?= htmlSC(return_translation('admin_analytics_overview_title')) ?>">
    <?php foreach (['entries', 'views', 'sessions', 'campaigns'] as $metric): ?>
        <div class="fb-card">
            <strong><?= number_format((int)$report['summary'][$metric], 0, '.', ' ') ?></strong>
            <span><?= htmlSC($label($metric)) ?></span>
        </div>
    <?php endforeach; ?>
</section>

<form class="fb-card fb-analytics-panel" method="get" action="<?= htmlSC($base) ?>" aria-labelledby="utm-filter-title">
    <h2 class="h5 mb-3" id="utm-filter-title"><?= print_translation('admin_analytics_filters_title') ?></h2>
    <input type="hidden" name="sort" value="<?= htmlSC($report['sort']) ?>">
    <input type="hidden" name="direction" value="<?= htmlSC($report['direction']) ?>">
    <div class="fb-analytics-filters fb-utm-fields">
        <div>
            <label for="utm-period" class="form-label"><?= print_translation('admin_analytics_filter_period') ?></label>
            <select id="utm-period" name="period" class="form-select">
                <?php foreach (UtmAnalyticsService::PERIODS as $days): ?>
                    <option value="<?= $days ?>"<?= $report['period'] === $days ? ' selected' : '' ?>><?= print_translation('admin_analytics_range_' . $days) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="utm-group" class="form-label"><?= print_translation('admin_utm_group_by') ?></label>
            <select id="utm-group" name="group" class="form-select">
                <?php foreach (UtmAnalyticsRepository::GROUPS as $group): ?>
                    <option value="<?= $group ?>"<?= $report['group'] === $group ? ' selected' : '' ?>><?= htmlSC($label($group)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="utm-entry" class="form-label"><?= print_translation('admin_utm_type') ?></label>
            <select name="entry" id="utm-entry" class="form-select">
                <?php foreach (['' => 'admin_analytics_filter_all', '1' => 'admin_utm_explicit', '0' => 'admin_utm_inherited'] as $value => $key): ?>
                    <option value="<?= $value ?>"<?= $scope['entry'] === (string)$value ? ' selected' : '' ?>><?= print_translation($key) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php foreach ($fields as $field): ?>
            <div>
                <label for="utm-filter-<?= $field ?>" class="form-label"><?= htmlSC($label($field)) ?></label>
                <input id="utm-filter-<?= $field ?>" name="<?= $field ?>" class="form-control" value="<?= htmlSC($scope['filters'][$field] ?? '') ?>"
                       placeholder="<?= htmlSC(return_translation('admin_analytics_filter_all')) ?>" maxlength="<?= $field === 'landing' ? 2048 : 255 ?>">
                <?php if (in_array($field, $scope['missing'], true)): ?>
                    <input type="hidden" name="missing[]" value="<?= $field ?>">
                    <a class="small" href="<?= htmlSC($queryUrl(['missing' => array_values(array_diff($scope['missing'], [$field]))])) ?>"><?= print_translation('admin_utm_clear_missing') ?></a>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <div class="fb-analytics-filter-actions d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-dark rounded-pill"><?= print_translation('admin_analytics_filter_apply') ?></button>
            <a class="btn btn-outline-secondary rounded-pill" href="<?= htmlSC($base) ?>"><?= print_translation('admin_analytics_filter_reset') ?></a>
        </div>
    </div>
</form>

<section class="fb-card fb-analytics-panel fb-dashboard-chart" aria-labelledby="utm-daily-title" data-admin-analytics
         data-admin-analytics-payload="<?= htmlSC(json_encode($chartData, JSON_THROW_ON_ERROR)) ?>"
         data-admin-analytics-i18n="<?= htmlSC(json_encode($chartLabels, JSON_THROW_ON_ERROR)) ?>" data-utm-initial-range="<?= $report['period'] ?>">
    <h2 class="h5 mb-1" id="utm-daily-title"><?= print_translation('admin_utm_traffic') ?></h2>
    <p class="fb-card-subtitle mb-3"><?= print_translation('admin_utm_chart_hint') ?></p>
    <div data-analytics-chart="utm" aria-label="<?= htmlSC($label('traffic')) ?>"></div>
</section>

<?= view()->renderPartial('admin/partials/utm_group_table', compact('report', 'drillUrl', 'label')) ?>
<?= view()->renderPartial('admin/partials/utm_history_table', compact('report', 'base', 'parameters', 'drillUrl', 'label')) ?>
<?= view()->renderPartial('admin/partials/utm_generator') ?>
<?= view()->renderPartial('admin/shell_close') ?>
