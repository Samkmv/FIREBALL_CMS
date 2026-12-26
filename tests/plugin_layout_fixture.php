<?php

declare(strict_types=1);

namespace FBL {
    final class Auth
    {
        public static function isAdmin(): bool { return true; }
    }
}

namespace {
    $root = dirname(__DIR__);
    $locale = $argv[1] ?? 'ru';
    $screen = $argv[2] ?? 'plugins';
    if (!in_array($locale, ['ru', 'en', 'de', 'zh-cn'], true)
        || !in_array($screen, ['plugins', 'plugin_catalog'], true)) {
        throw new \InvalidArgumentException('Invalid layout fixture.');
    }
    $translations = require $root . '/app/Languages/' . $locale . '.php';

    function return_translation(string $key): string { return $GLOBALS['translations'][$key] ?? $key; }
    function print_translation(string $key): string { return htmlSC(return_translation($key)); }
    function htmlSC(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
    function base_href(string $path): string { return $path; }
    function get_alerts(): void {}
    function get_csrf_field(): string { return '<input type="hidden" name="needCSRFToken" value="layout-test">'; }
    function view(): object
    {
        return new class {
            public function renderPartial(string $name, array $data = []): string
            {
                if (!in_array($name, ['admin/shell_open', 'admin/shell_close'], true)) {
                    return '';
                }
                extract($data);
                ob_start();
                require $GLOBALS['root'] . '/app/Views/themes/default/' . $name . '.php';
                return (string)ob_get_clean();
            }
        };
    }

    $plugin = [
        'name' => 'VPN Manager – ' . str_repeat('LongPluginName', 4),
        'slug' => 'vpn-manager-' . str_repeat('long-slug-', 6) . 'end',
        'description' => 'External subscriptions and connections with server presets.',
        'author' => 'FIREBALL CMS', 'status' => 'active', 'installed' => true, 'valid' => true,
        'version' => '4.0.0-dev.6', 'error' => '', 'load_error' => '',
    ];
    $plugins = [
        $plugin + ['update' => [
            'configured' => true, 'update_available' => true, 'remote_version' => '4.0.0-dev.7-long-release-label',
            'status' => 'ok', 'backup_file' => str_repeat('plugin-backup', 6) . '.zip',
        ]],
        array_replace($plugin, ['name' => 'Camera Archive', 'slug' => 'camera-archive', 'status' => 'inactive']) + ['update' => [
            'configured' => true, 'source_older' => true, 'remote_version' => '1.1.1',
            'status' => 'error', 'message' => str_repeat('LongDiagnosticMessage', 6),
        ]],
        array_replace($plugin, ['name' => 'Notifications', 'slug' => 'notifications', 'status' => 'inactive', 'valid' => false]),
    ];
    $catalog = [
        'plugins' => [array_replace($plugin, ['installed' => false]) + ['category' => 'network', 'local' => true]],
        'categories' => ['network' => ['label' => return_translation('admin_plugin_category_network'), 'count' => 1]],
        'category' => 'network', 'query' => 'VPN', 'total' => 1, 'checked_at' => 0, 'error' => '',
    ];
    $assets = 'file://' . implode('/', array_map('rawurlencode', explode('/', $root))) . '/public/assets/default';
    ?>
<!doctype html>
<html lang="<?= htmlSC($locale) ?>" data-bs-theme="dark" data-fb-admin-hydrated="false">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="<?= $assets ?>/icons/cartzilla-icons.min.css">
    <link rel="stylesheet" href="<?= $assets ?>/css/theme.min.css">
    <link rel="stylesheet" href="<?= $assets ?>/css/style.css">
    <link rel="stylesheet" href="<?= $assets ?>/css/admin-ui.css">
    <title>FIREBALL CMS</title>
</head>
<body class="fb-admin-body">
<?php require $root . '/app/Views/themes/default/admin/' . $screen . '.php'; ?>
</body>
</html>
    <?php
}
