<?php

declare(strict_types=1);

require dirname(__DIR__) . '/config/config.php';
require ROOT . '/vendor/autoload.php';
require HELPERS . '/helpers.php';
require ROOT . '/plugins/vpn-manager-v2/Plugin.php';

use Fireball\VpnManagerV2\Clients\ThreeXuiClient;
use Fireball\VpnManagerV2\DTO\ThreeXuiHttpResponse;
use Fireball\VpnManagerV2\DTO\ThreeXuiServerConfig;
use Fireball\VpnManagerV2\Exceptions\ProvisioningException;
use Fireball\VpnManagerV2\Repositories\InboundRepository;
use Fireball\VpnManagerV2\Repositories\OperationQueueRepository;
use Fireball\VpnManagerV2\Repositories\PlanReconciliationRepository;
use Fireball\VpnManagerV2\Repositories\VpnProfileRepository;
use Fireball\VpnManagerV2\Services\FastServerRecoveryService;
use Fireball\VpnManagerV2\Services\InboundParser;
use Fireball\VpnManagerV2\Services\RemoteOperationProcessor;
use Fireball\VpnManagerV2\Services\SubscriptionDeletionService;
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
function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class BatchFixturePanel
{
    public array $global = [];
    public array $writes = [];
    public array $requests = [];
    public ?string $omitEmail = null;
    public int $maxBatch = 100;
    public int $bytes = 0;
    public bool $bulkUnavailable = false;

    public function inbound(int $id): array
    {
        $attached = array_values(array_filter($this->global,
            static fn(array $row): bool => in_array($id, $row['inboundIds'], true)));
        return ['id' => $id, 'protocol' => 'vless', 'port' => 443, 'enable' => true,
            'streamSettings' => ['network' => 'ws', 'security' => 'none', 'wsSettings' => ['path' => '/vpn']],
            'settings' => ['clients' => array_column($attached, 'client')]];
    }

    public function transport(string $method, string $url, array $body, string $encoding): ThreeXuiHttpResponse
    {
        check(parse_url($url, PHP_URL_HOST) === 'batch-recovery.example.invalid', 'Recovery contacted another server');
        $path = (string)parse_url($url, PHP_URL_PATH);
        $this->requests[] = $path;
        $this->bytes += strlen(json_encode($body, JSON_THROW_ON_ERROR));
        $response = match (true) {
            $path === '/panel/api/inbounds/list' => $this->response([$this->inbound(17001)]),
            $path === '/panel/api/inbounds/get/17001' => $this->response($this->inbound(17001)),
            $path === '/panel/api/clients/export' => $this->response(array_values($this->global)),
            $path === '/panel/api/clients/bulkCreate' => $this->bulkUnavailable
                ? new ThreeXuiHttpResponse(404, 'application/json', '{}') : $this->create($body),
            $path === '/panel/api/clients/add' => $this->create([$body]),
            $path === '/panel/api/clients/bulkAttach' => $this->attach($body),
            str_starts_with($path, '/panel/api/clients/get/') => $this->response($this->global[
                rawurldecode(substr($path, strlen('/panel/api/clients/get/')))
            ]),
            default => throw new RuntimeException('Unexpected panel request ' . $path),
        };
        if ($method === 'POST') {
            check($encoding === 'json', 'Modern panel expected a JSON payload');
        }
        $this->bytes += strlen($response->body);
        return $response;
    }

    private function create(array $rows): ThreeXuiHttpResponse
    {
        check(array_is_list($rows), 'bulkCreate expects a bare JSON list');
        if (count($rows) > $this->maxBatch) {
            return new ThreeXuiHttpResponse(413, 'application/json', '{}');
        }
        $skipped = false;
        foreach ($rows as $row) {
            check($row['inboundIds'] === [17001], 'Creation targeted the wrong inbound');
            $email = $row['client']['email'];
            check(!isset($this->global[$email]), 'A confirmed or conflicting client was sent for creation');
            $this->writes[] = $email;
            if ($email === $this->omitEmail) {
                $skipped = true;
            } else {
                $this->global[$email] = $row;
            }
        }
        return $this->response(['created' => count($rows) - (int)$skipped], !$skipped);
    }

    private function attach(array $body): ThreeXuiHttpResponse
    {
        check($body['inboundIds'] === [17001], 'Attachment targeted the wrong inbound');
        foreach ($body['emails'] as $email) {
            check(isset($this->global[$email]), 'Batch tried to attach a missing global client');
            $this->global[$email]['inboundIds'][] = 17001;
        }
        return $this->response(['attached' => count($body['emails'])]);
    }

    private function response(array $data, bool $success = true): ThreeXuiHttpResponse
    {
        return new ThreeXuiHttpResponse(200, 'application/json',
            json_encode(['success' => $success, 'obj' => $data, 'msg' => 'untrusted-panel-message'], JSON_THROW_ON_ERROR));
    }
}

$panel = new BatchFixturePanel();
$processor = new RemoteOperationProcessor(fastRecovery: new FastServerRecoveryService(
    static fn(ThreeXuiServerConfig $config): ThreeXuiClient => new ThreeXuiClient($config, $panel->transport(...))
));
$fixtureId = bin2hex(random_bytes(4));
db()->query("INSERT INTO users (name, login, email, password, role, created_at)
    VALUES ('Fast Recovery fixture', ?, ?, '-', 'admin', NOW())",
    ['fr-' . $fixtureId, 'fr-' . $fixtureId . '@example.invalid']);
$adminId = (int)db()->getInsertId();
db()->query("INSERT INTO vpn_v2_servers (name, code, panel_url, auth_type, encrypted_token,
    country_code, status, is_enabled, verify_ssl, created_at, updated_at)
    VALUES ('Fast Recovery fixture', ?, 'https://batch-recovery.example.invalid', 'token', ?,
        'DE', 'online', 1, 1, NOW(), NOW())", ['fast-' . $fixtureId, SecretCipher::encrypt('fixture-batch-token')]);
$serverId = (int)db()->getInsertId();
(new InboundRepository())->syncServer($serverId, [(new InboundParser())->parse($panel->inbound(17001))]);
$inboundId = (int)db()->query('SELECT id FROM vpn_v2_inbounds WHERE server_id = ?', [$serverId])->getColumn();
db()->query("INSERT INTO vpn_v2_plans (name, duration_days, traffic_limit_bytes, device_limit, is_active, created_at, updated_at)
    VALUES ('Fast Recovery fixture', 30, 1048576, 2, 1, NOW(), NOW())");
$planId = (int)db()->getInsertId();
db()->query('INSERT INTO vpn_v2_plan_nodes (plan_id, server_id, inbound_id, is_enabled, sort_order, created_at, updated_at)
    VALUES (?, ?, ?, 1, 10, NOW(), NOW())', [$planId, $serverId, $inboundId]);

$createSubscription = static function (string $status = 'active', bool $enabled = true, bool $withNode = true)
    use ($planId, $serverId, $inboundId, $adminId): array {
    $token = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', time() + ($status === 'expired' ? -60 : 86400));
    $profile = (new VpnProfileRepository())->createManual();
    db()->query("INSERT INTO vpn_v2_subscriptions (manual_customer_name, profile_id, plan_id, status, starts_at, expires_at,
        traffic_limit_bytes, traffic_used_bytes, device_limit, ip_limit, subscription_token, subscription_token_hash,
        revision, config_updated_at, created_by, created_at, updated_at)
        VALUES ('Batch fixture', ?, ?, ?, DATE_SUB(NOW(), INTERVAL 1 HOUR), ?, 1048576, 77, 2, 1, ?, ?, 1, NOW(), ?, NOW(), NOW())",
        [(int)$profile['id'], $planId, $status, $expires, $token, hash('sha256', $token), $adminId]);
    $id = (int)db()->getInsertId();
    $email = 'batch-' . $id . '@example.invalid';
    $uuid = sprintf('00000000-0000-4000-8000-%012d', $id);
    $subId = bin2hex(random_bytes(8));
    $nodeId = 0;
    if ($withNode) {
        db()->query("INSERT INTO vpn_v2_subscription_nodes (subscription_id,server_id,inbound_id,remote_client_id,
            client_uuid,client_email,client_sub_id,protocol,network,security,status,desired_enabled,traffic_used_bytes,
            upload_bytes,download_bytes,sync_status,created_at,updated_at)
            VALUES (?,?,?,?,?,?,?,'vless','ws','none',?,?,77,30,47,'synced',NOW(),NOW())",
            [$id, $serverId, $inboundId, $uuid, $uuid, $email, $subId, $enabled ? 'active' : 'disabled', (int)$enabled]);
        $nodeId = (int)db()->getInsertId();
    }
    $client = ['id' => $uuid, 'email' => $email, 'subId' => $subId, 'flow' => '', 'limitHwid' => 2,
        'limitIp' => 1, 'enable' => $enabled, 'totalGB' => 1048576, 'expiryTime' => strtotime($expires) * 1000];
    return compact('id', 'email', 'uuid', 'client', 'nodeId', 'token');
};
$queue = new OperationQueueRepository();
$planRepo = new PlanReconciliationRepository();
$signature = FastServerRecoveryService::targetSignature(FastServerRecoveryService::targets($planRepo, $planId, $serverId));
$enqueue = static function (array $ids, string $run) use ($queue, $serverId, $planId, $signature): string {
    return $queue->enqueue('recover_server_batch', 'manual_sync', $serverId, null, null, [
        'repair_server_id' => $serverId, 'recovery_run' => $run,
        'subscription_plans' => array_fill_keys($ids, $planId), 'target_signatures' => [$planId => $signature],
    ])['operation_id'];
};

$first = $createSubscription();
$existing = $createSubscription();
$orphaned = $createSubscription();
$suspended = $createSubscription('suspended', false);
$manualDisabled = $createSubscription('active', false);
$expired = $createSubscription('expired', false);
$conflict = $createSubscription();
$new = $createSubscription(withNode: false);
$omit = $createSubscription();
$panel->global[$existing['email']] = ['client' => $existing['client'], 'inboundIds' => [17001]];
$panel->global[$orphaned['email']] = ['client' => $orphaned['client'], 'inboundIds' => [17002]];
$panel->global[$conflict['email']] = ['client' => array_replace($conflict['client'], [
    'id' => 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb',
]), 'inboundIds' => [17001]];
$panel->omitEmail = $omit['email'];
$panel->maxBatch = 2;
$job = $enqueue(array_column([$first, $existing, $orphaned, $suspended, $manualDisabled, $expired, $conflict, $new, $omit], 'id'), 'partial');
$processor->processOperation($job);
$progress = $queue->progress($job);
check($progress['status'] === 'retry', 'Partial batch must be retriable: ' . json_encode($progress));
check($progress['recovery_results'][$expired['id']]['status'] === 'skipped', 'Expired subscription was not skipped');
check($progress['recovery_results'][$conflict['id']]['status'] === 'failed', 'Conflicting remote email was not isolated');
check($progress['recovery_results'][$first['id']]['status'] === 'completed', 'Successful write in partial batch was not confirmed: ' . json_encode($progress));
check($progress['recovery_results'][$omit['id']]['status'] === 'failed', 'Unconfirmed client was accepted');
check(in_array(17001, $panel->global[$orphaned['email']]['inboundIds'], true), 'Existing global client was not attached');
check(!$panel->global[$suspended['email']]['client']['enable'] && !$panel->global[$manualDisabled['email']]['client']['enable'],
    'Recovery re-enabled restricted client');
check(!isset($panel->global[$expired['email']]) && count($planRepo->subscriptionNodes($new['id'])) === 1,
    'Recovery activated an expired client or failed to create a new connection');
$confirmed = db()->query('SELECT * FROM vpn_v2_subscription_nodes WHERE id = ?', [$first['nodeId']])->getOne();
check($confirmed['client_uuid'] === $first['uuid'] && $confirmed['client_sub_id'] === $first['client']['subId']
    && (int)$confirmed['traffic_generation'] === 1 && (int)$confirmed['traffic_base_bytes'] === 77
    && (int)$confirmed['traffic_base_upload'] === 30 && (int)$confirmed['traffic_base_download'] === 47
    && $confirmed['lkg_validity'] === 'valid', 'Credentials, snapshot or accumulated traffic were lost');
check(db()->query('SELECT subscription_token FROM vpn_v2_subscriptions WHERE id = ?', [$first['id']])->getColumn() === $first['token'],
    'Original subscription link changed');
check(!str_contains(json_encode($progress), 'untrusted-panel-message'), 'Raw panel response leaked to recovery progress');

unset($panel->global[$conflict['email']]);
$panel->omitEmail = null;
$panel->writes = [];
$queue->retryOperation($job);
$processor->processOperation($job);
check($queue->progress($job)['status'] === 'completed',
    'Retry must complete after conflicts are resolved: ' . json_encode($queue->progress($job)));
sort($panel->writes);
$expected = [$conflict['email'], $omit['email']];
sort($expected);
check($panel->writes === $expected, 'Retry rewrote already confirmed clients');
check((int)db()->query('SELECT traffic_generation FROM vpn_v2_subscription_nodes WHERE id = ?', [$first['nodeId']])->getColumn() === 1,
    'Retry double-counted a traffic generation');
$legacy = $createSubscription();
$panel->bulkUnavailable = true;
$legacyJob = $enqueue([$legacy['id']], 'legacy-api');
$processor->processOperation($legacyJob);
check($queue->progress($legacyJob)['status'] === 'completed', 'Missing bulk API did not use the single-client path');
$panel->bulkUnavailable = false;

$stopped = $createSubscription();
$stopJob = $enqueue([$stopped['id']], 'stop');
check($queue->cancelRecoveryRun($serverId, 'stop') === 1 && $processor->processOperation($stopJob)['idle']
    && !isset($panel->global[$stopped['email']]), 'Stopped job still wrote to the panel');
check($queue->recoveryRunProgress($serverId, 'stop')[0]['status'] === 'cancelled'
    && $queue->recoveryRunProgress($serverId + 1, 'stop') === [], 'Recovery progress is not scoped to the server');

$manualClients = array_map(static fn(): array => $createSubscription(), range(1, 7));
$manualRun = bin2hex(random_bytes(16));
$manualJob = $enqueue(array_column($manualClients, 'id'), $manualRun);
$panel->writes = [];
$panel->omitEmail = $manualClients[0]['email'];
$processor->processOperation($manualJob, recoverySliceSize: 2);
$saved = $queue->progress($manualJob);
check($saved['status'] === 'pending' && (int)$saved['processed_count'] === 1 && (int)$saved['attempts'] === 0
    && count($panel->writes) === 2, 'Manual processing did not checkpoint a bounded slice');
$claim = $queue->claimByOperationId($manualJob);
check($claim && !$queue->recoveryRunProgress($serverId, $manualRun)[0]['recovery_stalled']
    && $processor->processOperation($manualJob, recoverySliceSize: 2)['idle'],
    'Manual processing started a second worker while the lease was active');
db()->query('UPDATE vpn_v2_operations SET lease_until = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE operation_id = ?', [$manualJob]);
check($queue->recoveryRunProgress($serverId, $manualRun)[0]['recovery_stalled'],
    'An interrupted worker still appeared to be running');
$processor->processOperation($manualJob, recoverySliceSize: 2);
check((int)$queue->progress($manualJob)['processed_count'] === 3 && count($panel->writes) === 4,
    'Manual continuation did not resume after the interrupted lease');
$processor->processNext(['recover_server_batch']);
check($queue->progress($manualJob)['status'] === 'retry' && count($panel->writes) === 7,
    'The scheduler did not continue the same batch or lost an earlier failed client');
$panel->writes = [];
$panel->omitEmail = null;
$queue->retryOperation($manualJob);
$processor->processOperation($manualJob, recoverySliceSize: 2);
check($queue->progress($manualJob)['status'] === 'completed' && $panel->writes === [$manualClients[0]['email']],
    'Retry after manual continuation did not process only the failed client');

$otherWorker = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$lockName = 'vpn_v2:server_operation:' . $serverId;
$claim = $otherWorker->prepare('SELECT GET_LOCK(?, 0)');
$claim->execute([$lockName]);
check((int)$claim->fetchColumn() === 1, 'Could not acquire a concurrent worker lock');
try {
    try {
        (new SubscriptionDeletionService())->suspend($first['id']);
        throw new RuntimeException('Administrator changed access while a worker held the server');
    } catch (ProvisioningException) {
        check($planRepo->subscription($first['id'])['status'] === 'active', 'Blocked command changed access');
    }
} finally {
    $release = $otherWorker->prepare('SELECT RELEASE_LOCK(?)');
    $release->execute([$lockName]);
}

echo "PASS: partial result, 413 split, attachment, conflict, disabled/expired users, fallback, queue cancellation, credentials and traffic.\n";

if (in_array('--benchmark', $argv, true)) {
    foreach ([100, 500, 1000, 5000] as $size) {
        foreach ([true, false] as $bulk) {
            $panel->global = $panel->writes = $panel->requests = [];
            $panel->bulkUnavailable = !$bulk;
            $panel->bytes = 0;
            $panel->maxBatch = 100;
            $ids = [];
            for ($index = 0; $index < $size; $index++) {
                $ids[] = $createSubscription()['id'];
            }
            $batchIds = [];
            $run = bin2hex(random_bytes(16));
            foreach (array_chunk($ids, 100) as $batch) {
                $batchIds[] = $enqueue($batch, $run);
            }
            $started = microtime(true);
            if (function_exists('memory_reset_peak_usage')) {
                memory_reset_peak_usage();
            }
            foreach ($batchIds as $job) {
                check($processor->processOperation($job)['success'] === 1, 'Benchmark recovery failed');
            }
            $elapsed = microtime(true) - $started;
            printf("%d\t%s\t%d\t%d\t%.2f\t%d\n", $size, $bulk ? 'bulk' : 'single',
                count($panel->requests), $panel->bytes, $elapsed, memory_get_peak_usage(true));
            check(count($panel->global) === $size, 'Benchmark fixture did not recover all clients');
        }
    }
}
