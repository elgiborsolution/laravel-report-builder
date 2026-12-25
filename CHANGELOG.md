# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased] - 2.0.0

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

### Added
- `permissions` config with `Module.Resource.Action` names (`Reports.Reports.*`, `Reports.Sources.*`).
- `performance.max_group_rows` (default 50,000) caps in-memory grouping with a clear error.
- `AdvancedReportsManager::execute()` for already-authorized runs (used by queued exports).
- LICENSE, CI workflow, security tests.

### Fixed
- `ReportPolicy`: creators can export their own reports and public reports can be run/exported without explicit permission rows.
- `TenantScope::remove()` now removes the tenant clause and its binding.
- Models now use the `advanced_report_*` tables created by the migrations.
- Facade accessor, container recursion between the manager and `ExportManager`, `ReportSource::field()` redeclaration, queued export push, inline preview of unsaved reports, and engine type hints for dynamic sources.
- Queued exports no longer run the report twice and no longer fail authorization in the worker.

### Changed
- Requires Laravel 12 or 13.
- The form-builder bridge is optional (`suggest`), registered only when the package is installed.
- Report schedules are documented as not yet executed by the package.
