<?php

namespace Fireball\VpnManagerV2\Repositories;

final class ServerHealthRepository
{
    public function nextDue(array $excluded = [], array $agents = []): ?array
    {
        $filter = $excluded === [] ? '' : ' AND s.id NOT IN (' . implode(',', array_fill(0, count($excluded), '?')) . ')';
        if ($agents !== []) {
            $filter .= " AND (s.auth_type = 'xray' OR s.id NOT IN (" . implode(',', array_fill(0, count($agents), '?')) . '))';
        }
        $row = db()->query("SELECT s.id, COALESCE(h.consecutive_failures, 0) AS consecutive_failures,
                h.last_success_at, h.snapshot_json
            FROM vpn_v2_servers s LEFT JOIN vpn_v2_server_health h ON h.server_id = s.id
            WHERE s.is_enabled = 1 AND s.maintenance_mode = 0
              AND (h.server_id IS NULL OR h.next_check_at <= NOW()) {$filter}
            ORDER BY COALESCE(h.next_check_at, '1970-01-01') ASC, s.id ASC LIMIT 1", [...$excluded, ...$agents])->getOne();
        return is_array($row) ? $row : null;
    }

    public function find(int $serverId): array
    {
        return db()->query('SELECT * FROM vpn_v2_server_health WHERE server_id = ?', [$serverId])->getOne() ?: [];
    }

    public function reschedule(int $serverId): void
    {
        db()->query('UPDATE vpn_v2_server_health SET next_check_at = NOW() WHERE server_id = ?', [$serverId]);
    }

    public function inbounds(int $serverId): array
    {
        return db()->query("SELECT id, port, network, security FROM vpn_v2_inbounds
            WHERE server_id = ? AND is_enabled = 1 AND status = 'active' ORDER BY id LIMIT 8", [$serverId])->get() ?: [];
    }

    public function save(int $serverId, array $snapshot, int $failures, int $delay): void
    {
        $json = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $now = date('Y-m-d H:i:s');
        $success = $snapshot['state'] === 'healthy' ? $now : null;
        db()->query('INSERT INTO vpn_v2_server_health
            (server_id, state, consecutive_failures, last_check_at, last_success_at, next_check_at, snapshot_json)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE state = VALUES(state), consecutive_failures = VALUES(consecutive_failures),
                last_check_at = VALUES(last_check_at), last_success_at = COALESCE(VALUES(last_success_at), last_success_at),
                next_check_at = VALUES(next_check_at), snapshot_json = VALUES(snapshot_json)',
            [$serverId, $snapshot['state'], $failures, $now, $success, date('Y-m-d H:i:s', time() + $delay), $json]);
        db()->query('INSERT INTO vpn_v2_server_health_checks (server_id, state, checked_at, snapshot_json) VALUES (?, ?, ?, ?)',
            [$serverId, $snapshot['state'], $now, $json]);
        $cutoff = (int)db()->query('SELECT id FROM vpn_v2_server_health_checks WHERE server_id = ? ORDER BY id DESC LIMIT 1 OFFSET 49', [$serverId])->getColumn();
        if ($cutoff > 0) {
            db()->query('DELETE FROM vpn_v2_server_health_checks WHERE server_id = ? AND id < ?', [$serverId, $cutoff]);
        }
    }

    public function latest(): array
    {
        return db()->query('SELECT h.*, s.name AS server_name FROM vpn_v2_server_health h
            INNER JOIN vpn_v2_servers s ON s.id = h.server_id AND s.status <> \'archived\' ORDER BY s.id')->get() ?: [];
    }

    public function all(): array
    {
        $rows = $this->latest();
        foreach ($rows as &$row) {
            $checks = db()->query('SELECT state, checked_at, snapshot_json FROM vpn_v2_server_health_checks
                WHERE server_id = ? ORDER BY id DESC LIMIT 50', [(int)$row['server_id']])->get() ?: [];
            $counts = ['healthy' => 0, 'failed' => 0, 'tunnel_verified' => 0, 'tunnel_failed' => 0];
            $history = [];
            foreach ($checks as $check) {
                $snapshot = json_decode((string)($check['snapshot_json'] ?? ''), true);
                $tunnel = $snapshot['tunnel']['state'] ?? 'unverified';
                $counts[$check['state'] === 'healthy' ? 'healthy' : 'failed']++;
                if (in_array($tunnel, ['verified', 'failed'], true)) {
                    $counts['tunnel_' . $tunnel]++;
                }
                $history[] = ['checked_at' => $check['checked_at'], 'state' => $check['state'], 'tunnel' => $tunnel,
                    'warp' => $snapshot['warp']['state'] ?? 'unverified'];
            }
            $row['checks'] = $counts;
            $row['history'] = $history;
        }
        unset($row);
        return $rows;
    }
}
