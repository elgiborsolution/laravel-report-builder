# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [3.1.0] - 2026-12-27

Run `php artisan migrate` (see [UPGRADE.md](UPGRADE.md)).

### Added
- Non-numeric tenant keys (stancl UUIDs, string ids): a new migration changes `tenant_id` on every package table to
  `string(64)`, keeping the nullability and indexes. Existing numeric tenants are kept as text (`"5"`) and keep
  matching. The column change locks each table while it runs.

### Changed
- Tenant ids are strings end to end and always bound as strings (`TenantScope::resolveTenantId(): ?string`,
  schedule and queued-export jobs, `sources/connect`, the custom-SQL `:tenant_id` placeholder); JSON `tenant_id`
  values are now strings.

## [3.0.0] - 2026-12-26

### Breaking
See [UPGRADE.md](UPGRADE.md).
- Requires PHP ^8.3 and `elgibor-solution/laravel-support` ^1.1.
- Routes config is flat: `routes.{enabled, prefix, middleware, web}`; `routes.api` and env `ADVANCED_REPORTS_API_ROUTES`
  are removed. Default URLs, names and middleware are unchanged.
- The tenant comes from laravel-support's `TenantResolver` (the `advanced-reports.tenant` binding is still read
  first); `security.tenant_resolver` is removed and `security.tenant_column` is only the table column. An `X-Tenant`
  header on the API routes is honoured when the user may access that tenant, else 403.
- Customized removed settings throw `LegacyConfigException` (maintenance commands and `advanced-reports:install` warn).
- `advanced-reports:install` publishes config + views only and never runs `migrate`.
- `PermissionDeniedException::render()` takes the `Request`.

### Added
- Opt-in response envelope (`ELGIBOR_RESPONSE_ENVELOPE=true`): `{status, message, data, errors}` (+ `meta` on pages)
  on every API route, errors included. Off (default) stays byte-identical to 2.2.2 (golden tests).
- Scheduled runs keep the schedule's tenant through `TenantResolver::runAs()` as well as the binding (also for
  `Reports.Tenants.ViewAll` owners); queued exports run inside `runAs()` of the export's tenant.
- CI: PHP 8.3/8.4 x Laravel 12/13, PHPStan level 5 (baseline), README and money lint; Dependabot; CODEOWNERS.

## [2.2.2] - 2026-12-26

### Changed
- License is Apache-2.0 everywhere: `composer.json` and the LICENSE file now agree.

## [2.2.1] - 2026-12-26

### Documentation
- README / AGENTS.md: `security.enforce_tenant_scope` and `tenant_column` scope only the package's own
  `BelongsToTenant` models; registered custom sources must filter `query()` by tenant themselves and fail closed
  (example using `TenantScope::resolveTenantId()`).

## [2.2.0] - 2026-12-26

### Added
- `docs/openapi.json`: OpenAPI 3.1 spec of every API route (request/response schemas, bearer auth, required permission in `x-permission`), generated with dedoc/scramble (dev-only, pinned 0.13.55) by `tools/openapi.php`.
- `composer openapi` (regenerate) and `composer openapi:check` (fail on drift; runs in CI on PHP 8.4/Laravel 13).
- Scramble attributes/PHPDoc on controllers (summaries, ReportPolicy notes, preview `parameters` body, preview and bridge response shapes). Attributes are inert at runtime; no behaviour change.

### Changed
- `ReportSchemaGenerator::forDesigner()` builds `field_categories` in a typed private helper so the generated schema is identical on Laravel 12 and 13. Same output; no behaviour change.

## [2.1.1] - 2026-12-26

### Added
- `AGENTS.md` (public API, routes and abilities, config keys, permissions, events, testing, invariants, repo workflow), `CLAUDE.md` (`@AGENTS.md`) and `llms.txt` for developers and AI agents. Documentation only; no code or config changes.

## [2.1.0] - 2026-12-26

### Fixed
- `decimal` report parameters are no longer cast to float before binding. They are validated as plain decimal strings (optional `-`, digits, optional fraction; no exponent, NaN/INF, thousands or other separators) and bound as strings, so a filter such as `= 123456789012345.67` matches exactly on MySQL and PostgreSQL. Invalid values throw `DefinitionInvalidException` (preview returns 422).
- CSV, HTML/PDF and XLSX exports no longer round decimals past 14 significant digits (e.g. `12345678901234567.01` was printed as `1.2345678901235E+16`). `decimal` cells whose float form would print rounded use the exact string; `currency` and `percentage` format such values from the exact digits with the same locale symbols and separators (also in JSON, where they are already strings). Normal values and JSON `decimal` types are unchanged.
  Values with more than 15 significant digits are rounded half-up from their exact digits; ICU (used for normal values) rounds half-even, so ties beyond float precision may differ by one in the last shown digit.
- XLSX: decimals with more than 15 significant digits (Excel's number precision) are written as text cells with the exact value; normal decimals stay numeric. The XLSX renderer also no longer fails outright (syntax error in `headings()`, lazy row collections, header font styling).
- XLSX rows are projected to the report's columns (order and selection, then formula columns) like CSV, so values sit under their headers and unselected source fields are not exported. CSV and XLSX share one row projection; CSV headers now include formula column labels.
- JSON output (run/export endpoints, queued and scheduled JSON exports) and `ReportResult::toArray()` return only the report's selected columns and formula columns per row (via `ReportResult::project()`), plus visible fields referenced by drilldowns (trigger and `{{row.x}}`/`{{x}}` tokens in target/parameters) so client-side drilldowns keep working; other source fields are no longer included. Hidden fields are never added, even when a drilldown references them (such a token resolves empty).
- Without maatwebsite/excel, XLSX export throws `MissingDependencyException` instead of a fatal error (the Laravel Excel export moved to `Renderers\Excel\ReportSheetExport`).
- On PostgreSQL, plain decimal strings compared with `integer`/`decimal` fields (`=`, `!=`, `<`, `>`, `<=`, `>=`, `in`, `between`) are bound as `CAST(? AS numeric)`, so a `decimal` parameter such as `5.0` matches an integer column value 5 (and `5.5` matches nothing) instead of failing with 22P02. MySQL already compares numeric strings by value.

### Added
- CI runs the decimal-parameter tests on PostgreSQL 16 and MySQL 8 (`DB_CONNECTION=pgsql|mysql` in the test suite).

### Upgrading
- JSON run/export/schedule output (and `ReportResult::toArray()`) now contains only the report's selected columns and formulas. Fields referenced by drilldowns are kept automatically (except hidden fields); clients relying on any other source fields in JSON rows must add them as report columns.
- `decimal` parameters must be plain decimal numbers (e.g. `1234.50`); exponents, NaN/INF and separators are rejected.

## [2.0.0] - 2026-12-25

### Security
- Form-builder custom SQL parameters are passed as query bindings instead of being escaped into the SQL string.
- Report preview now authorizes the `run` ability; inline preview, source listing/schema and source connect/disconnect require `Reports.*` permissions.
- Preview, run and export of dynamic sources pass through the data source's own middleware.
- Previews only return declared columns and formulas (no hidden fields).
- HTML/PDF conditional-formatting styles are allow-listed and escaped; drilldown URLs restricted to http(s)/relative.
- Formula evaluator no longer exposes `constant()`/`enum()`, rejects the `matches` operator and member access (`a.b`, `a.b()`); `now()`/`date()` return ISO-8601 strings and object values never reach formulas.
- Preview errors return a generic message plus `error_id` (details logged; shown only with `app.debug`); export status hides stored error text unless debugging.
- Default route middleware is `['api', 'auth:api']` (web: `['web', 'auth']`).
- Dynamic-source tenant comes from the authenticated user, not request input.

- Formulas reject the range (`..`) and power (`**`) operators and are capped at 500 characters.
- Hidden fields never leave the engine: rows are projected to non-hidden fields (plain query-builder sources also SELECT only those), and formulas, groups and aggregates may not reference hidden fields.
- Web preview/download routes run the data source's middleware like the API.
- Form-builder custom SQL only binds parameters the data source declares; `security.server_parameters` (`tenant_id`, `user_id`) always use server values.
- Drilldown/link URLs validated with `parse_url` (no backslashes, protocol-relative or non-http(s) URLs).
- `enforce_tenant_scope` defaults to `true` and resolves the tenant from the binding, resolver or the authenticated user; new reports get the current tenant. Tenant-less users see nothing unless granted `Reports.Tenants.ViewAll`.

### Added
- Report schedules: `advanced-reports:run-schedules` (auto-registered every minute, configurable), timezone-aware cron, atomic slot claim + per-schedule lock, runs as the owner within their tenant (requires `Reports.Reports.Export` + report access, else marked failed), stored export, mail delivery to recipients via a configurable notification/channels, run state columns (new migration), schedule CRUD routes guarded by `Reports.Schedules.*`; users only access their own schedules unless granted `Reports.Schedules.Manage` (audited, owner export re-checked on recipient/parameter changes).
- `permissions` config with `Module.Resource.Action` names (`Reports.Reports.*`, `Reports.Sources.*`).
- `performance.max_group_rows` (default 50,000) caps in-memory grouping with a clear error.
- `AdvancedReportsManager::execute()` for already-authorized runs (used by queued exports).
- LICENSE, CI workflow, security tests.

### Fixed
- `ReportPolicy`: creators can export their own reports and public reports can be run/exported without explicit permission rows.
- `TenantScope::remove()` now removes the tenant clause and its binding.
- Models now use the `advanced_report_*` tables created by the migrations.
- Facade accessor, container recursion between the manager and `ExportManager`, `ReportSource::field()` redeclaration, queued export push, inline preview of unsaved reports, and engine type hints for dynamic sources.
- `advanced_report_permissions.role_id` is a plain indexed column (no FK to an external `roles` table, which broke MySQL with signed INT role ids).
- Config no longer reads other config files at load time (`filesystems.default`, `queue.default`, ...); fallbacks resolve at use time, fixing queued exports with no export disk set.
- Permission names fall back to package defaults when an older published config lacks newer keys (no boot crash).
- Synchronous JSON/HTML exports return proper responses instead of a 500.
- Queued exports no longer run the report twice and no longer fail authorization in the worker.

### Changed
- Requires Laravel 12 or 13.
- The form-builder bridge is optional (`suggest`), registered only when the package is installed.
