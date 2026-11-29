<?php
$userUrl = base_href('/admin/users/edit/' . (int)$user_item['id']);
?>
<?= view()->renderPartial('admin/shell_open', [
    'title' => $title,
    'subtitle' => (string)$user_item['name'],
]) ?>

<div class="border rounded-5 p-3 p-md-4" style="max-width: 40rem">
    <?php if (isset($new_password)): ?>
        <p class="fw-semibold" role="status"><?= print_translation('admin_password_reset_success') ?></p>
        <label class="form-label" for="admin-reset-generated-password"><?= print_translation('admin_password_reset_new') ?></label>
        <input class="form-control font-monospace mb-3" type="text" id="admin-reset-generated-password" value="<?= htmlSC($new_password) ?>" readonly autocomplete="off" spellcheck="false">
        <p class="text-body-secondary mb-3"><?= print_translation('admin_password_reset_share_hint') ?></p>
        <a class="btn btn-dark rounded-pill" href="<?= htmlSC($userUrl) ?>"><?= print_translation('admin_btn_back') ?></a>
    <?php else: ?>
        <p class="text-body-secondary"><?= print_translation('admin_password_reset_warning') ?></p>
        <form method="post" action="<?= htmlSC($action) ?>">
            <?= get_csrf_field() ?>
            <input type="hidden" name="confirmation" value="<?= htmlSC($confirmation) ?>">
            <div class="mb-3">
                <?= view()->renderPartial('incs/password_field', [
                    'id' => 'admin-reset-current-password',
                    'name' => 'admin_password',
                    'label' => return_translation('admin_2fa_reset_admin_password'),
                    'autocomplete' => 'current-password',
                    'required' => true,
                ]) ?>
            </div>
            <?php if ($requires_code): ?>
                <div class="mb-3">
                    <label class="form-label" for="admin-reset-code"><?= print_translation('admin_2fa_reset_admin_code') ?></label>
                    <input class="form-control" type="text" id="admin-reset-code" name="admin_2fa_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" required>
                </div>
            <?php endif; ?>
            <div class="mb-3">
                <label class="form-label" for="admin-reset-reason"><?= print_translation('admin_2fa_reset_reason') ?></label>
                <textarea class="form-control" id="admin-reset-reason" name="reason" rows="2" maxlength="500" required></textarea>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-danger rounded-pill" type="submit"><?= print_translation('admin_password_reset_title') ?></button>
                <a class="btn btn-outline-secondary rounded-pill" href="<?= htmlSC($userUrl) ?>"><?= print_translation('admin_btn_cancel') ?></a>
            </div>
        </form>
    <?php endif; ?>
</div>

<?= view()->renderPartial('admin/shell_close') ?>
