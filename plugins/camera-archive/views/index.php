<?php
$t = static fn(string $key): string => htmlSC(return_translation('camera_archive_' . $key));
$pageUrl = base_href('/profile/camera-archive');
?>
<section class="container camera-archive py-4 py-lg-5">
    <a class="btn btn-sm btn-outline-secondary mb-3" href="<?= htmlSC(base_href('/profile')) ?>">
        <i class="ci-chevron-left" aria-hidden="true"></i> <?= $t('back') ?>
    </a>
    <h1 class="h2 mb-4"><?= $t('title') ?></h1>

    <?php if ($message !== ''): ?>
        <p class="alert alert-info" role="status"><?= htmlSC(return_translation($message)) ?></p>
        <?php if ($message === 'camera_archive_subscription_required'): ?>
            <a class="btn btn-primary" href="<?= htmlSC(base_href('/subscriptions/plans')) ?>"><?= $t('plans') ?></a>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (!empty($cameras)): ?>
        <div class="border rounded-4 p-3 p-lg-4">
            <form action="<?= htmlSC($pageUrl) ?>" method="get" class="row g-3 align-items-end">
                <div class="col-12 col-md">
                    <label class="form-label" for="camera-archive-camera"><?= $t('camera') ?></label>
                    <select class="form-select" id="camera-archive-camera" name="camera">
                        <?php foreach ($cameras as $id => $camera): ?>
                            <option value="<?= (int)$id ?>" <?= $id === $cameraId ? 'selected' : '' ?>>
                                <?= htmlSC($camera['site_name'] . ' · ' . $camera['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-7 col-md-auto">
                    <label class="form-label" for="camera-archive-day"><?= $t('date') ?></label>
                    <input class="form-control" id="camera-archive-day" type="date" name="day"
                           value="<?= htmlSC($date) ?>" min="<?= htmlSC($firstDay) ?>" max="<?= htmlSC($lastDay) ?>" required>
                </div>
                <div class="col-7 col-md-auto">
                    <label class="form-label" for="camera-archive-slot"><?= $t('time') ?></label>
                    <select class="form-select" id="camera-archive-slot" name="slot">
                        <option value=""><?= $t('all_day') ?></option>
                        <?php foreach ($slots as $index => $window): ?>
                            <option value="<?= $index ?>" <?= $index === $slot ? 'selected' : '' ?>>
                                <?= htmlSC(date('H:i', $window['from']) . ' – ' . ($window['to'] === $dayEnd ? '24:00' : date('H:i', $window['to']))) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <button class="btn btn-primary" type="submit"><?= $t('show') ?></button>
                </div>
            </form>
            <p class="text-body-secondary small mt-3 mb-0">
                <?= $t('available_since') ?> <time datetime="<?= htmlSC(date(DATE_ATOM, $availableFrom)) ?>"><?= htmlSC(date('d.m.Y H:i:s', $availableFrom)) ?></time>
                <span class="text-nowrap">(<?= htmlSC(date_default_timezone_get()) ?>)</span>
            </p>
        </div>

        <?php if ($clipId !== null): ?>
            <?php
            $clip = $clips[$clipId];
            $formatTime = static fn(int $timestamp): string => date($timestamp < $dayStart || $timestamp >= $dayEnd ? 'd.m H:i:s' : 'H:i:s', $timestamp);
            $recordedFrom = static fn(array $recording): int => $recording['recorded_from'] ?? $recording['from'];
            $recordedTo = static fn(array $recording): int => $recording['recorded_to'] ?? $recording['to'];
            $clipLabel = static fn(array $recording): string => $formatTime($recordedFrom($recording)) . ' – ' . $formatTime($recordedTo($recording));
            $clipUrl = static fn(string $id): string => $pageUrl . '?' . http_build_query(['camera' => $cameraId, 'day' => $date, 'slot' => $slot, 'clip' => $id]);
            $mediaUrl = static fn(string $action, string $id): string => $pageUrl . '/' . $action . '/' . $cameraId . '/' . $id . '.mp4';
            $groups = [];
            foreach ($clips as $id => $recording) {
                $group = date($recordedFrom($recording) < $dayStart ? 'd.m H:00' : 'H:00', $recordedFrom($recording));
                $groups[$group][$id] = $recording;
            }
            ?>
            <div class="camera-archive-timeline mt-4">
                <h2 class="h5"><?= $t('timeline') ?></h2>
                <div class="camera-archive-track rounded-2" aria-hidden="true">
                    <?php
                    $rangeLength = $rangeEnd - $rangeStart;
                    $position = static fn(int $seconds): string => number_format($seconds * 100 / $rangeLength, 5, '.', '');
                    ?>
                    <?php foreach ($clips as $id => $recording): ?>
                        <?php
                        $from = max($rangeStart, $recordedFrom($recording));
                        $to = min($rangeEnd, max($from, $recordedTo($recording)));
                        ?>
                        <a class="camera-archive-segment<?= $id === $clipId ? ' is-current' : '' ?>"
                           style="left:<?= $position($from - $rangeStart) ?>%;width:<?= $position($to - $from) ?>%"
                           tabindex="-1" href="<?= htmlSC($clipUrl($id)) ?>" data-archive-clip="<?= htmlSC($id) ?>" title="<?= htmlSC($clipLabel($recording)) ?>"></a>
                    <?php endforeach; ?>
                </div>
                <div class="camera-archive-scale d-flex justify-content-between small text-body-secondary" aria-hidden="true">
                    <?php foreach ([0, 0.25, 0.5, 0.75] as $tick): ?>
                        <span><?= htmlSC(date('H:i', $rangeStart + (int)round($rangeLength * $tick))) ?></span>
                    <?php endforeach; ?>
                    <span><?= $rangeEnd === $dayEnd ? '24:00' : htmlSC(date('H:i', $rangeEnd)) ?></span>
                </div>
                <form action="<?= htmlSC($pageUrl) ?>" method="get" class="d-flex flex-wrap align-items-end gap-2 mt-3" data-archive-picker>
                    <input type="hidden" name="camera" value="<?= (int)$cameraId ?>">
                    <input type="hidden" name="day" value="<?= htmlSC($date) ?>">
                    <?php if ($slot !== null): ?><input type="hidden" name="slot" value="<?= $slot ?>"><?php endif; ?>
                    <div>
                        <label class="form-label" for="camera-archive-clip"><?= $t('clip') ?></label>
                        <select class="form-select" id="camera-archive-clip" name="clip">
                            <?php foreach ($groups as $hour => $recordings): ?>
                                <optgroup label="<?= htmlSC($hour) ?>">
                                    <?php foreach ($recordings as $id => $recording): ?>
                                        <option value="<?= htmlSC($id) ?>" data-play-url="<?= htmlSC($mediaUrl('play', $id)) ?>"
                                                <?= isset($downloadable[$id]) ? 'data-download-url="' . htmlSC($mediaUrl('download', $id)) . '"' : '' ?>
                                                <?= $id === $clipId ? 'selected' : '' ?>><?= htmlSC($clipLabel($recording)) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-outline-secondary"><?= $t('open') ?></button>
                </form>
            </div>

            <section class="mt-4" aria-labelledby="camera-archive-playing">
                <h2 class="h5" id="camera-archive-playing"><?= htmlSC($clipLabel($clip)) ?></h2>
                <video class="camera-archive-video rounded-3" controls playsinline preload="none" data-archive-player
                       aria-labelledby="camera-archive-playing" src="<?= htmlSC($mediaUrl('play', $clipId)) ?>"></video>
                <p class="alert alert-warning mt-2" data-archive-error hidden role="status"><?= $t('play_error') ?></p>
                <?php if ($export !== null): ?>
                    <?php
                    $exportUrl = static fn(string $action, string $extension = ''): string =>
                        $pageUrl . '/window/' . $action . '/' . $cameraId . '/' . $export . $extension;
                    $exportTitle = date('H:i', $rangeStart) . ' – ' . ($rangeEnd === $dayEnd ? '24:00' : date('H:i', $rangeEnd));
                    ?>
                    <form action="<?= htmlSC($exportUrl('prepare')) ?>" method="post" class="mt-3" data-archive-export
                          data-status-url="<?= htmlSC($exportUrl('status')) ?>"
                          data-play-url="<?= htmlSC($exportUrl('play', '.mp4')) ?>" data-title="<?= htmlSC($exportTitle) ?>"
                          data-preparing="<?= $t('preparing_window') ?>" data-ready="<?= $t('window_ready') ?>"
                          data-failed="<?= $t('window_error') ?>" data-busy="<?= $t('window_busy') ?>" hidden>
                        <?= get_csrf_field() ?>
                        <div class="d-flex flex-wrap gap-2">
                            <button class="btn btn-outline-primary btn-sm" type="submit"><?= $t('prepare_window') ?></button>
                            <button class="btn btn-primary btn-sm" type="button" data-export-play hidden><?= $t('open') ?></button>
                            <?php if ($exportDownload): ?>
                                <a class="btn btn-outline-secondary btn-sm" data-export-download hidden
                                   href="<?= htmlSC($exportUrl('download', '.mp4')) ?>"><?= $t('download') ?></a>
                            <?php endif; ?>
                        </div>
                        <p class="small text-body-secondary mt-2 mb-0" data-export-status role="status"></p>
                    </form>
                <?php endif; ?>
                <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
                    <?php if ($downloadable !== []): ?>
                        <a class="btn btn-outline-secondary btn-sm" data-archive-download
                           <?= isset($downloadable[$clipId]) ? 'href="' . htmlSC($mediaUrl('download', $clipId)) . '"' : 'hidden' ?>>
                            <i class="ci-download" aria-hidden="true"></i> <?= $t('download') ?>
                        </a>
                    <?php endif; ?>
                </div>
            </section>
            <script src="<?= htmlSC($script) ?>" defer></script>
        <?php else: ?>
            <p class="text-body-secondary border rounded-4 p-4 mt-4 mb-0"><?= $t('no_recordings') ?></p>
        <?php endif; ?>
    <?php endif; ?>
</section>
