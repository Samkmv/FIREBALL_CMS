<section class="border rounded-5 p-3 p-md-4">
    <h2 class="h5"><?= $t('gateway') ?></h2>
    <p class="text-body-secondary"><?= $t('gateway_description') ?></p>
    <form action="<?= htmlSC($adminUrl . '/gateway') ?>" method="post" class="row g-3">
        <?= get_csrf_field() ?>
        <div class="col-md-6">
            <label class="form-label" for="archive-gateway-url"><?= $t('gateway_url') ?></label>
            <input class="form-control" id="archive-gateway-url" type="url" name="url" placeholder="https://archive.example.com/" value="<?= htmlSC($gatewayUrl) ?>">
        </div>
        <div class="col-md-6">
            <label class="form-label" for="archive-gateway-token"><?= $t('gateway_token') ?></label>
            <input class="form-control" id="archive-gateway-token" type="password" name="token" minlength="64" maxlength="64" autocomplete="new-password"
                   placeholder="<?= $t($gatewayConfigured ? 'token_saved' : 'token_format') ?>">
        </div>
        <div class="col-12">
            <button class="btn btn-dark rounded-pill" type="submit"><?= $core('admin_btn_save') ?></button>
        </div>
    </form>
</section>
