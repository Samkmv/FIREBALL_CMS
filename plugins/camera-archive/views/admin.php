<?php
$t = static fn(string $key): string => htmlSC(return_translation('camera_archive_admin_' . $key));
$core = static fn(string $key): string => htmlSC(return_translation($key));
$cameras = $section === 'cameras';
$listUrl = $adminUrl . ($cameras ? '/cameras' : '');
$entity = $cameras ? 'camera' : 'recorder';
$isList = $panel === 'table';
$editing = !empty($id);
$title = $isList || $section === 'settings' ? return_translation('camera_archive_title')
    : return_translation('camera_archive_admin_' . ($editing ? 'edit_' : 'new_') . $entity);
$tabs = [
    'recorders' => [$adminUrl, 'ci-hard-drive'],
    'cameras' => [$adminUrl . '/cameras', 'ci-video'],
    'settings' => [$adminUrl . '/settings', 'ci-settings'],
];

ob_start();
if ($isList && (!$cameras || $hasRecorders)):
    $newUrl = $adminUrl . '/' . $section . '/new' . ($cameras && $recorderId !== null ? '?recorder=' . $recorderId : '');
    ?>
    <a class="btn btn-dark rounded-pill d-inline-flex align-items-center gap-2" href="<?= htmlSC($newUrl) ?>">
        <i class="ci-plus" aria-hidden="true"></i><?= $t('new_' . $entity) ?>
    </a>
<?php elseif (!$isList && $section !== 'settings'): ?>
    <a class="btn btn-outline-secondary rounded-pill d-inline-flex align-items-center gap-2" href="<?= htmlSC($listUrl) ?>">
        <i class="ci-arrow-left" aria-hidden="true"></i><?= $t('back_to_' . $section) ?>
    </a>
<?php endif;
$actions = (string)ob_get_clean();
?>

<?= view()->renderPartial('admin/shell_open', ['title' => $title, 'actions' => $actions]) ?>

<nav class="nav nav-pills flex-wrap gap-2 mb-4" aria-label="<?= $core('camera_archive_title') ?>">
    <?php foreach ($tabs as $key => [$href, $icon]): ?>
        <a class="nav-link rounded-pill d-inline-flex align-items-center gap-2<?= $key === $section ? ' active' : '' ?>"
           href="<?= htmlSC($href) ?>" <?= $key === $section ? 'aria-current="page"' : '' ?>>
            <i class="<?= htmlSC($icon) ?>" aria-hidden="true"></i><?= $t($key) ?>
        </a>
    <?php endforeach; ?>
</nav>

<?php require __DIR__ . '/admin/' . $panel . '.php'; ?>

<?= view()->renderPartial('admin/shell_close') ?>
