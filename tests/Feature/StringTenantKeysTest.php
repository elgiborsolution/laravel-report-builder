<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Tests\Feature;

use ElgiborSolution\AdvancedReports\Bridge\DynamicDataSourceAdapter;
use ElgiborSolution\AdvancedReports\Export\Jobs\ExportReportJob;
use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Models\ReportExport;
use ElgiborSolution\AdvancedReports\Models\ReportSchedule;
use ElgiborSolution\AdvancedReports\Schedules\RunReportScheduleJob;
use ElgiborSolution\AdvancedReports\Tests\TestCase;
use ESolution\DataSources\Models\DataSource;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** 3.1: tenant keys are strings end to end (UUIDs, string ids); numeric tenants keep working. */
class StringTenantKeysTest extends TestCase
{
    private const A = '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d';

    private const B = '1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed';

    private const MIGRATION = __DIR__.'/../../database/migrations/2026_12_27_000001_change_tenant_id_to_string_on_advanced_report_tables.php';

    private DataSource $ds;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        Notification::fake();

        if (! Schema::hasTable('users')) {
            Schema::create('users', fn ($t) => $t->id());
        }
        DB::table('users')->insertOrIgnore(['id' => 7]); // owner without a tenant, holds ViewAll

        Schema::create('uuid_orders', function ($t) {
            $t->id();
            $t->string('order_number');
            $t->string('tenant_id', 64);
        });
        DB::table('uuid_orders')->insert([
            ['order_number' => 'A-1', 'tenant_id' => self::A], ['order_number' => 'B-1', 'tenant_id' => self::B],
        ]);
        Schema::create('data_sources', function ($t) {
            $t->id(); $t->string('name'); $t->string('table_name')->nullable(); $t->boolean('use_custom_query')->default(false);
            $t->json('columns')->nullable(); $t->text('custom_query')->nullable(); $t->json('custom_parameters')->nullable(); $t->timestamps();
        });
        Schema::create('data_source_parameters', function ($t) {
            $t->id(); $t->foreignId('data_source_id'); $t->string('param_name'); $t->timestamps();
        });
        $this->ds = DataSource::create(['name' => 'Orders', 'use_custom_query' => true, 'columns' => ['order_number'],
            'custom_query' => 'select order_number from uuid_orders where tenant_id = :tenant_id order by order_number']);
        $adapter = new DynamicDataSourceAdapter($this->ds);
        AdvancedReports::registerSource($adapter, $adapter->key());

        config(['advanced-reports.security.enforce_permissions' => true]);
        $this->grantAllPermissions = false;
        $this->grantedAbilities = ['Reports.Tenants.ViewAll', 'Reports.Reports.Export'];
    }

    protected function tearDown(): void
    {
        // Real MySQL/PostgreSQL databases persist between tests (only package migrations are rolled back).
        foreach (['uuid_orders', 'data_source_parameters', 'data_sources'] as $table) {
            Schema::dropIfExists($table);
        }
        // The rollback converts tenant_id back to bigint: UUID rows must be gone first.
        foreach (['advanced_report_connected_sources', 'advanced_report_schedules', 'advanced_report_snapshots',
            'advanced_report_exports', 'advanced_report_runs', 'advanced_reports'] as $table) {
            DB::table($table)->delete();
        }
        parent::tearDown();
    }

    private function report(string|int|null $tenant, string $code): Report
    {
        $key = "dynamic:{$this->ds->id}";

        return Report::withoutGlobalScopes()->create(['name' => $code, 'code' => $code, 'data_source' => $key,
            'is_active' => true, 'is_public' => true, 'created_by' => 7, 'tenant_id' => $tenant,
            'definition' => ['name' => $code, 'data_source' => $key, 'columns' => [['field' => 'order_number', 'label' => 'Order']]]]);
    }

    private function csvOf(ReportExport $export): string
    {
        return (string) Storage::disk($export->disk)->get($export->file_path);
    }

    public function test_uuid_tenants_only_see_their_own_reports_schedules_and_exports(): void
    {
        $a = $this->report(self::A, 'rep_a');
        $b = $this->report(self::B, 'rep_b');

        // HTTP: the user's tenant attribute scopes the list.
        config(['advanced-reports.security.enforce_permissions' => false]);
        $this->actingAs((new User)->forceFill(['id' => 7, 'tenant_id' => self::A]));
        $this->assertSame(['rep_a'], array_column($this->getJson('/api/advanced-reports/reports')->assertOk()->json('data'), 'code'));
        $this->getJson("/api/advanced-reports/reports/{$b->uuid}")->assertNotFound();
        app('auth')->forgetGuards();
        config(['advanced-reports.security.enforce_permissions' => true]);

        // Scheduled run for tenant A by a ViewAll owner: only A's rows.
        $schedule = new ReportSchedule;
        $schedule->forceFill(['report_id' => $a->id, 'user_id' => 7, 'tenant_id' => self::A, 'name' => 'Daily',
            'cron_expression' => '0 7 * * *', 'format' => 'csv', 'recipients' => ['boss@example.com'], 'is_active' => true])->save();
        (new RunReportScheduleJob($schedule->id))->handle(app());
        $schedule = ReportSchedule::withoutGlobalScopes()->find($schedule->id);
        $this->assertSame('completed', $schedule->last_status, (string) $schedule->last_error_id);
        $export = ReportExport::withoutGlobalScopes()->findOrFail($schedule->last_export_id);
        $this->assertSame(self::A, $export->tenant_id);
        $this->assertStringContainsString('A-1', $this->csvOf($export));
        $this->assertStringNotContainsString('B-1', $this->csvOf($export));

        // Queued export in a worker (no user, no binding) for tenant B: only B's rows.
        $exportB = ReportExport::withoutGlobalScopes()->create(['report_id' => $b->id, 'user_id' => 7, 'format' => 'csv',
            'status' => ReportExport::STATUS_PENDING, 'tenant_id' => self::B]);
        (new ExportReportJob($exportB, [], []))->handle(app());
        $this->assertStringContainsString('B-1', $this->csvOf($exportB->fresh()));
        $this->assertStringNotContainsString('A-1', $this->csvOf($exportB->fresh()));
    }

    public function test_numeric_tenants_keep_working(): void
    {
        DB::table('uuid_orders')->insert(['order_number' => 'N-5', 'tenant_id' => '5']);
        $this->report(5, 'rep_5'); // int written, stored as "5"
        $this->report(6, 'rep_6');
        $this->actingAs((new User)->forceFill(['id' => 7]));

        app()->instance('advanced-reports.tenant', 5); // an int binding (2.x/3.0 apps) is bound as the string "5"
        try {
            $this->assertSame(['rep_5'], Report::pluck('code')->all());
            $this->assertSame('5', Report::query()->value('tenant_id'));
            $this->assertSame(1, Report::withoutGlobalScopes()->where('tenant_id', '5')->count());
            $rows = AdvancedReports::execute(Report::query()->firstOrFail())->rows->pluck('order_number')->all();
            $this->assertSame(['N-5'], $rows);
        } finally {
            app()->forgetInstance('advanced-reports.tenant');
        }
    }

    public function test_migration_converts_existing_integer_tenants_and_keeps_indexes(): void
    {
        $migration = require self::MIGRATION;
        $migration->down(); // back to the 3.0 bigint columns
        DB::table('advanced_reports')->insert(['uuid' => '00000000-0000-4000-8000-000000000001', 'name' => 'Old', 'code' => 'old',
            'data_source' => 'x', 'tenant_id' => 5, 'is_public' => false, 'is_active' => true]);
        DB::table('advanced_report_connected_sources')->insert(['source_key' => 'dynamic:1', 'data_source_id' => 1, 'tenant_id' => 12]);

        $migration->up();

        $this->assertSame('5', (string) DB::table('advanced_reports')->where('code', 'old')->value('tenant_id'));
        $this->assertSame(1, DB::table('advanced_reports')->where('tenant_id', '5')->count());
        $this->assertSame(1, DB::table('advanced_report_connected_sources')->where('tenant_id', '12')->count());
        DB::table('advanced_reports')->where('code', 'old')->update(['tenant_id' => self::A]); // now holds a UUID
        $this->assertSame(self::A, DB::table('advanced_reports')->where('code', 'old')->value('tenant_id'));

        foreach (['advanced_reports', 'advanced_report_runs', 'advanced_report_exports', 'advanced_report_snapshots',
            'advanced_report_schedules', 'advanced_report_connected_sources'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'));
            $this->assertContains(strtolower(Schema::getColumnType($table, 'tenant_id')), ['varchar', 'string', 'character varying', 'text'], $table);
            $indexed = collect(Schema::getIndexes($table))->contains(fn ($i) => in_array('tenant_id', $i['columns'], true));
            $this->assertTrue($indexed, "{$table}.tenant_id lost its index");
        }
    }
}
