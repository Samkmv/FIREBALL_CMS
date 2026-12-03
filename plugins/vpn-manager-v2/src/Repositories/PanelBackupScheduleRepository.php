<?php

namespace Fireball\VpnManagerV2\Repositories;

final class PanelBackupScheduleRepository
{
    public function find(int $serverId): array
    {
        return db()->query('SELECT * FROM vpn_v2_panel_backup_schedules WHERE server_id = ?', [$serverId])->getOne()
            ?: ['interval_hours' => 0, 'retention_days' => 30, 'next_attempt_at' => null, 'last_status' => null];
    }

    public function save(int $serverId, int $intervalHours, int $retentionDays): void
    {
        $next = $intervalHours > 0 ? date('Y-m-d H:i:s', time() + $intervalHours * 3600) : null;
        db()->query(
            'INSERT INTO vpn_v2_panel_backup_schedules (server_id, interval_hours, retention_days, next_attempt_at)
             VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE
             interval_hours = ?, retention_days = ?, next_attempt_at = ?, last_attempt_at = NULL, last_status = NULL',
            [$serverId, $intervalHours, $retentionDays, $next, $intervalHours, $retentionDays, $next]
        );
    }

    public function due(): array
    {
        return db()->query(
            "SELECT backup.* FROM vpn_v2_panel_backup_schedules backup
             INNER JOIN vpn_v2_servers server ON server.id = backup.server_id
             WHERE backup.interval_hours > 0 AND backup.next_attempt_at <= NOW()
                 AND server.is_enabled = 1 AND server.auth_type <> 'xray' AND server.status <> 'archived'
             ORDER BY backup.next_attempt_at, backup.server_id LIMIT 5"
        )->get() ?: [];
    }

    public function reserve(array $schedule, string $startedAt): bool
    {
        db()->query(
            "UPDATE vpn_v2_panel_backup_schedules SET next_attempt_at = DATE_ADD(NOW(), INTERVAL 15 MINUTE),
                 last_attempt_at = ?, last_status = 'running'
             WHERE server_id = ? AND interval_hours = ? AND next_attempt_at = ? AND next_attempt_at <= NOW()",
            [$startedAt, (int)$schedule['server_id'], (int)$schedule['interval_hours'], $schedule['next_attempt_at']]
        );
        return db()->rowCount() === 1;
    }

    public function finish(int $serverId, string $startedAt, bool $success): void
    {
        db()->query(
            "UPDATE vpn_v2_panel_backup_schedules SET last_status = ?,
                  next_attempt_at = IF(?, DATE_ADD(last_attempt_at, INTERVAL interval_hours HOUR), next_attempt_at)
             WHERE server_id = ? AND last_attempt_at = ? AND last_status = 'running'",
            [$success ? 'completed' : 'failed', (int)$success, $serverId, $startedAt]
        );
    }
}
