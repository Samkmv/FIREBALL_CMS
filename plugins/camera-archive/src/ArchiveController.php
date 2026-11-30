<?php

namespace Fireball\CameraArchive;

use DateTimeImmutable;
use Fireball\Subscriptions\Services\AccessService;

final class ArchiveController
{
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
        $camera = $cameras[$cameraId];
        $clips = [];
        try {
            if ($camera['host'] === '') {
                $clips = \FireballPluginCameraArchive::archive()?->clips($cameraId, $dayStart, $dayEnd) ?? [];
            } elseif (max($availableFrom, $dayStart - 3600) < min(time(), $dayEnd)) {
                $clips = (new Gateway())->list($camera, max($availableFrom, $dayStart - 3600), min(time(), $dayEnd));
                $clips = array_filter($clips, static fn(array $clip): bool =>
                    $clip['recorded_from'] < $dayEnd && $clip['recorded_to'] >= $dayStart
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
            'clips' => $clips,
            'clipId' => $clipId,
            'downloadable' => $downloadable,
        ]);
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
