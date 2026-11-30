<?php use Fireball\CameraArchive\Sources; ?>

<fieldset class="row g-3">
    <legend class="h6 mb-0"><?= $t('address') ?></legend>
    <?php foreach (Sources::ADDRESS_FIELDS as $field => $length): ?>
        <div class="col-12 <?= $field === 'house' ? 'col-sm-3' : ($field === 'street' ? 'col-sm-5' : 'col-sm-4') ?>">
            <label class="form-label" for="archive-<?= $field ?>"><?= $t($field) ?></label>
            <input class="form-control" id="archive-<?= $field ?>" name="<?= $field ?>" maxlength="<?= $length ?>"
                   value="<?= htmlSC((string)($entry[$field] ?? '')) ?>"
                   <?php if ($cameras): ?>placeholder="<?= htmlSC((string)($recorders[$recorderId][$field] ?? '')) ?>" data-archive-address="<?= $field ?>"<?php endif; ?>>
        </div>
    <?php endforeach; ?>
    <p class="form-text mb-0"><?= $t($cameras ? 'camera_address_help' : 'recorder_address_help') ?></p>
</fieldset>
