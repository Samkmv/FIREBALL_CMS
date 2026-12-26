<?php

use App\Repositories\UtmAnalyticsRepository;
use App\Services\UtmAttribution;

$rows = [];
$mobileCards = [];
foreach ($report['history'] as $row) {
    $type = $label((int)$row['utm_entry'] === 1 ? 'explicit' : 'inherited');
    $link = static function (string $field) use ($row, $drillUrl, $label): string {
        $value = (string)($row[$field] ?? '');
        return '<a href="' . htmlSC($drillUrl([$field => $value])) . '">' . htmlSC($value !== '' ? $value : $label('missing')) . '</a>';
    };
    $secondary = static fn(string $field): string => '<span class="fb-analytics-cell-detail">' . htmlSC($label($field)) . ': ' . $link($field) . '</span>';
    $rows[] = ['cells' => [
        ['value' => $row['created_at']],
        ['html' => htmlSC($row['page']) . $secondary('landing')],
        ['html' => $link('utm_source') . $secondary('utm_medium')],
        ['html' => $link('utm_campaign') . $secondary('utm_id')],
        ['html' => $link('utm_content') . $secondary('utm_term')],
        ['value' => $type],
    ]];
    $details = [
        ['label' => $label('type'), 'value' => $type],
        ['label' => $label('landing'), 'html' => $link('landing')],
    ];
    foreach (UtmAttribution::FIELDS as $field) {
        $details[] = ['label' => $label($field), 'html' => $link($field)];
    }
    $mobileCards[] = [
        'title' => $row['page'],
        'published_at' => $row['created_at'],
        'published_at_label' => $label('created_at'),
        'extra_fields' => $details,
    ];
}
$hiddenParameters = $parameters;
unset($hiddenParameters['sort'], $hiddenParameters['direction']);
$groupPage = $report['group_pagination']?->toArray()['current_page'] ?? 1;
?>
<section class="fb-card fb-analytics-panel admin-table-card" aria-labelledby="utm-history-title" id="utm-history">
    <h2 class="h5 mb-3" id="utm-history-title"><?= print_translation('admin_utm_history') ?></h2>
    <form method="get" action="<?= htmlSC($base . '#utm-history') ?>" class="fb-utm-sort-form mb-3">
        <?php foreach ($hiddenParameters as $key => $value): ?>
            <?php foreach ((array)$value as $item): ?>
                <input type="hidden" name="<?= htmlSC($key . (is_array($value) ? '[]' : '')) ?>" value="<?= htmlSC($item) ?>">
            <?php endforeach; ?>
        <?php endforeach; ?>
        <input type="hidden" name="group_page" value="<?= $groupPage ?>">
        <div>
            <label for="utm-sort" class="form-label"><?= print_translation('admin_analytics_sort_by') ?></label>
            <select id="utm-sort" name="sort" class="form-select">
                <?php foreach (UtmAnalyticsRepository::SORTS as $field): ?>
                    <option value="<?= $field ?>"<?= $report['sort'] === $field ? ' selected' : '' ?>><?= htmlSC($label($field === 'utm_entry' ? 'type' : $field)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="utm-direction" class="form-label"><?= print_translation('admin_utm_direction') ?></label>
            <select id="utm-direction" name="direction" class="form-select">
                <?php foreach (['desc', 'asc'] as $direction): ?>
                    <option value="<?= $direction ?>"<?= $report['direction'] === $direction ? ' selected' : '' ?>><?= htmlSC($label($direction)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div><button class="btn btn-outline-secondary rounded-pill" type="submit"><?= print_translation('admin_analytics_filter_apply') ?></button></div>
    </form>
    <?= view()->renderPartial('admin/partials/table', [
        'caption' => $label('history'),
        'table_class' => 'fb-utm-table fb-utm-history',
        'columns' => array_map(static fn(string $field): array => ['label' => $label($field)],
            ['created_at', 'page', 'utm_source', 'utm_campaign', 'utm_content', 'type']),
        'rows' => $rows,
        'mobile_cards' => $mobileCards,
        'mobile_breakpoint' => 'xl',
    ]) ?>
    <?= view()->renderPartial('admin/partials/table_footer', [
        'visible' => count($rows), 'total' => (int)$report['summary']['views'], 'pagination' => $report['history_pagination'],
    ]) ?>
</section>
