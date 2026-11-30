<?php
$sourceType = $entry['source_type'] ?? ($editing && $entry['host'] === '' ? 'local' : 'dahua');
$value = static fn(string $field, string $default = ''): string => htmlSC((string)($entry[$field] ?? $default));
?>

<form class="border rounded-5 p-3 p-md-4" action="<?= htmlSC($adminUrl . '/recorder') ?>" method="post" data-archive-recorder-form>
    <?= get_csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">
    <div class="row g-3">
        <div class="col-md-7">
            <label class="form-label" for="archive-name"><?= $t('name') ?></label>
            <input class="form-control" id="archive-name" name="name" maxlength="190" required value="<?= $value('name') ?>">
        </div>
        <div class="col-md-5">
            <label class="form-label" for="archive-type"><?= $t('type') ?></label>
            <?php if ($editing): ?>
                <input class="form-control" id="archive-type" value="<?= $t('type_' . $sourceType) ?>" readonly>
                <input type="hidden" name="source_type" value="<?= htmlSC($sourceType) ?>">
            <?php else: ?>
                <select class="form-select" id="archive-type" name="source_type">
                    <option value="dahua" <?= $sourceType === 'dahua' ? 'selected' : '' ?>><?= $t('type_dahua') ?></option>
                    <option value="local" <?= $sourceType === 'local' ? 'selected' : '' ?>><?= $t('type_local') ?></option>
                </select>
            <?php endif; ?>
        </div>
    </div>
    <?php if (!$editing || $sourceType === 'dahua'): ?>
        <fieldset class="row g-3 mt-3" data-archive-dahua>
            <legend class="h6 mb-0"><?= $t('connection') ?></legend>
            <div class="col-md-6">
                <label class="form-label" for="archive-host"><?= $t('host') ?></label>
                <input class="form-control" id="archive-host" name="host" maxlength="45" value="<?= $value('host') ?>" data-archive-required>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="archive-port"><?= $t('port') ?></label>
                <input class="form-control" id="archive-port" name="sdk_port" type="number" min="1" max="65535" value="<?= $value('sdk_port', '37777') ?>" data-archive-required>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="archive-username"><?= $t('username') ?></label>
                <input class="form-control" id="archive-username" name="username" maxlength="63" autocomplete="off" value="<?= $value('username') ?>" data-archive-required>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="archive-password"><?= $t('password') ?></label>
                <input class="form-control" id="archive-password" name="password" type="password" maxlength="63" autocomplete="new-password"
                       placeholder="<?= !empty($entry['has_password']) ? $t('password_saved') : '' ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="archive-timezone"><?= $t('timezone') ?></label>
                <input class="form-control" id="archive-timezone" name="timezone" maxlength="64" value="<?= $value('timezone', 'Europe/Moscow') ?>" data-archive-required>
            </div>
        </fieldset>
    <?php endif; ?>
    <div class="mt-4">
        <?php require __DIR__ . '/address-fields.php'; ?>
    </div>
    <div class="form-check form-switch mt-4">
        <input class="form-check-input" id="archive-enabled" name="enabled" value="1" type="checkbox" <?= !empty($entry['enabled']) ? 'checked' : '' ?>>
        <label class="form-check-label" for="archive-enabled"><?= $t('enable_recorder') ?></label>
    </div>
    <button class="btn btn-dark rounded-pill mt-4" type="submit"><?= $core('admin_btn_save') ?></button>
</form>

<?php if ($editing && $sourceType === 'dahua'): ?>
    <section class="border rounded-5 p-3 p-md-4 mt-4">
        <h2 class="h5"><?= $t('test_title') ?></h2>
        <form action="<?= htmlSC($adminUrl . '/test') ?>" method="post" class="d-flex flex-wrap gap-2 align-items-end">
            <?= get_csrf_field() ?>
            <input type="hidden" name="recorder_id" value="<?= $id ?>">
            <div>
                <label class="form-label" for="archive-test-channel"><?= $t('channel') ?></label>
                <input class="form-control" id="archive-test-channel" name="channel" type="number" min="1" max="4096" value="1" required>
            </div>
            <button class="btn btn-outline-secondary rounded-pill" type="submit"><?= $t('test') ?></button>
        </form>
    </section>
<?php endif; ?>

<script defer src="<?= htmlSC(base_href('/plugins/camera-archive/assets/admin.js')) ?>"></script>
