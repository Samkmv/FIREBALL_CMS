<?php

namespace App\Services;

use FBL\Pagination;

final class UtmReportPagination extends Pagination
{
    public function __construct(int $total, int $perPage, string $parameter, private array $parameters)
    {
        parent::__construct($total, $perPage, PAGINATION_SETTINGS['midSize'],
            PAGINATION_SETTINGS['maxPages'], PAGINATION_SETTINGS['tpl'], $parameter);
    }

    protected function getCurrentPage(): int
    {
        $page = request()->get($this->pageParam, 1);
        $page = is_scalar($page) ? (int)$page : 1;
        return min($this->countPages, max(1, $page));
    }

    protected function getParams(): string
    {
        $parameters = $this->parameters;
        $other = $this->pageParam === 'group_page' ? 'history_page' : 'group_page';
        $otherPage = request()->get($other, 1);
        if (is_scalar($otherPage) && (int)$otherPage > 1) {
            $parameters[$other] = (int)$otherPage;
        }
        return base_href('/admin/analytics/utm') . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    protected function getLink($page): string
    {
        return parent::getLink($page) . ($this->pageParam === 'group_page' ? '#utm-groups' : '#utm-history');
    }
}
