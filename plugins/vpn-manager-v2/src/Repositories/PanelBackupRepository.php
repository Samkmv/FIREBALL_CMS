<?php

namespace Fireball\VpnManagerV2\Repositories;

final class PanelBackupRepository
{
    public function recent(int $serverId): array
    {
        return db()->query(
            'SELECT id, backup_format, panel_version, size_bytes, created_at, verified_at
             FROM vpn_v2_panel_backups WHERE server_id = ? ORDER BY created_at DESC, id DESC LIMIT 20',
            [$serverId]
        )->get() ?: [];
    }

    public function countSince(int $serverId, string $cutoff): int
    {
        return (int)db()->query('SELECT COUNT(*) FROM vpn_v2_panel_backups WHERE server_id = ? AND created_at >= ?',
            [$serverId, $cutoff])->getColumn();
    }

    public function save(array $backup, string $encrypted): void
    {
        db()->query(
            'INSERT INTO vpn_v2_panel_backups
                (id, server_id, created_by, backup_format, panel_version, size_bytes, checksum, encrypted_payload,
                 created_at, verified_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$backup['id'], $backup['server_id'], $backup['created_by'], $backup['backup_format'],
                $backup['panel_version'], $backup['size_bytes'], $backup['checksum'], $encrypted,
                $backup['created_at'], $backup['verified_at']]
        );
    }

    public function find(int $serverId, string $id): ?array
    {
        $row = db()->query('SELECT * FROM vpn_v2_panel_backups WHERE server_id = ? AND id = ?', [$serverId, $id])->getOne();

        return is_array($row) ? $row : null;
    }

    public function markVerified(int $serverId, string $id): void
    {
        db()->query('UPDATE vpn_v2_panel_backups SET verified_at = ? WHERE server_id = ? AND id = ?',
            [date('Y-m-d H:i:s'), $serverId, $id]);
    }

    public function purgeExpired(int $serverId, string $cutoff): void
    {
        db()->query('DELETE FROM vpn_v2_panel_backups WHERE server_id = ? AND created_at < ?', [$serverId, $cutoff]);
    }

    public function purgeOverflow(int $serverId): void
    {
        db()->query(
            'DELETE FROM vpn_v2_panel_backups WHERE server_id = ? AND id IN (
                 SELECT id FROM (
                     SELECT id FROM vpn_v2_panel_backups WHERE server_id = ?
                     ORDER BY created_at DESC, id DESC LIMIT 18446744073709551615 OFFSET 30
                 ) AS old_backups
             )',
            [$serverId, $serverId]
        );
    }
}
