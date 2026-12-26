<?php

declare(strict_types=1);

/**
 * Configuration for ElgiborSolution Advanced Reports.
 *
 * Publish with: php artisan vendor:publish --tag=advanced-reports-config
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Database
    |--------------------------------------------------------------------------
    */
    'database' => [
        'connection' => env('ADVANCED_REPORTS_DB_CONNECTION'), // null = app default
        'table_prefix' => 'advanced_report_',
    ],

    /*
    |--------------------------------------------------------------------------
    | Security
    |--------------------------------------------------------------------------
    | Sources are the trust boundary. A definition may only reference sources
    | that have been explicitly registered by a developer. End-users never
    | pass raw SQL or table names directly.
    */
    'security' => [
        'require_source_registration' => true,
        'enforce_permissions' => (bool) env('ADVANCED_REPORTS_ENFORCE_PERMISSIONS', true),
        // Scopes reports/runs/exports to the current tenant: the `advanced-reports.tenant` container
        // binding (set per schedule run) wins, else ElgiborSolution\Support\Tenancy\TenantResolver::current()
        // (configure it in config/elgibor.php: user attribute, header, gate). No tenant = no filter.
        'enforce_tenant_scope' => (bool) env('ADVANCED_REPORTS_ENFORCE_TENANT_SCOPE', true),
        // Column holding the tenant key on the package tables (the user attribute is elgibor.tenancy.user_attribute).
        'tenant_column' => env('ADVANCED_REPORTS_TENANT_COLUMN', 'tenant_id'),
        // Custom-SQL placeholders of form-builder data sources that always take a
        // server value and can never be set by request/definition parameters.
        'server_parameters' => ['tenant_id' => 'tenant', 'user_id' => 'user'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Permissions (Module.Resource.Action)
    |--------------------------------------------------------------------------
    | Ability names checked via Laravel's Gate. With elgibor-solution/laravel-authentication
    | they resolve through role permissions; otherwise define matching Gates.
    | Per-report access (owner, public flag, report permission rows) is still
    | decided by ReportPolicy; these abilities grant the action on ANY report.
    */
    'permissions' => [
        'reports.view' => 'Reports.Reports.View',
        'reports.create' => 'Reports.Reports.Create',
        'reports.edit' => 'Reports.Reports.Edit',
        'reports.delete' => 'Reports.Reports.Delete',
        'reports.run' => 'Reports.Reports.Run',
        'reports.export' => 'Reports.Reports.Export',
        'sources.view' => 'Reports.Sources.View',
        'sources.connect' => 'Reports.Sources.Connect',
        'sources.disconnect' => 'Reports.Sources.Disconnect',
        'schedules.view' => 'Reports.Schedules.View',
        'schedules.create' => 'Reports.Schedules.Create',
        'schedules.edit' => 'Reports.Schedules.Edit',
        'schedules.delete' => 'Reports.Schedules.Delete',
        // Admin: view/edit/delete other users' schedules (edits are audited in the log).
        'schedules.manage' => 'Reports.Schedules.Manage',
        // With tenant scoping on, users without a tenant see nothing unless granted this.
        'tenants.view_all' => 'Reports.Tenants.ViewAll',
    ],

    /*
    |--------------------------------------------------------------------------
    | Renderers
    |--------------------------------------------------------------------------
    */
    'renderers' => [
        'html' => \ElgiborSolution\AdvancedReports\Renderers\HtmlRenderer::class,
        'json' => \ElgiborSolution\AdvancedReports\Renderers\JsonRenderer::class,
        'csv' => \ElgiborSolution\AdvancedReports\Renderers\CsvRenderer::class,
        'pdf' => \ElgiborSolution\AdvancedReports\Renderers\PdfRenderer::class,
        'xlsx' => \ElgiborSolution\AdvancedReports\Renderers\ExcelRenderer::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | PDF Engine
    |--------------------------------------------------------------------------
    | Supported drivers: dompdf, browsershot, custom
    | For "custom", register a binding tagged `advanced-reports.pdf.engine`.
    */
    'pdf' => [
        'driver' => env('ADVANCED_REPORTS_PDF_DRIVER', 'dompdf'),
        'options' => [
            'paper' => 'a4',
            'orientation' => 'portrait',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Export
    |--------------------------------------------------------------------------
    */
    'export' => [
        'default_format' => 'pdf',
        'queue' => [
            'enabled' => (bool) env('ADVANCED_REPORTS_QUEUE_EXPORTS', false),
            'connection' => env('ADVANCED_REPORTS_QUEUE_CONNECTION'), // null = queue.default
            'queue' => env('ADVANCED_REPORTS_QUEUE_NAME', 'default'),
        ],
        'chunk_size' => (int) env('ADVANCED_REPORTS_EXPORT_CHUNK_SIZE', 1000),
        'disk' => env('ADVANCED_REPORTS_EXPORT_DISK'), // null = filesystems.default (resolved at use time)
        'path' => env('ADVANCED_REPORTS_EXPORT_PATH', 'advanced-reports/exports'),
        'retention_days' => (int) env('ADVANCED_REPORTS_EXPORT_RETENTION_DAYS', 7),
    ],

    /*
    |--------------------------------------------------------------------------
    | Performance
    |--------------------------------------------------------------------------
    */
    'performance' => [
        'use_lazy_collections' => (bool) env('ADVANCED_REPORTS_LAZY_COLLECTIONS', true),
        'max_rows_sync' => (int) env('ADVANCED_REPORTS_MAX_ROWS_SYNC', 10000),
        // Grouping sorts rows in PHP memory; larger results fail with a clear error.
        'max_group_rows' => (int) env('ADVANCED_REPORTS_MAX_GROUP_ROWS', 50000),
        'row_limit' => (int) env('ADVANCED_REPORTS_ROW_LIMIT', 0), // 0 = no limit
        'cache' => [
            'enabled' => (bool) env('ADVANCED_REPORTS_CACHE', false),
            'store' => env('ADVANCED_REPORTS_CACHE_STORE'), // null = cache.default
            'prefix' => 'advanced-reports:',
            'ttl' => (int) env('ADVANCED_REPORTS_CACHE_TTL', 300), // seconds
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Schedules
    |--------------------------------------------------------------------------
    | `advanced-reports:run-schedules` queues due schedules; it is added to the
    | Laravel scheduler automatically (needs `schedule:run` cron) unless disabled.
    | Runs act as the schedule owner and deliver via `notification` on `channels`
    | to the schedule's email recipients.
    */
    'schedules' => [
        'enabled' => (bool) env('ADVANCED_REPORTS_SCHEDULES_ENABLED', true),
        'cron' => env('ADVANCED_REPORTS_SCHEDULES_CRON', '* * * * *'),
        'lock_seconds' => (int) env('ADVANCED_REPORTS_SCHEDULES_LOCK_SECONDS', 3600),
        'queue' => [
            'connection' => env('ADVANCED_REPORTS_SCHEDULES_QUEUE_CONNECTION'),
            'queue' => env('ADVANCED_REPORTS_SCHEDULES_QUEUE', 'default'),
        ],
        'notification' => \ElgiborSolution\AdvancedReports\Schedules\ScheduledReportNotification::class,
        'channels' => ['mail'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Run history / snapshots
    |--------------------------------------------------------------------------
    */
    'history' => [
        'auto_snapshot' => (bool) env('ADVANCED_REPORTS_AUTO_SNAPSHOT', false),
        'cleanup' => [
            'enabled' => (bool) env('ADVANCED_REPORTS_CLEANUP_RUNS', true),
            'keep_days' => (int) env('ADVANCED_REPORTS_KEEP_RUN_DAYS', 30),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    */
    'routes' => [
        // Switches the JSON API routes (and, with it, the web routes below).
        'enabled' => (bool) env('ADVANCED_REPORTS_ROUTES_ENABLED', true),
        'prefix' => env('ADVANCED_REPORTS_API_PREFIX', 'api/advanced-reports'),
        'middleware' => ['api', 'auth:api'],
        // HTML preview/download pages: a plain group, never enveloped.
        'web' => [
            'enabled' => (bool) env('ADVANCED_REPORTS_WEB_ROUTES', false),
            'prefix' => env('ADVANCED_REPORTS_WEB_PREFIX', 'advanced-reports'),
            'middleware' => ['web', 'auth'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | UI / Designer
    |--------------------------------------------------------------------------
    */
    'designer' => [
        'enabled' => (bool) env('ADVANCED_REPORTS_DESIGNER_ENABLED', true),
    ],

    // Removed env vars still set in .env (names only, never values); see UPGRADE.md.
    'removed_env' => \ElgiborSolution\Support\Config\LegacyConfig::env(['ADVANCED_REPORTS_API_ROUTES']),

];
