<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Tests\Feature;

use ElgiborSolution\AdvancedReports\Bridge\DynamicDataSourceAdapter;
use ElgiborSolution\AdvancedReports\Events\ReportExportStarted;
use ElgiborSolution\AdvancedReports\Export\Jobs\ExportReportJob;
use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Models\ReportExport;
use ElgiborSolution\AdvancedReports\Models\ReportSchedule;
use ElgiborSolution\AdvancedReports\Schedules\RunReportScheduleJob;
use ElgiborSolution\AdvancedReports\Security\TenantScope;
use ElgiborSolution\AdvancedReports\Tests\TestCase;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\DataSources\Models\DataSource;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** B4: the tenant comes from the `advanced-reports.tenant` binding first, then TenantResolver::current(). */
class TenancyTest extends TestCase
{
    private DataSource $ds;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        Notification::fake();

        if (! Schema::hasTable('users')) {
            Schema::create('users', fn ($t) => $t->id());
        }
        if (! Schema::hasColumn('users', 'tenant_id')) {
            Schema::table('users', fn ($t) => $t->unsignedBigInteger('tenant_id')->nullable());
        }
        DB::table('users')->insert(['id' => 7, 'tenant_id' => null]); // owner without a tenant, holds ViewAll

        Schema::create('tenant_orders', function ($t) {
            $t->id();
            $t->string('order_number');
            $t->unsignedBigInteger('tenant_id');
        });
        DB::table('tenant_orders')->insert([
            ['order_number' => 'X-1', 'tenant_id' => 1], ['order_number' => 'X-2', 'tenant_id' => 1],
            ['order_number' => 'Y-1', 'tenant_id' => 2],
        ]);
        Schema::create('data_sources', function ($t) {
            $t->id(); $t->string('name'); $t->string('table_name')->nullable(); $t->boolean('use_custom_query')->default(false);
            $t->json('columns')->nullable(); $t->text('custom_query')->nullable(); $t->json('custom_parameters')->nullable(); $t->timestamps();
        });
        Schema::create('data_source_parameters', function ($t) {
            $t->id(); $t->foreignId('data_source_id'); $t->string('param_name'); $t->timestamps();
        });

        // Custom SQL scoped by the server parameter `tenant_id` (config security.server_parameters).
        $this->ds = DataSource::create(['name' => 'Tenant orders', 'use_custom_query' => true, 'columns' => ['order_number'],
            'custom_query' => 'select order_number from tenant_orders where tenant_id = :tenant_id order by order_number']);
        $adapter = new DynamicDataSourceAdapter($this->ds);
        AdvancedReports::registerSource($adapter, $adapter->key());

        config(['advanced-reports.security.enforce_permissions' => true]);
        $this->grantAllPermissions = false;
        $this->grantedAbilities = ['Reports.Tenants.ViewAll', 'Reports.Reports.Export'];
    }

    private function report(?int $tenant): Report
    {
        $key = "dynamic:{$this->ds->id}";

        return Report::withoutGlobalScopes()->create(['name' => 'Orders', 'code' => 'orders_'.($tenant ?? 'all'), 'data_source' => $key,
            'is_active' => true, 'is_public' => true, 'created_by' => 7, 'tenant_id' => $tenant,
            'definition' => ['name' => 'Orders', 'data_source' => $key, 'columns' => [['field' => 'order_number', 'label' => 'Order']]]]);
    }

    private function csvOf(ReportExport $export): string
    {
        return (string) Storage::disk($export->disk)->get($export->file_path);
    }

    public function test_view_all_owners_schedule_for_tenant_x_exports_only_x_rows(): void
    {
        $report = $this->report(1);
        $schedule = new ReportSchedule;
        $schedule->forceFill(['report_id' => $report->id, 'user_id' => 7, 'tenant_id' => 1, 'name' => 'Daily',
            'cron_expression' => '0 7 * * *', 'format' => 'csv', 'recipients' => ['boss@example.com'], 'is_active' => true])->save();

        $seen = [];
        Event::listen(ReportExportStarted::class, function () use (&$seen) {
            $seen[] = app(TenantResolver::class)->current();
        });

        (new RunReportScheduleJob($schedule->id))->handle(app());

        $this->assertSame(['1'], $seen, 'code reading TenantResolver::current() during the run sees the schedule tenant');
        $schedule = ReportSchedule::withoutGlobalScopes()->find($schedule->id);
        $this->assertSame('completed', $schedule->last_status, (string) $schedule->last_error_id);
        $csv = $this->csvOf(ReportExport::withoutGlobalScopes()->findOrFail($schedule->last_export_id));
        $this->assertStringContainsString('X-1', $csv);
        $this->assertStringContainsString('X-2', $csv);
        $this->assertStringNotContainsString('Y-1', $csv);

        // The run's binding and runAs() are gone afterwards (long-running workers).
        $this->assertFalse(app()->bound('advanced-reports.tenant'));
        $this->assertNull(app(TenantResolver::class)->current());
    }

    public function test_schedule_without_tenant_falls_back_to_the_owners_tenant_via_the_resolver(): void
    {
        config(['elgibor.tenancy.user_attribute' => 'tenant_id']);
        DB::table('users')->where('id', 7)->update(['tenant_id' => 2]);
        $report = $this->report(2); // a schedule row stored without its tenant
        $schedule = new ReportSchedule;
        $schedule->forceFill(['report_id' => $report->id, 'user_id' => 7, 'tenant_id' => null, 'name' => 'Daily',
            'cron_expression' => '0 7 * * *', 'format' => 'csv', 'recipients' => ['boss@example.com'], 'is_active' => true])->save();

        (new RunReportScheduleJob($schedule->id))->handle(app());

        $schedule = ReportSchedule::withoutGlobalScopes()->find($schedule->id);
        $csv = $this->csvOf(ReportExport::withoutGlobalScopes()->findOrFail($schedule->last_export_id));
        $this->assertStringContainsString('Y-1', $csv);
        $this->assertStringNotContainsString('X-1', $csv);
    }

    public function test_queued_export_in_a_worker_runs_in_the_exports_tenant(): void
    {
        $report = $this->report(2);
        $export = ReportExport::withoutGlobalScopes()->create(['report_id' => $report->id, 'user_id' => 7, 'format' => 'csv',
            'status' => ReportExport::STATUS_PENDING, 'tenant_id' => 2]);

        (new ExportReportJob($export, [], []))->handle(app()); // console, no user, no binding

        $csv = $this->csvOf($export->fresh());
        $this->assertStringContainsString('Y-1', $csv);
        $this->assertStringNotContainsString('X-1', $csv);
    }

    public function test_binding_wins_over_run_as_and_explicit_tenants_scope_view_all_users(): void
    {
        $this->report(1);
        $this->report(2);
        $this->actingAs((new User)->forceFill(['id' => 7]));
        $scope = app(TenantScope::class);

        $this->assertNull($scope->resolveTenantId());
        $this->assertSame(2, Report::count(), 'ViewAll without an explicit tenant sees every tenant');

        app(TenantResolver::class)->runAs('2', function () use ($scope) {
            $this->assertSame('2', $scope->resolveTenantId());
            $this->assertSame(['orders_2'], Report::pluck('code')->all(), 'runAs scopes even a ViewAll user');

            app()->instance('advanced-reports.tenant', 1);
            $this->assertSame('1', $scope->resolveTenantId());
            $this->assertSame(['orders_1'], Report::pluck('code')->all());
            app()->forgetInstance('advanced-reports.tenant');
        });
    }

    public function test_x_tenant_header_on_package_routes_is_authorized_through_the_gate(): void
    {
        $this->report(1);
        $this->report(2);
        config(['advanced-reports.security.enforce_permissions' => false]);
        $user = (new User)->forceFill(['id' => 7, 'tenant_id' => 1]);
        $this->actingAs($user);

        $codes = fn ($res) => array_column($res->assertOk()->json('data'), 'code');
        $this->assertSame(['orders_1'], $codes($this->getJson('/api/advanced-reports/reports')));
        $this->getJson('/api/advanced-reports/reports', ['X-Tenant' => '2'])->assertForbidden();

        Gate::define('elgibor.tenant-access', fn ($u, string $tenantId) => in_array($tenantId, ['1', '2'], true));
        $this->assertSame(['orders_2'], $codes($this->getJson('/api/advanced-reports/reports', ['X-Tenant' => '2'])));
    }

    public function test_connected_source_tenant_comes_from_the_resolver_not_the_body(): void
    {
        $this->grantAllPermissions = true;
        $other = DataSource::create(['name' => 'Other', 'table_name' => 'tenant_orders', 'columns' => ['order_number']]);
        $this->actingAs((new User)->forceFill(['id' => 7, 'tenant_id' => 3]));

        $this->postJson('/api/advanced-reports/sources/connect', ['data_source_id' => $other->id, 'tenant_id' => 9])->assertCreated();

        $this->assertSame('3', DB::table('advanced_report_connected_sources')->where('data_source_id', $other->id)->value('tenant_id'));
    }
}
