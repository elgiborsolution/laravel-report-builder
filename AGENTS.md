# elgibor-solution/laravel-report-builder

Metadata-driven reporting engine for Laravel: registered sources + JSON definitions (columns, parameters, filters, grouping, aggregates, formulas, drilldowns, subreports) rendered as HTML, JSON, CSV, PDF or XLSX. PHP namespace `ElgiborSolution\AdvancedReports`, config key `advanced-reports`.

## Install

```bash
composer require elgibor-solution/laravel-report-builder
php artisan advanced-reports:install          # publishes config + views (keeps edited files unless --force), prints permissions + next steps
php artisan migrate                           # migrations are auto-loaded; install never migrates
```

- Provider and `AdvancedReports` facade alias are auto-discovered.
- Migrations are **auto-loaded** (`loadMigrationsFrom`) and also publishable; publishing is optional.
- Tag `advanced-reports` publishes config + migrations + views together.
- No env key is required. Optional: `barryvdh/laravel-dompdf` (PDF), `maatwebsite/excel` (XLSX),
  `elgibor-solution/laravel-form-builder` (dynamic data-source bridge routes).
- Requires `elgibor-solution/laravel-support` ^1.1 (PackageRoutes, ApiResponse envelope, TenantResolver, LegacyConfig).
- API middleware defaults to `['api', 'auth:api']`; change `routes.middleware` for another guard.

## Public API

- `Facades\AdvancedReports` → `AdvancedReportsManager`:
  - `registerSource(string|ReportSourceContract $source, ?string $key = null): SourceRegistry`
  - `source(string $key): ?ReportSourceContract`, `sources(): SourceRegistry`
  - `run(string|Report $report, array $parameters = [], ?Authenticatable $user = null): ReportResult` (checks policy `run`)
  - `render(string|Report $report, string $format = 'html', array $parameters = [], ?Authenticatable $user = null): mixed`
  - `export(string|Report $report, string $format = 'pdf', array $parameters = [], array $options = [], ?Authenticatable $user = null)` (policy `export`, returns a Response)
  - `queueExport(...): ReportExport` (policy `export`, runs `Export\Jobs\ExportReportJob`)
  - `execute(Report $report, array $parameters = [], ?Authenticatable $user = null): ReportResult` (no authorization; validation still applies)
  - `definition(array|ReportDefinition $definition): ReportDefinition`, `authorize(string $ability, Report $report, ?Authenticatable $user): void`
- `Sources\ReportSource` (abstract, implements `Contracts\ReportSourceContract`): implement `key()`, `label()`,
  `defineFields()`, optional `defineParameters()`, and `query(array $parameters = []): Builder`. Generate with `php artisan make:report-source Name`.
  The engine adds no tenant filter to `query()`: in multi-tenant apps the source must filter by
  `app(Security\TenantScope::class)->resolveTenantId()` itself and return no rows when it is null (fail closed).
- Contracts: `ReportSourceContract`, `ReportRenderer`, `ReportExporter`, `ExpressionEvaluator`.
- `Engine\ReportResult` (`toArray()`, `project(array $row)`): run output.
- Models: `Report` (route key = UUID), `ReportRun`, `ReportExport`, `ReportSnapshot`, `ReportSchedule`, `ReportPermission` (per-report grant rows: view|edit|run|export|delete).
- `Security\ReportPolicy` is registered for `Report` (abilities `view`, `edit`, `run`, `export`, `delete`).
- Exceptions (`Exceptions\*`): `PermissionDeniedException`, `DefinitionInvalidException`, `SourceNotRegisteredException`, `ReportNotFoundException`, `MissingDependencyException`, `RendererNotFoundException`, ...
- Commands: `advanced-reports:install [--force]`, `make:report-source`, `advanced-reports:cleanup-runs [--days=] [--dry-run]`, `advanced-reports:run-schedules` (auto-added to the scheduler).

### Routes (prefix `api/advanced-reports`, `PackageRoutes::api('advanced-reports')`)

Full OpenAPI 3.1 spec (request/response schemas, `x-permission`): `docs/openapi.json`.

| Method | Path | Ability | Purpose |
|---|---|---|---|
| GET | `sources` | `Reports.Sources.View` | List registered sources |
| GET | `sources/dynamic` * | `Reports.Sources.View` | List connected form-builder sources |
| GET | `sources/available` * | `Reports.Sources.Connect` | List connectable form-builder data sources |
| POST | `sources/connect` * | `Reports.Sources.Connect` | Connect a form-builder data source |
| DELETE | `sources/{key}/disconnect` * | `Reports.Sources.Disconnect` | Disconnect it |
| GET | `sources/{source}/schema`, `.../designer-schema` | `Reports.Sources.View` | Source schema |
| GET | `reports` | authenticated | Public, own and shared reports |
| POST | `reports` | `Reports.Reports.Create` | Create report |
| GET / PUT,PATCH / DELETE | `reports/{report}` | policy `view` / `edit` / `delete` | Show / update / delete |
| POST | `reports/preview-inline` | `Reports.Reports.Create` | Designer preview of an unsaved definition |
| POST | `reports/{report}/preview`, `reports/{report}/run` | policy `run` | Preview / run |
| GET | `reports/{report}/runs`, `runs/{run}` | policy `view` | Run history |
| POST | `reports/{report}/export` | policy `export` | Export (sync or queued) |
| GET | `exports/{export}` / `exports/{export}/download` | policy `view` / `export` | Export status / file |
| GET | `schedules`, `schedules/{schedule}` | `Reports.Schedules.View` | List / show schedules |
| POST | `schedules` | `Reports.Schedules.Create` + policy `export` | Create schedule |
| PUT,PATCH | `schedules/{schedule}` | `Reports.Schedules.Edit` | Update schedule |
| DELETE | `schedules/{schedule}` | `Reports.Schedules.Delete` | Delete schedule |

\* only registered when laravel-form-builder is installed. Optional web routes (off by default, `['web','auth']`):
`GET reports/{report}/preview` and `GET reports/{report}/download` (policy `run` / `export` via the facade).
Policy `X` = `ReportPolicy::X`: allowed for the creator, public reports (view/run/export), a matching
`advanced_report_permissions` row (a `view` row also grants run/export), or the global `Reports.Reports.*` ability.

## Config (`config/advanced-reports.php`)

- `database`: connection and table prefix (`advanced_report_`).
- `security`: `require_source_registration`, `enforce_permissions` (policy checks), `enforce_tenant_scope` + `tenant_column` (global scope on the package's own `BelongsToTenant` models only: `Report`, `ReportRun`, `ReportExport`, `ReportSnapshot`, `ReportSchedule`; not applied to source queries; `tenant_column` is the table column only), `server_parameters` (server-filled custom-SQL placeholders).
- `permissions`: key → ability name map (below); missing keys fall back to package defaults.
- `renderers`: format → renderer class (`html`, `json`, `csv`, `pdf`, `xlsx`).
- `pdf`: driver (`dompdf`, `browsershot`, `custom`) and paper options.
- `export`: default format, queue settings, chunk size, disk/path, retention days.
- `performance`: lazy collections, `max_rows_sync`, `max_group_rows`, `row_limit`, result cache.
- `schedules`: enable, cron, lock seconds, queue, notification class, channels.
- `history`: auto snapshot, run cleanup retention.
- `routes`: `enabled`, `prefix`, `middleware` (API, `PackageRoutes`), `web.{enabled, prefix, middleware}` (plain group, never enveloped).
- `removed_env`: `LegacyConfig::env(['ADVANCED_REPORTS_API_ROUTES'])`. Removed in 3.0 (throw `LegacyConfigException` when customized): `routes.api`, `security.tenant_resolver`.
- `designer`: enable flag.

## Permissions

Read via `Support\Permissions::name($key)`. Keys and default values:

| Key | Ability | Checked by |
|---|---|---|
| `reports.view` | `Reports.Reports.View` | `ReportPolicy::view` |
| `reports.create` | `Reports.Reports.Create` | route `POST reports`, `POST reports/preview-inline` |
| `reports.edit` | `Reports.Reports.Edit` | `ReportPolicy::edit` |
| `reports.delete` | `Reports.Reports.Delete` | `ReportPolicy::delete` |
| `reports.run` | `Reports.Reports.Run` | `ReportPolicy::run` |
| `reports.export` | `Reports.Reports.Export` | `ReportPolicy::export`; schedule create/update and scheduled runs (owner) |
| `sources.view` | `Reports.Sources.View` | source routes |
| `sources.connect` | `Reports.Sources.Connect` | `sources/available`, `sources/connect` |
| `sources.disconnect` | `Reports.Sources.Disconnect` | `sources/{key}/disconnect` |
| `schedules.view` / `.create` / `.edit` / `.delete` | `Reports.Schedules.View` / `Create` / `Edit` / `Delete` | schedule routes |
| `schedules.manage` | `Reports.Schedules.Manage` | access to other users' schedules |
| `tenants.view_all` | `Reports.Tenants.ViewAll` | `TenantScope`: tenant-less user sees all tenants |

## Events (`ElgiborSolution\AdvancedReports\Events`)

- `ReportRunning(Report $report, ReportRun $run, array $parameters)`: before a run executes (`ReportEngine::run`).
- `ReportCompleted(Report $report, ReportRun $run, ReportResult $result)`: run succeeded.
- `ReportFailed(Report $report, ReportRun $run, Throwable $exception)`: run threw.
- `ReportExportStarted(Report $report, ReportExport $export)`: queued export job starts.
- `ReportExportCompleted(Report $report, ReportExport $export)`: queued export stored.
- `ReportExportFailed(Report $report, ReportExport $export, Throwable $exception)`: queued export failed.

No webhooks or inbound callbacks. Scheduled exports are delivered by `schedules.notification` (default `Schedules\ScheduledReportNotification`, mail with attachment).

## Testing in apps

No fake yet. Register a small `ReportSource` over a test table, then call `AdvancedReports::run()`/`render()`,
or hit the API with `actingAs($user)`. Grant abilities with `Gate::before` / `Gate::define` (or laravel-authentication roles),
or set `advanced-reports.security.enforce_permissions=false` to skip policy checks (route `can:` middleware still applies).
Use `Event::fake([ReportCompleted::class, ...])` and `Queue::fake()` for queued exports / `RunReportScheduleJob`.

## Invariants (do not break)

- Sources are the trust boundary: definitions reference only registered sources; field/filter/sort/group identifiers come from declared fields; request values are bindings only (no raw SQL from input).
- Hidden fields never reach output, formulas, groups or aggregates.
- Formulas run in a restricted Symfony ExpressionLanguage (no `constant()`/`enum()`/`matches`/`..`/`**`/member access, 500-char cap).
- `decimal` parameters/values are exact strings, never floats (bound as strings; exports keep exact digits).
- Permissions are 3-segment `Module.Resource.Action` names from config; route guards and policies read them via `Support\Permissions`.
- Both envelope modes: `ELGIBOR_RESPONSE_ENVELOPE` off = byte-identical 2.2.2 bodies (`tests/Fixtures/legacy/responses.json`), on = `ApiResponse::*` via the mechanical rule (`LegacyResponsesTest`). Keep `ApiResponse::enabled() ? ApiResponse::x(...) : response()->json(...)` inline in controllers (Scramble).
- Tenant ids are strings end to end (`tenant_id` columns are `string(64)` since 3.1); normalize with `TenantScope::key()` and never cast to int (PostgreSQL rejects `varchar = integer`).
- Tenancy: never read `X-Tenant`/body tenant for authorization; use `TenantScope::resolveTenantId()` (binding `advanced-reports.tenant` first, then `TenantResolver::current()`), resolve `TenantResolver` per use (scoped). Jobs use `runAs()`: `RunReportScheduleJob` keeps its binding/restore AND wraps the run in `runAs($tenant)`; `ExportReportJob` runs in `runAs($export->tenant_id)`. An explicit tenant scopes even `Reports.Tenants.ViewAll` users.
- Tenant scoping fails closed (tenant-less user sees nothing without `Reports.Tenants.ViewAll`) and covers only the package's `BelongsToTenant` models; registered custom sources filter by tenant themselves and fail closed; `server_parameters` placeholders are always server-filled.
- Dynamic (form-builder) sources pass through the data source's own middlewares on preview/run/export.
- Schedules: each slot is claimed atomically and runs under a per-schedule lock; the job runs as the owner and is skipped if the owner can no longer export. Runs are not retried.
- Released migrations are immutable: schema changes go in a new migration with rerun-safe guards.

## Working on this repo

- `composer install`, `composer validate --strict`, `composer audit`, `composer test` (Pest on Orchestra Testbench, in-memory SQLite).
- Tests: `tests/Feature`, `tests/Unit`; base class `tests/TestCase.php` (set `DB_CONNECTION=pgsql|mysql` to run on those engines).
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 x Laravel 12/13; the 8.4/13 cell also runs `composer openapi:check`, `composer analyse` (PHPStan level 5 + `phpstan-baseline.neon`; fix new findings instead of baselining), `esol-lint readme README.md`, `esol-lint money src/Engine`; plus decimal tests on PostgreSQL 16 and MySQL 8.
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI checks cell). Rerun after changing routes, controllers, validation rules or models.
- CHANGELOG.md (Keep a Changelog) entry per change; SemVer, tags without prefix (e.g. `2.1.0`). Breaking changes → next major with a section in UPGRADE.md.
