<?php

declare(strict_types=1);

use Fireball\CameraArchive\Archive;
use Fireball\CameraArchive\AdminController;
use Fireball\CameraArchive\MediaResponse;
use Fireball\CameraArchive\Sources;
use Fireball\Subscriptions\Services\AccessService;
use Fireball\Subscriptions\Services\MediaTokenService;
use Fireball\Subscriptions\Support\SubscriptionStatus;

date_default_timezone_set('Europe/Moscow');
define('CHAT_ENCRYPTION_KEY', str_repeat('camera-archive-test-', 4));
define('PAGINATION_SETTINGS', ['perPage' => 25, 'midSize' => 2, 'maxPages' => 7, 'tpl' => 'pagination/base']);
require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/plugins/subscriptions/Plugin.php';
require dirname(__DIR__) . '/plugins/camera-archive/Plugin.php';

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function add_filter(string $event, callable $callback): void
{
    $GLOBALS['archiveTestHooks'][$event][] = $callback;
}

function apply_filters(string $event, mixed $value, mixed ...$args): mixed
{
    foreach ($GLOBALS['archiveTestHooks'][$event] ?? [] as $callback) {
        $value = $callback($value, ...$args);
    }
    return $value;
}

function plugin_setting(string $plugin, string $key, mixed $default = null): mixed { return $default; }
function base_url(string $path): string { return $path; }
function base_href(string $path): string { return $path; }
function htmlSC(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function return_translation(string $key): string { return $GLOBALS['archiveTestLang'][$key] ?? $key; }
function print_translation(string $key): string { return htmlSC(return_translation($key)); }
function get_csrf_field(): string { return '<input type="hidden" name="csrf_token" value="fixture">'; }
function abort(): never { response()->text('', 404); }
function session(): FBL\Session
{
    return new class extends FBL\Session {
        public function __construct() {}
    };
}
function get_user(): array { return ['id' => (int)($_COOKIE['fixture-user'] ?? 0)]; }
function get_route_param(string $key): string { return $GLOBALS['archiveTestParams'][$key] ?? ''; }
function request(): FBL\Request { return new FBL\Request((string)$_SERVER['REQUEST_URI']); }
function response(): FBL\Response { return new FBL\Response(); }

function view(): object
{
    return new class {
        public function renderPartial(string $name, array $data = []): string
        {
            if ($name === 'admin/shell_open' || $name === 'admin/shell_close') {
                return $name === 'admin/shell_open' ? ($data['actions'] ?? '') : '';
            }
            extract($data, EXTR_SKIP);
            ob_start();
            require dirname(__DIR__) . '/app/Views/themes/default/' . $name . '.php';
            return (string)ob_get_clean();
        }
    };
}

function plugin_view(string $slug, string $view, array $data): string
{
    extract($data, EXTR_SKIP);
    ob_start();
    require dirname(__DIR__) . "/plugins/{$slug}/views/{$view}.php";
    return (string)ob_get_clean();
}

final class ArchiveTestDatabase extends FBL\Database
{
    public SQLite3 $sqlite;
    private SQLite3Result $result;

    public function __construct()
    {
        $this->sqlite = new SQLite3(':memory:');
        $this->sqlite->enableExceptions(true);
    }

    public function query(string $sql, array $params = []): static
    {
        $statement = $this->sqlite->prepare($sql);
        foreach ($params as $index => $param) {
            $statement->bindValue($index + 1, $param);
        }
        $this->result = $statement->execute();
        return $this;
    }

    public function get(): array
    {
        $rows = [];
        while ($row = $this->result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        return $rows;
    }

    public function getOne(): array|false
    {
        return $this->result->fetchArray(SQLITE3_ASSOC);
    }

    public function getInsertId(): string
    {
        return (string)$this->sqlite->lastInsertRowID();
    }
}

function db(): ArchiveTestDatabase { return $GLOBALS['archiveTestDb']; }

function fixtures(int $now, string $scratch): array
{
    define('ROOT', $scratch . '/cms');
    define('WWW', ROOT . '/public');
    define('CAMERA_ARCHIVE_DIRECTORY', $scratch . '/private');
    $_SERVER['DOCUMENT_ROOT'] = WWW;
    $GLOBALS['archiveTestLang'] = require dirname(__DIR__) . '/plugins/camera-archive/lang/en.php';
    $GLOBALS['archiveTestDb'] = $database = new ArchiveTestDatabase();
    $database->sqlite->exec("
        CREATE TABLE subscriptions (user_id INTEGER, plan_id INTEGER, status TEXT, starts_at TEXT, ends_at TEXT, archive_starts_at TEXT, archived_at TEXT);
        CREATE TABLE subscription_plan_permissions (plan_id INTEGER, permission_key TEXT, permission_value TEXT);
        CREATE TABLE subscription_plan_resources (id INTEGER PRIMARY KEY, plan_id INTEGER, resource_type TEXT, resource_id TEXT, can_view INTEGER, can_download INTEGER, archive_days INTEGER, max_fragment_minutes INTEGER);
        CREATE TABLE camera_archive_recorders (
            id INTEGER PRIMARY KEY, name TEXT, host TEXT, sdk_port INTEGER DEFAULT 37777, timezone TEXT DEFAULT 'Europe/Moscow',
            username TEXT DEFAULT '', password_encrypted TEXT DEFAULT '', enabled INTEGER,
            city TEXT DEFAULT '', street TEXT DEFAULT '', house TEXT DEFAULT ''
        );
        CREATE TABLE camera_archive_channels (
            id INTEGER PRIMARY KEY, recorder_id INTEGER, channel INTEGER, name TEXT, local_archive_id INTEGER, enabled INTEGER,
            city TEXT DEFAULT '', street TEXT DEFAULT '', house TEXT DEFAULT '',
            UNIQUE (recorder_id, channel), UNIQUE (local_archive_id)
        );
        INSERT INTO subscription_plan_permissions VALUES
            (1, 'camera_archive.view', 'true'), (2, 'camera_archive.view', 'true'), (2, 'camera_archive.download', 'true'),
            (3, 'camera_archive.view', 'true');
        INSERT INTO subscription_plan_resources VALUES
            (1, 2, 'camera_group', '7', 1, 1, 1, 5), (2, 2, 'camera', '13', 0, 0, NULL, NULL);
        INSERT INTO camera_archive_recorders (id, name, host, enabled, city, street, house)
            VALUES (7, 'City', '', 1, 'Тестоград', 'Берёзовая', '24'), (8, 'Closed', '', 0, '', '', '');
        INSERT INTO camera_archive_channels (id, recorder_id, channel, name, local_archive_id, enabled, city, street, house)
            VALUES (1000012, 7, 1, 'Main square', 12, 1, '', '', ''), (1000013, 7, 2, 'Entrance', 13, 1, 'Тестоград', 'Берёзовая', '25'),
                (1000014, 8, 3, 'Disabled', 14, 1, '', '', '');
    ");
    $moment = static fn(?int $offset): ?string => $offset === null ? null : date('Y-m-d H:i:s', $now + $offset);
    foreach ([
        [1, 1, 'active', -600, 86400, null, null],
        [2, 1, 'expired', -86400, -600, null, null],
        [2, 2, 'active', -600, 86400, null, null],
        [3, 1, 'expired', -86400, -1200, null, null],
        [3, 2, 'active', -600, 86400, null, null],
        [4, 1, 'active', -86400, 86400, -600, null],
        [5, 2, 'grace_period', -86400, -60, null, null],
        [6, 1, 'cancelled', -20 * 86400, 86400, null, null],
        [7, 1, 'active', -86400, 86400, null, -60],
        [8, 1, 'pending', 60, 86400, null, null],
        [9, 3, 'active', -86400, null, null, null],
        [9, 2, 'active', -600, 86400, null, null],
    ] as [$user, $plan, $status, $start, $end, $archiveStart, $archived]) {
        $database->query('INSERT INTO subscriptions VALUES (?, ?, ?, ?, ?, ?, ?)', [
            $user, $plan, $status, $moment($start), $moment($end), $moment($archiveStart), $moment($archived),
        ]);
    }

    (new FireballPluginCameraArchive())->boot();
    return [
        'yesterday' => ($now - 86400) . '-' . ($now - 86340),
        'early' => ($now - 900) . '-' . ($now - 840),
        'crossing' => ($now - 610) . '-' . ($now - 590),
        'allowed' => ($now - 600) . '-' . ($now - 540),
        'future' => ($now - 10) . '-' . ($now + 60),
        'link' => ($now - 530) . '-' . ($now - 510),
    ];
}

// Serve the actual plugin routes and templates, with isolated CMS dependencies.
if (PHP_SAPI === 'cli-server') {
    $scratch = (string)getenv('FIREBALL_ARCHIVE_TEST_SCRATCH');
    fixtures((int)getenv('FIREBALL_ARCHIVE_TEST_NOW'), $scratch);
    $router = new class {
        public array $routes = [];
        public function get(string $path, callable|array $callback): self { return $this->add($path, $callback, ['GET']); }
        public function post(string $path, callable|array $callback): self { return $this->add($path, $callback, ['POST']); }
        public function add(string $path, callable|array $callback, array $methods): self
        {
            $this->routes[] = [$path, $callback, $methods, []];
            return $this;
        }
        public function middleware(array $types): void { $this->routes[array_key_last($this->routes)][3] = $types; }
    };
    require dirname(__DIR__) . '/plugins/camera-archive/routes.php';
    foreach ($router->routes as [$route, $callback, $methods, $middleware]) {
        if (!in_array($_SERVER['REQUEST_METHOD'], $methods, true)
            || !preg_match("~^{$route}$~D", (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $matches)) {
            continue;
        }
        if (in_array('auth', $middleware, true) && get_user()['id'] <= 0) {
            response()->text('', 401);
        }
        if (in_array('admin', $middleware, true) && get_user()['id'] !== 99) {
            response()->text('', 403);
        }
        $GLOBALS['archiveTestParams'] = $matches;
        if (is_array($callback)) {
            $callback[0] = new $callback[0]();
        }
        echo $callback();
        return;
    }
    response()->text('', 404);
}

function clipPath(string $id, int $camera = 12): string
{
    $from = (int)strtok($id, '-');
    return CAMERA_ARCHIVE_DIRECTORY . '/' . $camera . '/' . gmdate('Y-m-d', $from) . '/' . $id . '.mp4';
}

function removeScratch(string $directory): void
{
    foreach (new FilesystemIterator($directory) as $entry) {
        if (!$entry->isLink() && $entry->isDir()) {
            removeScratch($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($directory);
}

$testRoot = __DIR__ . '/.tmp';
if (!is_dir($testRoot)) {
    mkdir($testRoot, 0700);
}
$scratch = $testRoot . '/camera-archive-' . bin2hex(random_bytes(6));
mkdir($scratch . '/cms/public', 0700, true);
$now = time();
$server = null;
try {
    $clips = fixtures($now, $scratch);
    $payload = 'archive-bytes-fixture';
    foreach ($clips as $key => $id) {
        $path = clipPath($id);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        if ($key === 'link') {
            symlink(clipPath($clips['early']), $path);
        } else {
            file_put_contents($path, $payload);
        }
    }
    mkdir(CAMERA_ARCHIVE_DIRECTORY . '/13');
    mkdir(CAMERA_ARCHIVE_DIRECTORY . '/14');

    $archive = FireballPluginCameraArchive::archive();
    verify($archive !== null && FireballPluginCameraArchive::ready(), 'Private source can be opened.');
    verify(Archive::open(WWW, [ROOT, WWW]) === null, 'Public source is rejected.');
    verify(Archive::open(CAMERA_ARCHIVE_DIRECTORY, [$scratch]) === null, 'Document root containment is rejected.');
    verify(array_keys(Fireball\CameraArchive\Sources::cameras()) === [12, 13], 'Only cameras at enabled sites are listed.');
    verify($archive->clipFile(12, $clips['link']) === null, 'Linked files are rejected.');
    verify($archive->clipFile(12, '../clip') === null, 'Noncanonical clip IDs are rejected.');
    verify($archive->clipFile(12, $clips['allowed']) === clipPath($clips['allowed']), 'Canonical file is resolved.');
    verify(isset($archive->clips(12, $now - 86400, $now)[$clips['allowed']]), 'Day lookup returns recorded intervals.');
    verify(apply_filters('profile_menu', [], ['id' => 1])[0]['href'] === '/profile/camera-archive', 'Archive appears in the profile menu.');

    $access = new AccessService();
    $allowed = static function (int $user, string $key, string $permission = 'camera_archive.view', string $camera = '12') use ($access, $clips): bool {
        $clip = Archive::interval($clips[$key]);
        return AccessService::archiveContains($access->archiveWindows($user, $camera, $permission), $clip['from'], $clip['to']);
    };
    verify(!$allowed(1, 'yesterday') && !$allowed(1, 'early'), 'A new subscriber cannot view older recordings.');
    verify(!$allowed(1, 'crossing') && $allowed(1, 'allowed'), 'Whole clip must fit the activation boundary.');
    verify(!$allowed(1, 'future'), 'An unfinished clip is denied.');
    verify($allowed(2, 'early') && !$allowed(3, 'early'), 'Adjacent plans preserve coverage and gaps reset it.');
    verify(!$allowed(4, 'early') && $allowed(4, 'allowed'), 'Same-row reactivation resets the archive boundary.');
    verify(!$allowed(5, 'allowed') && !$allowed(7, 'allowed') && !$allowed(8, 'allowed'), 'Expired, archived and future subscriptions are denied.');
    verify(!$allowed(1, 'allowed', 'camera_archive.download') && $allowed(2, 'allowed', 'camera_archive.download'), 'Download requires its own permission.');
    verify(!$allowed(2, 'allowed', 'camera_archive.view', '13'), 'Specific camera deny overrides the group.');
    verify($allowed(9, 'allowed', 'camera_archive.download'), 'A second active plan can grant archive download.');
    verify($access->archiveWindows(6, '12')[0]['from'] >= $now - 7 * 86400, 'Global retention narrows long subscriptions.');
    $activation = date('Y-m-d H:i:s', $now);
    verify(SubscriptionStatus::archiveContinuesAt(['status' => 'active', 'starts_at' => date('Y-m-d H:i:s', $now - 60), 'ends_at' => $activation], $activation), 'A renewal at the exact end is continuous.');

    $tokens = new MediaTokenService();
    $context = ['from' => date(DATE_ATOM, $now - 600), 'to' => date(DATE_ATOM, $now - 540)];
    $token = $tokens->issue(2, 'camera_archive.view', 'camera_archive', '12', $context);
    verify($tokens->verify($token, 2, 'camera_archive', '12') !== null, 'Token covers an authorized interval.');
    verify($tokens->verify($token, 3, 'camera_archive', '12') === null
        && $tokens->verifyForResource($token, 'camera_archive', '13') === null, 'Token is bound to subscriber and camera.');
    foreach ([
        ['12', ['from' => date(DATE_ATOM, $now - 86400)] + $context, 1],
        ['13', ['camera_id' => '12', 'camera_group_ids' => ['7']] + $context, 2],
    ] as [$camera, $claims, $subscriber]) {
        try {
            $tokens->issue($subscriber, 'camera_archive.view', 'camera_archive', $camera, $claims);
            $denied = false;
        } catch (RuntimeException) {
            $denied = true;
        }
        verify($denied, 'Token service rejects out-of-window intervals and a substituted camera.');
    }

    verify(MediaResponse::range('bytes=0-2', 10) === [0, 2], 'Bounded byte range.');
    verify(MediaResponse::range('bytes=5-', 10) === [5, 9], 'Open-ended byte range.');
    verify(MediaResponse::range('bytes=-3', 10) === [7, 9], 'Suffix byte range.');
    verify(MediaResponse::range('bytes=99-', 10) === null, 'Invalid byte range.');

    $_COOKIE['fixture-user'] = '1';
    $_SERVER['REQUEST_URI'] = '/profile/camera-archive';
    $_GET['camera'] = '12';
    $_GET['day'] = date('Y-m-d', $now - 600);
    $html = (new Fireball\CameraArchive\ArchiveController())->index();
    verify(str_contains($html, '/play/12/' . $clips['allowed'] . '.mp4')
        && str_contains($html, 'data-archive-player') && !str_contains($html, $clips['crossing']) && !str_contains($html, '/download/'), 'The profile shows only eligible clips and actions.');
    verify(str_contains($html, '<optgroup label=') && str_contains($html, 'data-archive-picker')
        && str_contains($html, 'data-play-url="/profile/camera-archive/play/12/' . $clips['allowed'] . '.mp4"'),
        'Eligible clips are grouped by hour and carry a protected URL for switching without reloading the day.');
    $startOfDay = strtotime($_GET['day']);
    $allowed = Archive::interval($clips['allowed']);
    if ($allowed['from'] >= $startOfDay) {
        $_GET['slot'] = (string)intdiv($allowed['from'] - $startOfDay, 600);
        $windowHtml = (new Fireball\CameraArchive\ArchiveController())->index();
        verify(str_contains($windowHtml, 'name="slot" value="' . $_GET['slot'] . '"')
            && str_contains($windowHtml, $clips['allowed']) && !str_contains($windowHtml, $clips['crossing']),
            'A 10-minute window keeps its selection without widening media access.');
        unset($_GET['slot']);
    }
    $_GET['day'] = date('Y-m-d', $now - 86400 * 2);
    verify(str_contains((new Fireball\CameraArchive\ArchiveController())->index(), 'outside your archive window'), 'Earlier calendar dates are rejected on the server.');

    $admin = new AdminController();
    $_GET = ['search' => 'БЕРЁЗОВАЯ, 24'];
    $_SERVER['REQUEST_URI'] = '/admin/camera-archive?search=' . urlencode($_GET['search']);
    $recorderHtml = $admin->index();
    verify(str_contains($recorderHtml, 'data-admin-table-search')
        && str_contains($recorderHtml, 'data-ajax-table="camera-archive-recorders"')
        && str_contains($recorderHtml, '/recorders/7') && !str_contains($recorderHtml, '/recorders/8')
        && !str_contains($recorderHtml, 'Main square'), 'Recorder search matches Cyrillic address and renders an independent CMS table.');
    $GLOBALS['archiveTestParams'] = ['section' => 'cameras'];
    $_SERVER['REQUEST_URI'] = '/admin/camera-archive/cameras?search=' . urlencode($_GET['search']);
    $cameraHtml = $admin->index();
    verify(str_contains($cameraHtml, 'data-ajax-table="camera-archive-cameras"')
        && str_contains($cameraHtml, 'Main square') && !str_contains($cameraHtml, 'Entrance')
        && str_contains($cameraHtml, 'href="/admin/camera-archive/recorders/7">City'),
        'Camera search uses the inherited address and links to the owning recorder.');
    $_GET['search'] = '25';
    verify(str_contains($admin->index(), 'Entrance'), 'A camera with an explicit address can be found under its own house.');
    $_GET['search'] = 'Closed';
    verify(str_contains($admin->index(), 'Recorder disabled'), 'An enabled camera under a disabled recorder is shown as unavailable.');

    $connection = ['name' => 'Test Dahua', 'source_type' => 'dahua', 'host' => '192.0.2.17', 'sdk_port' => '37777',
        'timezone' => 'Europe/Moscow', 'username' => 'fixture', 'enabled' => '1'];
    $newRecorder = Sources::saveRecorder($connection + ['password' => 'test-secret', 'city' => 'Город', 'street' => 'Улица', 'house' => '17А']);
    $saved = Sources::recorder($newRecorder);
    verify($saved !== null && $saved['password_encrypted'] !== 'test-secret'
        && Sources::address($saved) === 'Город, Улица, 17А', 'Recorder creation stores structured address and encrypted credentials.');
    Sources::saveRecorder(['id' => $newRecorder, 'name' => 'East'] + $connection);
    $savedAgain = Sources::recorder($newRecorder);
    verify($savedAgain['name'] === 'East' && $savedAgain['password_encrypted'] === $saved['password_encrypted']
        && Sources::address($savedAgain) === 'Город, Улица, 17А', 'Editing a recorder preserves its saved password and address when omitted.');
    Sources::saveChannel(['recorder_id' => $newRecorder, 'channel' => '1', 'name' => 'Fresh camera', 'enabled' => '1']);
    $newCamera = Sources::channel((int)db()->getInsertId());
    verify($newCamera['recorder_id'] === $newRecorder && $newCamera['local_archive_id'] === null,
        'A Dahua camera is attached to the selected recorder without a directory ID.');
    Sources::saveChannel(['id' => $newCamera['id'], 'recorder_id' => $newRecorder, 'channel' => '2', 'name' => 'Renamed camera',
        'city' => 'Город', 'street' => 'Улица', 'house' => '18']);
    verify(Sources::address(Sources::channel($newCamera['id'])) === 'Город, Улица, 18', 'Camera editing saves a building override under the same ID.');
    try {
        Sources::saveChannel(['id' => $newCamera['id'], 'recorder_id' => 7, 'channel' => '1', 'name' => 'Wrong parent', 'local_archive_id' => '777']);
        verify(false, 'A camera ID cannot be reassigned to a different recorder through the form.');
    } catch (InvalidArgumentException) {
        verify(Sources::channel($newCamera['id'])['recorder_id'] === $newRecorder, 'Rejected reassignment preserves the camera association.');
    }
    try {
        Sources::saveRecorder(['id' => $newRecorder, 'house' => '19'] + $connection);
        verify(false, 'An incomplete address cannot be saved.');
    } catch (InvalidArgumentException) {
        verify(Sources::address(Sources::recorder($newRecorder)) === 'Город, Улица, 17А', 'An invalid address leaves the saved fields intact.');
    }
    $GLOBALS['archiveTestParams'] = ['section' => 'recorders', 'id' => (string)$newRecorder];
    $editorHtml = $admin->editor();
    verify(str_contains($editorHtml, 'Password saved') && !str_contains($editorHtml, $saved['password_encrypted'])
        && !str_contains($editorHtml, 'test-secret') && str_contains($editorHtml, '/admin/camera-archive/test'),
        'Recorder editor retains the archive check and keeps password material out of its response.');

    if (in_array('--http', $argv, true)) {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        verify($socket !== false, 'Test requires a loopback socket.');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $server = proc_open(
            [PHP_BINARY, '-n', '-d', "session.save_path={$scratch}", '-d', "sys_temp_dir={$scratch}", '-S', $address, '-t', WWW, __FILE__],
            [0 => ['pipe', 'r'], 1 => ['file', $scratch . '/stdout', 'a'], 2 => ['file', $scratch . '/stderr', 'a']],
            $pipes,
            null,
            ['FIREBALL_ARCHIVE_TEST_SCRATCH' => $scratch, 'FIREBALL_ARCHIVE_TEST_NOW' => (string)$now]
        );
        verify(is_resource($server), 'PHP HTTP fixture must start.');
        fclose($pipes[0]);
        $http = static function (string $path, int $user, array $headers = [], bool $head = false, ?array $form = null) use ($address): array {
            $request = curl_init('http://' . $address . $path);
            curl_setopt_array($request, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_NOBODY => $head,
                CURLOPT_HTTPHEADER => $headers, CURLOPT_COOKIE => 'fixture-user=' . $user,
                CURLOPT_TIMEOUT => 3,
            ]);
            if ($form !== null) {
                curl_setopt($request, CURLOPT_POSTFIELDS, http_build_query($form));
            }
            $data = curl_exec($request);
            $info = curl_getinfo($request);
            return [$info['http_code'], substr((string)$data, 0, $info['header_size']), substr((string)$data, $info['header_size'])];
        };
        $route = '/profile/camera-archive';
        for ($attempt = 0; $attempt < 30 && $http($route, 0)[0] === 0; $attempt++) {
            usleep(50000);
        }
        $play = $route . '/play/12/';
        $download = $route . '/download/12/' . $clips['allowed'] . '.mp4';
        verify($http($route, 0)[0] === 401, 'Profile route is authenticated.');
        verify($http($play . $clips['allowed'] . '.mp4', 0)[0] === 401, 'Media route is authenticated.');
        verify($http($play . $clips['crossing'] . '.mp4', 1, ['Range: bytes=0-3'])[0] === 403, 'A range request cannot retrieve an out-of-window clip.');
        [$status, $headers, $body] = $http($play . $clips['allowed'] . '.mp4', 1, ['Range: bytes=0-3']);
        verify($status === 206 && $body === 'arch' && str_contains($headers, 'Content-Range: bytes 0-3/')
            && str_contains($headers, 'no-store'), 'Authorized range response contains exactly the requested bytes and forbids caching.');
        verify($http($play . $clips['allowed'] . '.mp4', 1, ['Range: bytes=99-'])[0] === 416, 'Unsatisfiable range returns 416.');
        [$status, $headers, $body] = $http($play . $clips['allowed'] . '.mp4', 1, [], true);
        verify($status === 200 && $body === '' && str_contains($headers, 'Content-Length: ' . strlen($payload)), 'HEAD returns metadata without a body.');
        verify($http($download, 1)[0] === 403, 'Direct download checks the download permission.');
        [$status, $headers, $body] = $http($download, 2);
        verify($status === 200 && $body === $payload && str_contains($headers, 'Content-Disposition: attachment'), 'Authorized MP4 download.');
        verify($http($play . $clips['link'] . '.mp4', 1)[0] === 404, 'A symlink is unavailable from the media route.');
        $windowId = ($now - 1200) . '-' . ($now - 600);
        $windowPlay = $route . '/window/play/12/' . $windowId . '.mp4';
        verify($http($windowPlay, 0)[0] === 401 && $http($windowPlay, 1, ['Range: bytes=0-3'])[0] === 403,
            'Combined exports require authentication and authorization for the entire window.');
        verify($http($route . '/window/download/12/' . $windowId . '.mp4', 1)[0] === 403,
            'Combined MP4 downloads require the separate download permission.');
        verify($http('/plugins/camera-archive/assets/archive.js', 0)[0] === 200, 'Archive JavaScript is served by the asset route.');
        $adminRoute = '/admin/camera-archive';
        verify($http($adminRoute, 0)[0] === 401 && $http($adminRoute . '/cameras', 1)[0] === 403,
            'Archive administration requires an authenticated administrator.');
        foreach (['', '/cameras', '/recorders/new', '/recorders/7', '/cameras/new?recorder=7', '/cameras/1000012', '/settings'] as $path) {
            verify($http($adminRoute . $path, 99)[0] === 200, 'Admin section or form responds for ' . $path);
        }
        [$status, , $cameraResults] = $http($adminRoute . '/cameras?recorder=7&search=' . urlencode('БЕРЁЗОВАЯ 24'), 99,
            ['X-Requested-With: XMLHttpRequest']);
        verify($status === 200 && str_contains($cameraResults, 'Main square') && !str_contains($cameraResults, 'Entrance')
            && str_contains($cameraResults, 'data-admin-table-results'), 'AJAX search honors both the address and recorder filters.');
        verify($http($adminRoute . '/recorders/99999', 99)[0] === 404, 'A missing recorder returns 404.');
        verify($http('/plugins/camera-archive/assets/admin.js', 99)[0] === 200, 'Admin form JavaScript is served by the asset route.');
        $cameraForm = ['csrf_token' => 'fixture', 'recorder_id' => 7, 'channel' => 3, 'name' => 'New local camera', 'local_archive_id' => 55];
        [$status, $headers] = $http($adminRoute . '/channel', 99, form: $cameraForm);
        verify($status === 302 && str_contains($headers, "Location: {$adminRoute}/cameras\r\n"), 'Saving a camera redirects to the camera list.');
        [$status, $headers] = $http($adminRoute . '/channel', 99, form: ['local_archive_id' => ''] + $cameraForm);
        verify($status === 302 && str_contains($headers, "Location: {$adminRoute}/cameras/new\r\n"), 'An invalid camera submission returns to its form.');
        echo "PASS: authenticated archive HTTP routes and byte ranges.\n";
    }

    echo "PASS: archive access, media, profile and admin tables, source forms and address associations.\n";
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    removeScratch($scratch);
}
