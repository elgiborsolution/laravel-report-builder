<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Tests\Feature;

use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Tests\Fixtures\SalesOrderReportSource;
use ElgiborSolution\AdvancedReports\Tests\TestCase;
use ESolution\DataSources\Models\DataSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Golden responses of every JSON endpoint, recorded from 2.2.2 (before the envelope existed).
 * With the envelope off the package must answer byte-identically (status + raw body).
 * Re-record only on purpose: RECORD_LEGACY=1 vendor/bin/pest --filter LegacyResponsesTest
 */
class LegacyResponsesTest extends TestCase
{
    public const FIXTURE = __DIR__.'/../Fixtures/legacy/responses.json';

    protected function setUp(): void
    {
        parent::setUp();

        $n = 0;
        Str::createUuidsUsing(function () use (&$n) {
            return Uuid::fromString(sprintf('00000000-0000-4000-8000-%012d', ++$n));
        });
        Carbon::setTestNow('2026-12-01 10:00:00');
        config(['app.debug' => false]);
        Storage::fake(config('filesystems.default'));

        if (! Schema::hasTable('users')) {
            Schema::create('users', fn ($table) => $table->id());
        }
        DB::table('users')->insert([['id' => 1], ['id' => 2]]);
        Schema::create('data_sources', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('table_name');
            $table->boolean('use_custom_query')->default(false);
            $table->json('columns')->nullable();
            $table->text('custom_query')->nullable();
            $table->timestamps();
        });
        Schema::create('data_source_parameters', function ($table) {
            $table->id();
            $table->foreignId('data_source_id');
            $table->string('param_name');
            $table->string('param_type')->default('string');
            $table->string('param_default_value')->nullable();
            $table->boolean('is_required')->default(true);
            $table->timestamps();
        });

        AdvancedReports::registerSource(SalesOrderReportSource::class);
    }

    protected function tearDown(): void
    {
        Str::createUuidsNormally();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_off_mode_answers_byte_identically_to_the_legacy_release(): void
    {
        $actual = $this->scenario();

        if (env('RECORD_LEGACY')) {
            // The fixture is the 2.x contract: never overwrite it in CI, and never let a recording run pass.
            $this->assertEmpty(env('CI'), 'RECORD_LEGACY must not be set in CI');
            @mkdir(dirname(self::FIXTURE), 0777, true);
            file_put_contents(self::FIXTURE, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            $this->markTestIncomplete('Recorded '.self::FIXTURE.'; review the diff, then rerun without RECORD_LEGACY.');
        }

        $expected = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($expected), array_keys($actual), 'same cases');
        foreach ($expected as $case => $response) {
            $this->assertSame($response, $actual[$case], "legacy response changed: {$case}");
        }
    }

    /**
     * Same scenario with ELGIBOR_RESPONSE_ENVELOPE on: every response is the legacy one converted by the
     * design's mechanical rule (old success body -> data, resource unwrapped, paginator -> data + meta,
     * `message` -> message, error -> message/errors).
     */
    public function test_on_mode_converts_every_legacy_response_by_the_mechanical_rule(): void
    {
        config(['elgibor.responses.envelope' => true]);
        $legacy = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);

        foreach ($this->scenario() as $case => $response) {
            $this->assertSame($legacy[$case]['status'], $response['status'], "status unchanged: {$case}");
            if ($legacy[$case]['status'] === 204) {
                $this->assertSame('', $response['body'], "no body: {$case}");

                continue;
            }
            $this->assertSame(self::envelopeOf($legacy[$case]), json_decode($response['body'], true), "envelope: {$case}");
        }
    }

    /** @param  array{status: int, body: string}  $legacy */
    private static function envelopeOf(array $legacy): array
    {
        $status = $legacy['status'];
        $old = json_decode($legacy['body'], true);
        $reason = Response::$statusTexts[$status];

        if ($status < 300) {
            return match (true) {
                // Resource::collection($paginator) or a raw paginator
                isset($old['meta']['current_page'], $old['links']) => ['status' => 200, 'message' => 'OK', 'data' => $old['data'], 'errors' => null,
                    'meta' => ['current_page' => $old['meta']['current_page'], 'per_page' => $old['meta']['per_page'], 'total' => $old['meta']['total'], 'last_page' => $old['meta']['last_page']]],
                is_array($old) && isset($old['current_page'], $old['total']) => ['status' => 200, 'message' => 'OK', 'data' => $old['data'], 'errors' => null,
                    'meta' => ['current_page' => $old['current_page'], 'per_page' => $old['per_page'], 'total' => $old['total'], 'last_page' => $old['last_page']]],
                is_array($old) && array_keys($old) === ['data'] => ['status' => $status, 'message' => $reason, 'data' => $old['data'], 'errors' => null],
                // A confirmation message stays the message; the other keys are the data.
                is_array($old) && isset($old['message']) => ['status' => $status, 'message' => $old['message'],
                    'data' => array_diff_key($old, ['message' => true]) ?: null, 'errors' => null],
                default => ['status' => $status, 'message' => $reason, 'data' => $old, 'errors' => null],
            };
        }

        $message = match (true) {
            $status === 401 => 'Unauthenticated.',
            $status === 404 && str_starts_with($old['message'], 'No query results') => 'Not found.', // never names the model
            $status >= 500 => 'Server error.',
            default => $old['message'] ?? $reason,
        };

        return ['status' => $status, 'message' => $message, 'data' => null, 'errors' => $old['errors'] ?? null];
    }

    public function test_on_mode_keeps_host_routes_unchanged(): void
    {
        config(['elgibor.responses.envelope' => true]);

        Route::middleware('api')->get('host/report-missing', fn () => throw new \ElgiborSolution\AdvancedReports\Exceptions\PermissionDeniedException('view', new Report(['code' => 'x'])));
        $this->getJson('/host/report-missing')->assertStatus(403)->assertExactJson(['message' => 'This action is unauthorized.']);
    }

    /**
     * Calls every JSON endpoint (success and error shapes) in a fixed order with fixed ids and clock.
     *
     * @return array<string, array{status: int, body: string}>
     */
    protected function scenario(): array
    {
        $out = [];
        $rec = function (string $case, TestResponse $r) use (&$out): TestResponse {
            $out[$case] = ['status' => $r->getStatusCode(), 'body' => (string) $r->getContent()];

            return $r;
        };
        $api = '/api/advanced-reports';
        $params = ['date_from' => '2026-01-01', 'date_to' => '2026-12-31'];
        $definition = ['name' => 'Sales', 'data_source' => 'sales_orders',
            'columns' => [['field' => 'order_number', 'label' => 'Order'], ['field' => 'total_amount', 'label' => 'Amount']],
            'sorts' => [['field' => 'order_number', 'direction' => 'asc']]];

        $rec('unauthenticated_401', $this->getJson("$api/reports"));
        $owner = $this->actingAsUser(1);

        // Sources
        $rec('sources_index_200', $this->getJson("$api/sources"));
        $rec('sources_schema_200', $this->getJson("$api/sources/sales_orders/schema"));
        $rec('sources_schema_404', $this->getJson("$api/sources/nope/schema"));
        $rec('sources_designer_schema_200', $this->getJson("$api/sources/sales_orders/designer-schema"));
        $rec('sources_designer_schema_404', $this->getJson("$api/sources/nope/designer-schema"));

        // Dynamic data source bridge
        $ds = DataSource::create(['name' => 'Orders', 'table_name' => 'sales_orders', 'use_custom_query' => false,
            'columns' => ['order_number', 'customer_name', 'total_amount']]);
        $rec('bridge_available_200', $this->getJson("$api/sources/available"));
        $rec('bridge_connect_422', $this->postJson("$api/sources/connect", []));
        $rec('bridge_connect_201', $this->postJson("$api/sources/connect", ['data_source_id' => $ds->id]));
        $rec('bridge_connect_409', $this->postJson("$api/sources/connect", ['data_source_id' => $ds->id]));
        $rec('bridge_dynamic_200', $this->getJson("$api/sources/dynamic"));
        $rec('bridge_disconnect_404', $this->deleteJson("$api/sources/dynamic:999/disconnect"));
        $rec('bridge_disconnect_200', $this->deleteJson("$api/sources/dynamic:{$ds->id}/disconnect"));

        // Reports CRUD
        $rec('reports_store_422', $this->postJson("$api/reports", []));
        $uuid = $rec('reports_store_201', $this->postJson("$api/reports", [
            'name' => 'Sales', 'code' => 'sales', 'data_source' => 'sales_orders', 'definition' => $definition,
        ]))->json('data.uuid');
        $rec('reports_index_200', $this->getJson("$api/reports"));
        $rec('reports_show_200', $this->getJson("$api/reports/$uuid"));
        $rec('reports_show_404', $this->getJson("$api/reports/00000000-0000-4000-8000-999999999999"));
        $rec('reports_update_200', $this->putJson("$api/reports/$uuid", ['name' => 'Sales 2']));
        $rec('reports_update_422', $this->putJson("$api/reports/$uuid", ['name' => '']));

        // Preview
        $rec('preview_200', $this->postJson("$api/reports/$uuid/preview", ['parameters' => $params]));
        $rec('preview_422_definition', $this->postJson("$api/reports/preview-inline", [
            'definition' => ['name' => 'Bad', 'data_source' => 'sales_orders', 'columns' => [['field' => 'nope', 'label' => 'Nope']]], 'parameters' => $params]));
        $rec('preview_inline_200', $this->postJson("$api/reports/preview-inline", ['definition' => $definition, 'parameters' => $params]));
        $rec('preview_inline_422', $this->postJson("$api/reports/preview-inline", []));

        // Run
        $rec('run_200_metadata', $this->postJson("$api/reports/$uuid/run", ['parameters' => $params]));
        $rec('run_200_json', $this->postJson("$api/reports/$uuid/run", ['parameters' => $params, 'format' => 'json']));
        $rec('run_422', $this->postJson("$api/reports/$uuid/run", ['format' => 'nope']));
        $rec('runs_index_200', $this->getJson("$api/reports/$uuid/runs"));
        $runUuid = DB::table('advanced_report_runs')->orderBy('id')->value('uuid');
        $rec('runs_show_200', $this->getJson("$api/runs/$runUuid"));
        $rec('runs_show_404', $this->getJson("$api/runs/00000000-0000-4000-8000-999999999999"));

        // Export
        $rec('export_200_json', $this->postJson("$api/reports/$uuid/export", ['format' => 'json', 'parameters' => $params, 'queued' => false]));
        $rec('export_422', $this->postJson("$api/reports/$uuid/export", ['format' => 'nope']));
        $exportUuid = $rec('export_202_queued', $this->postJson("$api/reports/$uuid/export", ['format' => 'csv', 'parameters' => $params, 'queued' => true]))
            ->json(config('elgibor.responses.envelope') ? 'data.export_uuid' : 'export_uuid');
        $rec('exports_show_200', $this->getJson("$api/exports/$exportUuid"));
        $rec('exports_show_404', $this->getJson("$api/exports/00000000-0000-4000-8000-999999999999"));
        DB::table('advanced_report_exports')->where('uuid', $exportUuid)->update(['status' => 'processing']);
        $rec('exports_download_409', $this->getJson("$api/exports/$exportUuid/download"));
        DB::table('advanced_report_exports')->where('uuid', $exportUuid)->update(['status' => 'completed', 'file_path' => 'missing.csv']);
        $rec('exports_download_404', $this->getJson("$api/exports/$exportUuid/download"));
        DB::table('advanced_report_exports')->where('uuid', $exportUuid)->update(['status' => 'failed', 'error_message' => 'SQLSTATE secret']);
        $rec('exports_show_200_failed', $this->getJson("$api/exports/$exportUuid"));

        // Schedules
        $rec('schedules_store_422', $this->postJson("$api/schedules", ['report' => $uuid]));
        $scheduleId = $rec('schedules_store_201', $this->postJson("$api/schedules", ['report' => $uuid, 'name' => 'Daily',
            'cron_expression' => '0 7 * * *', 'format' => 'csv', 'parameters' => $params, 'recipients' => ['boss@example.com']]))->json('data.uuid');
        $rec('schedules_store_404', $this->postJson("$api/schedules", ['report' => '00000000-0000-4000-8000-999999999999', 'name' => 'Daily',
            'cron_expression' => '0 7 * * *', 'format' => 'csv', 'recipients' => ['boss@example.com']]));
        $rec('schedules_index_200', $this->getJson("$api/schedules"));
        $rec('schedules_show_200', $this->getJson("$api/schedules/$scheduleId"));
        $rec('schedules_update_200', $this->putJson("$api/schedules/$scheduleId", ['name' => 'Nightly']));
        $rec('schedules_update_422', $this->putJson("$api/schedules/$scheduleId", ['cron_expression' => 'nope']));

        // Another user, without blanket permissions
        $this->grantAllPermissions = false;
        $this->grantedAbilities = ['Reports.Schedules.View', 'Reports.Tenants.ViewAll'];
        config(['advanced-reports.security.enforce_permissions' => true]);
        DB::table('advanced_reports')->where('uuid', $uuid)->update(['is_public' => false]);
        $this->actingAsUser(2);
        $rec('reports_show_403', $this->getJson("$api/reports/$uuid"));
        $rec('reports_store_403', $this->postJson("$api/reports", ['name' => 'x']));
        $rec('schedules_show_403', $this->getJson("$api/schedules/$scheduleId"));
        $rec('schedules_index_200_other', $this->getJson("$api/schedules"));

        // Back to the owner: failures inside the engine
        $this->grantAllPermissions = true;
        config(['advanced-reports.security.enforce_permissions' => false]);
        $this->actingAs($owner);
        Schema::rename('sales_orders', 'sales_orders_gone');
        $rec('preview_422_failed', $this->postJson("$api/reports/$uuid/preview", ['parameters' => $params]));
        $rec('run_500', $this->postJson("$api/reports/$uuid/run", ['parameters' => $params]));
        Schema::rename('sales_orders_gone', 'sales_orders');

        // Deletes last
        $rec('schedules_destroy_204', $this->deleteJson("$api/schedules/$scheduleId"));
        $rec('reports_destroy_204', $this->deleteJson("$api/reports/$uuid"));

        return $out;
    }
}
