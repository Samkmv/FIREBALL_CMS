<?php

namespace App\Services;

use App\Repositories\UtmAnalyticsRepository;
use DateTimeImmutable;

final class UtmAnalyticsService
{
    public const PERIODS = [7, 30, 90, 365];
    public const EXPORT_LIMIT = 10000;
    private const PAGE_SIZE = 20;

    public function __construct(private readonly UtmAnalyticsRepository $repository = new UtmAnalyticsRepository())
    {
    }

    public function report(array $query): array
    {
        $selection = $this->selection($query);
        $scope = $selection['scope'];
        $group = $selection['group'];
        $summary = $this->repository->summary($scope);
        $groupTotal = $this->repository->groupCount($scope, $group);
        $parameters = self::queryParameters($selection);
        $groupPagination = new UtmReportPagination($groupTotal, self::PAGE_SIZE, 'group_page', $parameters);
        $historyPagination = new UtmReportPagination((int)$summary['views'], self::PAGE_SIZE, 'history_page', $parameters);

        return $selection + [
            'summary' => $summary,
            'series' => $this->series($scope, $this->repository->daily($scope)),
            'group_fields' => UtmAnalyticsRepository::groupFields($group),
            'group_total' => $groupTotal,
            'groups' => $this->repository->groups($scope, $group, self::PAGE_SIZE, $groupPagination->getOffset()),
            'group_pagination' => $groupPagination,
            'history' => $this->repository->history($scope, $selection['sort'], $selection['direction'],
                self::PAGE_SIZE, $historyPagination->getOffset()),
            'history_pagination' => $historyPagination,
        ];
    }

    public function dashboardData(): array
    {
        $today = new DateTimeImmutable('today');
        $windows = [];
        $starts = [];
        foreach ([7, 30, 90] as $days) {
            $windows[$days] = $this->range($days, $today);
            $starts[$days] = $windows[$days]['from'];
        }
        $daily = $this->repository->daily($windows[90]);
        $sessions = $this->repository->sessionWindows($starts, $windows[90]['to']);

        $result = [];
        foreach ($windows as $days => $scope) {
            $series = $this->series($scope, $daily);
            $result[$days] = $series + [
                'summary' => [
                    'entries' => array_sum($series['entries']),
                    'views' => array_sum($series['entries']) + array_sum($series['followups']),
                    'sessions' => (int)$sessions['sessions_' . $days],
                ],
                'sources' => $this->repository->topSources($scope),
            ];
        }
        return $result;
    }

    public function export(array $query): array
    {
        $selection = $this->selection($query);
        return [
            'fields' => [...UtmAnalyticsRepository::groupFields($selection['group']), 'entries', 'views', 'sessions'],
            'rows' => $this->repository->groups($selection['scope'], $selection['group'], self::EXPORT_LIMIT),
        ];
    }

    public static function csvCell(mixed $value): string
    {
        $value = (string)$value;
        // Spreadsheet applications may ignore leading Unicode whitespace or format characters.
        if (preg_match('/^(?:[\p{Z}\p{C}]*[=+@-]|[\t\r\n])/u', $value) === 1) {
            return "'" . $value;
        }
        return $value;
    }

    /** @param resource $stream */
    public static function writeCsv($stream, array $export): void
    {
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, array_map(self::label(...), $export['fields']), ',', '"', '', "\r\n");
        foreach ($export['rows'] as $row) {
            $cells = array_map(static fn(string $field): string => self::csvCell($row[$field] ?? ''),
                $export['fields']);
            fputcsv($stream, $cells, ',', '"', '', "\r\n");
        }
    }

    public static function label(string $field): string
    {
        return return_translation('admin_utm_' . $field);
    }

    public static function queryParameters(array $selection): array
    {
        $scope = $selection['scope'];
        return [
            'period' => $selection['period'],
            'group' => $selection['group'],
            'entry' => $scope['entry'],
            'sort' => $selection['sort'],
            'direction' => $selection['direction'],
            'missing' => $scope['missing'],
        ] + $scope['filters'];
    }

    private function selection(array $query): array
    {
        $period = $query['period'] ?? '30';
        $days = in_array($period, ['7', '30', '90', '365'], true) ? (int)$period : 30;
        $group = $query['group'] ?? 'utm_source';
        $sort = $query['sort'] ?? 'created_at';
        $fields = [...UtmAttribution::FIELDS, 'landing'];
        $filters = [];
        $missing = [];
        $queryMissing = (array)($query['missing'] ?? []);
        foreach ($fields as $field) {
            $value = UtmAttribution::value($query[$field] ?? null, $field === 'landing' ? 2048 : 255);
            if ($value !== '') {
                $filters[$field] = $value;
            } elseif (in_array($field, $queryMissing, true)) {
                $missing[] = $field;
            }
        }

        $entry = $query['entry'] ?? '';
        return [
            'scope' => $this->range($days, new DateTimeImmutable('today')) + [
                'filters' => $filters,
                'missing' => $missing,
                'entry' => in_array($entry, ['0', '1'], true) ? $entry : '',
            ],
            'period' => $days,
            'group' => in_array($group, UtmAnalyticsRepository::GROUPS, true) ? $group : 'utm_source',
            'sort' => in_array($sort, UtmAnalyticsRepository::SORTS, true) ? $sort : 'created_at',
            'direction' => ($query['direction'] ?? '') === 'asc' ? 'asc' : 'desc',
        ];
    }

    private function range(int $days, DateTimeImmutable $today): array
    {
        return [
            'from' => $today->modify('-' . ($days - 1) . ' days')->format('Y-m-d H:i:s'),
            'to' => $today->modify('+1 day')->format('Y-m-d H:i:s'),
        ];
    }

    private function series(array $scope, array $rows): array
    {
        $lookup = array_column($rows, null, 'day');
        $series = ['labels' => [], 'entries' => [], 'followups' => []];
        $end = new DateTimeImmutable($scope['to']);
        for ($date = new DateTimeImmutable($scope['from']); $date < $end; $date = $date->modify('+1 day')) {
            $day = $date->format('Y-m-d');
            $entryCount = (int)($lookup[$day]['entries'] ?? 0);
            $series['labels'][] = $day;
            $series['entries'][] = $entryCount;
            $series['followups'][] = (int)($lookup[$day]['views'] ?? 0) - $entryCount;
        }
        return $series;
    }

}
