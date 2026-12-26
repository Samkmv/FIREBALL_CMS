<?php

namespace App\Controllers;

use App\Repositories\UtmAnalyticsRepository;
use App\Services\UtmAnalyticsService;

final class UtmAnalyticsController extends BaseController
{
    public function index()
    {
        if (!UtmAnalyticsRepository::schemaAvailable()) {
            return view('admin/analytics_utm_pending', ['title' => return_translation('admin_utm_title')]);
        }
        return view('admin/analytics_utm', [
            'title' => return_translation('admin_utm_title'),
            'report' => (new UtmAnalyticsService())->report(request()->getData()),
            'footer_scripts' => [
                base_url('/assets/default/vendor/chart.js/chart.umd.js'),
                asset_versioned_url(base_url('/assets/default/js/admin-analytics.js'), WWW . '/assets/default/js/admin-analytics.js'),
                asset_versioned_url(base_url('/assets/default/js/admin-utm-generator.js'), WWW . '/assets/default/js/admin-utm-generator.js'),
            ],
        ]);
    }

    public function export(): void
    {
        if (!UtmAnalyticsRepository::schemaAvailable()) {
            response()->text(htmlSC(return_translation('admin_utm_migration_pending')), 503);
        }
        $export = (new UtmAnalyticsService())->export(request()->getData());
        $stream = fopen('php://output', 'wb');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open CSV response.');
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="utm-report-' . date('Y-m-d') . '.csv"');
        header('Cache-Control: private, no-store');
        UtmAnalyticsService::writeCsv($stream, $export);
        fclose($stream);
        exit;
    }
}
