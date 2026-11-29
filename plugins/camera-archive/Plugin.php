<?php

use FBL\Plugins\PluginInterface;
use Fireball\CameraArchive\Archive;
use Fireball\Subscriptions\Services\AccessService;

final class FireballPluginCameraArchive implements PluginInterface
{
    public function install(): void {}
    public function uninstall(): void {}
    public function activate(): void {}
    public function deactivate(): void {}

    public function boot(): void
    {
        require_once __DIR__ . '/src/Archive.php';
        require_once __DIR__ . '/src/ArchiveController.php';
        require_once __DIR__ . '/src/MediaResponse.php';

        add_filter('profile_menu', static function (array $items, array $user = []): array {
            if ((int)($user['id'] ?? 0) > 0 && self::ready()) {
                $items[] = [
                    'key' => 'camera-archive',
                    'label' => return_translation('camera_archive_title'),
                    'href' => base_href('/profile/camera-archive'),
                    'icon' => 'ci-video',
                    'order' => 37,
                    'plugin' => 'camera-archive',
                ];
            }

            return $items;
        });

        add_filter('subscriptions_camera_groups_for_resource', static function (array $groups, string $cameraId): array {
            $archive = self::archive();
            $camera = $archive?->cameras()[$cameraId] ?? null;
            if ($camera !== null) {
                $groups[] = (string)$camera['site_id'];
            }

            return $groups;
        });
    }

    public static function ready(): bool
    {
        return class_exists(FireballPluginCameraManager::class, false)
            && class_exists(FireballPluginSubscriptions::class, false)
            && method_exists(AccessService::class, 'archiveWindows')
            && self::archive() !== null;
    }

    public static function archive(): ?Archive
    {
        static $archive;
        static $resolved = false;
        if (!$resolved) {
            $archive = Archive::open((string)CAMERA_ARCHIVE_DIRECTORY, [ROOT, WWW, (string)($_SERVER['DOCUMENT_ROOT'] ?? '')]);
            $resolved = true;
        }

        return $archive;
    }
}
