<?php

namespace Fireball\VpnManagerV2\Repositories;

final class BalancerGroupRepository
{
    public function all(): array
    {
        return db()->query('SELECT * FROM vpn_v2_balancer_groups ORDER BY sort_order, id')->get() ?: [];
    }

    public function forPlan(int $planId): array
    {
        return db()->query(
            'SELECT g.* FROM vpn_v2_balancer_groups g
             INNER JOIN vpn_v2_balancer_group_plans p ON p.group_id = g.id
             INNER JOIN vpn_v2_plans plan ON plan.id = p.plan_id AND plan.deleted_at IS NULL
             WHERE p.plan_id = ? AND g.is_enabled = 1 ORDER BY g.sort_order, g.id',
            [$planId]
        )->get() ?: [];
    }

    public function find(int $id, bool $lock = false): ?array
    {
        $row = db()->query('SELECT * FROM vpn_v2_balancer_groups WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id])->getOne();
        return is_array($row) ? $row : null;
    }

    public function plans(int $groupId): array
    {
        return array_map('intval', array_column(db()->query(
            'SELECT plan_id FROM vpn_v2_balancer_group_plans WHERE group_id = ? ORDER BY plan_id', [$groupId]
        )->get() ?: [], 'plan_id'));
    }

    public function save(int $id, array $group, array $plans): int
    {
        $values = [
            $group['name'], $group['icon'], $group['sort_order'], (int)$group['is_enabled'],
            json_encode($group['options'], JSON_THROW_ON_ERROR), json_encode($group['members'], JSON_THROW_ON_ERROR),
        ];
        if ($id === 0) {
            db()->query('INSERT INTO vpn_v2_balancer_groups
                (name, icon, sort_order, is_enabled, options_json, members_json) VALUES (?, ?, ?, ?, ?, ?)', $values);
            $id = (int)db()->getInsertId();
        } else {
            db()->query('UPDATE vpn_v2_balancer_groups SET
                name = ?, icon = ?, sort_order = ?, is_enabled = ?, options_json = ?, members_json = ? WHERE id = ?',
                [...$values, $id]);
            db()->query('DELETE FROM vpn_v2_balancer_group_plans WHERE group_id = ?', [$id]);
        }
        foreach ($plans as $plan) {
            db()->query('INSERT INTO vpn_v2_balancer_group_plans (group_id, plan_id) VALUES (?, ?)', [$id, $plan]);
        }
        return $id;
    }

    public function delete(int $id): void
    {
        db()->query('DELETE FROM vpn_v2_balancer_groups WHERE id = ?', [$id]);
    }
}
