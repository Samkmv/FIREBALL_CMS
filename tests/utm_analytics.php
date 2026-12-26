<?php

declare(strict_types=1);

use App\Repositories\UtmAnalyticsRepository;
use App\Services\AnalyticsService;
use App\Services\MigrationRunner;
use App\Services\SqlFileRunner;
use App\Services\UtmAnalyticsService;
use App\Services\UtmAttribution;
use FBL\Application;
use FBL\Cache;
use FBL\Database;
use FBL\Request;
use FBL\Session;

$scratch = realpath($argv[1] ?? '');
if (PHP_SAPI !== 'cli' || $scratch === false || !str_starts_with($scratch, __DIR__ . '/.tmp/utm-analytics-')
    || !is_file($scratch . '/db.pid') || filetype($scratch . '/db.sock') !== 'socket') {
    throw new RuntimeException('Pass an isolated, running UTM test database directory.');
}

$project = dirname(__DIR__);
$suffix = bin2hex(random_bytes(5));
$run = $scratch . '/run-' . $suffix;
foreach (['config', 'storage', 'cache', 'sessions', 'uploads', 'plugins', 'www'] as $directory) {
    mkdir($run . '/' . $directory, 0700, true);
}
symlink($project . '/config/version.php', $run . '/config/version.php');
symlink($project . '/config/migrations', $run . '/config/migrations');
require $project . '/vendor/autoload.php';
foreach ([
    'ROOT' => $project, 'CONFIG' => $run . '/config', 'APP' => $project . '/app',
    'STORAGE' => $run . '/storage', 'CACHE' => $run . '/cache', 'ERROR_LOGS' => $run . '/errors.log',
    'PATH' => 'https://example.test', 'TRUSTED_PROXIES' => [], 'MULTILANGS' => 0, 'DEFAULT_LOCALE' => 'ru',
    'SITE_NAME' => 'UTM test', 'APP_TIMEZONE' => 'UTC', 'THEME' => 'default', 'DEBUG' => 0,
    'WWW' => $run . '/www', 'PLUGINS' => $run . '/plugins', 'UPLOADS' => $run . '/uploads',
    'INSTALLED_LOCK' => $run . '/storage/installed.lock',
    'LANGS' => ['ru' => ['code' => 'ru'], 'en' => ['code' => 'en'], 'de' => ['code' => 'de'], 'zh-cn' => ['code' => 'zh-cn']],
    'ANALYTICS_SETTINGS' => ['geoip_enabled' => false],
    'PAGINATION_SETTINGS' => ['perPage' => 20, 'midSize' => 2, 'maxPages' => 7, 'tpl' => 'pagination/base'],
] as $key => $value) {
    define($key, $value);
}
date_default_timezone_set('UTC');
require $project . '/helpers/helpers.php';

ini_set('session.save_path', $run . '/sessions');
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
ini_set('session.gc_probability', '0');
$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/admin/analytics/utm';

$app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
Application::$app = $app;
$app->cache = new Cache();
$app->session = new class extends Session {
    public function __construct() {}
};
$app->request = new Request($_SERVER['REQUEST_URI']);
$app->set('lang', ['code' => 'ru']);
FBL\Language::$lang_data = require $project . '/app/Languages/ru.php';
(new ReflectionProperty(Application::class, 'installationStatus'))->setValue($app, ['state' => 'not_installed', 'errors' => []]);
$app->response = new FBL\Response();
$app->router = new FBL\Router($app->request, $app->response);
require $project . '/config/routes.php';

$dsn = 'mysql:unix_socket=' . $scratch . '/db.sock;charset=utf8mb4';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false];
$server = new PDO($dsn, 'root', '', $options);
$runner = new MigrationRunner();
$sqlRunner = new SqlFileRunner();
$migrationFile = '20261226_analytics_utm_attribution.php';
$checks = [];

function checkUtm(string $label, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks'][] = $label;
}

function recordUtm(AnalyticsService $analytics, array $payload): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $analytics->track($payload);
}

$utmRoutes = array_filter($app->router->getRoutes(), static fn(array $route): bool =>
    is_array($route['callback']) && $route['callback'][0] === App\Controllers\UtmAnalyticsController::class);
checkUtm('Report and CSV routes have authentication and administrator middleware',
    count($utmRoutes) === 2 && count(array_filter($utmRoutes, static fn(array $route): bool =>
        $route['method'] === ['GET'] && $route['middleware'] === ['auth', 'admin'])) === 2);

$database = static function (string $name, bool $emulated = false) use ($app, $server, $suffix, $options, $dsn): Database {
    $name = 'utm_' . $name . '_' . $suffix;
    $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    return $app->db = new Database(new PDO($dsn . ';dbname=' . $name, 'root', '',
        array_replace($options, [PDO::ATTR_EMULATE_PREPARES => $emulated])));
};

$db = $database('upgrade');
$sqlRunner->executeDatabase(file_get_contents($project . '/database/migrations/20260602_create_analytics_visits.sql'));
$today = date('Y-m-d H:i:s');
$db->query('INSERT INTO analytics_visits (session_id, ip, landing_page, current_page, utm_source, created_at)
    VALUES (?, ?, ?, ?, ?, ?), (?, ?, ?, ?, ?, ?)',
    ['legacy', '8.8.8.8', '/', '/old?token=hidden', ' legacy ', $today, 'plain', '8.8.8.8', '/', '/', null, $today]);
checkUtm('Before the UTM migration, the dashboard serves standard analytics',
    !UtmAnalyticsRepository::schemaAvailable() && (new AnalyticsService())->dashboardData()['utm'] === []);
recordUtm(new AnalyticsService(), ['page' => '/before-schema-update']);
checkUtm('Before the UTM migration, ordinary tracking still writes visits',
    (int)$db->query('SELECT COUNT(*) FROM analytics_visits WHERE current_page = ?', ['/before-schema-update'])->getColumn() === 1);
session_id('utm-test-after-migration');
checkUtm('Migration journal records the upgrade', $runner->run($db, [$migrationFile]) === [$migrationFile]);
$migration = require $project . '/database/migrations/' . $migrationFile;
$migration();
checkUtm('Migration can run again and keeps previous records and legacy tags',
    (int)$db->query('SELECT COUNT(*) FROM analytics_visits')->getColumn() === 3
    && $db->query('SELECT utm_source FROM analytics_visits WHERE utm_entry = 1')->getColumn() === ' legacy ');
checkUtm('Upgrade adds the attribution/time index',
    (int)$db->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'analytics_visits' AND INDEX_NAME = 'idx_utm_entry_created'")->getColumn() === 2);

$analytics = new AnalyticsService();
$tags = ['utm_source' => 'telegram', 'utm_medium' => 'social', 'utm_campaign' => 'Лето',
    'utm_content' => '<b>Баннер</b>', 'utm_term' => '=5+5', 'utm_id' => 'summer-01'];
$now = time();
checkUtm('All six UTM fields are accepted including Cyrillic',
    UtmAttribution::record($tags, '/campaign', null, $now)['visit'] === $tags + ['utm_landing_page' => '/campaign', 'utm_entry' => 1]);
checkUtm('Campaign is active until the exact inactivity cutoff',
    UtmAttribution::record([], '/', ['tags' => $tags, 'landing' => '/campaign', 'last_seen' => $now], $now + 1799)['visit']['utm_entry'] === 0
    && UtmAttribution::record([], '/', ['tags' => $tags, 'landing' => '/campaign', 'last_seen' => $now], $now + 1800)['state'] === null);
checkUtm('Malformed field values are ignored and lengths are bounded',
    UtmAttribution::value(['campaign']) === '' && UtmAttribution::value("line\nbreak") === ''
    && mb_strlen(UtmAttribution::value(str_repeat('я', 300))) === 255);
checkUtm('Localized technical pages and external URLs are excluded',
    !UtmAttribution::eligiblePath('/cms/ru/admin/analytics', '/cms', ['ru'])
    && !UtmAttribution::eligiblePath('/cms/ru/api/private', '/cms', ['ru'])
    && !UtmAttribution::eligiblePath('/ru/reset-password?token=hidden', '', ['ru'])
    && !UtmAttribution::eligiblePath('https://elsewhere.test/'));

recordUtm($analytics, ['page' => '/campaign?token=hidden'] + $tags);
$sessionId = session_id();
recordUtm($analytics, ['page' => '/ru/admin/analytics', 'utm_source' => 'bad']);
recordUtm($analytics, ['page' => '/catalog?private=hidden']);
recordUtm($analytics, ['page' => '/second', 'utm_source' => 'search']);
recordUtm($analytics, ['page' => '/third']);
session_start();
session()->set(UtmAttribution::SESSION_KEY . '.last_seen', time() - 1800);
recordUtm($analytics, ['page' => '/expired']);

$records = $db->query('SELECT * FROM analytics_visits WHERE session_id = ? ORDER BY id', [$sessionId])->get();
checkUtm('Visits use the same session and exclude admin requests', count($records) === 5);
checkUtm('Entry and follow-up are stored separately and use a campaign landing path',
    (int)$records[0]['utm_entry'] === 1 && (int)$records[1]['utm_entry'] === 0
    && array_intersect_key($records[0], $tags) == $tags && array_intersect_key($records[1], $tags) == $tags
    && $records[1]['utm_landing_page'] === '/campaign');
checkUtm('A partial replacement clears the old tags and expired visits are organic',
    $records[2]['utm_source'] === 'search' && $records[2]['utm_content'] === null
    && $records[3]['utm_landing_page'] === '/second' && $records[4]['utm_entry'] === null
    && $records[4]['utm_source'] === null);
$migration();
checkUtm('Reapplying the migration preserves inherited classifications',
    (int)$db->query('SELECT COUNT(*) FROM analytics_visits WHERE utm_entry = 0')->getColumn() === 2);

$service = new UtmAnalyticsService();
$report = $service->report(['period' => '7', 'group' => 'combination']);
checkUtm('Totals include historical entries and deduplicate attributed sessions',
    (int)$report['summary']['entries'] === 3 && (int)$report['summary']['views'] === 5
    && (int)$report['summary']['sessions'] === 2 && (int)$report['summary']['campaigns'] === 1
    && $report['group_total'] === 3 && count($report['group_fields']) === 6);
$filtered = $service->report(['period' => '7', 'group' => 'landing', 'utm_id' => 'summer-01', 'entry' => '0']);
checkUtm('History filters by campaign ID and type, and reveals no query or session information',
    (int)$filtered['summary']['views'] === 1 && $filtered['history'][0]['page'] === '/catalog'
    && $filtered['groups'][0]['landing'] === '/campaign'
    && !isset($filtered['history'][0]['session_id']) && !isset($filtered['history'][0]['ip']));
$invalid = $service->report(['utm_source' => "' OR 1=1 --", 'group' => 'bad SQL', 'sort' => 'bad SQL']);
checkUtm('Filters are bound values and unsupported grouping and sorting fall back safely',
    $invalid['group'] === 'utm_source' && $invalid['sort'] === 'created_at' && $invalid['history'] === []);
checkUtm('365-day reports include one value per date and fill missing dates with zero',
    count($service->report(['period' => '365'])['series']['labels']) === 365 && $report['series']['entries'][0] === 0);
$dashboard = $analytics->dashboardData();
checkUtm('Shared dashboard reports three periods and reuses the analytics cache',
    array_keys($dashboard['utm']) === [7, 30, 90] && $dashboard['utm'][7]['summary']['entries'] === 3
    && $dashboard['utm'][7]['summary']['views'] === 5 && $dashboard['utm'][90]['summary']['sessions'] === 2
    && $dashboard === $analytics->dashboardData());
checkUtm('Existing analytics still counts ordinary and paid visits together', $analytics->legacyStats()['page_views'] === 8);
$csv = $service->export(['period' => '7', 'group' => 'utm_term', 'utm_id' => 'summer-01']);
checkUtm('CSV accepts the same scope and neutralizes formulas including invisible prefixes',
    $csv['fields'] === ['utm_term', 'entries', 'views', 'sessions'] && count($csv['rows']) === 1
    && UtmAnalyticsService::csvCell($csv['rows'][0]['utm_term']) === "'=5+5"
    && UtmAnalyticsService::csvCell("\u{FEFF}+5") === "'\u{FEFF}+5"
    && UtmAnalyticsService::csvCell('Лето') === 'Лето');
$stream = fopen('php://memory', 'w+b');
UtmAnalyticsService::writeCsv($stream, $csv);
rewind($stream);
checkUtm('CSV bytes include BOM, translated headers and escaped formula cells',
    fread($stream, 3) === "\xEF\xBB\xBF"
    && fgetcsv($stream, separator: ',', enclosure: '"', escape: '') === ['Ключевое слово', 'Входы по UTM', 'Просмотры с UTM', 'Уникальные сессии']
    && fgetcsv($stream, separator: ',', enclosure: '"', escape: '') === ["'=5+5", '1', '2', '1']);
fclose($stream);

for ($i = 1; $i <= 24; $i++) {
    $db->query('INSERT INTO analytics_visits (session_id, ip, landing_page, current_page, utm_source, utm_entry, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?)', ['paged', '8.8.8.8', '/', "/page-{$i}", "source-{$i}", 1, $today]);
}
$_GET = ['group_page' => '2', 'history_page' => '2'];
$_SERVER['REQUEST_URI'] = '/admin/analytics/utm?group_page=2&history_page=2';
$app->request = new Request($_SERVER['REQUEST_URI']);
$page2 = $service->report(['sort' => 'utm_source', 'direction' => 'asc']);
checkUtm('Both tables paginate and preserve full totals',
    count($page2['groups']) === 7 && count($page2['history']) === 9 && $page2['group_total'] === 27);
$parameters = ['utm_campaign' => 'А & Б + C'];
$pagination = new App\Services\UtmReportPagination(30, 20, 'history_page', $parameters);
parse_str((string)parse_url($pagination->toArray()['prev_url'], PHP_URL_QUERY), $previousQuery);
checkUtm('Pagination preserves encoded values, the other table page and the history anchor',
    ($previousQuery['utm_campaign'] ?? '') === $parameters['utm_campaign'] && $previousQuery['group_page'] === '2'
    && str_ends_with($pagination->toArray()['prev_url'], '#utm-history'));
$_GET = [];
$_SERVER['REQUEST_URI'] = '/admin/analytics/utm';
$app->request = new Request($_SERVER['REQUEST_URI']);

$db = $database('fresh', true);
if (ini_get('pdo_mysql.default_socket') !== $scratch . '/db.sock') {
    throw new RuntimeException('Pass -d pdo_mysql.default_socket=<test directory>/db.sock so the installer connects only to the fixture.');
}
$installed = (new App\Services\InstallService())->install([
    'db' => ['host' => 'localhost', 'database' => 'utm_fresh_' . $suffix, 'username' => 'root', 'charset' => 'utf8mb4'],
    'site' => ['name' => 'UTM test', 'url' => 'https://example.test', 'timezone' => 'Europe/Moscow'],
    'admin' => ['login' => 'creator', 'email' => 'creator@example.test', 'password' => 'Only-for-the-UTM-test',
        'password_confirmation' => 'Only-for-the-UTM-test'],
    'locale' => 'ru',
]);
checkUtm('Clean CMS installation and all registered migrations agree',
    !empty($installed['ok']) && is_file(INSTALLED_LOCK)
    && $runner->run($db) === [] && (int)$service->report([])['summary']['views'] === 0);

class UtmRedirect extends RuntimeException {}
$app->response = new class extends FBL\Response {
    public function redirect($url = '') { throw new UtmRedirect((string)$url); }
};
session()->remove('user');
try {
    (new FBL\Middleware\Auth())->handle();
    throw new RuntimeException('Guest was not redirected.');
} catch (UtmRedirect $redirect) {
    checkUtm('Authentication middleware redirects guests', str_ends_with($redirect->getMessage(), '/login'));
}
session()->set('user', ['id' => 1, 'role' => 'user']);
try {
    (new FBL\Middleware\Admin())->handle();
    throw new RuntimeException('Non-admin was not redirected.');
} catch (UtmRedirect $redirect) {
    checkUtm('Administrator middleware denies ordinary users', str_ends_with($redirect->getMessage(), '/profile'));
}
session()->set('user', ['id' => 1, 'role' => 'admin']);
(new FBL\Middleware\Admin())->handle();

foreach (array_keys(LANGS) as $locale) {
    $strings = require $project . "/app/Languages/{$locale}.php";
    foreach ([...UtmAttribution::FIELDS, 'title', 'entries', 'views', 'sessions', 'generator', 'export', 'history'] as $key) {
        checkUtm("{$locale} includes {$key}", !empty($strings['admin_utm_' . $key]));
    }
}

echo 'PASS: ' . count($checks) . " UTM integration checks.\n";
