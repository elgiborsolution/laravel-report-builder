# Laravel Advanced Reports

`elgibor-solution/laravel-report-builder` is a metadata-driven reporting engine for Laravel. It runs registered report sources through definitions containing columns, parameters, filters, sorting, grouping, aggregates, formulas, drilldowns, subreports, and conditional formatting. Results can be rendered as HTML, JSON, CSV, PDF, or XLSX.

## Requirements

- PHP 8.3 or newer.
- Laravel 12 or 13.
- `elgibor-solution/laravel-support` ^1.1 (installed automatically: routes, response envelope, tenant resolver).
- SQLite, MySQL, PostgreSQL, or another database supported by the configured Laravel connection.

Optional render dependencies:

- `barryvdh/laravel-dompdf` for the default PDF renderer.
- `maatwebsite/excel` for XLSX rendering.
- `spatie/browsershot` can be used as an alternative PDF driver.

The dynamic data-source bridge is optional. It is enabled only when `elgibor-solution/laravel-form-builder` (which provides `ESolution\\DataSources\\Models\\DataSource`) is installed; otherwise the `sources/dynamic`, `sources/available`, `sources/connect` and `sources/{key}/disconnect` routes are not registered.

## Installation

```bash
composer require elgibor-solution/laravel-report-builder
php artisan advanced-reports:install
```

The service provider is auto-discovered. The installer publishes the configuration and views (existing files are kept
unless `--force`), lists the permissions to create and prints the next steps. It never migrates: the migrations are
loaded from the package, so run them yourself:

```bash
php artisan migrate
```

Tags can also be published individually (`advanced-reports-migrations` only if you need to edit the migrations):

```bash
php artisan vendor:publish --tag=advanced-reports-config
php artisan vendor:publish --tag=advanced-reports-views
```

The migrations create report definitions, runs, exports, snapshots, schedules, permissions, and connected-source records. The reports migration has an optional foreign key to `users.created_by`; applications using that migration should have their users table available first.

## Configuration

The package uses `config/advanced-reports.php`. It controls the database connection and table prefix, permission and tenant settings, renderer classes, PDF options, synchronous/queued export behavior, cache and row limits, run history, route prefixes/middleware, and designer settings.

Environment variables documented in the configuration file override these settings, including
`ADVANCED_REPORTS_API_PREFIX`, `ADVANCED_REPORTS_WEB_PREFIX`, `ADVANCED_REPORTS_PDF_DRIVER`,
`ADVANCED_REPORTS_QUEUE_EXPORTS`, and the security/performance variables.

Routes:

```php
'routes' => [
    'enabled' => env('ADVANCED_REPORTS_ROUTES_ENABLED', true),   // API routes (and the web routes with them)
    'prefix' => env('ADVANCED_REPORTS_API_PREFIX', 'api/advanced-reports'),
    'middleware' => ['api', 'auth:api'],
    'web' => [                                                  // HTML preview/download, a plain group
        'enabled' => env('ADVANCED_REPORTS_WEB_ROUTES', false),
        'prefix' => env('ADVANCED_REPORTS_WEB_PREFIX', 'advanced-reports'),
        'middleware' => ['web', 'auth'],
    ],
],
```

**Response envelope.** `ELGIBOR_RESPONSE_ENVELOPE` (config `elgibor.responses.envelope`, from laravel-support) is one
switch for every Elgibor package in the app:

- `false` (default): the API answers exactly as 2.x (byte-identical bodies and status codes): JsonResources
  (`{"data": {...}}`), `{data, links, meta}` report pages, raw paginator for schedules, raw arrays for
  schema/preview/run, `{"message": ...}` errors.
- `true`: every API route answers `{"status", "message", "data", "errors"}` (+ `meta` on pages): resources are
  unwrapped into `data`, pages become `data` + `meta {current_page, per_page, total, last_page}`, a confirmation
  `message` stays the message (`{"message": "Export queued.", "data": {"export_uuid": ..., "status": ...}}`), and every
  error (validation, 401, 403, 404 `Not found.`, 409, 500 `Server error.` unless `app.debug`) is the envelope with
  `data: null`. Extra error keys are dropped (`source_key` on the 409 "already connected", `error_id` on a failed
  preview: find it in the log). Deletes stay `204` without a body, file downloads and the web routes never change.

**Tenancy.** The tenant comes from `ElgiborSolution\Support\Tenancy\TenantResolver` (config `elgibor.tenancy`:
`ELGIBOR_TENANT_USER_ATTRIBUTE`, the `X-Tenant` header, the `elgibor.tenant-access` Gate); see
[Security notes](#security-notes). `security.tenant_column` names the tenant column of the package tables.
Tenant keys are strings (`tenant_id` is `varchar(64)` since 3.1): UUIDs, string ids and numeric ids all work; the
package always binds the tenant as a string.

## Report sources

Create a source by using the included generator:

```bash
php artisan make:report-source SalesOrderReportSource
```

A source extends `ReportSource`, declares a key, label, fields, optional parameters, and a query:

```php
namespace App\Reports\Sources;

use ElgiborSolution\AdvancedReports\Sources\ReportSource;
use Illuminate\Contracts\Database\Query\Builder;

class SalesOrderReportSource extends ReportSource
{
    public function key(): string { return 'sales_orders'; }
    public function label(): string { return 'Sales Orders'; }

    protected function defineFields(): array
    {
        return [
            $this->field('order_number', 'Order No'),
            $this->field('order_date', 'Order Date', type: 'date'),
            $this->field('total_amount', 'Amount', type: 'decimal', aggregatable: true),
        ];
    }

    public function query(array $parameters = []): Builder
    {
        return \DB::table('sales_orders');
    }
}
```

Register the source from an application service provider:

```php
use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;

AdvancedReports::registerSource(\App\Reports\Sources\SalesOrderReportSource::class);
```

**Tenant isolation is the source's job.** `security.enforce_tenant_scope` / `tenant_column` scope only the
package's own models (`Report`, `ReportRun`, `ReportExport`, `ReportSnapshot`, `ReportSchedule`); the engine does not
add a tenant filter to a registered source's `query()`. In a multi-tenant app every custom source must filter by
tenant itself and fail closed when no tenant is resolved. Use `TenantScope::resolveTenantId()`: it returns the
`advanced-reports.tenant` binding (set per scheduled run), else `TenantResolver::current()` (inside
`TenantResolver::runAs()` in jobs, the authorized `X-Tenant` or the user's tenant on HTTP). Do not read the tenant from
the request, the auth guard or `auth()->user()` yourself: schedules and queued exports run without a request user,
and a long-running worker may still hold the previous job's user:

```php
public function query(array $parameters = []): Builder
{
    $tenant = app(\ElgiborSolution\AdvancedReports\Security\TenantScope::class)->resolveTenantId();

    return \DB::table('sales_orders')
        ->when($tenant === null, fn ($q) => $q->whereRaw('1 = 0'), fn ($q) => $q->where('tenant_id', $tenant));
}
```

Fields support the existing types `string`, `integer`, `decimal`, `boolean`, `date`, `datetime`, and `json`; they can be sortable, filterable, aggregatable, hidden, and formatted. Parameters support `string`, `integer`, `decimal`, `boolean`, `date`, `datetime`, and `array`. `decimal` parameters must be plain decimal numbers (`-1234.50`; no exponent, NaN/INF or separators) and are bound as exact strings, never floats.

## Report definitions and execution

Definitions are arrays or `ReportDefinition` objects. The persisted `Report` model stores the definition as JSON:

```php
use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;
use ElgiborSolution\AdvancedReports\Models\Report;

Report::create([
    'name' => 'Sales',
    'code' => 'sales',
    'data_source' => 'sales_orders',
    'definition' => [
        'name' => 'Sales',
        'data_source' => 'sales_orders',
        'parameters' => [
            ['name' => 'date_from', 'type' => 'date', 'required' => true],
        ],
        'columns' => [
            ['field' => 'order_number', 'label' => 'Order'],
            ['field' => 'total_amount', 'label' => 'Amount', 'format' => 'decimal'],
        ],
        'filters' => [
            ['field' => 'total_amount', 'operator' => 'gte', 'value' => 1000],
        ],
        'sorts' => [
            ['field' => 'total_amount', 'direction' => 'desc'],
        ],
        'aggregates' => [
            ['field' => 'total_amount', 'function' => 'sum'],
        ],
    ],
    'is_active' => true,
    'is_public' => true,
]);

$result = AdvancedReports::run('sales', ['date_from' => '2026-01-01']);
$html = AdvancedReports::render('sales', 'html');
$json = AdvancedReports::render('sales', 'json');
$download = AdvancedReports::export('sales', 'csv');
$export = AdvancedReports::queueExport('sales', 'pdf');
```

The manager also exposes `definition`, `resolveReport`, `authorize`, `sources`, `source`, `registerSource`, `fields`, and `listRegisteredSources`. The facade exposes the corresponding report operations shown above.

## HTTP routes

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.1, generated by `composer openapi`; each operation lists its required permission in `x-permission`). Paths use the default prefix; the `sources/dynamic|available|connect|disconnect` bridge routes exist only when laravel-form-builder is installed. Per-report routes (no `x-permission`) are authorized by `ReportPolicy`, described in each operation. The optional web routes (session auth, disabled by default) are not in the spec.

API routes use the prefix `api/advanced-reports` and the middleware `['api', 'auth:api']`
(`advanced-reports.routes.prefix` / `routes.middleware`). Web routes (disabled by default) use `['web', 'auth']`
(`routes.web.*`). Response shapes: see [Configuration](#configuration) (`ELGIBOR_RESPONSE_ENVELOPE`).

## Permissions

Permissions use the `Module.Resource.Action` format and are configurable under
`advanced-reports.permissions`. With `elgibor-solution/laravel-authentication` they resolve through
role permissions; otherwise define Gates with these names. Create them with:

```bash
php artisan authentication:sync-permissions Reports.Reports.View Reports.Reports.Create Reports.Reports.Edit \
    Reports.Reports.Delete Reports.Reports.Run Reports.Reports.Export \
    Reports.Sources.View Reports.Sources.Connect Reports.Sources.Disconnect Reports.Tenants.ViewAll \
    Reports.Schedules.View Reports.Schedules.Create Reports.Schedules.Edit Reports.Schedules.Delete Reports.Schedules.Manage
```

Keys missing from an older published config fall back to the package defaults.

| Permission | Allows |
|---|---|
| `Reports.Reports.View` | View any report (show, run history, export status) |
| `Reports.Reports.Create` | Create reports and use the designer's inline preview |
| `Reports.Reports.Edit` | Edit any report |
| `Reports.Reports.Delete` | Delete any report |
| `Reports.Reports.Run` | Run / preview any report |
| `Reports.Reports.Export` | Export any report and download its exports |
| `Reports.Sources.View` | List sources and read source / designer schemas |
| `Reports.Sources.Connect` | List available form-builder data sources and connect them |
| `Reports.Sources.Disconnect` | Disconnect a dynamic source |
| `Reports.Schedules.View` | List and show report schedules |
| `Reports.Schedules.Create` | Create schedules (the creator must also be able to export the report) |
| `Reports.Schedules.Edit` | Edit schedules |
| `Reports.Schedules.Delete` | Delete schedules |
| `Reports.Schedules.Manage` | Admin: see, edit and delete other users' schedules (edits/deletes are logged) |
| `Reports.Tenants.ViewAll` | With tenant scoping on, lets a user without a tenant see all tenants' reports |

Per-report rules (`ReportPolicy`) still apply on top: the creator may do everything with their own
report, public reports can be viewed / run / exported by any authenticated user, and
`advanced_report_permissions` rows grant an action on one report to a user or role (a `view` row also
grants run and export). The global permissions above grant the action on every report.

| Method | Path | Guard |
|---|---|---|
| GET | `sources` | `Reports.Sources.View` |
| GET | `sources/dynamic` | `Reports.Sources.View` |
| GET | `sources/available` | `Reports.Sources.Connect` |
| POST | `sources/connect` | `Reports.Sources.Connect` |
| DELETE | `sources/{key}/disconnect` | `Reports.Sources.Disconnect` |
| GET | `sources/{source}/schema`, `sources/{source}/designer-schema` | `Reports.Sources.View` |
| GET | `reports` | authenticated (lists public, own and shared reports) |
| POST | `reports` | `Reports.Reports.Create` |
| GET | `reports/{report}` | policy `view` |
| PUT/PATCH | `reports/{report}` | policy `edit` |
| DELETE | `reports/{report}` | policy `delete` |
| POST | `reports/preview-inline` | `Reports.Reports.Create` |
| POST | `reports/{report}/preview` | policy `run` |
| GET | `reports/{report}/runs`, `runs/{run}` | policy `view` |
| POST | `reports/{report}/run` | policy `run` |
| POST | `reports/{report}/export` | policy `export` |
| GET | `schedules`, `schedules/{schedule}` | `Reports.Schedules.View` |
| POST | `schedules` | `Reports.Schedules.Create` + policy `export` on the report |
| PUT/PATCH | `schedules/{schedule}` | `Reports.Schedules.Edit` |
| DELETE | `schedules/{schedule}` | `Reports.Schedules.Delete` |
| GET | `exports/{export}` | policy `view` |
| GET | `exports/{export}/download` | policy `export` |
| GET (web) | `reports/{report}/preview`, `reports/{report}/download` | policy `run` / `export` |

`{report}` is the report UUID. Policy checks honour `advanced-reports.security.enforce_permissions`.

## Security notes

- Reports read only from registered sources; field, filter, sort and group identifiers come from the
  source's declared fields. Custom SQL of form-builder data sources receives parameters as bindings.
- Preview, run and export of a dynamic (form-builder) source first pass the request through that data
  source's own `middlewares`, so the report API cannot bypass its access rules.
- Previews return only declared columns and formulas, never hidden fields.
- Conditional-formatting styles are reduced to an allow-list of CSS properties and plain values
  (no `url()`, `expression()`, `@import`, `javascript:`) and escaped; drilldown URLs must be http(s)
  or same-origin paths.
- Formulas run in Symfony ExpressionLanguage without `constant()`/`enum()`; `matches`, `..`, `**` and
  member access (`a.b`, `a.b()`) are rejected, and formulas are capped at 500 characters. Formulas,
  groups and aggregates cannot use hidden fields; result rows only ever contain non-hidden fields. `now()`/`date()` return ISO-8601 strings.
- Preview failures return `Preview failed.` plus an `error_id` that matches the logged exception;
  details are included only when `app.debug` is on.
- Grouping happens in PHP memory and is capped by `advanced-reports.performance.max_group_rows`
  (default 50,000 rows).
- The tenant (dynamic-source connection, `:tenant_id` placeholder, model scope) comes from the
  `advanced-reports.tenant` binding or `TenantResolver::current()`, never from the request body. An `X-Tenant`
  header is honoured on the package API routes only when the user may access that tenant (Gate
  `elgibor.tenant-access`, else the user's own tenant), otherwise 403.
- Form-builder custom SQL binds only parameters the data source declares. Placeholders listed in
  `security.server_parameters` (default `tenant_id` => current tenant, `user_id` => current user)
  always get the server value.
- Tenant scoping is on by default (`enforce_tenant_scope`): reports, runs and exports, public ones
  included, are limited to the current tenant (binding `advanced-reports.tenant`, else
  `TenantResolver::current()`). An explicit tenant (binding or `runAs()`) always scopes, even for
  `Reports.Tenants.ViewAll` users. Fail closed: an authenticated user without a tenant sees nothing
  unless granted `Reports.Tenants.ViewAll`. Console/queue work without a user or tenant is unscoped;
  queued exports run inside `runAs()` of the export's tenant.
  This scope covers only the package's own models (`BelongsToTenant`), not report data: registered custom
  sources must filter their `query()` by tenant and fail closed themselves (see
  [Report sources](#report-sources) example).

## Scheduling

`advanced-reports:run-schedules` queues every due schedule. The package adds it to Laravel's
scheduler (every minute, `withoutOverlapping()->onOneServer()`), so the app only needs the usual
`* * * * * php artisan schedule:run` cron. Disable with `ADVANCED_REPORTS_SCHEDULES_ENABLED=false`
or change the frequency with `ADVANCED_REPORTS_SCHEDULES_CRON`.

- Cron expressions are evaluated in the schedule's `timezone` (default `app.timezone`).
- Each due slot is claimed atomically (only one runner queues it) and the job holds a per-schedule
  cache lock (`schedules.lock_seconds`), so a schedule never runs twice in parallel across servers.
  Use a cache store that supports locks (redis, database, memcached, dynamodb).
- The job runs as the schedule owner (the user who created it) inside the schedule's tenant (schedule
  `tenant_id`, else the owner's tenant from the resolver): the `advanced-reports.tenant` binding plus
  `TenantResolver::runAs()`, so a `Reports.Tenants.ViewAll` owner still exports only that tenant's rows. The owner
  must still hold `Reports.Reports.Export` and be allowed to export the report (policy); otherwise the
  run is skipped and marked `failed`.
- The export is stored like a queued export (`advanced_report_exports`) and delivered to the
  schedule's `recipients` (emails; invalid entries are ignored) via `schedules.notification`
  (default `ScheduledReportNotification`, mail with the file attached) on `schedules.channels`.
- Each run records `last_run_at`, `next_run_at`, `last_status` (`queued` / `completed` / `failed`),
  `last_error_id` (matches the logged exception) and `last_export_id`. Runs are not retried.

Users only see and change their own schedules; `Reports.Schedules.Manage` grants access to all.
Changing `recipients` or `parameters` requires that the owner can still export the report, and
manager edits/deletes of another user's schedule are written to the log. A run that finds the
schedule locked by another worker is recorded as `skipped`.

Schedule API body (`POST schedules`): `report` (report UUID), `name`, `cron_expression`, optional
`timezone`, `format` (`csv`, `pdf`, `xlsx`, `json`, `html`), `parameters`, `recipients` (emails),
`is_active`.

## Events

Plain classes in `ElgiborSolution\AdvancedReports\Events` (listen per class):

| Event | When | Properties |
|---|---|---|
| `ReportRunning` | a run starts | `report`, `run`, `parameters` |
| `ReportCompleted` | a run finished | `report`, `run`, `result` |
| `ReportFailed` | a run threw | `report`, `run`, `exception` |
| `ReportExportStarted` | a stored export starts | `report`, `export` |
| `ReportExportCompleted` | the export file is written | `report`, `export` |
| `ReportExportFailed` | the export failed | `report`, `export`, `exception` |

## Customization

The service provider publishes `resources/views/vendor/advanced-reports` for customized HTML/PDF views. Renderer classes are configurable under `renderers`; custom implementations can implement `ReportRenderer` or `ReportExporter` and be registered in application configuration/container bindings. PDF supports `dompdf`, `browsershot`, and a custom tagged engine binding as described in the configuration file.

## Console commands

```bash
php artisan advanced-reports:install
php artisan make:report-source SalesOrderReportSource
php artisan advanced-reports:cleanup-runs --dry-run
php artisan advanced-reports:run-schedules
```

`advanced-reports:cleanup-runs` removes old runs and expired export records/files according to configuration, or reports what it would remove with `--dry-run`.

## Testing

```bash
composer validate --strict
composer test
composer analyse
```

The test suite uses Pest on Orchestra Testbench with an in-memory SQLite database. `LegacyResponsesTest` pins every
JSON response of 2.2.2 (envelope off: byte-identical) and its envelope conversion (envelope on).

## Upgrading

3.0 requires PHP 8.3 and `elgibor-solution/laravel-support`, flattens `routes.api` into `routes`, takes the tenant
from `TenantResolver` (`security.tenant_resolver` removed) and adds the opt-in response envelope. Removed settings
fail loudly with `LegacyConfigException`. See [UPGRADE.md](UPGRADE.md) (also the 2.0 notes).

## License

This package is released under the Apache License 2.0.
