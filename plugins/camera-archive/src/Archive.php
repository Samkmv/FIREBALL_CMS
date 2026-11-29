<?php

namespace Fireball\CameraArchive;

final class Archive
{
    private const MAX_CLIP_SECONDS = 3600;
    private ?array $cameras = null;

    private function __construct(private readonly string $root)
    {
    }

    public static function open(string $directory, array $publicRoots): ?self
    {
        $root = $directory !== '' && $directory[0] === '/' ? realpath($directory) : false;
        if ($root === false || $root === '/' || !is_dir($root) || !is_readable($root)) {
            return null;
        }
        foreach ($publicRoots as $publicRoot) {
            $public = $publicRoot === '' ? false : realpath($publicRoot);
            if ($public !== false && (str_starts_with($root . '/', rtrim($public, '/') . '/')
                || str_starts_with($public . '/', $root . '/'))) {
                return null;
            }
        }

        return new self($root);
    }

    public function cameras(): array
    {
        if ($this->cameras !== null) {
            return $this->cameras;
        }
        $this->cameras = [];
        if (!class_exists(\FireballPluginCameraManager::class, false)) {
            return [];
        }
        $cameraDirectories = [];
        foreach (new \FilesystemIterator($this->root) as $entry) {
            $name = $entry->getFilename();
            if (preg_match('/\A[1-9][0-9]{0,9}\z/', $name) && !$entry->isLink() && $entry->isDir()) {
                $cameraDirectories[(int)$name] = (int)$name;
            }
        }
        if ($cameraDirectories !== []) {
            $markers = implode(',', array_fill(0, count($cameraDirectories), '?'));
            $rows = db()->query(
                "SELECT c.id, c.name, c.site_id, s.name AS site_name
                 FROM camera_manager_cameras c
                 INNER JOIN camera_manager_sites s ON s.id = c.site_id
                 WHERE c.enabled = 1 AND s.enabled = 1 AND c.id IN ({$markers})
                 ORDER BY s.name, c.name, c.id",
                array_values($cameraDirectories)
            )->get() ?: [];
            $this->cameras = array_column($rows, null, 'id');
        }

        return $this->cameras;
    }

    public static function interval(string $id): ?array
    {
        if (!preg_match('/\A([1-9][0-9]{0,9})-([1-9][0-9]{0,9})\z/', $id, $match)) {
            return null;
        }
        $from = (int)$match[1];
        $to = (int)$match[2];

        return $to > $from && $to - $from <= self::MAX_CLIP_SECONDS ? ['from' => $from, 'to' => $to] : null;
    }

    public function clips(int $camera, int $dayStart, int $dayEnd): array
    {
        $first = intdiv($dayStart - self::MAX_CLIP_SECONDS, 86400) * 86400;
        $clips = [];
        for ($utc = $first; $utc < $dayEnd; $utc += 86400) {
            $folder = $this->dayFolder($camera, $utc);
            if ($folder === null) {
                continue;
            }
            foreach (new \FilesystemIterator($folder) as $entry) {
                $name = $entry->getFilename();
                if (!str_ends_with($name, '.mp4')) {
                    continue;
                }
                $id = substr($name, 0, -4);
                $interval = self::interval($id);
                if ($interval === null || $interval['from'] < $utc || $interval['from'] >= $utc + 86400
                    || $interval['from'] >= $dayEnd || $interval['to'] <= $dayStart
                    || $entry->isLink() || !$entry->isFile() || $entry->getSize() <= 0) {
                    continue;
                }
                $clips[$id] = $interval;
            }
        }
        uasort($clips, static fn(array $a, array $b): int => [$a['from'], $a['to']] <=> [$b['from'], $b['to']]);

        return $clips;
    }

    public function clipFile(int $camera, string $id): ?string
    {
        $interval = self::interval($id);
        $folder = $interval === null ? null : $this->dayFolder($camera, $interval['from']);
        if ($folder === null) {
            return null;
        }
        $path = $folder . '/' . $id . '.mp4';

        return !is_link($path) && is_file($path) && realpath($path) === $path ? $path : null;
    }

    private function dayFolder(int $camera, int $timestamp): ?string
    {
        $folder = $this->root . '/' . $camera . '/' . gmdate('Y-m-d', $timestamp);

        return realpath($folder) === $folder && is_dir($folder) && is_readable($folder) ? $folder : null;
    }
}
