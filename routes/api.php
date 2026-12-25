<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/**
 * API routes for ElgiborSolution Advanced Reports.
 *
 * Loaded by AdvancedReportsServiceProvider when
 * config('advanced-reports.routes.api.enabled') is true.
 */

$middleware = config('advanced-reports.routes.api.middleware', ['api', 'auth:api']);
$can = fn (string $key) => 'can:'.\ElgiborSolution\AdvancedReports\Support\Permissions::name($key);
$prefix = config('advanced-reports.routes.api.prefix', 'api/advanced-reports');

Route::prefix($prefix)
    ->middleware($middleware)
    ->namespace('ElgiborSolution\\AdvancedReports\\Http\\Controllers')
    ->group(function () use ($can) {

        // Sources (read-only)
        Route::get('sources', 'ReportSourceController@index')->middleware($can('sources.view'))->name('advanced-reports.sources.index');

        // Dynamic data source bridge (static paths BEFORE wildcard {source}); needs laravel-form-builder.
        if (class_exists(\ESolution\DataSources\Models\DataSource::class)) {
            Route::get('sources/dynamic', 'DataSourceBridgeController@listDynamic')->middleware($can('sources.view'))->name('advanced-reports.sources.dynamic');
            Route::get('sources/available', 'DataSourceBridgeController@listAvailable')->middleware($can('sources.connect'))->name('advanced-reports.sources.available');
            Route::post('sources/connect', 'DataSourceBridgeController@connect')->middleware($can('sources.connect'))->name('advanced-reports.sources.connect');
            Route::delete('sources/{key}/disconnect', 'DataSourceBridgeController@disconnect')->middleware($can('sources.disconnect'))->name('advanced-reports.sources.disconnect');
        }

        // Source schema (wildcard routes AFTER static paths)
        Route::get('sources/{source}/schema', 'ReportSourceController@schema')->middleware($can('sources.view'))->name('advanced-reports.sources.schema');
        Route::get('sources/{source}/designer-schema', 'ReportSourceController@designerSchema')->middleware($can('sources.view'))->name('advanced-reports.sources.designer-schema');

        // Reports CRUD (per-report access is checked by ReportPolicy in the controllers)
        Route::get('reports', 'ReportController@index')->name('advanced-reports.reports.index');
        Route::post('reports', 'ReportController@store')->middleware($can('reports.create'))->name('advanced-reports.reports.store');
        Route::get('reports/{report}', 'ReportController@show')->name('advanced-reports.reports.show');
        Route::put('reports/{report}', 'ReportController@update')->name('advanced-reports.reports.update');
        Route::patch('reports/{report}', 'ReportController@update');
        Route::delete('reports/{report}', 'ReportController@destroy')->name('advanced-reports.reports.destroy');

        // Preview endpoints
        Route::post('reports/preview-inline', 'ReportPreviewController@inlinePreview')->middleware($can('reports.create'))->name('advanced-reports.reports.preview-inline');
        Route::post('reports/{report}/preview', 'ReportPreviewController@preview')->name('advanced-reports.reports.preview');

        // Run / export endpoints
        Route::get('reports/{report}/runs', 'ReportRunController@index')->name('advanced-reports.runs.index');
        Route::post('reports/{report}/run', 'ReportRunController@run')->name('advanced-reports.reports.run');
        Route::post('reports/{report}/export', 'ReportExportController@export')->name('advanced-reports.reports.export');

        // Schedules (owner must also be allowed to export the report)
        Route::get('schedules', 'ReportScheduleController@index')->middleware($can('schedules.view'))->name('advanced-reports.schedules.index');
        Route::post('schedules', 'ReportScheduleController@store')->middleware($can('schedules.create'))->name('advanced-reports.schedules.store');
        Route::get('schedules/{schedule}', 'ReportScheduleController@show')->middleware($can('schedules.view'))->name('advanced-reports.schedules.show');
        Route::match(['put', 'patch'], 'schedules/{schedule}', 'ReportScheduleController@update')->middleware($can('schedules.edit'))->name('advanced-reports.schedules.update');
        Route::delete('schedules/{schedule}', 'ReportScheduleController@destroy')->middleware($can('schedules.delete'))->name('advanced-reports.schedules.destroy');

        // Standalone run / export lookup (UUID route-binding)
        Route::get('runs/{run}', 'ReportRunController@show')->name('advanced-reports.runs.show');
        Route::get('exports/{export}', 'ReportExportController@show')->name('advanced-reports.exports.show');
        Route::get('exports/{export}/download', 'ReportExportController@download')->name('advanced-reports.exports.download');
    });
