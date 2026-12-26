# Upgrade guide

## From 3.0 to 3.1

Run `php artisan migrate`. The new migration changes `tenant_id` on the six package tables from `unsignedBigInteger`
to `string(64)` so non-numeric tenant keys (stancl UUIDs, string ids) work. Existing numeric tenants are kept as text
(`5` becomes `"5"`) and keep matching.

- The column change rewrites (and locks) each table while it runs: schedule it in a maintenance window on large
  installs.
- Tenant ids are strings end to end: `TenantScope::resolveTenantId()` returns `?string` (an int binding `5` is
  bound as `"5"`), and JSON fields such as a schedule's or a connected source's `tenant_id` are now strings.
- Your own queries on these columns should bind the tenant as a string; PostgreSQL rejects `varchar = integer`.
- Rolling the migration back fails once non-numeric tenant keys are stored.

## From 2.x to 3.0

Requires elgibor-solution/laravel-support ^1.1 (installed with the package), PHP ^8.3, Laravel 12 or 13.

### Config

Republish or edit `config/advanced-reports.php`:

```diff
 'security' => [
     'enforce_tenant_scope' => (bool) env('ADVANCED_REPORTS_ENFORCE_TENANT_SCOPE', true),
     'tenant_column' => env('ADVANCED_REPORTS_TENANT_COLUMN', 'tenant_id'),
-    'tenant_resolver' => env('ADVANCED_REPORTS_TENANT_RESOLVER', null),
     ...
 ],

 'routes' => [
     'enabled' => (bool) env('ADVANCED_REPORTS_ROUTES_ENABLED', true),
-    'api' => [
-        'enabled' => (bool) env('ADVANCED_REPORTS_API_ROUTES', true),
-        'prefix' => env('ADVANCED_REPORTS_API_PREFIX', 'api/advanced-reports'),
-        'middleware' => ['api', 'auth:api'],
-    ],
+    'prefix' => env('ADVANCED_REPORTS_API_PREFIX', 'api/advanced-reports'),
+    'middleware' => ['api', 'auth:api'],
     'web' => [/* unchanged */],
 ],
+
+'removed_env' => \ElgiborSolution\Support\Config\LegacyConfig::env(['ADVANCED_REPORTS_API_ROUTES']),
```

- Default URLs, route names and middleware are unchanged.
- `ADVANCED_REPORTS_API_ROUTES` is removed: `ADVANCED_REPORTS_ROUTES_ENABLED=false` switches the API routes off
  (and the web routes with them, as before). Remove the variable from `.env`.
- Customized removed keys (`routes.api`, `security.tenant_resolver`) and a set `ADVANCED_REPORTS_API_ROUTES` throw
  `LegacyConfigException` until they are moved (HTTP, queue workers, scheduled commands such as
  `advanced-reports:run-schedules`, `route:cache`, `config:cache`); only maintenance commands (`package:discover`,
  `vendor:publish`, `config:clear`, `advanced-reports:install`, ...) warn. An untouched 2.x `routes.api` block is
  ignored, but a published 2.x `routes` array has no `routes.prefix`, which also throws: republish or edit it.
- `advanced-reports:install` no longer publishes the migrations (they are loaded from the package) and never runs
  `migrate`; run `php artisan migrate` yourself.

### Tenancy

The tenant comes from elgibor-solution/laravel-support's `TenantResolver` (`config/elgibor.php`, `tenancy`). The
`advanced-reports.tenant` container binding is still honoured first.

```diff
- 'tenant_resolver' => fn () => app('currentTenant')?->id,   // config/advanced-reports.php
+ // AppServiceProvider::register(): one resolver for every Elgibor package
+ $this->app->scoped(\ElgiborSolution\Support\Tenancy\TenantResolver::class, \App\Tenancy\MyTenantResolver::class);
+ // or keep the default resolver and set config('elgibor.tenancy.user_attribute') / the Gate below
```

- Order: the `advanced-reports.tenant` binding, then `TenantResolver::current()`: a `runAs()` tenant (jobs), an
  `X-Tenant` header on the package API routes that the user may access, the trusted service tenant, the initialized
  stancl tenant, then the user's `ELGIBOR_TENANT_USER_ATTRIBUTE` (default `tenant_id`).
- `security.tenant_column` is now only the column of the package tables. If your users keep the tenant in another
  attribute, set `ELGIBOR_TENANT_USER_ATTRIBUTE` (2.x read the user's `tenant_column`).
- `X-Tenant` is new: a user naming a tenant they may not access gets 403. Allow cross-tenant users with
  `Gate::define('elgibor.tenant-access', fn ($user, string $tenantId) => ...)` (receives the key string).
- An explicit tenant (binding or `runAs()`) always scopes, even for `Reports.Tenants.ViewAll` users; ViewAll lifts
  the scope only when no tenant is resolved (unchanged).
- Scheduled runs keep the schedule's tenant (schedule `tenant_id`, else the owner's tenant from
  `TenantResolver::forUser()`): binding plus `runAs()`. Queued exports now run inside `runAs()` of the export's
  `tenant_id`, so `:tenant_id` custom SQL and custom sources see the right tenant in a queue worker (2.x got none).
- `sources/connect` stores the tenant from `TenantResolver::current()` (was the user's `tenant_column`).
- **Custom sources:** the engine never adds a tenant filter to a registered source's `query()`. Filter by
  `app(\ElgiborSolution\AdvancedReports\Security\TenantScope::class)->resolveTenantId()` and fail closed on null
  (README, Report sources). Do not read `auth()->user()` / the request there: schedules and queued exports have no
  request user.
- A `tenant_resolver` config value that is still set throws `LegacyConfigException` (see Config).

### Responses (optional)

Unchanged by default (byte-identical to 2.2.2). With `ELGIBOR_RESPONSE_ENVELOPE=true` every JSON response of the
API routes is the envelope (web routes, file downloads and `204` deletes never change):

```diff
- {"data": {"uuid": "…", "name": "Sales"}}
+ {"status": 200, "message": "OK", "data": {"uuid": "…", "name": "Sales"}, "errors": null}
- {"data": [{"uuid": "…"}], "links": {…}, "meta": {"current_page": 1, "per_page": 20, "total": 1, "last_page": 1, …}}
+ {"status": 200, "message": "OK", "data": [{"uuid": "…"}], "errors": null, "meta": {"current_page": 1, "per_page": 20, "total": 1, "last_page": 1}}
- {"columns": […], "rows": […], "row_count": 3, …}
+ {"status": 200, "message": "OK", "data": {"columns": […], "rows": […], "row_count": 3, …}, "errors": null}
- HTTP 202 {"message": "Export queued.", "export_uuid": "…", "status": "pending"}
+ HTTP 202 {"status": 202, "message": "Export queued.", "data": {"export_uuid": "…", "status": "pending"}, "errors": null}
- HTTP 404 {"message": "No query results for model [ElgiborSolution\\AdvancedReports\\Models\\Report]."}
+ HTTP 404 {"status": 404, "message": "Not found.", "data": null, "errors": null}
- HTTP 409 {"message": "Data source is already connected.", "source_key": "dynamic:1"}
+ HTTP 409 {"status": 409, "message": "Data source is already connected.", "data": null, "errors": null}
- HTTP 422 {"message": "Preview failed.", "error_id": "…"}
+ HTTP 422 {"status": 422, "message": "Preview failed.", "data": null, "errors": null}
- HTTP 500 {"message": "Server Error"}
+ HTTP 500 {"status": 500, "message": "Server error.", "data": null, "errors": null}
```

- Extra error keys are dropped by the mechanical rule: `source_key` on the 409 "already connected" (list
  `sources/dynamic` to find it) and `error_id` on a failed preview (it is still logged with the exception).
- Validation errors keep their field map in `errors`; 401 is `Unauthenticated.`, 403 `This action is unauthorized.`.
- `PermissionDeniedException::render()` now takes the `Request` (`render(Request $request)`); thrown from your own
  routes it keeps the 2.x body.

## From 1.x to 2.0


- Requires Laravel 12 or 13 (10/11 dropped).
- API routes now default to `['api', 'auth:api']` and web routes to `['web', 'auth']`. Set
  `advanced-reports.routes.*.middleware` if your app uses another guard (e.g. `auth:sanctum`).
- Source endpoints, report creation and inline preview require the permissions listed above. Create
  them with `authentication:sync-permissions` (or define Gates) and assign them to roles.
- `ReportPolicy` changed: creators may run/export their own reports, public reports are runnable and
  exportable by authenticated users, and global permissions apply to any report.
  `AdvancedReportsManager::run()` now checks the `run` ability (was `view`); export downloads check
  `export` (was `view`).
- Preview responses return `row_count` / `truncated` at the top level (also still under `metadata`)
  and contain only declared columns and formulas.
- Tenant scoping is enabled by default and fails closed: tenant-less users need
  `Reports.Tenants.ViewAll` (e.g. super-admins); set `ADVANCED_REPORTS_ENFORCE_TENANT_SCOPE=false` for the old
  behaviour. Custom SQL placeholders `:tenant_id` / `:user_id` are server-filled; other placeholders
  must be declared data-source parameters.
- Formulas, groups and aggregates referencing hidden fields fail validation; result rows contain only
  non-hidden source fields.
- Formulas using `constant()`, `enum()`, `matches`, `..`, `**` or member access now fail validation; `now()` and
  `date()` return ISO-8601 strings instead of Carbon objects.
- Preview error responses are `{message, error_id}` (plus `detail` in debug) instead of the raw error.
- Conditional-formatting styles outside the CSS allow-list are dropped. Drilldown `url` targets must
  be http(s) or start with `/`; parameter values substituted into them are URL-encoded.
- Run the new migration (`advanced_report_schedules` gets `timezone`, `last_status`, `last_error_id`,
  `last_export_id`). Active schedules start running once deployed; deactivate any you do not want.
  `ReportSchedule::markRan()` was removed.
- The form-builder bridge is optional; `sources/connect` ignores a `tenant_id` input.
- `ReportSource::field($key)` (lookup) was removed; it collided with the `field()` builder helper.
  Use `$source->fields()->get($key)`.

