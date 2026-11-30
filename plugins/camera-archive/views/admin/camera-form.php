<?php if ($recorders === []): ?>
    <div class="alert alert-warning rounded-4">
        <?= $t('create_recorder_first') ?>
        <a href="<?= htmlSC($adminUrl . '/recorders/new') ?>"><?= $t('new_recorder') ?></a>
    </div>
<?php else: ?>
    <form action="<?= htmlSC($adminUrl . '/channel') ?>" method="post" class="border rounded-5 p-3 p-md-4" data-archive-camera-form>
        <?= get_csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <div class="row g-3">
            <div class="col-md-5">
                <label class="form-label" for="archive-name"><?= $t('name') ?></label>
                <input class="form-control" id="archive-name" name="name" maxlength="190" required value="<?= htmlSC((string)($entry['name'] ?? '')) ?>">
            </div>
            <div class="col-md-5">
                <label class="form-label" for="archive-recorder"><?= $t('recorder') ?></label>
                <select class="form-select" id="archive-recorder" name="recorder_id" required>
                    <?php if (!$editing): ?><option value=""><?= $t('select_recorder') ?></option><?php endif; ?>
                    <?php foreach ($recorders as $recorder): ?>
                        <option value="<?= (int)$recorder['id'] ?>" <?= $recorderId === (int)$recorder['id'] ? 'selected' : '' ?>
                                data-local="<?= $recorder['host'] === '' ? '1' : '0' ?>"
                                data-city="<?= htmlSC($recorder['city']) ?>" data-street="<?= htmlSC($recorder['street']) ?>" data-house="<?= htmlSC($recorder['house']) ?>">
                            <?= htmlSC($recorder['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="archive-channel"><?= $t('channel') ?></label>
                <input class="form-control" id="archive-channel" name="channel" type="number" min="1" max="4096" required
                       value="<?= htmlSC((string)($entry['channel'] ?? '')) ?>">
            </div>
            <?php if (!$editing || ($recorders[$recorderId]['host'] ?? null) === ''): ?>
                <div class="col-md-5" data-archive-local>
                    <label class="form-label" for="archive-directory"><?= $t('directory') ?></label>
                    <input class="form-control" id="archive-directory" name="local_archive_id" type="number" min="1" max="1000000"
                           value="<?= htmlSC((string)($entry['local_archive_id'] ?? '')) ?>">
                    <div class="form-text"><?= $t('directory_help') ?></div>
                </div>
            <?php endif; ?>
        </div>
        <div class="mt-4">
            <?php require __DIR__ . '/address-fields.php'; ?>
        </div>
        <div class="form-check form-switch mt-4">
            <input class="form-check-input" id="archive-enabled" name="enabled" value="1" type="checkbox" <?= ($entry['enabled'] ?? true) ? 'checked' : '' ?>>
            <label class="form-check-label" for="archive-enabled"><?= $t('enable_camera') ?></label>
        </div>
        <button class="btn btn-dark rounded-pill mt-4" type="submit"><?= $core('admin_btn_save') ?></button>
    </form>
    <script defer src="<?= htmlSC(base_href('/plugins/camera-archive/assets/admin.js')) ?>"></script>
<?php endif; ?>
