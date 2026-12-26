<?= view()->renderPartial('admin/shell_open', ['title' => return_translation('admin_utm_title')]) ?>
<div class="alert alert-warning" role="status"><?= htmlSC(return_translation('admin_utm_migration_pending')) ?></div>
<a class="btn btn-outline-secondary rounded-pill" href="<?= base_href('/admin/analytics') ?>">
    <?= print_translation('admin_analytics_full_heading') ?>
</a>
<?= view()->renderPartial('admin/shell_close') ?>
