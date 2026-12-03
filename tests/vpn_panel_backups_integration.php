<?php

declare(strict_types=1);

require dirname(__DIR__) . '/config/config.php';
require ROOT . '/vendor/autoload.php';
require HELPERS . '/helpers.php';
require ROOT . '/plugins/vpn-manager-v2/Plugin.php';

use Fireball\VpnManagerV2\Clients\ThreeXuiClient;
use Fireball\VpnManagerV2\DTO\ThreeXuiHttpResponse;
use Fireball\VpnManagerV2\DTO\ThreeXuiServerConfig;
use Fireball\VpnManagerV2\Exceptions\ThreeXuiResponseException;
use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Repositories\PanelBackupRepository;
use Fireball\VpnManagerV2\Repositories\PanelBackupScheduleRepository;
use Fireball\VpnManagerV2\Jobs\VpnV2PanelBackupsJob;
use Fireball\VpnManagerV2\Services\PanelBackupService;
use Fireball\VpnManagerV2\Support\SecretCipher;

$dsn = (string)getenv('FIREBALL_VPN_TEST_DSN');
$socket = realpath(sys_get_temp_dir() . '/../m.sock');
if ($socket === false || !str_starts_with($socket, ROOT . '/tests/.tmp/')
    || $dsn !== 'mysql:unix_socket=' . $socket . ';dbname=vpn_safe_fixture;charset=utf8mb4') {
    throw new RuntimeException('An isolated MySQL test socket and fixture database are required.');
}
$app = new FBL\Application(false);
$app->db = new FBL\Database(new PDO($dsn, 'root', '', [
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]));
FBL\Language::registerPluginLanguage('vpn-manager-v2', ROOT . '/plugins/vpn-manager-v2/lang');

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$file = tempnam(sys_get_temp_dir(), 'panel-');
if ($file === false) {
    throw new RuntimeException('Could not create SQLite fixture');
}
$serverId = 0;
try {
    $sqlite = new SQLite3($file);
    $sqlite->exec("CREATE TABLE fixture (message TEXT); INSERT INTO fixture VALUES ('fixture-data-marker');");
    $sqlite->close();
    $bytes = (string)file_get_contents($file);
    $token = SecretCipher::encrypt('fixture-transport-token');
    db()->query(
        "INSERT INTO vpn_v2_servers (name, code, panel_url, auth_type, encrypted_token, country_code, status,
            is_enabled, verify_ssl, api_version, created_at, updated_at)
         VALUES ('Backup test', 'backup-test', 'https://backup.example.invalid', 'token', ?, 'DE',
            'online', 1, 1, '3.12.0', NOW(), NOW())",
        [$token]
    );
    $serverId = (int)db()->getInsertId();
    $requests = [];
    $mode = 'valid';
    $service = new PanelBackupService(static function (ThreeXuiServerConfig $config) use ($bytes, &$requests, &$mode, $check): ThreeXuiClient {
        return new ThreeXuiClient($config, static function (string $method, string $url) use (
            $bytes, &$requests, &$mode, $check
        ): ThreeXuiHttpResponse {
            $check($method === 'GET', 'Backup attempted to modify the panel');
            $path = parse_url($url, PHP_URL_PATH);
            $requests[] = $path;
            if ($path === '/panel/api/inbounds/list') {
                return new ThreeXuiHttpResponse(200, 'application/json', '{"success":true,"obj":[]}');
            }
            $check($path === '/panel/api/server/getDb', 'Backup used an unexpected API');
            return $mode === 'valid'
                ? new ThreeXuiHttpResponse(200, 'application/octet-stream', $bytes)
                : new ThreeXuiHttpResponse(200, 'application/octet-stream', substr($bytes, 0, -1));
        });
    });

    $id = $service->create($serverId, null);
    $repository = new PanelBackupRepository();
    $record = $repository->find($serverId, $id);
    $check($record !== null && $record['backup_format'] === 'SQLite'
        && $record['panel_version'] === '3.12.0' && (int)$record['size_bytes'] === strlen($bytes)
        && $record['checksum'] === hash('sha256', $bytes) && str_starts_with($record['encrypted_payload'], 'v3.')
        && !str_contains($record['encrypted_payload'], 'fixture-data-marker'), 'Backup bytes or metadata were invalid');
    $service->verify($serverId, $id);
    $export = $service->export($serverId, $id, 0);
    $check($export['data'] === $bytes && str_ends_with($export['filename'], '.db'), 'Verified export differs from the source');
    $check($requests === ['/panel/api/inbounds/list', '/panel/api/server/getDb'],
        'Verification made additional panel requests');
    try {
        $service->verify($serverId + 1, $id);
        throw new RuntimeException('A different server accessed the backup');
    } catch (ValidationException) {
    }
    try {
        $service->create($serverId, null);
        throw new RuntimeException('Immediate repeated download was accepted');
    } catch (ValidationException) {
        $check(count($requests) === 2, 'Rate-limited backup contacted the panel');
    }

    db()->query("UPDATE vpn_v2_panel_backups SET encrypted_payload = 'v3.bad' WHERE id = ?", [$id]);
    try {
        $service->verify($serverId, $id);
        throw new RuntimeException('Tampering was accepted');
    } catch (ValidationException) {
    }
    db()->query('UPDATE vpn_v2_panel_backups SET created_at = DATE_SUB(NOW(), INTERVAL 31 DAY) WHERE id = ?', [$id]);
    $mode = 'truncated';
    try {
        $service->create($serverId, null);
        throw new RuntimeException('Truncated backup was accepted');
    } catch (ValidationException) {
        $check(count($repository->recent($serverId)) === 1, 'Failed backup removed or replaced an existing copy');
    }
    $mode = 'valid';
    $service->create($serverId, null);
    $list = $repository->recent($serverId);
    $check(count($list) === 1 && $list[0]['id'] !== $id && !isset($list[0]['encrypted_payload']),
        'Retention or metadata-only list failed');

    $schedule = new PanelBackupScheduleRepository();
    $schedule->save($serverId, 6, 7);
    $job = new VpnV2PanelBackupsJob($service);
    $check($job->handle()['completed'] === 0, 'Backup ran ahead of schedule');
    db()->query('UPDATE vpn_v2_panel_backups SET created_at = DATE_SUB(NOW(), INTERVAL 8 DAY) WHERE server_id = ?', [$serverId]);
    db()->query('UPDATE vpn_v2_panel_backup_schedules SET next_attempt_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE)
                  WHERE server_id = ?', [$serverId]);
    $check($job->handle() === ['completed' => 1, 'failed' => 0] && $schedule->find($serverId)['last_status'] === 'completed'
        && count($repository->recent($serverId)) === 1, 'Due backup or custom retention failed');
    $check($job->handle()['completed'] === 0, 'Scheduled backup ran twice');

    db()->query('UPDATE vpn_v2_panel_backup_schedules SET next_attempt_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE)
                  WHERE server_id = ?', [$serverId]);
    $check($job->handle()['failed'] === 1 && $schedule->find($serverId)['last_status'] === 'failed'
        && count($repository->recent($serverId)) === 1, 'Scheduled failure lost the previous backup');
    $schedule->save($serverId, 0, 7);
    $check($schedule->find($serverId)['next_attempt_at'] === null && $job->handle()['completed'] === 0, 'Disabled schedule ran');

    foreach ([
        new ThreeXuiServerConfig('http://fixture.invalid', '', 'token', '', '', 'fixture'),
        new ThreeXuiServerConfig('https://fixture.invalid', '', 'token', '', '', 'fixture', verifySsl: false),
        new ThreeXuiServerConfig('http://fixture.invalid', '', 'password', 'fixture', 'fixture', '',
            apiUrl: 'https://secure-fixture.invalid'),
    ] as $config) {
        $client = new ThreeXuiClient($config, static fn() => throw new RuntimeException('Unsafe backup sent a request'));
        try {
            $client->downloadPanelDatabase();
            throw new RuntimeException('Unsafe HTTPS requirements were accepted');
        } catch (ThreeXuiResponseException) {
        }
    }

    echo "PASS encrypted backup, verified export, schedule, server scope, throttling, tampering, truncation and retention\n";
} finally {
    if ($serverId > 0) {
        db()->query('DELETE FROM vpn_v2_panel_backups WHERE server_id = ?', [$serverId]);
        db()->query('DELETE FROM vpn_v2_events WHERE server_id = ?', [$serverId]);
        db()->query('DELETE FROM vpn_v2_servers WHERE id = ?', [$serverId]);
    }
    unlink($file);
}
