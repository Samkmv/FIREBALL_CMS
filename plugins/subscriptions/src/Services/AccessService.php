<?php

namespace Fireball\Subscriptions\Services;

use Fireball\Subscriptions\Repositories\ContentRuleRepository;

final class AccessService
{
    private array $subscriptionCache = [];
    private array $permissionCache = [];
    private array $roleCache = [];
    private array $prefetchedRules = [];
    private array $archivePeriods = [];
    private array $archiveResources = [];

    public function prefetchContentRules(string $type, array $ids): void
    {
        foreach ((new ContentRuleRepository())->findMany($type, $ids) as $id => $rule) {
            $this->prefetchedRules[$type . ':' . $id] = $rule;
        }
    }

    public function activeSubscription(int $userId, bool $lock = false): ?array
    {
        return $this->findActiveSubscription($userId, $lock);
    }

    /** Match any current subscription, not just the longest/latest one. */
    public function activeSubscriptionForPlans(int $userId, array $planIds): ?array
    {
        $planIds = array_values(array_unique(array_filter(array_map('intval', $planIds), static fn(int $id): bool => $id > 0)));
        if ($planIds === []) return null;
        sort($planIds);

        return $this->findActiveSubscription($userId, false, $planIds);
    }

    private function findActiveSubscription(int $userId, bool $lock, array $planIds = []): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        $cacheKey = $planIds === [] ? $userId : 'plans:' . $userId . ':' . implode(',', $planIds);
        if (!$lock && array_key_exists($cacheKey, $this->subscriptionCache)) {
            return $this->subscriptionCache[$cacheKey];
        }
        $now = date('Y-m-d H:i:s');
        $suffix = $lock ? ' FOR UPDATE' : '';
        $planWhere = $planIds === [] ? '' : ' AND s.plan_id IN (' . implode(',', array_fill(0, count($planIds), '?')) . ')';
        $row = db()->query(
            "SELECT s.*, p.name AS plan_name, p.slug AS plan_slug, p.grace_period_days
             FROM subscriptions s
             INNER JOIN subscription_plans p ON p.id = s.plan_id
             WHERE s.user_id = ?
               AND s.archived_at IS NULL
               AND (
                    (s.status IN ('active', 'cancelled') AND s.starts_at <= ? AND (s.ends_at IS NULL OR s.ends_at > ?))
                    OR (s.status = 'grace_period' AND s.starts_at <= ? AND COALESCE(s.grace_ends_at, s.ends_at) > ?)
               )
             {$planWhere}
             ORDER BY (s.ends_at IS NULL) DESC, COALESCE(s.grace_ends_at, s.ends_at) DESC, s.id DESC
             LIMIT 1{$suffix}",
            [$userId, $now, $now, $now, $now, ...$planIds]
        )->getOne();

        $subscription = is_array($row) ? $row : null;
        if (!$lock) {
            $this->subscriptionCache[$cacheKey] = $subscription;
        }

        return $subscription;
    }

    public function hasActiveSubscription(int $userId): bool
    {
        return $this->activeSubscription($userId) !== null;
    }

    public function can(int $userId, string $permission, array $context = []): bool
    {
        if ($userId <= 0) {
            return false;
        }
        if (str_starts_with($permission, 'camera_archive.')) {
            $from = isset($context['from']) && is_string($context['from']) ? strtotime($context['from']) : false;
            $to = isset($context['to']) && is_string($context['to']) ? strtotime($context['to']) : false;
            $cameraId = $context['camera_id'] ?? null;

            return (is_int($cameraId) || is_string($cameraId)) && $from !== false && $to !== false
                && self::archiveContains($this->archiveWindows($userId, (string)$cameraId, $permission), $from, $to);
        }
        if (in_array($this->userRole($userId), ['creator', 'admin'], true)) {
            return true;
        }

        $subscription = $this->activeSubscription($userId);
        if (!$subscription) {
            return false;
        }
        $permissions = $this->permissions((int)$subscription['plan_id']);
        if (empty($permissions[$permission])) {
            return false;
        }

        return true;
    }

    public function contentDecision(int $userId, string $contentType, string|int $contentId): array
    {
        $key = $contentType . ':' . $contentId;
        $rule = array_key_exists($key, $this->prefetchedRules)
            ? $this->prefetchedRules[$key] : (new ContentRuleRepository())->find($contentType, $contentId);
        if (!$rule && $contentType === 'post') {
            $rule = $this->defaultPostRule();
        }
        if (!$rule || (string)$rule['access_mode'] === 'public') {
            return ['allowed' => true, 'reason' => 'public', 'rule' => $rule];
        }
        if (in_array((string)($this->userRole($userId)), ['creator', 'admin'], true)) {
            return ['allowed' => true, 'reason' => 'administrator', 'rule' => $rule];
        }
        if ($userId <= 0) {
            return ['allowed' => false, 'reason' => 'authentication_required', 'rule' => $rule];
        }
        if ((string)$rule['access_mode'] === 'authenticated') {
            return ['allowed' => true, 'reason' => 'authenticated', 'rule' => $rule];
        }
        $subscription = $this->activeSubscription($userId);
        if (!$subscription) {
            return ['allowed' => false, 'reason' => 'subscription_required', 'rule' => $rule];
        }
        if ((string)$rule['access_mode'] === 'plans') {
            $subscription = $this->activeSubscriptionForPlans($userId, (array)$rule['plan_ids']);
            if (!$subscription) {
                return ['allowed' => false, 'reason' => 'plan_required', 'rule' => $rule];
            }
        }
        if ((string)$rule['access_mode'] === 'permission') {
            $permission = trim((string)($rule['required_permission'] ?? 'posts.view_paid')) ?: 'posts.view_paid';
            if (!$this->can($userId, $permission, ['content_type' => $contentType, 'content_id' => $contentId])) {
                return ['allowed' => false, 'reason' => 'permission_required', 'rule' => $rule];
            }
        }
        $subscriberPermission = $contentType === 'video' ? 'videos.view_paid' : 'posts.view_paid';
        if ((string)$rule['access_mode'] === 'subscribers' && !$this->can($userId, $subscriberPermission)) {
            return ['allowed' => false, 'reason' => 'permission_required', 'rule' => $rule];
        }

        return ['allowed' => true, 'reason' => 'subscription', 'rule' => $rule, 'subscription' => $subscription];
    }

    public function permissions(int $planId): array
    {
        if (array_key_exists($planId, $this->permissionCache)) {
            return $this->permissionCache[$planId];
        }
        $rows = db()->query(
            'SELECT permission_key, permission_value FROM subscription_plan_permissions WHERE plan_id = ?',
            [$planId]
        )->get() ?: [];
        $permissions = [];
        foreach ($rows as $row) {
            $decoded = json_decode((string)$row['permission_value'], true);
            $permissions[(string)$row['permission_key']] = json_last_error() === JSON_ERROR_NONE
                ? $decoded
                : (string)$row['permission_value'];
        }

        return $this->permissionCache[$planId] = $permissions;
    }

    /** Archive windows are half-open, using only the paid or granted period. */
    public function archiveWindows(int $userId, string $cameraId, string $permission = 'camera_archive.view'): array
    {
        if ($userId <= 0 || !preg_match('/\A[a-zA-Z0-9._:-]{1,190}\z/', $cameraId)
            || !in_array($permission, ['camera_archive.view', 'camera_archive.download'], true)) {
            return [];
        }

        $now = time();
        $period = $this->archivePeriod($userId, $now);
        if ($period['plans'] === []) {
            return [];
        }
        $resolvedGroups = (array)apply_filters('subscriptions_camera_groups_for_resource', [], $cameraId);
        $groupIds = [];
        foreach ($resolvedGroups as $groupId) {
            if (is_string($groupId) || is_int($groupId)) {
                $groupIds[] = (string)$groupId;
            }
        }
        $retention = max(1, min(365, (int)(defined('CAMERA_ARCHIVE_RETENTION_DAYS') ? CAMERA_ARCHIVE_RETENTION_DAYS : 7)));
        $windows = [];
        foreach ($period['plans'] as $planId) {
            $permissions = $this->permissions($planId);
            if (empty($permissions[$permission])) {
                continue;
            }
            $resources = $this->archiveResources[$planId] ??= db()->query(
                "SELECT * FROM subscription_plan_resources WHERE plan_id = ? AND resource_type IN ('camera', 'camera_group') ORDER BY id",
                [$planId]
            )->get() ?: [];
            $resource = $this->archiveResource($resources, $cameraId, $groupIds);
            $flag = $permission === 'camera_archive.download' ? 'can_download' : 'can_view';
            if ($resources !== [] && empty($resource[$flag])) {
                continue;
            }
            $days = (int)($resource['archive_days'] ?? $permissions['camera_archive.max_days'] ?? 0);
            $minutes = (int)($resource['max_fragment_minutes'] ?? $permissions['camera_archive.max_fragment_minutes'] ?? 0);
            $from = max($period['start'], $now - min($retention, $days > 0 ? $days : $retention) * 86400);
            $windows[] = ['from' => $from, 'to' => $now, 'max_minutes' => $minutes];
        }

        return $windows;
    }

    public static function archiveContains(array $windows, int $from, int $to): bool
    {
        if ($to <= $from) {
            return false;
        }
        foreach ($windows as $window) {
            if ($from >= $window['from'] && $to <= $window['to']
                && ($window['max_minutes'] <= 0 || $to - $from <= $window['max_minutes'] * 60)) {
                return true;
            }
        }

        return false;
    }

    private function archivePeriod(int $userId, int $now): array
    {
        if (isset($this->archivePeriods[$userId][$now])) {
            return $this->archivePeriods[$userId][$now];
        }
        $rows = db()->query(
            "SELECT plan_id, status, starts_at, archive_starts_at, ends_at
             FROM subscriptions
             WHERE user_id = ? AND archived_at IS NULL AND starts_at <= ?
               AND status IN ('active', 'cancelled', 'grace_period', 'past_due', 'expired')",
            [$userId, date('Y-m-d H:i:s', $now)]
        )->get() ?: [];
        $periods = [];
        foreach ($rows as $row) {
            $start = strtotime(max((string)$row['starts_at'], (string)$row['archive_starts_at']));
            $activeStatus = in_array($row['status'], ['active', 'cancelled', 'grace_period'], true);
            $end = $row['ends_at'] === null && $activeStatus ? PHP_INT_MAX : strtotime((string)$row['ends_at']);
            if ($start === false || $end === false || $start > $now || $end <= $start || (!$activeStatus && $end > $now)) {
                continue;
            }
            $periods[] = [
                'start' => $start,
                'end' => $end,
                'plan' => $activeStatus && $end > $now ? (int)$row['plan_id'] : null,
            ];
        }
        usort($periods, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
        $start = 0;
        $end = 0;
        $plans = [];
        foreach ($periods as $period) {
            if ($period['start'] > $end) {
                $start = $period['start'];
                $plans = [];
            }
            $end = max($end, $period['end']);
            if ($period['plan'] !== null) {
                $plans[$period['plan']] = $period['plan'];
            }
        }

        return $this->archivePeriods[$userId][$now] = ['start' => $start, 'plans' => $plans];
    }

    private function archiveResource(array $resources, string $cameraId, array $groupIds): ?array
    {
        $group = $all = null;
        foreach ($resources as $resource) {
            $id = (string)$resource['resource_id'];
            if ($resource['resource_type'] === 'camera') {
                if ($id === $cameraId) {
                    return $resource;
                }
                if ($id === '*') {
                    $all = $resource;
                }
            } elseif ($group === null && in_array($id, $groupIds, true)) {
                $group = $resource;
            }
        }

        return $group ?? $all;
    }

    private function userRole(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }
        if (array_key_exists($userId, $this->roleCache)) {
            return $this->roleCache[$userId];
        }

        return $this->roleCache[$userId] = (string)(db()->query(
            'SELECT role FROM users WHERE id = ? LIMIT 1',
            [$userId]
        )->getColumn() ?: '');
    }

    private function defaultPostRule(): array
    {
        return [
            'access_mode' => 'public',
            'show_title' => 1,
            'show_excerpt' => 1,
            'show_image' => 1,
            'hide_video' => 0,
            'required_permission' => 'posts.view_paid',
            'plan_ids' => [],
            'is_default' => true,
        ];
    }
}
