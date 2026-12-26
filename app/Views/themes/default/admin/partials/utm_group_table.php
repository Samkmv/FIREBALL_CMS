<?php
$groupFields = $report['group_fields'];
$rows = [];
$mobileCards = [];
foreach ($report['groups'] as $row) {
    $values = [];
    foreach ($groupFields as $field) {
        $values[$field] = (string)($row[$field] ?? '');
    }
    $details = [];
    foreach ($values as $field => $value) {
        $link = '<a href="' . htmlSC($drillUrl([$field => $value])) . '">' . htmlSC($value !== '' ? $value : $label('missing')) . '</a>';
        $details[] = ['label' => $label($field), 'html' => $link];
    }
    $groupHtml = count($details) === 1 ? $details[0]['html'] : implode('', array_map(
        static fn(array $item): string => '<div><span class="text-body-secondary">' . htmlSC($item['label']) . '</span> ' . $item['html'] . '</div>',
        $details
    ));
    if (count($values) > 1) {
        $all = '<a href="' . htmlSC($drillUrl($values)) . '">' . htmlSC($label('filter_combination')) . '</a>';
        $groupHtml .= '<div class="mt-1">' . $all . '</div>';
        $details[] = ['label' => $label('group_by'), 'html' => $all];
    }
    $cells = [['html' => $groupHtml, 'header' => true]];
    foreach (['entries', 'views', 'sessions'] as $metric) {
        $number = number_format((int)$row[$metric], 0, '.', ' ');
        $cells[] = ['value' => $number, 'class' => 'text-end'];
        $details[] = ['label' => $label($metric), 'value' => $number];
    }
    $rows[] = ['cells' => $cells];
    $mobileCards[] = ['title' => $label($report['group']), 'extra_fields' => $details];
}
?>
<section class="fb-card fb-analytics-panel admin-table-card" aria-labelledby="utm-groups-title" id="utm-groups">
    <h2 class="h5 mb-2" id="utm-groups-title"><?= print_translation('admin_utm_groups') ?></h2>
    <p class="fb-card-subtitle mb-3"><?= print_translation('admin_utm_export_hint') ?></p>
    <?= view()->renderPartial('admin/partials/table', [
        'caption' => $label('groups'),
        'table_class' => 'fb-utm-table',
        'columns' => [
            ['label' => $label($report['group'])],
            ['label' => $label('entries'), 'class' => 'text-end'],
            ['label' => $label('views'), 'class' => 'text-end'],
            ['label' => $label('sessions'), 'class' => 'text-end'],
        ],
        'rows' => $rows,
        'mobile_cards' => $mobileCards,
    ]) ?>
    <?= view()->renderPartial('admin/partials/table_footer', [
        'visible' => count($rows), 'total' => $report['group_total'], 'pagination' => $report['group_pagination'],
    ]) ?>
</section>
