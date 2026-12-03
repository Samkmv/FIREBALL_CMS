<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Clients\ServerClientFactory;
use Fireball\VpnManagerV2\Clients\ThreeXuiClient;
use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Repositories\PanelBackupRepository;
use Fireball\VpnManagerV2\Repositories\PanelBackupScheduleRepository;
use Fireball\VpnManagerV2\Repositories\ServerRepository;
use Fireball\VpnManagerV2\Repositories\SubscriptionRepository;
use Fireball\VpnManagerV2\Support\SecretCipher;
use Fireball\VpnManagerV2\Support\ServerConfigurationSignature;
use Fireball\VpnManagerV2\Support\Uuid;
use Fireball\VpnManagerV2\Support\VpnReconciliationLock;

final class PanelBackupService
{
    public function __construct(private readonly ?\Closure $clientFactory = null)
    {
    }

    public function create(int $serverId, ?int $adminId, ?string $scheduledAt = null): string
    {
        return (new VpnReconciliationLock())->server($serverId, function () use ($serverId, $adminId, $scheduledAt): string {
            $servers = new ServerRepository();
            $server = $servers->findWithSecrets($serverId);
            if (!$server || empty($server['is_enabled']) || $server['auth_type'] === 'xray') {
                throw $this->error('vpn_manager_v2_backup_unavailable');
            }
            $repository = new PanelBackupRepository();
            $schedule = (new PanelBackupScheduleRepository())->find($serverId);
            if ($scheduledAt !== null && (($schedule['last_attempt_at'] ?? '') !== $scheduledAt
                    || ($schedule['last_status'] ?? '') !== 'running' || empty($schedule['interval_hours']))) {
                throw $this->error('vpn_manager_v2_backup_unavailable');
            }
            $now = time();
            $cutoff = date('Y-m-d H:i:s', $now - (int)$schedule['retention_days'] * 86400);
            $latest = $repository->recent($serverId)[0]['created_at'] ?? '';
            if (strtotime($latest) > $now - 60 || ($scheduledAt === null && $repository->countSince($serverId, $cutoff) >= 30)) {
                throw $this->error('vpn_manager_v2_backup_limit');
            }

            $config = (new ServerSecretService())->clientConfig($server);
            $client = $this->clientFactory !== null ? ($this->clientFactory)($config) : ServerClientFactory::create($config);
            if (!$client instanceof ThreeXuiClient) {
                throw $this->error('vpn_manager_v2_backup_unavailable');
            }
            $bytes = $client->downloadPanelDatabase();
            $format = $this->databaseFormat($bytes);
            $currentServer = $servers->findWithSecrets($serverId);
            if ($format === null || !$currentServer
                || !hash_equals(ServerConfigurationSignature::hash($server), ServerConfigurationSignature::hash($currentServer))) {
                throw $this->error('vpn_manager_v2_backup_download_failed');
            }

            $backup = [
                'id' => Uuid::v4(), 'server_id' => $serverId, 'created_by' => $adminId,
                'backup_format' => $format, 'panel_version' => $server['api_version'] ?? null,
                'size_bytes' => strlen($bytes), 'checksum' => hash('sha256', $bytes),
                'created_at' => date('Y-m-d H:i:s', $now), 'verified_at' => null,
            ];
            $encrypted = SecretCipher::encrypt(json_encode([
                'id' => $backup['id'], 'server_id' => $serverId, 'format' => $format,
                'content' => base64_encode($bytes),
            ], JSON_THROW_ON_ERROR));
            unset($bytes);
            $this->verifiedBytes($backup + ['encrypted_payload' => $encrypted]);
            $backup['verified_at'] = $backup['created_at'];

            $database = db();
            $database->beginTransaction();
            try {
                $repository->save($backup, $encrypted);
                $repository->purgeExpired($serverId, $cutoff);
                if ($scheduledAt !== null) {
                    $repository->purgeOverflow($serverId);
                }
                (new SubscriptionRepository())->logEvent('server.backup_created', null, null, $serverId, null, $adminId,
                    ['backup_id' => $backup['id'], 'size_bytes' => $backup['size_bytes']]);
                $database->commit();
            } catch (\Throwable $exception) {
                if ($database->inTransaction()) {
                    $database->rollBack();
                }
                throw $exception;
            }

            return $backup['id'];
        });
    }

    public function verify(int $serverId, string $id): void
    {
        $repository = new PanelBackupRepository();
        $record = $repository->find($serverId, $id);
        if (!$record) {
            throw $this->error('vpn_manager_v2_backup_not_found');
        }
        $this->verifiedBytes($record);
        $repository->markVerified($serverId, $id);
    }

    public function export(int $serverId, string $id, int $adminId): array
    {
        $repository = new PanelBackupRepository();
        $record = $repository->find($serverId, $id);
        if (!$record) {
            throw $this->error('vpn_manager_v2_backup_not_found');
        }
        $bytes = $this->verifiedBytes($record);
        $repository->markVerified($serverId, $id);
        (new SubscriptionRepository())->logEvent('server.backup_exported', null, null, $serverId, null, $adminId,
            ['backup_id' => $id, 'size_bytes' => strlen($bytes)]);
        $extension = $record['backup_format'] === 'SQLite' ? 'db' : 'dump';
        return ['data' => $bytes, 'filename' => '3x-ui-' . $serverId . '-' . $id . '.' . $extension];
    }

    private function verifiedBytes(array $record): string
    {
        try {
            $content = json_decode(SecretCipher::decrypt($record['encrypted_payload']), true, 8, JSON_THROW_ON_ERROR);
            $bytes = base64_decode((string)($content['content'] ?? ''), true);
            if (is_string($bytes) && strlen($bytes) === (int)$record['size_bytes']
                && ($content['id'] ?? '') === $record['id'] && ($content['server_id'] ?? 0) === (int)$record['server_id']
                && ($content['format'] ?? '') === $record['backup_format'] && $this->databaseFormat($bytes) === $record['backup_format']
                && hash_equals((string)$record['checksum'], hash('sha256', $bytes))) {
                return $bytes;
            }
        } catch (\Throwable) {
            // Never include archived bytes or decryption details in flash messages or logs.
        }
        throw $this->error('vpn_manager_v2_backup_integrity_failed');
    }

    private function databaseFormat(string $bytes): ?string
    {
        if (strlen($bytes) >= 512 && str_starts_with($bytes, "SQLite format 3\0")) {
            $pageSize = unpack('n', substr($bytes, 16, 2))[1];
            $pageSize = $pageSize === 1 ? 65536 : $pageSize;
            $pageCount = unpack('N', substr($bytes, 28, 4))[1];
            if ($pageSize >= 512 && $pageSize <= 65536 && ($pageSize & ($pageSize - 1)) === 0
                && $pageCount > 0 && $pageSize * $pageCount === strlen($bytes)) {
                return 'SQLite';
            }
        }
        if (strlen($bytes) >= 64 && str_starts_with($bytes, 'PGDMP')) {
            return 'PostgreSQL';
        }

        return null;
    }

    private function error(string $key): ValidationException
    {
        return new ValidationException(\FireballPluginVpnManagerV2::t($key));
    }
}
