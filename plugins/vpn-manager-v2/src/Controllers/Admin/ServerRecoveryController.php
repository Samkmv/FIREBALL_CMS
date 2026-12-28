<?php

namespace Fireball\VpnManagerV2\Controllers\Admin;

use Fireball\VpnManagerV2\Exceptions\VpnManagerV2Exception;
use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Repositories\InboundRepository;
use Fireball\VpnManagerV2\Repositories\OperationQueueRepository;
use Fireball\VpnManagerV2\Repositories\PanelBackupRepository;
use Fireball\VpnManagerV2\Repositories\PanelBackupScheduleRepository;
use Fireball\VpnManagerV2\Repositories\PlanReconciliationRepository;
use Fireball\VpnManagerV2\Repositories\ServerRecoveryRepository;
use Fireball\VpnManagerV2\Repositories\ServerRepository;
use Fireball\VpnManagerV2\Services\InboundSyncService;
use Fireball\VpnManagerV2\Services\FastServerRecoveryService;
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
        $section = $canManageBackups && ($_GET['section'] ?? '') === 'backups' ? 'backups' : 'recovery';
        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/server-recovery', \FireballPluginVpnManagerV2::viewData($section, [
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
            'canExportBackups' => request_is_secure() && Permissions::allows(Permissions::RESTORE_BACKUPS),
            'backupSchedule' => $canManageBackups ? (new PanelBackupScheduleRepository())->find($id) : [],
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

    public function backupSchedule(): void
    {
        Permissions::authorize(Permissions::MANAGE_BACKUPS);
        $id = (int)get_route_param('id');
        try {
            $hours = filter_var(request()->post('interval_hours'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 168]]);
            $days = filter_var(request()->post('retention_days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
            $server = (new ServerRepository())->find($id);
            if ($hours === false || $days === false || !$server || $server['auth_type'] === 'xray') {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_schedule_invalid'));
            }
            (new VpnReconciliationLock())->server($id, fn() => (new PanelBackupScheduleRepository())->save($id, $hours, $days));
            session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_schedule_saved'));
        } catch (\Throwable $exception) {
            session()->setFlash('error', $this->safeError($exception));
        }
        response()->redirect(base_href('/admin/plugins/vpn-manager-v2/servers/' . $id . '/recovery#vpn-panel-backups'));
    }

    public function exportBackup(): never
    {
        Permissions::authorize(Permissions::RESTORE_BACKUPS);
        if (!request_is_secure()) {
            abort('', 403);
        }
        $id = (int)get_route_param('id');
        try {
            $backup = request()->post('backup_id', '');
            if (!is_string($backup) || !preg_match('/^[a-f0-9-]{36}$/D', $backup)
                || request()->post('confirmation') !== 'export_verified_backup') {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_backup_not_found'));
            }
            $download = (new PanelBackupService())->export($id, $backup, (int)(get_user()['id'] ?? 0));
        } catch (\Throwable $exception) {
            session()->setFlash('error', $this->safeError($exception));
            response()->redirect(base_href('/admin/plugins/vpn-manager-v2/servers/' . $id . '/recovery#vpn-panel-backups'));
            exit;
        }
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $download['filename'] . '"');
        header('Content-Length: ' . strlen($download['data']));
        echo $download['data'];
        exit;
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
            $batchSize = $this->batchSize();
            $confirmation = bin2hex(random_bytes(16));
            session()->set($key, ['confirmation' => $confirmation, 'at' => time(),
                'server_signature' => ServerConfigurationSignature::hash($server), 'plan_signature' => $plan['signature'],
                'batch_size' => $batchSize, 'backup' => request()->post('backup_before_recovery') === '1']);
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
                || !hash_equals((string)($preview['confirmation'] ?? ''), $confirmation)
                || ($preview['batch_size'] ?? 0) !== $this->batchSize()
                || ($preview['backup'] ?? false) !== (request()->post('backup_before_recovery') === '1')) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_preview_stale'));
            }
            $mapping = (array)request()->post('mapping', []);
            $result = (new VpnReconciliationLock())->server($id, fn(): array => $this->startRecovery($id, $mapping, $preview));
            $this->json($result + ['queued' => true,
                'message' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_batch_queued')]);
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
        if ($repository->hasPendingRecovery($id)) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_error_reconcile_locked'));
        }
        if (!empty($preview['backup'])) {
            Permissions::authorize(Permissions::MANAGE_BACKUPS);
            $repository->assertPreviewSignature($id, $mapping, (string)$preview['plan_signature']);
            $admin = (int)(get_user()['id'] ?? 0);
            (new PanelBackupService())->create($id, $admin ?: null);
        }
        $database = db();
        $database->beginTransaction();
        try {
            $repository->remap($id, $mapping, (string)$preview['plan_signature']);
            $queue = new OperationQueueRepository();
            $plans = new PlanReconciliationRepository();
            $admin = (int)(get_user()['id'] ?? 0);
            $run = bin2hex(random_bytes(16));
            $signatures = [];
            $operations = [];
            $subscriptions = $repository->subscriptions($id, availableOnly: true);
            foreach (array_chunk($subscriptions, (int)$preview['batch_size']) as $batch) {
                $subscriptionPlans = [];
                $targetSignatures = [];
                foreach ($batch as $subscription) {
                    $planId = (int)$subscription['plan_id'];
                    $subscriptionPlans[(int)$subscription['id']] = $planId;
                    $targetSignatures[$planId] = $signatures[$planId] ??= FastServerRecoveryService::targetSignature(
                        FastServerRecoveryService::targets($plans, $planId, $id)
                    );
                }
                $operation = $queue->enqueue('recover_server_batch', 'manual_sync', $id, null, null, [
                    'repair_server_id' => $id, 'repair_server_signature' => $signature, 'recovery_run' => $run,
                    'subscription_plans' => $subscriptionPlans, 'target_signatures' => $targetSignatures,
                ], $admin);
                $queue->setRecoveryTotal((int)$operation['id'], count($batch));
                $operations[] = (string)$operation['operation_id'];
            }
            if ($operations === []) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_no_targets'));
            }
            $database->commit();
            return ['operation_ids' => $operations, 'run_id' => $run];
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }
    }

    private function batchSize(): int
    {
        $value = request()->post('batch_size', 'auto');
        if (!in_array($value, ['auto', '25', '50', '100'], true)) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_recovery_preview_stale'));
        }
        return $value === 'auto' ? 100 : (int)$value;
    }

    public function process(): never
    {
        Permissions::authorize(Permissions::RECONCILE);
        $id = (int)get_route_param('id');
        $uuid = trim((string)request()->post('operation_id', ''));
        $row = (new ServerRecoveryRepository())->operation($id, $uuid);
        if (!$row) { $this->json(['error' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_operation_not_found')], 404); }
        $queue = new OperationQueueRepository();
        $cancel = request()->post('cancel') === '1';
        $retry = request()->post('retry') === '1';
        $batch = $row['operation_type'] === 'recover_server_batch';
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if ($cancel) {
            $queue->cancel($uuid);
        } elseif ($retry) {
            $queue->retryOperation($uuid);
        }
        if (!$cancel && (!$batch || $retry || request()->post('continue') === '1')) {
            (new RemoteOperationProcessor())->processOperation($uuid, recoverySliceSize: $batch ? 5 : null);
        }
        $progress = $queue->progress($uuid);
        if (!$progress) {
            $this->json(['error' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_operation_not_found')], 404);
        }
        if (!$batch && $progress['status'] !== 'completed') {
            $subscription = (new PlanReconciliationRepository())->subscription((int)$row['subscription_id']);
            $progress['last_error'] = ($subscription['last_error'] ?? null) ?: ($progress['last_error'] ?? null);
        }
        $progress['status_label'] = LocalizedValue::operationStatus($progress['status']);
        $this->json($progress);
    }

    public function runProgress(): never
    {
        Permissions::authorize(Permissions::VIEW);
        $id = (int)get_route_param('id');
        $run = request()->get('run', '');
        if (!is_string($run) || !preg_match('/^[a-f0-9]{32}$/D', $run)) {
            $this->json(['error' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_operation_not_found')], 404);
        }
        $this->json(['operations' => (new OperationQueueRepository())->recoveryRunProgress($id, $run)]);
    }

    public function stopRun(): never
    {
        Permissions::authorize(Permissions::RECONCILE);
        $id = (int)get_route_param('id');
        $run = request()->post('run', '');
        if (!is_string($run) || !preg_match('/^[a-f0-9]{32}$/D', $run)) {
            $this->json(['error' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_operation_not_found')], 404);
        }
        $this->json(['cancelled' => (new OperationQueueRepository())->cancelRecoveryRun($id, $run)]);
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
