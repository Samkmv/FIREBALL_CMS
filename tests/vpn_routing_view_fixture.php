<?php

declare(strict_types=1);

$project = dirname(__DIR__);
require $project . '/vendor/autoload.php';
require $project . '/plugins/vpn-manager-v2/Plugin.php';

function htmlSC(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function base_href(string $path): string { return $path; }
function return_translation(string $key): string
{
    static $language;
    $language ??= require dirname(__DIR__) . '/plugins/vpn-manager-v2/lang/ru.php';
    return $language[$key] ?? $key;
}
function get_csrf_field(): string { return '<input type="hidden" name="csrf" value="fixture">'; }
function view(): object
{
    return new class {
        public function renderPartial(string $name, array $data = []): string
        {
            return $name === 'admin/shell_open' ? '<main class="p-3"><h1>' . htmlSC($data['title']) . '</h1>' : '</main>';
        }
    };
}

echo '<!DOCTYPE html><html lang="ru" data-bs-theme="dark"><meta charset="UTF-8">';
echo '<meta name="viewport" content="width=device-width, initial-scale=1"><title>VPN routing fixture</title><style>';
foreach (['public/assets/default/bootstrap/css/bootstrap.min.css', 'public/assets/default/css/admin-ui-kit.css',
    'public/assets/default/css/admin-ui.css', 'plugins/vpn-manager-v2/assets/admin-vpn.css'] as $asset) {
    readfile($project . '/' . $asset);
}
echo '</style><body>';
$title = return_translation('vpn_manager_v2_tab_routing');
$profiles = [['id' => 1, 'name' => 'Тест маршрутизации']];
$profile = $profiles[0] + ['revision' => 1];
$balancerChoices = [['id' => 3, 'name' => 'Тестовая группа']];
$editor = new Fireball\VpnManagerV2\Services\XrayRoutingProfileService();
$configuration = $editor->normalize(['rules' => [
    ['target' => 'block', 'domains' => 'full:ads.example.test'],
    ['target' => 'vpn', 'ips' => '192.0.2.0/24'],
]]);
$preview = $configuration;
$warnings = [];
require $project . '/plugins/vpn-manager-v2/views/admin/routing.php';
echo '<script>';
readfile($project . '/plugins/vpn-manager-v2/assets/vpn-manager-v2.js');
echo '</script></body></html>';
