<?php

namespace Fireball\VpnManagerV2\Support;

use Fireball\VpnManagerV2\Exceptions\ProvisioningException;

final class VpnReconciliationLock
{
    public function plan(int $planId, callable $callback, int $timeout = 0): mixed
    {
        return $this->within('vpn_v2:plan_reconcile:' . $planId, $callback, $timeout);
    }

    public function subscriptionNode(
        int $subscriptionId,
        int $serverId,
        int $inboundId,
        callable $callback,
        int $timeout = 2
    ): mixed {
        return $this->within(
            'vpn_v2:subscription_node_create:' . $subscriptionId . ':' . $serverId . ':' . $inboundId,
            $callback,
            $timeout
        );
    }

    public function externalSource(int $sourceId, callable $callback): mixed
    {
        return $this->within('vpn_v2:external_source:' . $sourceId, $callback, 0);
    }

    public function server(int $serverId, callable $callback): mixed
    {
        return $this->within('vpn_v2:server_operation:' . $serverId, $callback, 0);
    }

    public function subscriptionServers(int $subscriptionId, callable $callback): mixed
    {
        $rows = db()->query(
            'SELECT server_id FROM vpn_v2_subscription_nodes WHERE subscription_id = ?
             UNION SELECT pn.server_id FROM vpn_v2_plan_nodes pn
                 INNER JOIN vpn_v2_subscriptions sub ON sub.plan_id = pn.plan_id
                 WHERE sub.id = ? AND pn.is_enabled = 1',
            [$subscriptionId, $subscriptionId]
        )->get() ?: [];
        $servers = array_map('intval', array_column($rows, 'server_id'));
        sort($servers, SORT_NUMERIC);
        foreach (array_reverse($servers) as $id) {
            $next = $callback;
            $callback = fn() => $this->server($id, $next);
        }
        return $callback();
    }

    private function within(string $name, callable $callback, int $timeout): mixed
    {
        $timeout = max(0, min(15, $timeout));
        if ((int)db()->query('SELECT GET_LOCK(?, ?)', [$name, $timeout])->getColumn() !== 1) {
            throw new ProvisioningException(
                \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_reconcile_locked')
            );
        }

        try {
            return $callback();
        } finally {
            try {
                db()->query('SELECT RELEASE_LOCK(?)', [$name]);
            } catch (\Throwable) {
                // MySQL releases advisory locks when the connection closes.
            }
        }
    }
}
