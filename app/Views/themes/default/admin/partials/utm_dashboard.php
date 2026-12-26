<?php
$initial = $utm[7] ?? [];
$initialSummary = $initial['summary'] ?? [];
$reportUrl = base_href('/admin/analytics/utm');
?>
<article class="fb-card fb-dashboard-widget fb-dashboard-span-3 fb-utm-dashboard" aria-labelledby="utm-dashboard-title">
    <header class="fb-card-header fb-utm-header">
        <div>
            <h2 class="fb-card-title" id="utm-dashboard-title"><?= print_translation('admin_utm_traffic') ?></h2>
            <p class="fb-card-subtitle"><?= print_translation('admin_utm_chart_hint') ?></p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <select class="form-select form-select-sm w-auto" data-utm-range aria-label="<?= htmlSC(return_translation('admin_analytics_range_label')) ?>">
                <?php foreach ([7, 30, 90] as $days): ?>
                    <option value="<?= $days ?>"><?= print_translation('admin_analytics_range_' . $days) ?></option>
                <?php endforeach; ?>
            </select>
            <a class="btn btn-sm btn-outline-secondary rounded-pill" href="<?= htmlSC($reportUrl . '?period=7') ?>" data-utm-details><?= print_translation('admin_utm_details') ?></a>
        </div>
    </header>
    <div class="fb-card-body fb-dashboard-chart">
        <div class="fb-utm-kpis" aria-live="polite">
            <?php foreach (['entries', 'views', 'sessions'] as $metric): ?>
                <div>
                    <strong data-utm-metric="<?= $metric ?>"><?= number_format((int)($initialSummary[$metric] ?? 0), 0, '.', ' ') ?></strong>
                    <span><?= print_translation('admin_utm_' . $metric) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
        <div data-analytics-chart="utm" aria-label="<?= htmlSC(return_translation('admin_utm_traffic')) ?>"></div>
        <div class="fb-utm-sources">
            <h3 class="fb-card-title"><?= print_translation('admin_utm_top_sources') ?></h3>
            <ul class="list-unstyled mb-0" data-utm-sources></ul>
            <p class="fb-card-subtitle" data-utm-sources-empty><?= print_translation('admin_analytics_empty') ?></p>
        </div>
    </div>
</article>
