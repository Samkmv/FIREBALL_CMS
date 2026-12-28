<?php

namespace Fireball\VpnManagerV2\Repositories;

final class RoutingProfileRepository
{
    public function choices(): array
    {
        return db()->query('SELECT id, name FROM vpn_v2_routing_profiles ORDER BY name, id')->get() ?: [];
    }

    public function find(int $id): ?array
    {
        $row = db()->query('SELECT * FROM vpn_v2_routing_profiles WHERE id = ?', [$id])->getOne();
        return is_array($row) ? $row : null;
    }

    public function save(int $id, string $name, array $configuration, int $revision): int
    {
        $json = json_encode($configuration, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($id === 0) {
            db()->query('INSERT INTO vpn_v2_routing_profiles (name, configuration_json) VALUES (?, ?)', [$name, $json]);
            return (int)db()->getInsertId();
        }

        db()->query('UPDATE vpn_v2_routing_profiles
            SET name = ?, configuration_json = ?, revision = revision + 1 WHERE id = ? AND revision = ?',
            [$name, $json, $id, $revision]);
        return db()->rowCount() === 1 ? $id : 0;
    }
}
