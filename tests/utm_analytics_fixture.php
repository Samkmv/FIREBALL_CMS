<?php

declare(strict_types=1);

use App\Services\UtmAttribution;

if (PHP_SAPI !== 'cli') {
    exit;
}

$project = dirname(__DIR__);
require $project . '/vendor/autoload.php';
$locale = $argv[1] ?? 'ru';
$screen = $argv[2] ?? 'report';
if (!in_array($locale, ['ru', 'en', 'de', 'zh-cn'], true) || !in_array($screen, ['report', 'dashboard', 'tracker'], true)) {
    throw new InvalidArgumentException('Unknown UTM fixture.');
}
$translations = require $project . '/app/Languages/' . $locale . '.php';

function return_translation(string $key): string { return $GLOBALS['translations'][$key] ?? $key; }
function print_translation(string $key): string { return htmlSC(return_translation($key)); }
function htmlSC(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function base_href(string $path): string { return $path; }
function get_alerts(): void {}
function uri_without_lang(): string { return '/campaign'; }
function site_setting(string $key, string $fallback): string { return $fallback; }
function request(): object
{
    return new class {
        public function get(string $key, mixed $default): mixed { return $default; }
    };
}
function view(): object
{
    return new class {
        public function renderPartial(string $name, array $data = []): string
        {
            if (in_array($name, ['admin/sidebar', 'admin/topbar', 'admin/mobile_bottom_nav', 'admin/command_palette'], true)) {
                return '';
            }
            extract($data);
            ob_start();
            require $GLOBALS['project'] . '/app/Views/themes/default/' . $name . '.php';
            return (string)ob_get_clean();
        }
    };
}

$target = '/catalog/' . str_repeat('extra-long-path-', 13);
$tags = array_combine(UtmAttribution::FIELDS, ['<img src=x onerror=alert(1)>', 'social', 'Лето', str_repeat('объявление', 16), '=7+2', 'summer-01']);
$series = ['labels' => ['2026-12-24', '2026-12-25', '2026-12-26'], 'entries' => [1, 0, 3], 'followups' => [5, 0, 2]];
$summary = ['entries' => 4, 'views' => 11, 'sessions' => 2, 'campaigns' => 1];
$report = [
    'scope' => ['entry' => '', 'missing' => [], 'filters' => []],
    'period' => 7, 'group' => 'combination', 'sort' => 'created_at', 'direction' => 'desc',
    'summary' => $summary, 'series' => $series,
    'group_fields' => UtmAttribution::FIELDS, 'group_total' => 1, 'groups' => [$tags + $summary], 'group_pagination' => null,
    'history' => [$tags + ['utm_entry' => 1, 'landing' => $target, 'page' => $target, 'created_at' => '2026-12-26 16:00:00']],
    'history_pagination' => null,
];
$ranges = [
    7 => $series + ['summary' => $summary, 'sources' => [['label' => '<b>Telegram</b>', 'entries' => 3]]],
    30 => $series + ['summary' => ['entries' => 10, 'views' => 24, 'sessions' => 7], 'sources' => [['label' => 'Search', 'entries' => 5]]],
    90 => $series + ['summary' => ['entries' => 12, 'views' => 32, 'sessions' => 9], 'sources' => []],
];
$assets = 'file://' . implode('/', array_map('rawurlencode', explode('/', $project))) . '/public/assets/default';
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
    <title>FIREBALL CMS · UTM</title>
</head>
<body class="fb-admin-body">
<?php if ($screen === 'report'): ?>
    <?php require $project . '/app/Views/themes/default/admin/analytics_utm.php'; ?>
<?php elseif ($screen === 'tracker'): ?>
    <script>
        history.replaceState(null, '', '?utm_source=telegram&utm_medium=social&utm_campaign=summer&utm_content=banner&utm_term=query&utm_id=42');
        navigator.sendBeacon = (url, blob) => {
            window.trackerCalls = (window.trackerCalls || 0) + 1;
            blob.text().then(text => { window.trackerPayload = JSON.parse(text); });
            return true;
        };
    </script>
    <?= (new App\Components\AnalyticsTracker())->render() ?>
<?php else: ?>
    <main class="fb-content">
        <section class="fb-dashboard-grid" data-admin-analytics
                 data-admin-analytics-payload="<?= htmlSC(json_encode(['utm' => $ranges], JSON_THROW_ON_ERROR)) ?>"
                 data-admin-analytics-i18n="<?= htmlSC(json_encode(['utmEntries' => return_translation('admin_utm_entries'),
                     'utmFollowups' => return_translation('admin_utm_followups'), 'utmMissing' => '—'], JSON_THROW_ON_ERROR)) ?>">
            <?= view()->renderPartial('admin/partials/utm_dashboard', ['utm' => $ranges]) ?>
        </section>
    </main>
<?php endif; ?>
<script src="<?= $assets ?>/vendor/chart.js/chart.umd.js"></script>
<script src="<?= $assets ?>/js/admin-analytics.js"></script>
<script src="<?= $assets ?>/js/admin-utm-generator.js"></script>
</body>
</html>
