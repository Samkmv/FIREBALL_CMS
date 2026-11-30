<?php
$adminUrl = base_href('/admin/camera-archive');
$channelForm = static function (array $recorder, array $channel = []) use ($adminUrl): void {
    ?>
    <form action="<?= htmlSC($adminUrl . '/channel') ?>" method="post" class="row g-2 align-items-end mb-3">
        <?= get_csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int)($channel['id'] ?? 0) ?>">
        <input type="hidden" name="recorder_id" value="<?= (int)$recorder['id'] ?>">
        <label class="col-sm-2 form-label mb-0">Канал
            <input class="form-control" type="number" name="channel" min="1" max="4096" required value="<?= htmlSC((string)($channel['channel'] ?? '')) ?>">
        </label>
        <label class="col-sm form-label mb-0">Название камеры
            <input class="form-control" name="name" required maxlength="190" value="<?= htmlSC((string)($channel['name'] ?? '')) ?>">
        </label>
        <?php if ($recorder['host'] === ''): ?>
            <label class="col-sm-3 form-label mb-0">ID каталога
                <input class="form-control" type="number" name="local_archive_id" min="1" max="1000000" required
                       value="<?= htmlSC((string)($channel['local_archive_id'] ?? '')) ?>">
            </label>
        <?php endif; ?>
        <label class="col-auto form-check mb-2 ms-2">
            <input class="form-check-input" type="checkbox" name="enabled" value="1" <?= ($channel === [] || !empty($channel['enabled'])) ? 'checked' : '' ?>>
            <span class="form-check-label">Показывать</span>
        </label>
        <div class="col-auto"><button class="btn btn-outline-primary"><?= $channel === [] ? 'Добавить камеру' : 'Сохранить' ?></button></div>
        <?php if ($channel !== []): ?>
            <small class="text-body-secondary">ID камеры в тарифе <?= (int)($channel['local_archive_id'] ?? $channel['id']) ?></small>
        <?php endif; ?>
    </form>
    <?php
};
?>

<?= view()->renderPartial('admin/shell_open', ['title' => $title]) ?>

<section class="card p-3 p-lg-4 mb-4">
    <h2 class="h5">Обработчик Dahua NetSDK</h2>
    <p class="text-body-secondary">Укажите HTTPS-адрес обработчика на сервере, который имеет доступ к регистраторам.</p>
    <form action="<?= htmlSC($adminUrl . '/gateway') ?>" method="post" class="row g-3 align-items-end">
        <?= get_csrf_field() ?>
        <label class="col-md form-label mb-0">HTTPS-адрес
            <input class="form-control" type="url" name="url" placeholder="https://archive.example.com/" value="<?= htmlSC($gatewayUrl) ?>">
        </label>
        <label class="col-md form-label mb-0">Токен обработчика
            <input class="form-control" type="password" name="token" minlength="64" maxlength="64" autocomplete="new-password"
                   placeholder="<?= $gatewayConfigured ? 'Токен сохранён' : '64 шестнадцатеричных символа' ?>">
        </label>
        <div class="col-md-auto"><button class="btn btn-primary">Сохранить обработчик</button></div>
    </form>
</section>

<?php foreach ([...$recorders, []] as $recorder): ?>
    <?php
    $id = (int)($recorder['id'] ?? 0);
    $isLocal = $id > 0 && $recorder['host'] === '';
    ?>
    <section id="archive-recorder-<?= $id ?>" class="card p-3 p-lg-4 mb-4">
        <h2 class="h5"><?= htmlSC($recorder['name'] ?? 'Добавить регистратор') ?></h2>
        <?php if ($id > 0): ?>
            <p class="text-body-secondary small mb-2">ID группы в тарифе <?= $id ?><?= $isLocal ? ' · локальные MP4' : '' ?></p>
        <?php endif; ?>
        <form action="<?= htmlSC($adminUrl . '/recorder') ?>" method="post" class="row g-3 align-items-end mb-3">
            <?= get_csrf_field() ?>
            <input type="hidden" name="id" value="<?= $id ?>">
            <label class="col-md-<?= $isLocal ? '8' : '6' ?> form-label mb-0">Название
                <input class="form-control" name="name" maxlength="190" required value="<?= htmlSC((string)($recorder['name'] ?? '')) ?>">
            </label>
            <?php if (!$isLocal): ?>
                <label class="col-md-4 form-label mb-0">IP регистратора
                    <input class="form-control" name="host" maxlength="45" <?= $id > 0 ? 'required' : '' ?> value="<?= htmlSC((string)($recorder['host'] ?? '')) ?>">
                </label>
                <label class="col-md-2 form-label mb-0">Порт DMSS
                    <input class="form-control" type="number" name="sdk_port" min="1" max="65535" required value="<?= (int)($recorder['sdk_port'] ?? 37777) ?>">
                </label>
                <label class="col-md-4 form-label mb-0">Логин
                    <input class="form-control" name="username" maxlength="63" autocomplete="off" value="<?= htmlSC((string)($recorder['username'] ?? '')) ?>">
                </label>
                <label class="col-md-4 form-label mb-0">Пароль
                    <input class="form-control" type="password" name="password" maxlength="63" autocomplete="new-password"
                           placeholder="<?= !empty($recorder['has_password']) ? 'Пароль сохранён' : '' ?>">
                </label>
                <label class="col-md-4 form-label mb-0">Часовой пояс регистратора
                    <input class="form-control" name="timezone" maxlength="64" required value="<?= htmlSC((string)($recorder['timezone'] ?? 'Europe/Moscow')) ?>">
                </label>
            <?php endif; ?>
            <?php if ($id === 0): ?>
                <small class="text-body-secondary">Для существующего архива MP4 оставьте IP пустым и укажите ID каталогов в настройках камер.</small>
            <?php endif; ?>
            <label class="col-auto form-check mb-2 ms-3">
                <input class="form-check-input" type="checkbox" name="enabled" value="1" <?= !empty($recorder['enabled']) ? 'checked' : '' ?>>
                <span class="form-check-label">Включить</span>
            </label>
            <div class="col-auto"><button class="btn btn-primary"><?= $id > 0 ? 'Сохранить регистратор' : 'Добавить регистратор' ?></button></div>
        </form>
        <?php if ($id > 0): ?>
            <hr class="my-3">
            <h3 class="h6">Камеры</h3>
            <?php foreach ($channels[$id] ?? [] as $channel) $channelForm($recorder, $channel); ?>
            <?php $channelForm($recorder); ?>
            <?php if (!$isLocal): ?>
                <form action="<?= htmlSC($adminUrl . '/test') ?>" method="post" class="d-flex gap-2 align-items-center border-top pt-3">
                    <?= get_csrf_field() ?>
                    <input type="hidden" name="recorder_id" value="<?= $id ?>">
                    <label class="form-label mb-0">Канал для проверки
                        <input class="form-control" type="number" name="channel" min="1" max="4096" value="1" required>
                    </label>
                    <button class="btn btn-outline-primary align-self-end">Проверить архив</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<?= view()->renderPartial('admin/shell_close') ?>
