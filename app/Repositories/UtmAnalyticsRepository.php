<?php

namespace App\Repositories;

use App\Services\UtmAttribution;
use App\Services\SchemaManifest;

final class UtmAnalyticsRepository
{
    private const PAGE_PATH = "SUBSTRING_INDEX(SUBSTRING_INDEX(current_page, '?', 1), '#', 1)";
    private const LANDING_PATH = "SUBSTRING_INDEX(SUBSTRING_INDEX(COALESCE(utm_landing_page, current_page), '?', 1), '#', 1)";
    private const METRICS = "COUNT(*) AS views, COALESCE(SUM(utm_entry = 1), 0) AS entries,
        COUNT(DISTINCT NULLIF(session_id, '')) AS sessions";
    public const GROUPS = [...UtmAttribution::FIELDS, 'landing', 'combination'];
    public const SORTS = ['created_at', 'page', ...UtmAttribution::FIELDS, 'utm_entry'];
    public const STORAGE_FIELDS = ['utm_id', 'utm_entry', 'utm_landing_page'];

    public static function schemaAvailable(): bool
    {
        if (array_diff(self::STORAGE_FIELDS, SchemaManifest::columns('analytics_visits')) === []) {
            return true;
        }

        // The metadata file can be missing on an otherwise migrated installation.
        return (int)db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'analytics_visits' AND COLUMN_NAME IN (?, ?, ?)",
            self::STORAGE_FIELDS)->getColumn() === count(self::STORAGE_FIELDS);
    }

    public function summary(array $scope): array
    {
        [$where, $values] = $this->conditions($scope);
        // Prefer a stable campaign ID. Without one, use the named campaign in its source/medium.
        return db()->query("SELECT " . self::METRICS . ",
            COUNT(DISTINCT
                CASE WHEN NULLIF(utm_id, '') IS NOT NULL THEN 'id'
                     WHEN NULLIF(utm_campaign, '') IS NOT NULL THEN 'name' END,
                COALESCE(NULLIF(utm_id, ''), utm_campaign),
                IF(NULLIF(utm_id, '') IS NOT NULL, '', COALESCE(utm_source, '')),
                IF(NULLIF(utm_id, '') IS NOT NULL, '', COALESCE(utm_medium, ''))
            ) AS campaigns
            FROM analytics_visits WHERE {$where}", $values)->getOne();
    }

    public function daily(array $scope): array
    {
        [$where, $values] = $this->conditions($scope);
        return db()->query("SELECT DATE(created_at) AS day, COUNT(*) AS views, SUM(utm_entry = 1) AS entries
            FROM analytics_visits WHERE {$where} GROUP BY DATE(created_at) ORDER BY day", $values)->get() ?: [];
    }

    public function sessionWindows(array $starts, string $to): array
    {
        $columns = [];
        $values = [];
        foreach ([7, 30, 90] as $days) {
            $columns[] = "COUNT(DISTINCT CASE WHEN created_at >= ? THEN NULLIF(session_id, '') END) AS sessions_{$days}";
            $values[] = $starts[$days];
        }
        return db()->query('SELECT ' . implode(', ', $columns) . ' FROM analytics_visits
            WHERE utm_entry IN (0, 1) AND created_at >= ? AND created_at < ?',
            [...$values, $starts[90], $to])->getOne();
    }

    public function topSources(array $scope): array
    {
        [$where, $values] = $this->conditions($scope + ['entry' => '1']);
        return db()->query("SELECT COALESCE(utm_source, '') AS label, COUNT(*) AS entries
            FROM analytics_visits WHERE {$where}
            GROUP BY COALESCE(utm_source, '') ORDER BY entries DESC, label ASC LIMIT 5", $values)->get() ?: [];
    }

    public static function groupFields(string $group): array
    {
        if ($group === 'combination') {
            return UtmAttribution::FIELDS;
        }
        return [in_array($group, self::GROUPS, true) ? $group : 'utm_source'];
    }

    public function groupCount(array $scope, string $group): int
    {
        [$where, $values] = $this->conditions($scope);
        $fields = array_map(self::expression(...), self::groupFields($group));
        $columns = implode(', ', $fields);
        $selection = $this->groupSelection($group);
        return (int)db()->query("SELECT COUNT(*) FROM (
            SELECT {$selection} FROM analytics_visits WHERE {$where} GROUP BY {$columns}
        ) utm_groups", $values)->getColumn();
    }

    public function groups(array $scope, string $group, int $limit, int $offset = 0): array
    {
        [$where, $values] = $this->conditions($scope);
        $fields = self::groupFields($group);
        $groupBy = implode(', ', array_map(self::expression(...), $fields));
        $order = implode(', ', array_map(static fn(string $field): string => "`{$field}` ASC", $fields));
        $selection = $this->groupSelection($group);
        $metrics = self::METRICS;
        $limit = max(1, min(10000, $limit));
        $offset = max(0, $offset);
        return db()->query("SELECT {$selection}, {$metrics}
            FROM analytics_visits WHERE {$where} GROUP BY {$groupBy}
            ORDER BY entries DESC, views DESC, {$order} LIMIT {$limit} OFFSET {$offset}", $values)->get() ?: [];
    }

    public function history(array $scope, string $sort, string $direction, int $limit, int $offset): array
    {
        [$where, $values] = $this->conditions($scope);
        $order = in_array($sort, self::SORTS, true) ? $sort : 'created_at';
        $orderBy = $order === 'page' ? self::PAGE_PATH : "`{$order}`";
        $direction = $direction === 'asc' ? 'ASC' : 'DESC';
        $page = self::PAGE_PATH;
        $landing = self::LANDING_PATH;
        $tags = implode(', ', UtmAttribution::FIELDS);
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        return db()->query("SELECT created_at, {$page} AS page, {$landing} AS landing, {$tags}, utm_entry
            FROM analytics_visits WHERE {$where}
            ORDER BY {$orderBy} {$direction}, id {$direction} LIMIT {$limit} OFFSET {$offset}", $values)->get() ?: [];
    }

    private function conditions(array $scope): array
    {
        $clauses = ['utm_entry IN (0, 1)', 'created_at >= ?', 'created_at < ?'];
        $values = [$scope['from'], $scope['to']];
        if (in_array($scope['entry'] ?? '', ['0', '1'], true)) {
            $clauses[] = 'utm_entry = ?';
            $values[] = (int)$scope['entry'];
        }
        foreach ([...UtmAttribution::FIELDS, 'landing'] as $field) {
            $expression = $field === 'landing' ? self::LANDING_PATH : "`{$field}`";
            if (isset($scope['filters'][$field])) {
                $clauses[] = "{$expression} = ?";
                $values[] = $scope['filters'][$field];
            } elseif (in_array($field, $scope['missing'] ?? [], true)) {
                $clauses[] = "({$expression} IS NULL OR {$expression} = '')";
            }
        }

        return [implode(' AND ', $clauses), $values];
    }

    private static function expression(string $field): string
    {
        return $field === 'landing' ? self::LANDING_PATH : "COALESCE(`{$field}`, '')";
    }

    private function groupSelection(string $group): string
    {
        return implode(', ', array_map(static fn(string $field): string => self::expression($field) . " AS `{$field}`",
            self::groupFields($group)));
    }
}
