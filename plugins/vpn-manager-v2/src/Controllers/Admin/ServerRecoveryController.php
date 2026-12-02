<?php

namespace Fireball\VpnManagerV2\Controllers\Admin;

use Fireball\VpnManagerV2\Exceptions\VpnManagerV2Exception;
use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Repositories\InboundRepository;
use Fireball\VpnManagerV2\Repositories\OperationQueueRepository;
use Fireball\VpnManagerV2\Repositories\PanelBackupRepository;
use Fireball\VpnManagerV2\Repositories\ServerRecoveryRepository;
use Fireball\VpnManagerV2\Repositories\ServerRepository;
use Fireball\VpnManagerV2\Services\InboundSyncService;
use Fireball\VpnManagerV2\Services\PanelBackupService;
use Fireball\VpnManagerV2\Services\RemoteOperationProcessor;
use Fireball\VpnManagerV2\Support\LocalizedValue;
use Fireball\VpnManagerV2\Support\Permissions;
use Fireball\VpnManagerV2\Support\ServerConfigurationSignature;
use Fireball\VpnManagerV2\Support\VpnReconciliationLock;

final class ServerRecoveryController
{
    public function discrepancies(): string
    {
        Permissions::authorize(Permissions::VIEW);
        $servers = array_column((new ServerRepository())->all(), null, 'id');
        $id = (int)request()->get('server', array_key_first($servers));
        $server = $servers[$id] ?? null;
        $page = max(1, min(100000, (int)request()->get('page', 1)));
        $rows = $server ? (new ServerRecoveryRepository())->discrepancies($id, ($page - 1) * 50) : [];

        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/discrepancies',
            \FireballPluginVpnManagerV2::viewData('discrepancies', [
                'title' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_discrepancies_title'),
                'servers' => $servers,
                'server' => $server,
                'rows' => array_slice($rows, 0, 50),
                'page' => $page,
                'hasNext' => count($rows) > 50,
            ]));
    }

    public function index(): string
    {
        Permissions::authorize(Permissions::VIEW);
        $id = (int)get_route_param('id');
        $server = (new ServerRepository())->find($id);
        if (!$server) { abort('', 404); }
        $repository = new ServerRecoveryRepository();
        $canManageBackups = Permissions::allows(Permissions::MANAGE_BACKUPS);
        $targets = $repository->targets($id);
        $inbounds = (new InboundRepository())->forServer($id);
        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/server-recovery', \FireballPluginVpnManagerV2::viewData('servers', [
            'title' => sprintf(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_title'), $server['name']),
            'subtitle' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_help'),
            'server' => $server,
            'targets' => $targets,
            'inbounds' => $inbounds,
            'suggestedMapping' => $repository->suggestMapping($targets, $inbounds) ?? [],
            'subscriptions' => $repository->subscriptions($id),
            'dependencies' => (new ServerRepository())->dependencies($id),
            'recoveryOperations' => $repository->operations($id),
            'recoverySignature' => $this->signature($id),
            'inspected' => $this->inspected($id),
            'canManageBackups' => $canManageBackups,
            'backups' => $canManageBackups ? (new PanelBackupRepository())->recent($id) : [],
        ]));
    }

    public function backup(): void
    {
        Permissions::authorize(Permissions::MANAGE_BACKUPS);
        $id = (int)get_route_param('id');
        try {
            $userId = (int)(get_user()['id'] ?? 0);
            (new PanelBackupService())->create($id, $userId > 0 ? $userId : null);
            session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_created'));
        } catch (\Throwable $exception) {
            session()->setFlash('error', $this->safeError($exception));
        }
        response()->redirect(base_href('/admin/plugins/vpn-manager-v2/servers/' . $id . '/recovery#vpn-panel-backups'));
    }

    public function verifyBackup(): void
    {
        Permissions::authorize(Permissions::MANAGE_BACKUPS);
        $id = (int)get_route_param('id');
        try {
            $backupId = request()->post('backup_id', '');
            if (!is_string($backupId)) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_not_found'));
            }
            (new PanelBackupService())->verify($id, $backupId);
            session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_verified'));
        } catch (\Throwable $exception) {
            session()->setFlash('error', $this->safeError($exception));
        }
        response()->redirect(base_href('/admin/plugins/vpn-manager-v2/servers/' . $id . '/recovery#vpn-panel-backups'));
    }

    public function inspect(): void
    {
        Permissions::authorize(Permissions::RECONCILE);
        $id = (int)get_route_param('id');
        try {
            $this->inspectServer($id);
            session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_inspected'));
        } catch (\Throwable $exception) {
            session()->remove('vpn_recovery_' . $id);
            session()->setFlash('error', $this->safeError($exception));
        }
        response()->redirect(base_href('/admin/plugins/vpn-manager-v2/servers/' . $id . '/recovery'));
    }

    public function preview(): never
    {
        Permissions::authorize(Permissions::RECONCILE);
        $id = (int)get_route_param('id');
        $key = 'vpn_recovery_preview_' . $id;
        session()->remove($key);
        try {
            $server = $this->requireInspectedServer($id);
            $plan = (new ServerRecoveryRepository())->preview($id, (array)request()->post('mapping', []));
            $confirmation = bin2hex(random_bytes(16));
            session()->set($key, ['confirmation' => $confirmation, 'at' => time(),
                'server_signature' => ServerConfigurationSignature::hash($server), 'plan_signature' => $plan['signature']]);
            $this->json(['confirmation' => $confirmation, 'rows' => $plan['rows'], 'moving' => $plan['moving'],
                'subscription_count' => $plan['subscription_count']]);
        } catch (\Throwable $exception) {
            $this->json(['error' => $this->safeError($exception)], 422);
        }
    }

    public function apply(): never
    {
        Permissions::authorize(Permissions::RECONCILE);
        $id = (int)get_route_param('id');
        $key = 'vpn_recovery_preview_' . $id;
        $preview = session()->get($key, []);
        // Consume the approval before any write so a repeated POST cannot start another recovery.
        session()->remove($key);
        try {
            $confirmation = request()->post('confirmation', '');
            if (!is_array($preview) || (int)($preview['at'] ?? 0) <= time() - 300 || !is_string($confirmation) || $confirmation === ''
                || !hash_equals((string)($preview['confirmation'] ?? ''), $confirmation)) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_preview_stale'));
            }
            $mapping = (array)request()->post('mapping', []);
            $operations = (new VpnReconciliationLock())->server($id, fn(): array => $this->startRecovery($id, $mapping, $preview));
            $this->json(['operation_ids' => $operations, 'message' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_started')]);
        } catch (\Throwable $exception) {
            $this->json(['error' => $this->safeError($exception)], 422);
        }
    }

    public function quickReplace(int $id): void
    {
        Permissions::authorize(Permissions::RECONCILE);
        try {
            $this->inspectServer($id);
            session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_choose_targets'));
        } catch (\Throwable $exception) {
            session()->setFlash('error', $this->safeError($exception));
        }
    }

    private function inspectServer(int $id): void
    {
        session()->remove('vpn_recovery_' . $id);
        session()->remove('vpn_recovery_preview_' . $id);
        $signature = $this->signature($id);
        (new InboundSyncService())->sync($id);
        session()->set('vpn_recovery_' . $id, ['signature' => $signature, 'at' => time()]);
    }

    private function requireInspectedServer(int $id): array
    {
        $server = (new ServerRepository())->findWithSecrets($id);
        if (!$this->inspected($id) || !$server || empty($server['is_enabled']) || !empty($server['maintenance_mode'])
            || empty($server['allow_new_connections'])) {
            throw new ValidationException(
                \FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_check_required'));
        }

        return $server;
    }

    private function startRecovery(int $id, array $mapping, array $preview): array
    {
        $signature = ServerConfigurationSignature::hash($this->requireInspectedServer($id));
        if (!hash_equals((string)$preview['server_signature'], $signature)) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_preview_stale'));
        }
        $repository = new ServerRecoveryRepository();
        $repository->remap($id, $mapping, (string)$preview['plan_signature']);
        $queue = new OperationQueueRepository();
        $user = get_user();
        $operations = [];
        foreach ($repository->subscriptions($id, availableOnly: true) as $subscription) {
            $operation = $queue->enqueue('sync_subscription', 'manual_sync', $id,
                (int)$subscription['id'], null,
                ['repair_server_id' => $id, 'repair_server_signature' => $signature], (int)($user['id'] ?? 0));
            $operations[] = (string)$operation['operation_id'];
        }

        return $operations;
    }

    public function process(): never
    {
        Permissions::authorize(Permissions::RECONCILE);
        $id = (int)get_route_param('id');
        $uuid = trim((string)request()->post('operation_id', ''));
        $row = (new ServerRecoveryRepository())->operation($id, $uuid);
        if (!$row) { $this->json(['error' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_operation_not_found')], 404); }
        $queue = new OperationQueueRepository();
        if (!empty(request()->post('retry'))) { $queue->retryOperation($uuid); }
        (new RemoteOperationProcessor())->processOperation($uuid);
        $progress = $queue->progress($uuid) ?? $row;
        if ($progress['status'] !== 'completed') {
            $subscription = (new \Fireball\VpnManagerV2\Repositories\PlanReconciliationRepository())
                ->subscription((int)$row['subscription_id']);
            $progress['last_error'] = ($subscription['last_error'] ?? null) ?: ($progress['last_error'] ?? null);
        }
        $progress['status_label'] = LocalizedValue::operationStatus($progress['status']);
        $this->json($progress);
    }

    private function safeError(\Throwable $exception): string
    {
        return $exception instanceof VpnManagerV2Exception ? $exception->getMessage()
            : \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_sync_generic');
    }

    private function signature(int $id): string
    {
        $server = (new ServerRepository())->findWithSecrets($id) ?? [];
        return ServerConfigurationSignature::hash($server);
    }

    private function inspected(int $id): bool
    {
        $check = session()->get('vpn_recovery_' . $id, []);
        return is_array($check) && (int)($check['at'] ?? 0) > time() - 1800
            && hash_equals((string)($check['signature'] ?? ''), $this->signature($id));
    }

    private function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }
}
