<?php

namespace Fireball\CameraArchive;

use DateTimeImmutable;
use Fireball\Subscriptions\Services\AccessService;

final class ArchiveController
{
    private const SLOT_SECONDS = 600;

    public function index(): string
    {
        MediaResponse::privateHeaders();
        if (!\FireballPluginCameraArchive::ready()) {
            return $this->page(['message' => 'camera_archive_unavailable']);
        }

        $userId = (int)(get_user()['id'] ?? 0);
        $access = new AccessService();
        $cameras = Sources::cameras();
        if ($cameras === []) {
            return $this->page(['message' => 'camera_archive_unavailable']);
        }
        $windows = [];
        foreach (array_keys($cameras) as $id) {
            $cameraWindows = $access->archiveWindows($userId, (string)$id);
            if ($cameraWindows !== []) {
                $windows[$id] = $cameraWindows;
            }
        }
        $cameras = array_intersect_key($cameras, $windows);
        if ($cameras === []) {
            return $this->page(['message' => 'camera_archive_subscription_required']);
        }

        $requestedCamera = request()->get('camera');
        $cameraId = is_string($requestedCamera) && isset($cameras[$requestedCamera])
            ? (int)$requestedCamera : array_key_first($cameras);
        $availableFrom = min(array_column($windows[$cameraId], 'from'));
        $firstDay = date('Y-m-d', $availableFrom);
        $today = new DateTimeImmutable('today');
        $lastDay = $today->format('Y-m-d');
        $date = request()->get('day');
        $day = is_string($date) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date)
            : $today;
        $message = '';
        if ($date !== null && (!$day || $day->format('Y-m-d') !== $date || $date < $firstDay || $date > $lastDay)) {
            $message = 'camera_archive_day_unavailable';
            $day = $today;
        }
        $dayStart = $day->getTimestamp();
        $dayEnd = $day->modify('+1 day')->getTimestamp();
        $slots = [];
        for ($start = $dayStart; $start < $dayEnd; $start += self::SLOT_SECONDS) {
            $slots[] = ['from' => $start, 'to' => min($start + self::SLOT_SECONDS, $dayEnd)];
        }
        $slot = Sources::integer(request()->get('slot'), 0, count($slots) - 1);
        $rangeStart = $slot !== null ? $slots[$slot]['from'] : $dayStart;
        $rangeEnd = $slot !== null ? $slots[$slot]['to'] : $dayEnd;
        $camera = $cameras[$cameraId];
        $clips = [];
        try {
            if ($camera['host'] === '') {
                $clips = \FireballPluginCameraArchive::archive()?->clips($cameraId, $rangeStart, $rangeEnd) ?? [];
            } elseif (max($availableFrom, $rangeStart - 3600) < min(time(), $rangeEnd)) {
                $clips = (new Gateway())->list($camera, max($availableFrom, $rangeStart - 3600), min(time(), $rangeEnd));
                $clips = array_filter($clips, static fn(array $clip): bool =>
                    $clip['recorded_from'] < $rangeEnd && $clip['recorded_to'] >= $rangeStart
                );
            }
        } catch (\Throwable) {
            $message = 'camera_archive_unavailable';
        }
        $clips = array_filter(
            $clips,
            static fn(array $clip): bool => AccessService::archiveContains($windows[$cameraId], $clip['from'], $clip['to'])
        );
        $requestedClip = request()->get('clip');
        $clipId = is_string($requestedClip) && isset($clips[$requestedClip]) ? $requestedClip : array_key_last($clips);
        $downloadWindows = $clips !== [] ? $access->archiveWindows($userId, (string)$cameraId, 'camera_archive.download') : [];
        $downloadable = array_filter($clips, static fn(array $clip): bool =>
            AccessService::archiveContains($downloadWindows, $clip['from'], $clip['to'])
        );
        $export = $slot !== null && $clipId !== null && $camera['host'] !== ''
            && $rangeEnd - $rangeStart === self::SLOT_SECONDS && $rangeEnd <= time() - 5
            && AccessService::archiveContains($windows[$cameraId], $rangeStart, $rangeEnd)
            ? $rangeStart . '-' . $rangeEnd : null;

        return $this->page([
            'message' => $message,
            'cameras' => $cameras,
            'cameraId' => $cameraId,
            'availableFrom' => $availableFrom,
            'firstDay' => $firstDay,
            'lastDay' => $lastDay,
            'date' => $day->format('Y-m-d'),
            'dayStart' => $dayStart,
            'dayEnd' => $dayEnd,
            'slots' => $slots,
            'slot' => $slot,
            'rangeStart' => $rangeStart,
            'rangeEnd' => $rangeEnd,
            'clips' => $clips,
            'clipId' => $clipId,
            'downloadable' => $downloadable,
            'export' => $export,
            'exportDownload' => $export !== null && AccessService::archiveContains($downloadWindows, $rangeStart, $rangeEnd),
        ]);
    }

    public function window(): never
    {
        MediaResponse::privateHeaders();
        $cameraId = (int)get_route_param('camera');
        $id = get_route_param('clip');
        $clip = Archive::interval($id);
        if (!\FireballPluginCameraArchive::ready() || $clip === null
            || $clip['to'] - $clip['from'] !== self::SLOT_SECONDS || $clip['to'] > time() - 5) {
            response()->text('', 404);
        }

        $action = get_route_param('action');
        $userId = (int)(get_user()['id'] ?? 0);
        $access = new AccessService();
        $viewWindow = self::windowAccess($access->archiveWindows($userId, (string)$cameraId), $clip);
        $download = $action === 'download';
        $downloadWindow = $download ? self::windowAccess(
            $access->archiveWindows($userId, (string)$cameraId, 'camera_archive.download'), $clip
        ) : $viewWindow;
        if ($viewWindow === null || $downloadWindow === null) {
            response()->text('', 403);
        }
        $bounds = [
            'from' => max($viewWindow['from'], $downloadWindow['from']),
            'to' => min($viewWindow['to'], $downloadWindow['to']),
        ];
        $camera = Sources::cameras()[$cameraId] ?? null;
        if ($camera === null || $camera['host'] === '') {
            response()->text('', 404);
        }
        try {
            $gateway = new Gateway();
            if ($action === 'prepare' || $action === 'status') {
                response()->json(['state' => $gateway->windowState($camera, $clip, $bounds, $action === 'prepare')]);
            }
            $gateway->streamWindow($camera, $clip, $bounds, "camera-{$cameraId}-{$id}.mp4", $download);
        } catch (\Throwable) {
            response()->text('', 502);
        }
    }

    private static function windowAccess(array $windows, array $clip): ?array
    {
        $allowed = null;
        foreach ($windows as $window) {
            if (AccessService::archiveContains([$window], $clip['from'], $clip['to'])
                && ($allowed === null || $window['from'] < $allowed['from'])) {
                $allowed = $window;
            }
        }
        return $allowed;
    }

    public function media(): never
    {
        MediaResponse::privateHeaders();
        $cameraId = (int)get_route_param('camera');
        $clipId = get_route_param('clip');
        $clip = Archive::interval($clipId);
        if (!\FireballPluginCameraArchive::ready() || $clip === null) {
            response()->text('', 404);
        }

        $userId = (int)(get_user()['id'] ?? 0);
        $access = new AccessService();
        $download = get_route_param('action') === 'download';
        $allowed = AccessService::archiveContains($access->archiveWindows($userId, (string)$cameraId), $clip['from'], $clip['to']);
        if ($allowed && $download) {
            $allowed = AccessService::archiveContains(
                $access->archiveWindows($userId, (string)$cameraId, 'camera_archive.download'),
                $clip['from'],
                $clip['to']
            );
        }
        if (!$allowed) {
            response()->text('', 403);
        }

        $camera = Sources::cameras()[$cameraId] ?? null;
        if ($camera === null) {
            response()->text('', 404);
        }
        if ($camera['host'] !== '') {
            try {
                $video = (new Gateway())->video($camera, $clip);
            } catch (\Throwable) {
                response()->text('', 502);
            }
        } else {
            $path = \FireballPluginCameraArchive::archive()?->clipFile($cameraId, $clipId);
            $video = $path !== null ? @fopen($path, 'rb') : false;
            if ($video === false) {
                response()->text('', 404);
            }
        }
        MediaResponse::send($video, "camera-{$cameraId}-{$clipId}.mp4", $download);
    }

    private function page(array $data): string
    {
        $assets = base_href('/plugins/camera-archive/assets/');

        return plugin_view('camera-archive', 'index', $data + [
            'title' => return_translation('camera_archive_title'),
            'styles' => [$assets . 'archive.css?v=' . filemtime(__DIR__ . '/../assets/archive.css')],
            'script' => $assets . 'archive.js?v=' . filemtime(__DIR__ . '/../assets/archive.js'),
            'robots' => 'noindex,nofollow',
        ]);
    }
}
