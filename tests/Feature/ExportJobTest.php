<?php

declare(strict_types=1);

use ElgiborSolution\AdvancedReports\Export\Jobs\ExportReportJob;
use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Models\ReportExport;
use ElgiborSolution\AdvancedReports\Tests\Fixtures\SalesOrderReportSource;
use ElgiborSolution\AdvancedReports\Tests\TestCase;
use Illuminate\Support\Facades\Queue;

uses(TestCase::class);

beforeEach(function () {
    AdvancedReports::registerSource(SalesOrderReportSource::class);

    $this->report = Report::create([
        'name' => 'Exportable',
        'code' => 'exportable',
        'data_source' => 'sales_orders',
        'definition' => [
            'name' => 'Exportable',
            'data_source' => 'sales_orders',
            'columns' => [
                ['field' => 'order_number', 'label' => 'Order'],
                ['field' => 'total_amount', 'label' => 'Amount'],
            ],
        ],
        'is_active' => true,
        'is_public' => true,
    ]);
});

it('queues an export and creates a pending ReportExport row', function () {
    Queue::fake();

    $export = AdvancedReports::queueExport('exportable', 'csv', []);

    expect($export)->toBeInstanceOf(ReportExport::class)
        ->and($export->status)->toBe(ReportExport::STATUS_PENDING)
        ->and($export->format)->toBe('csv');

    Queue::assertPushed(ExportReportJob::class);
});

it('synchronous export returns a streamed CSV response', function () {
    $response = AdvancedReports::export('exportable', 'csv');

    expect($response)->toBeInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class)
        ->and($response->headers->get('Content-Type'))->toStartWith('text/csv');
});

it('records an export row in the database when queued', function () {
    Queue::fake();

    $countBefore = ReportExport::count();

    AdvancedReports::queueExport('exportable', 'pdf');

    expect(ReportExport::count())->toBe($countBefore + 1);
});

it('returns a JSON response from the synchronous JSON export endpoint', function () {
    $this->actingAsUser();

    $this->postJson("/api/advanced-reports/reports/{$this->report->uuid}/export", ['format' => 'json', 'queued' => false])
        ->assertOk()
        ->assertJsonStructure(['metadata', 'columns', 'rows'])
        ->assertJsonPath('rows.0.order_number', 'SO-001');
});

it('falls back to the default filesystem disk at use time when no export disk is configured', function () {
    config()->set('advanced-reports.export.disk', null);
    config()->set('filesystems.default', 'local');
    \Illuminate\Support\Facades\Storage::fake('local');

    $export = AdvancedReports::queueExport('exportable', 'csv'); // sync queue in tests runs the job

    expect($export->fresh()->disk)->toBe('local')
        ->and($export->fresh()->status)->toBe(ReportExport::STATUS_COMPLETED);
});

it('does not hard-link role permissions to an external roles table', function () {
    $fks = collect(\Illuminate\Support\Facades\Schema::getForeignKeys('advanced_report_permissions'));

    expect($fks->pluck('foreign_table')->all())->not->toContain('roles')
        ->and(\Illuminate\Support\Facades\Schema::hasColumn('advanced_report_permissions', 'role_id'))->toBeTrue();
});
