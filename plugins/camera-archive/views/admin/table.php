<?php
$columns = [
    ['label' => return_translation('camera_archive_admin_' . ($cameras ? 'camera_id' : 'group_id'))],
    ['label' => return_translation('camera_archive_admin_name')],
    ['label' => return_translation('camera_archive_admin_address')],
];
$columns = array_merge($columns, $cameras ? [
    ['label' => return_translation('camera_archive_admin_recorder')],
    ['label' => return_translation('camera_archive_admin_channel')],
] : [
    ['label' => return_translation('camera_archive_admin_connection')],
]);
$columns[] = ['label' => return_translation('camera_archive_admin_status')];
$columns[] = ['label' => return_translation('admin_posts_col_actions'), 'class' => 'text-end'];

$tableRows = [];
foreach ($rows as $row) {
    $id = (int)$row['id'];
    $editUrl = $adminUrl . '/' . $section . '/' . $id;
    $recorderUrl = $adminUrl . '/recorders/' . (int)($row['recorder_id'] ?? $id);
    $connection = $row['host'] ?? '';
    if ($connection !== '') {
        $connection = (str_contains($connection, ':') ? '[' . $connection . ']' : $connection) . ':' . (int)$row['sdk_port'];
    }
    $badge = match ($row['status']) {
        'enabled' => 'bg-success-subtle text-success-emphasis',
        'recorder_disabled' => 'bg-warning-subtle text-warning-emphasis',
        default => 'bg-secondary-subtle text-body-secondary',
    };
    ob_start();
    ?>
    <div class="d-flex gap-2 justify-content-end">
        <?php if (!$cameras): ?>
            <a class="btn btn-sm btn-outline-secondary rounded-pill" href="<?= htmlSC($adminUrl . '/cameras?recorder=' . $id) ?>"><?= $t('cameras') ?></a>
        <?php endif; ?>
        <a class="btn btn-sm btn-outline-secondary rounded-pill" href="<?= htmlSC($editUrl) ?>">
            <i class="ci-edit me-1" aria-hidden="true"></i><?= $core('admin_btn_edit') ?>
        </a>
    </div>
    <?php
    $actions = (string)ob_get_clean();
    $cells = [
        ['value' => $row['resource_id'], 'header' => true],
        ['value' => $row['name'], 'class' => 'fw-semibold text-break'],
        ['value' => $row['address'] !== '' ? $row['address'] : '—', 'class' => 'text-break'],
    ];
    if ($cameras) {
        $cells[] = ['html' => '<a href="' . htmlSC($recorderUrl) . '">' . htmlSC($row['recorder_name']) . '</a>', 'class' => 'text-break'];
        $cells[] = ['value' => $row['channel']];
    } else {
        $cells[] = ['value' => $connection !== '' ? $connection : return_translation('camera_archive_admin_type_local'), 'class' => 'text-nowrap'];
    }
    $cells[] = ['html' => '<span class="badge rounded-pill ' . $badge . '">' . htmlSC($row['status_label']) . '</span>'];
    $cells[] = ['html' => $actions, 'class' => 'text-end'];
    $tableRows[] = ['cells' => $cells];
}
?>

<div class="border rounded-5 p-3 p-md-4 admin-table-card" data-admin-table>
    <form action="<?= htmlSC($listUrl) ?>" method="get" role="search" class="d-flex flex-wrap align-items-center gap-2 mb-3" data-admin-table-form>
        <div class="position-relative">
            <label for="archive-table-search" class="visually-hidden"><?= $core('admin_table_search_placeholder') ?></label>
            <i class="ci-search position-absolute top-50 start-0 translate-middle-y ms-3" aria-hidden="true"></i>
            <input type="search" id="archive-table-search" name="search" value="<?= htmlSC($search) ?>"
                   class="table-search form-control form-icon-start" placeholder="<?= $core('admin_table_search_placeholder') ?>"
                   maxlength="190" autocomplete="off" data-admin-table-search>
        </div>
        <?php if ($cameras && $recorderId !== null): ?>
            <input type="hidden" name="recorder" value="<?= $recorderId ?>">
            <a class="btn btn-outline-secondary btn-sm rounded-pill" href="<?= htmlSC($listUrl) ?>">
                <?= htmlSC($recorderFilter !== '' ? $recorderFilter : '#' . $recorderId) ?>
                <i class="ci-close ms-1" aria-hidden="true"></i><span class="visually-hidden"><?= $t('clear_recorder_filter') ?></span>
            </a>
        <?php endif; ?>
    </form>

    <div data-ajax-table="camera-archive-<?= htmlSC($section) ?>" data-admin-table-results aria-live="polite">
        <?php if ($cameras && !$hasRecorders): ?>
            <div class="admin-table-state">
                <?= $t('create_recorder_first') ?>
                <a href="<?= htmlSC($adminUrl . '/recorders/new') ?>"><?= $t('new_recorder') ?></a>
            </div>
        <?php elseif ($rows === []): ?>
            <div class="admin-table-state"><?= $core('admin_table_empty') ?></div>
        <?php else: ?>
            <?= view()->renderPartial('admin/partials/table', ['columns' => $columns, 'rows' => $tableRows, 'caption' => return_translation('camera_archive_admin_' . $section)]) ?>
            <?= view()->renderPartial('admin/partials/table_footer', ['visible' => count($rows), 'total' => $total, 'pagination' => $pagination]) ?>
        <?php endif; ?>
    </div>
</div>
