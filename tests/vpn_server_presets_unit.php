<?php

declare(strict_types=1);

use Fireball\VpnManagerV2\Exceptions\ProvisioningException;
use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Repositories\PlanReconciliationRepository;
use Fireball\VpnManagerV2\Repositories\PlanRepository;
use Fireball\VpnManagerV2\Repositories\ServerPresetRepository;
use Fireball\VpnManagerV2\Repositories\SubscriptionRepository;
use Fireball\VpnManagerV2\Services\ExternalVpnSourceService;
use Fireball\VpnManagerV2\Services\BalancerGroupService;
use Fireball\VpnManagerV2\Services\BalancerProfileService;
use Fireball\VpnManagerV2\Services\VpnV2SubscriptionDependencyService;
use Fireball\VpnManagerV2\Repositories\BalancerGroupRepository;
use Fireball\VpnManagerV2\Services\PlanManagerService;
use Fireball\VpnManagerV2\Services\ServerPresetService;
use Fireball\VpnManagerV2\Services\VpnSubscriptionBuilder;
use Fireball\VpnManagerV2\Services\XrayAutoConfigService;
use Fireball\VpnManagerV2\Support\XrayAutoSettings;

$root = dirname(__DIR__);
require $root . '/core/Plugins/PluginInterface.php';
require $root . '/core/Plugins/PluginMigrationInterface.php';
require $root . '/app/Services/ChatCipher.php';
require $root . '/plugins/vpn-manager-v2/Plugin.php';
define('CHAT_ENCRYPTION_KEY', 'vpn-preset-test-key');

function return_translation(string $key): string {
    static $strings;
    $strings ??= require dirname(__DIR__) . '/plugins/vpn-manager-v2/lang/ru.php';
    return $strings[$key] ?? $key;
}
function get_user(): array { return ['id' => 1, 'role' => 'creator']; }
function htmlSC(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function base_href(string $path): string { return $path; }
function get_csrf_field(): string { return '<input type="hidden" name="needCSRFToken" value="fixture">'; }
function cache(): object {
    return new class {
        public function get(string $key, mixed $default = null): mixed { return $GLOBALS['fixtureCache'][$key] ?? $default; }
        public function remove(string $key): void {}
    };
}
function view(): object {
    return new class {
        public function renderPartial(string $name, array $data = []): string {
            if ($name === 'admin/shell_open') return '<main><h1>' . htmlSC($data['title']) . '</h1>' . ($data['actions'] ?? '');
            if ($name === 'admin/shell_close') return '</main>';
            extract($data);
            ob_start();
            require dirname(__DIR__) . '/app/Views/themes/default/' . $name . '.php';
            return (string)ob_get_clean();
        }
    };
}
function db(): object {
    static $database;
    return $database ??= new class {
        public SQLite3 $sqlite;
        private int $affected = 0;
        private bool $inTransaction = false;
        public function __construct() {
            $this->sqlite = new SQLite3(':memory:');
            $this->sqlite->enableExceptions(true);
            $this->sqlite->createFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
            $this->sqlite->exec('PRAGMA foreign_keys = ON');
        }
        public function query(string $sql, array $parameters = []): object {
            $sql = str_replace(' FOR UPDATE', '', $sql);
            if (str_starts_with($sql, 'UPDATE vpn_v2_subscription_nodes sn')) {
                // SQLite equivalent of markTargetObsolete's MySQL UPDATE JOIN.
                $sql = "UPDATE vpn_v2_subscription_nodes SET is_obsolete = 1, updated_at = ?
                    WHERE subscription_id IN (SELECT id FROM vpn_v2_subscriptions WHERE plan_id = ?)
                      AND server_id = ? AND inbound_id = ? AND status NOT IN ('deleted', 'deleting') AND is_obsolete = 0";
                [$parameters[0], $parameters[1]] = [$parameters[1], $parameters[0]];
            }
            $statement = $this->sqlite->prepare($sql);
            foreach (array_values($parameters) as $index => $value) {
                $statement->bindValue($index + 1, $value);
            }
            $result = $statement->execute();
            $this->affected = $this->sqlite->changes();
            return new class($statement, $result) {
                public function __construct(private SQLite3Stmt $statement, private SQLite3Result $result) {}
                public function get(): array {
                    $rows = [];
                    while ($row = $this->getOne()) $rows[] = $row;
                    return $rows;
                }
                public function getOne(): mixed { return $this->result->fetchArray(SQLITE3_ASSOC); }
                public function getColumn(): mixed { return $this->result->fetchArray(SQLITE3_NUM)[0] ?? false; }
            };
        }
        public function getInsertId(): string { return (string)$this->sqlite->lastInsertRowID(); }
        public function rowCount(): int { return $this->affected; }
        public function beginTransaction(): void { $this->sqlite->exec('BEGIN'); $this->inTransaction = true; }
        public function commit(): void { $this->sqlite->exec('COMMIT'); $this->inTransaction = false; }
        public function rollBack(): void { $this->sqlite->exec('ROLLBACK'); $this->inTransaction = false; }
        public function inTransaction(): bool { return $this->inTransaction; }
    };
}
$db = db();
$db->sqlite->exec("CREATE TABLE vpn_v2_servers (id INTEGER PRIMARY KEY, name TEXT, code TEXT, status TEXT, is_enabled INTEGER);
CREATE TABLE vpn_v2_inbounds (id INTEGER PRIMARY KEY, server_id INTEGER, name TEXT, remote_inbound_id INTEGER,
 remark TEXT, port INTEGER, protocol TEXT, network TEXT, security TEXT, default_flow TEXT, status TEXT, is_enabled INTEGER);
CREATE TABLE vpn_v2_server_presets (id INTEGER PRIMARY KEY, name TEXT, created_at TEXT, updated_at TEXT);
CREATE TABLE vpn_v2_server_preset_nodes (id INTEGER PRIMARY KEY, preset_id INTEGER REFERENCES vpn_v2_server_presets(id) ON DELETE CASCADE,
 server_id INTEGER, inbound_id INTEGER, flow_override TEXT, sort_order INTEGER, UNIQUE(preset_id,server_id,inbound_id));
CREATE TABLE vpn_v2_plans (id INTEGER PRIMARY KEY, name TEXT, description TEXT, duration_days INTEGER, traffic_limit_bytes INTEGER,
 device_limit INTEGER, ip_limit INTEGER, is_active INTEGER, deleted_at TEXT, created_at TEXT, updated_at TEXT,
 server_preset_id INTEGER REFERENCES vpn_v2_server_presets(id));
CREATE TABLE vpn_v2_plan_nodes (id INTEGER PRIMARY KEY AUTOINCREMENT, plan_id INTEGER, server_id INTEGER, inbound_id INTEGER,
 flow_override TEXT, is_enabled INTEGER, sort_order INTEGER, created_at TEXT, updated_at TEXT, UNIQUE(plan_id,server_id,inbound_id));
CREATE TABLE vpn_v2_subscriptions (id INTEGER PRIMARY KEY, plan_id INTEGER, status TEXT, subscription_token TEXT, revision INTEGER,
 config_updated_at TEXT, updated_at TEXT, starts_at TEXT, expires_at TEXT, user_id INTEGER, traffic_limit_bytes INTEGER,
 traffic_used_bytes INTEGER, device_limit INTEGER, created_at TEXT, manual_customer_name TEXT);
CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, login TEXT, email TEXT);
CREATE TABLE vpn_v2_subscription_nodes (id INTEGER PRIMARY KEY, subscription_id INTEGER, server_id INTEGER, inbound_id INTEGER,
 status TEXT, is_obsolete INTEGER, updated_at TEXT, client_uuid TEXT);
CREATE TABLE vpn_v2_subscription_items (id INTEGER PRIMARY KEY, parent_subscription_id INTEGER, item_type TEXT, child_subscription_id INTEGER,
 connection_id INTEGER, is_enabled INTEGER, deleted_at TEXT);
CREATE TABLE vpn_v2_events (id INTEGER PRIMARY KEY, event_type TEXT, subscription_id INTEGER REFERENCES vpn_v2_subscriptions(id), node_id INTEGER, server_id INTEGER,
 user_id INTEGER, admin_id INTEGER, context_json TEXT, created_at TEXT);
CREATE TABLE vpn_v2_external_sources (id INTEGER PRIMARY KEY, preset_id INTEGER, plan_id INTEGER, parent_subscription_id INTEGER, balancer_group_id INTEGER, source_type TEXT, name TEXT,
 encrypted_source TEXT, source_hash TEXT, source_preview TEXT, encrypted_snapshot TEXT, snapshot_hash TEXT, config_count INTEGER,
 is_enabled INTEGER, sort_order INTEGER, sync_status TEXT, last_sync_at TEXT, last_error TEXT, relation_key TEXT, created_by INTEGER,
 created_at TEXT, updated_at TEXT, deleted_at TEXT, diagnostics_json TEXT, UNIQUE(preset_id, relation_key));
CREATE TABLE vpn_v2_reconcile_operations (id INTEGER PRIMARY KEY, operation_id TEXT, plan_id INTEGER, status TEXT,
 initiated_by INTEGER, last_subscription_id INTEGER, batch_size INTEGER, options_json TEXT, total_count INTEGER,
 processed_count INTEGER, success_count INTEGER, failure_count INTEGER, skipped_count INTEGER,
 started_at TEXT, finished_at TEXT, last_error TEXT, created_at TEXT, updated_at TEXT);
INSERT INTO vpn_v2_servers VALUES (1,'Germany','de','online',1), (2,'Netherlands','nl','online',1), (3,'France','fr','online',1);
ALTER TABLE vpn_v2_servers ADD COLUMN country_code TEXT;
ALTER TABLE vpn_v2_servers ADD COLUMN maintenance_mode INTEGER DEFAULT 0;
ALTER TABLE vpn_v2_servers ADD COLUMN allow_new_connections INTEGER DEFAULT 1;
INSERT INTO vpn_v2_inbounds VALUES (10,1,'DE 443',1,'',443,'vless','tcp','reality',NULL,'active',1),
 (20,2,'NL 443',1,'',443,'vless','tcp','reality',NULL,'active',1), (30,3,'FR 443',1,'',443,'vless','tcp','reality',NULL,'active',1);");

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$plans = new PlanRepository();
$presets = new ServerPresetRepository();
$service = new ServerPresetService();
$manager = new PlanManagerService();
$single = static fn(int $server, int $order): array => [
    'server_id' => $server, 'inbound_id' => $server * 10, 'sort_order' => $order,
];
$manual = $manager->create(['name' => 'Ручной тариф', 'nodes' => [$single(1, 15)], 'is_active' => 1]);
$presetId = $service->save(0, ['name' => 'Европа', 'nodes' => [$single(1, 2), $single(2, 1)]], 1)['id'];
$a = $manager->create(['name' => 'Start 30', 'server_preset_id' => (string)$presetId, 'is_active' => 1]);
$b = $manager->create(['name' => 'Ultra', 'server_preset_id' => (string)$presetId, 'is_active' => 1]);
$targetOrders = static fn(int $id): array => array_map('intval', array_column($plans->nodes($id), 'server_id'));
$check($targetOrders($a) === [2, 1] && $targetOrders($b) === [2, 1], 'Plans inherit matching ordered server sets.');
$oldPlanNodeId = (int)$plans->nodes($a)[1]['id'];
foreach ([$a,$b,$manual] as $id) {
    $db->query(
        "INSERT INTO vpn_v2_subscriptions (id, plan_id, status, subscription_token, revision, starts_at) VALUES (?,?,'active',?,1,'2020-01-01')",
        [$id,$id,'token-'.$id]
    );
    $db->query(
        "INSERT INTO vpn_v2_subscription_nodes (id,subscription_id,server_id,inbound_id,status,is_obsolete,client_uuid)
         VALUES (?,?,1,10,'active',0,?)",
        [$id,$id,'credential-'.$id]
    );
}
try {
    $service->delete($presetId, 1);
    throw new RuntimeException('A linked preset must not be deleted.');
} catch (ValidationException) {
    $check($presets->find($presetId) !== null, 'A linked preset remains present.');
}
$report = $service->save($presetId, ['name' => 'Европа', 'nodes' => [$single(2, 2), $single(3, 1)]], 1);
$check($report === ['id' => $presetId, 'plans' => 2, 'queued' => 2], 'One edit enqueues both affected plans.');
$check($targetOrders($a) === [3, 2] && $targetOrders($b) === [3, 2] && $targetOrders($manual) === [1], 'Only linked plans follow order and topology.');
$check((int)$db->query("SELECT COUNT(*) FROM vpn_v2_subscription_nodes WHERE is_obsolete = 1")->getColumn() === 2, 'Only removed targets are obsolete.');
$check($db->query('SELECT client_uuid FROM vpn_v2_subscription_nodes WHERE id = ?', [$a])->getColumn() === 'credential-'.$a, 'Local identity is retained.');
$check((int)$db->query('SELECT revision FROM vpn_v2_subscriptions WHERE id = ?', [$a])->getColumn() > 1, 'Subscription config is invalidated immediately.');
$check((int)$db->query('SELECT revision FROM vpn_v2_subscriptions WHERE id = ?', [$manual])->getColumn() === 1, 'Manual plan caches remain unchanged.');
$check($db->query('SELECT subscription_token FROM vpn_v2_subscriptions WHERE id = ?', [$a])->getColumn() === 'token-'.$a, 'The subscription link remains valid.');
try {
    (new PlanReconciliationRepository())->createOrClaimNode(['plan_id' => $a], ['plan_node_id' => $oldPlanNodeId], null);
    throw new RuntimeException('A removed worker target was allowed to be reprovisioned.');
} catch (ProvisioningException) {}

try {
    (new SubscriptionRepository())->createLocal(['plan_id' => $a], [['plan_node_id' => $oldPlanNodeId]]);
    throw new RuntimeException('A subscription was created from a stale preset.');
} catch (ValidationException $error) {
    $check($error->getMessage() === return_translation('vpn_manager_v2_create_plan_changed'), 'Stale topology can be retried safely.');
}

try {
    $service->save($presetId, ['name' => 'Broken', 'nodes' => [$single(2, 1), $single(2, 2)]], 1);
    throw new RuntimeException('A duplicate target was allowed.');
} catch (ValidationException) {
    $check($presets->find($presetId)['name'] === 'Европа' && $targetOrders($a) === [3, 2], 'Validation failure is atomic.');
}
$report = $service->save($presetId, ['name' => 'Европа 2', 'nodes' => [$single(3, 1), $single(2, 2)]], 1);
$check($report === ['id' => $presetId, 'plans' => 0, 'queued' => 0], 'Renaming preserves pending operations and plan targets.');

$unlinkedId = 100;
$db->query('INSERT INTO vpn_v2_server_presets (id, name) VALUES (?, ?)', [$unlinkedId, 'Внешние источники']);
$fixtureUri = 'vless://11111111-2222-4333-8444-555555555555@example.com:443?security=tls&type=tcp#Fixture';
$external = new ExternalVpnSourceService(forPreset: true, fetcher: static fn(string $url): string => $fixtureUri);
$external->attachSubscription($unlinkedId, 'https://example.com/subscription', '', 1);
$external->attachConnection($unlinkedId, $fixtureUri, 'Отдельное подключение', 1);
$sources = $external->itemsForParent($unlinkedId);
$check(array_column($sources, 'name') === [
    return_translation('vpn_manager_v2_external_subscription_default_name'), 'Отдельное подключение',
], 'Both source types are stored and a subscription name is optional.');
$check($presets->find($unlinkedId)['name'] === 'Внешние источники', 'Adding sources does not rename the preset.');
$events = $db->query("SELECT subscription_id, context_json FROM vpn_v2_events WHERE event_type = 'server_preset.external_source_attached'")->get();
$check(count($events) === 2, 'Both preset source additions are logged.');
foreach ($events as $event) {
    $context = json_decode($event['context_json'], true, 512, JSON_THROW_ON_ERROR);
    $check($event['subscription_id'] === null && $context['preset_id'] === $unlinkedId, 'Preset events do not reference subscription IDs.');
}

$render = static function (string $screen, array $data) use ($root): string {
    extract($data);
    ob_start();
    require $root . '/plugins/vpn-manager-v2/views/admin/' . $screen . '.php';
    return (string)ob_get_clean();
};
$presetBase = '/admin/plugins/vpn-manager-v2/servers/presets';
$formHtml = $render('server-preset-form', FireballPluginVpnManagerV2::viewData('servers', [
    'title' => 'Редактировать пресет', 'preset' => $presets->find($unlinkedId),
    'selectedNodes' => [], 'linkedPlans' => [], 'externalSources' => $sources,
    'servers' => $plans->serversForForm(), 'inbounds' => $plans->inboundsForForm(),
]));
preg_match_all('~<form\b[^>]*>.*?</form>~s', $formHtml, $matches);
$forms = [];
foreach ($matches[0] as $form) {
    $check(substr_count($form, '<form') === 1, 'Forms must not be nested.');
    if (preg_match('~action="([^"]+)"~', $form, $action)) $forms[$action[1]] = $form;
}
$presetAction = $presetBase . '/' . $unlinkedId;
$check(substr_count($forms[$presetAction] ?? '', 'name="name"') === 1
    && !str_contains($forms[$presetAction], 'name="source_url"'), 'Preset save submits just its own fields.');
$check(str_contains($forms[$presetAction . '/external/subscription'] ?? '', 'name="source_url"')
    && str_contains($forms[$presetAction . '/external/connection'] ?? '', 'name="connection_uri"')
    && str_contains($forms[$presetAction . '/external/order'] ?? '', 'name="external_source_order[]"'), 'External sources post to their own routes.');
$check(isset($forms[$presetAction . '/external/' . (int)$sources[0]['id'] . '/auto-select']),
    'The preset source menu can check Auto Select compatibility.');
$orderForm = $forms[$presetAction . '/external/order'];
$check(substr_count($orderForm, 'data-vpn-v2-order-move="up"') === 2
    && substr_count($orderForm, 'data-vpn-v2-order-move="down"') === 2, 'The same arrow controls can move both source types.');
$listHtml = $render('server-presets', FireballPluginVpnManagerV2::viewData('servers', [
    'title' => 'Пресеты', 'presets' => $presets->all(),
]));
$check(str_contains($listHtml, 'action="' . $presetAction . '/delete"')
    && str_contains($listHtml, 'data-admin-delete-form'), 'The actions menu offers confirmed deletion for an unused preset.');
$check(!str_contains($listHtml, 'action="' . $presetBase . '/' . $presetId . '/delete"')
    && str_contains($listHtml, 'disabled title="' . htmlSC(return_translation('vpn_manager_v2_preset_in_use')) . '"'),
    'A linked preset shows a disabled delete action with a reason.');
$service->delete($unlinkedId, 1);
$check($presets->find($unlinkedId) === null && $external->itemsForParent($unlinkedId) === []
    && (int)$db->query("SELECT COUNT(*) FROM vpn_v2_external_sources WHERE preset_id = ?
        AND deleted_at IS NOT NULL AND is_enabled = 0 AND sync_status = 'parent_deleted'", [$unlinkedId])->getColumn() === 2,
    'Deleting an unused preset archives both source types.');

$presetSubscription = $external->attachSubscription($presetId, 'https://example.com/subscription', 'Из пресета', 1);
$presetUri = str_replace('example.com', 'preset.example.com', $fixtureUri);
$presetConnection = $external->attachConnection($presetId, $presetUri, 'Подключение пресета', 1);
$planExternal = new ExternalVpnSourceService(forPlan: true);
$personal = new ExternalVpnSourceService();
$planDuplicate = str_replace('#Fixture', '#PlanCopy', $fixtureUri);
$planUri = str_replace('example.com', 'plan.example.com', $fixtureUri);
$personalUri = str_replace('example.com', 'personal.example.com', $fixtureUri);
$planExternal->attachConnection($a, $planDuplicate, 'Дубликат из тарифа', 1);
$planExternal->attachConnection($a, $planUri, 'Из тарифа', 1);
$personal->attachConnection($a, $personalUri, 'Личное подключение', 1);
$expected = [$fixtureUri, $presetUri, $planDuplicate, $planUri, $personalUri];
$check($personal->urisForParent($a) === $expected, 'A linked client inherits preset, plan and individual sources in order.');
$check($personal->urisForParent($b) === [$fixtureUri, $presetUri] && $personal->urisForParent($manual) === [],
    'Only linked plans inherit preset sources and individual sources stay scoped.');
$check($personal->urisForSubscriptions([$b, $a]) === $expected, 'Multiple linked subscriptions read each shared preset once.');
$builder = new VpnSubscriptionBuilder(externalSources: $personal);
$check($builder->mergeUris([], $expected) === [$fixtureUri, $presetUri, $planUri, $personalUri],
    'A preset entry wins the technical duplicate from the plan.');
$revisionBeforeOrder = (int)$db->query('SELECT revision FROM vpn_v2_subscriptions WHERE id = ?', [$a])->getColumn();
$check($external->reorder($presetId, [$presetConnection, $presetSubscription], 1)
    && $personal->urisForParent($a) === [$presetUri, $fixtureUri, $planDuplicate, $planUri, $personalUri]
    && $personal->urisForParent($b) === [$presetUri, $fixtureUri]
    && (int)$db->query('SELECT revision FROM vpn_v2_subscriptions WHERE id = ?', [$a])->getColumn() > $revisionBeforeOrder,
    'Swapping source types persists the order for all linked subscriptions and revises their published configs.');
$planHtml = $render('plan-form', FireballPluginVpnManagerV2::viewData('plans', [
    'title' => 'Редактировать тариф', 'plan' => $plans->find($a), 'selectedNodes' => $plans->nodes($a),
    'servers' => $plans->serversForForm(), 'inbounds' => $plans->inboundsForForm(),
    'presetExternalSources' => $external->itemsForParent($presetId), 'externalSources' => $planExternal->itemsForParent($a),
]));
$inheritedStart = strpos($planHtml, 'id="preset-external-sources"');
$planSourcesStart = strpos($planHtml, 'id="external-sources"');
$check($inheritedStart !== false && $planSourcesStart !== false && $inheritedStart < $planSourcesStart
    && str_contains(substr($planHtml, $inheritedStart, $planSourcesStart - $inheritedStart), 'Подключение пресета')
    && !str_contains(substr($planHtml, $inheritedStart, $planSourcesStart - $inheritedStart), 'name="external_source_order[]"'),
    'The plan displays inherited preset sources before its own sources and leaves their editing in the preset.');
$check($external->detach($presetId, $presetSubscription, 1)
    && $builder->mergeUris([], $personal->urisForParent($a)) === [$presetUri, $planDuplicate, $planUri, $personalUri],
    'The otherwise duplicate plan entry becomes available when the preset entry is removed.');

$GLOBALS['fixtureCache']['vpn-v2:settings:v1'] = ['xray_auto' => ['enabled' => true, 'routing' => 'roscomvpn']];
$diagnostics = $external->describeAutoSelectCompatibility($presetId, $presetConnection);
$check(str_contains($diagnostics, '0 из 1') && str_contains($diagnostics, 'Защита отличается от REALITY')
    && !str_contains($diagnostics, 'preset.example.com') && !str_contains($diagnostics, '555555555555'),
    'A preset source has credential-free Auto Select diagnostics.');
try {
    $planExternal->describeAutoSelectCompatibility($a, $presetConnection);
    throw new RuntimeException('An unrelated plan could inspect the preset source.');
} catch (InvalidArgumentException $exception) {
    $check($exception->getMessage() === 'external_source_missing', 'Diagnostics respect source ownership.');
}

foreach ([[$external, $presetId], [$planExternal, $a]] as $scope => [$editor, $ownerId]) {
    $previousIds = array_column($editor->itemsForParent($ownerId), 'id');
    $links = [];
    for ($index = 1; $index <= 4; $index++) {
        $uuidSuffix = sprintf('%012d', 100 * ($scope + 1) + $index);
        $links[] = str_replace('555555555555', $uuidSuffix, $fixtureUri);
    }

    $report = $editor->attachConnections($ownerId, implode("\r\n", [...$links, $links[0]]), 'Одинаковое название', 1);
    $allIds = array_column($editor->itemsForParent($ownerId), 'id');
    $check($report === ['saved' => 4, 'duplicates' => 1]
        && count($allIds) === count($previousIds) + 4
        && array_slice($allIds, 0, count($previousIds)) === $previousIds
        && array_slice($editor->urisForParent($ownerId), -4) === $links,
        'Same-name connections on one host append in input order without replacing existing sources.');
    $check($editor->attachConnections($ownerId, implode("\n", $links)) === ['saved' => 0, 'duplicates' => 4]
        && array_column($editor->itemsForParent($ownerId), 'id') === $allIds,
        'Retrying a batch with the same links leaves existing records in place.');
    try {
        $editor->attachConnections($ownerId, str_replace('555555555555', '333333333333', $fixtureUri) . "\ninvalid");
        throw new RuntimeException('An invalid connection list was accepted.');
    } catch (ValidationException $exception) {
        $check(str_contains($exception->getMessage(), '2')
            && array_column($editor->itemsForParent($ownerId), 'id') === $allIds,
            'An invalid line is identified and the batch leaves all records intact.');
    }
}

$providerPreset = $service->save(0, ['name' => 'Provider compatibility', 'nodes' => [$single(1, 1)]], 1)['id'];
$testKey = rtrim(strtr(base64_encode(str_repeat('b', 32)), '+/', '-_'), '=');
$providerUri = str_replace(
    'example.com:443?security=tls&type=tcp',
    '192.0.2.20:443?security=reality&type=tcp&encryption=none&fp=chrome&sni=cover.example.test&pbk=' . $testKey
        . '&sid=01&support-x25519mlkem768=true',
    $fixtureUri
);
$provider = new ExternalVpnSourceService(forPreset: true, fetcher: static fn(): string => base64_encode($providerUri));
$providerSource = $provider->attachSubscription($providerPreset, 'https://provider.example.test/subscription');
$xraySettings = array_replace(XrayAutoSettings::defaults(), ['routing' => 'roscomvpn']);
$check(str_contains($provider->describeAutoSelectCompatibility($providerPreset, $providerSource), '1 из 1')
    && (new XrayAutoConfigService())->build($provider->urisForParent($providerPreset), $xraySettings, 'Fixture')['count'] === 1,
    'A 3x-ui REALITY URI with its capability marker enters Auto Select from a saved preset subscription.');

$auto = new XrayAutoConfigService();
$profile = $auto->build([$providerUri], $xraySettings, 'External profile')['profile'];
$profile['routing'] = ['rules' => [['outboundTag' => 'foreign-direct']]];
$profile['outbounds'][] = ['tag' => 'foreign-direct', 'protocol' => 'freedom'];
$profile['outbounds'][] = ['protocol' => 'vless', 'streamSettings' => ['security' => 'reality', 'network' => 'raw']];
$profileJson = json_encode([$profile, $profile], JSON_THROW_ON_ERROR);
try {
    $provider->extractUrisFromPayload($profileJson);
    throw new RuntimeException('JSON profile import was enabled by default.');
} catch (ValidationException) {
    $GLOBALS['fixtureCache']['vpn-v2:settings:v1']['xray_auto']['import_profiles'] = true;
}
$profileUris = $provider->extractUrisFromPayload($profileJson);
$check(count($profileUris) === 1 && count($provider->extractUrisFromPayload(base64_encode($profileJson))) === 1
    && $auto->diagnose([$providerUri, ...$profileUris], $xraySettings)['reasons'] === ['duplicate' => 1]
    && !str_contains(json_encode($auto->build($profileUris, $xraySettings, 'Local')), 'foreign-direct'),
    'JSON imports only validated peer data and semantic duplicates keep the first local connection.');
$largePayload = array_map(static fn(int $port): string => str_replace(':443?', ':' . $port . '?', $providerUri), range(1000, 1309));
$report = null;
$check(count($provider->extractUrisFromPayload(base64_encode(implode("\n", [...$largePayload, 'unsupported://peer', $largePayload[0]])), $report)) === 310
    && $report === ['received' => 312, 'parsed' => 311, 'duplicates' => 1, 'excluded' => 1, 'protocols' => ['vless' => 311, 'other' => 1]],
    'Hundreds of mixed entries import without losing valid nodes or duplicating entries.');

$db->sqlite->exec('CREATE TABLE vpn_v2_balancer_groups (
    id INTEGER PRIMARY KEY, name TEXT, icon TEXT, sort_order INTEGER, is_enabled INTEGER, options_json TEXT, members_json TEXT);
CREATE TABLE vpn_v2_balancer_group_plans (
    group_id INTEGER REFERENCES vpn_v2_balancer_groups(id) ON DELETE CASCADE,
    plan_id INTEGER REFERENCES vpn_v2_plans(id) ON DELETE CASCADE, PRIMARY KEY (group_id, plan_id));
ALTER TABLE vpn_v2_subscription_nodes ADD COLUMN desired_enabled INTEGER;
ALTER TABLE vpn_v2_subscription_nodes ADD COLUMN protocol TEXT;
ALTER TABLE vpn_v2_subscription_items ADD COLUMN sort_order INTEGER;');
$localSource = $personal->attachConnection($a, str_replace(':443?', ':8443?', $providerUri));
$groupService = new BalancerGroupService();
$groupRepo = new BalancerGroupRepository();
$groupInput = [
    'name' => 'Europe Auto', 'icon' => '●', 'is_enabled' => '1', 'plans' => [$a], 'strategy' => 'leastLoad',
    'members' => 'source:' . $providerSource . "\nsource:" . $localSource . ':2',
    'sampling' => '4', 'max_rtt' => '500', 'tolerance_percent' => '25',
];
$groupA = $groupService->change(0, 'save', $groupInput + [
    'sort_order' => 20, 'fallback' => 'specified', 'fallback_member' => 'source:' . $localSource,
]);
$groupB = $groupService->change(0, 'save', array_replace($groupInput, ['name' => 'Backup', 'sort_order' => 10]));
$groupCopy = $groupService->change($groupA, 'copy', []);
$check((int)$groupRepo->find($groupCopy)['is_enabled'] === 0 && $groupRepo->plans($groupCopy) === []
    && array_map('intval', array_column($groupRepo->forPlan($a), 'id')) === [$groupB, $groupA],
    'Groups are ordered and copied groups start disabled and unassigned.');
$sub = $db->query('SELECT * FROM vpn_v2_subscriptions WHERE id = ?', [$a])->getOne();
$sub['plan_id'] = $a;
$xrayOptions = array_replace(XrayAutoSettings::defaults(), ['groups_enabled' => true]);
$profileService = new BalancerProfileService();
$dependencies = new VpnV2SubscriptionDependencyService();
$result = $profileService->profiles($sub, [], $xrayOptions, true, $dependencies, $builder);
$check(count($result) === 2 && $result[0]['remarks'] === '● Backup'
    && array_column($result[0]['outbounds'], 'protocol') === ['blackhole', 'vless', 'dns']
    && $result[0]['outbounds'][1]['settings']['vnext'][0]['port'] === 8443
    && $result[0]['routing']['balancers'][0]['strategy']['settings']['costs'][0]['match'] === '^vpn-node-1$'
    && $result[1]['routing']['balancers'][0]['fallbackTag'] === 'vpn-reserve'
    && $result[1]['routing']['balancers'][0]['selector'] === ['vpn-node-']
    && $result[0]['burstObservatory']['pingConfig']['sampling'] === 4,
    'Two independent groups contain only authorized sources and emit native leastLoad options.');
$blocked = $profileService->profiles($sub, [], $xrayOptions, false, $dependencies, $builder);
$check(array_column($blocked[0]['outbounds'], 'protocol') === ['blackhole']
    && $profileService->profiles($sub, [], XrayAutoSettings::defaults(), true, $dependencies, $builder) === [],
    'An HWID result excluding external sources leaves the group blocked and the master switch removes new profiles.');
$groupService->change($groupA, 'delete', []);
$check($groupRepo->find($groupA) === null && $groupRepo->plans($groupA) === [], 'Group deletion removes its assignments only.');

if (getenv('VPN_PRESET_FIXTURE_DIR')) {
    $directory = realpath((string)getenv('VPN_PRESET_FIXTURE_DIR'));
    $allowed = realpath(__DIR__ . '/.tmp');
    if (!$directory || !$allowed || !str_starts_with($directory, $allowed . '/')) throw new RuntimeException('Invalid fixture path');
    $data = [
        'presets' => $presets->all(), 'servers' => $plans->serversForForm(), 'inbounds' => $plans->inboundsForForm(),
        'linkedPlans' => $presets->plans($presetId), 'preset' => $presets->find($presetId),
    ];
    foreach (['server-presets', 'server-preset-form', 'plan-form'] as $screen) {
        $page = $screen === 'plan-form' ? ['plan' => $plans->find($a), 'selectedNodes' => $plans->nodes($a)]
            : ['selectedNodes' => $presets->nodes($presetId)];
        $viewData = FireballPluginVpnManagerV2::viewData($screen === 'plan-form' ? 'plans' : 'servers', $data + $page + [
            'title' => ['server-presets' => 'Пресеты серверов', 'server-preset-form' => 'Редактировать пресет', 'plan-form' => 'Редактировать тариф'][$screen],
        ]);
        file_put_contents($directory . '/' . $screen . '.html', $render($screen, $viewData));
    }
    $onlyGroup = new ExternalVpnSourceService(forBalancer: true);
    $onlyGroup->attachConnection($groupB, str_replace(':443?', ':9443?', $providerUri), 'Только в балансировщике');
    $exclusiveSources = $onlyGroup->itemsForParent($groupB);
    $balancerData = [
        'title' => 'Балансировщики', 'groups' => $groupRepo->all(),
        'plans' => $plans->choices(), 'groupExportEnabled' => true,
        'choices' => ['server' => $plans->serversForForm(), 'inbound' => $plans->inboundsForForm(),
            'preset' => $presets->all(), 'source' => (new \Fireball\VpnManagerV2\Repositories\ExternalSourceRepository())->choices(),
            'group_source' => $exclusiveSources],
        'groupExternalSources' => $exclusiveSources,
    ];
    foreach (['balancers' => BalancerGroupService::unpack($groupRepo->find($groupB)), 'balancers-new' => []] as $screen => $group) {
        $balancerHtml = $render('balancers', FireballPluginVpnManagerV2::viewData('balancers', $balancerData
            + ['group' => $group, 'selectedPlans' => $group ? [$a] : []]));
        file_put_contents($directory . '/' . $screen . '.html', '<!doctype html><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<link rel="stylesheet" href="file://' . htmlSC($root . '/public/assets/default/css/theme.min.css') . '">'
            . '<link rel="stylesheet" href="file://' . htmlSC($root . '/public/assets/default/icons/cartzilla-icons.min.css') . '">'
            . '<link rel="stylesheet" href="file://' . htmlSC($root . '/public/assets/default/css/admin-ui.css') . '">'
            . '<link rel="stylesheet" href="file://' . htmlSC($root . '/plugins/vpn-manager-v2/assets/admin-vpn.css') . '">'
            . '<body class="fb-admin-body"><div class="container py-4">' . $balancerHtml . '</div><script src="file://'
            . htmlSC($root . '/plugins/vpn-manager-v2/assets/vpn-manager-v2.js') . '"></script>');
    }
}
$manager->update($a, ['name' => 'Start 30', 'server_preset_id' => '', 'nodes' => [$single(3, 1)], 'is_active' => 1]);
$check($plans->find($a)['server_preset_id'] === null && $targetOrders($a) === [3], 'Switching to manual applies only the chosen nodes.');
$check($manager->delete($b), 'Archiving a plan releases its preset.');
$service->delete($presetId, 1);
$check($presets->find($presetId) === null && $targetOrders($b) === [3, 2], 'Deleting an unused preset leaves archived plan topology intact.');
echo "PASS preset forms, rename, external subscriptions and connections, plan propagation, and protected deletion.\n";
