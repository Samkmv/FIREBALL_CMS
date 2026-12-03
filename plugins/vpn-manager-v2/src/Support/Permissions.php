<?php

namespace Fireball\VpnManagerV2\Support;

final class Permissions
{
    public const VIEW = 'vpn_v2.view';
    public const MANAGE = 'vpn_v2.manage';
    public const MANAGE_SERVERS = 'vpn_v2.servers.manage';
    public const MANAGE_INBOUNDS = 'vpn_v2.inbounds.manage';
    public const MANAGE_PLANS = 'vpn_v2.plans.manage';
    public const MANAGE_SUBSCRIPTIONS = 'vpn_v2.subscriptions.manage';
    public const CREATE_CONNECTIONS = 'vpn_v2.connections.create';
    public const DELETE_CONNECTIONS = 'vpn_v2.connections.delete';
    public const RECONCILE = 'vpn_v2.reconcile';
    public const MANAGE_BACKUPS = 'vpn_v2.backups.manage';
    public const RESTORE_BACKUPS = 'vpn_v2.backups.restore';
    public const MANAGE_SETTINGS = 'vpn_v2.settings.manage';
    public const VIEW_EVENTS = 'vpn_v2.events.view';

    public static function definitions(): array
    {
        return [
            self::VIEW => 'vpn_manager_v2_permission_view',
            self::MANAGE => 'vpn_manager_v2_permission_manage',
            self::MANAGE_SERVERS => 'vpn_manager_v2_permission_servers',
            self::MANAGE_INBOUNDS => 'vpn_manager_v2_permission_inbounds',
            self::MANAGE_PLANS => 'vpn_manager_v2_permission_plans',
            self::MANAGE_SUBSCRIPTIONS => 'vpn_manager_v2_permission_subscriptions',
            self::CREATE_CONNECTIONS => 'vpn_manager_v2_permission_connections_create',
            self::DELETE_CONNECTIONS => 'vpn_manager_v2_permission_connections_delete',
            self::RECONCILE => 'vpn_manager_v2_permission_reconcile',
            self::MANAGE_BACKUPS => 'vpn_manager_v2_permission_backups',
            self::RESTORE_BACKUPS => 'vpn_manager_v2_permission_backup_restore',
            self::MANAGE_SETTINGS => 'vpn_manager_v2_permission_settings',
            self::VIEW_EVENTS => 'vpn_manager_v2_permission_events',
        ];
    }

    public static function allows(string $permission, ?array $user = null): bool
    {
        if (!array_key_exists($permission, self::definitions())) {
            return false;
        }
        $user ??= get_user();

        return is_array($user) && in_array((string)($user['role'] ?? ''), ['creator', 'admin'], true);
    }

    public static function authorize(string $permission): void
    {
        if (!self::allows($permission)) {
            abort('', 403);
        }
    }

    private function __construct()
    {
    }
}
