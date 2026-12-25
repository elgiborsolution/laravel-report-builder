<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/**
 * Web routes for ElgiborSolution Advanced Reports (optional).
 *
 * Loaded by AdvancedReportsServiceProvider when
 * config('advanced-reports.routes.web.enabled') is true (default: false).
 * Useful for the HTML preview UI.
 */

$middleware = config('advanced-reports.routes.web.middleware', ['web', 'auth']);
$prefix = config('advanced-reports.routes.web.prefix', 'advanced-reports');

Route::prefix($prefix)
    ->middleware($middleware)
    ->namespace('ElgiborSolution\\AdvancedReports\\Http\\Controllers')
    ->group(function () {

        // Same data-source middleware pipeline as the API routes.
        $throughSource = fn (\Illuminate\Http\Request $request, \ElgiborSolution\AdvancedReports\Models\Report $report, \Closure $next) => app(\ElgiborSolution\AdvancedReports\Bridge\SourceMiddleware::class)
            ->handle($request, $report->sourceKey(), $next);

        Route::get('reports/{report}/preview', function (\ElgiborSolution\AdvancedReports\Models\Report $report, \Illuminate\Http\Request $request) use ($throughSource) {
            return $throughSource($request, $report, fn () => response(
                \ElgiborSolution\AdvancedReports\Facades\AdvancedReports::render($report, 'html', $request->all())
            ));
        })->name('advanced-reports.reports.preview');

        Route::get('reports/{report}/download', function (\ElgiborSolution\AdvancedReports\Models\Report $report, \Illuminate\Http\Request $request) use ($throughSource) {
            return $throughSource($request, $report, fn () => \ElgiborSolution\AdvancedReports\Facades\AdvancedReports::export(
                $report, (string) $request->input('format', 'pdf'), (array) $request->input('parameters', [])
            ));
        })->name('advanced-reports.reports.download');
    });
