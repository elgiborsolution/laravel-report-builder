<?php

declare(strict_types=1);

use ElgiborSolution\AdvancedReports\Exceptions\MissingDependencyException;
use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Renderers\ExcelRenderer;
use ElgiborSolution\AdvancedReports\Support\Formatter;
use ElgiborSolution\AdvancedReports\Tests\Fixtures\SalesOrderReportSource;
use ElgiborSolution\AdvancedReports\Tests\TestCase;
use Illuminate\Support\Facades\DB;

uses(TestCase::class);

// Every renderer must output exactly the report's columns, in order, never hidden source fields.
beforeEach(function () {
    $this->app->register(\Maatwebsite\Excel\ExcelServiceProvider::class);
    AdvancedReports::registerSource(SalesOrderReportSource::class);
    DB::table('sales_orders')->update(['internal_cost' => '777.77']); // hidden field: must never appear

    Report::query()->where('code', 'projection')->delete();
    Report::create([
        'name' => 'Projection',
        'code' => 'projection',
        'data_source' => 'sales_orders',
        'definition' => [
            'name' => 'Projection',
            'data_source' => 'sales_orders',
            // Not the source's field order, and a subset of its fields.
            'columns' => [['field' => 'customer_name', 'label' => 'Customer'], ['field' => 'order_number', 'label' => 'Order']],
            'sorts' => [['field' => 'order_number', 'direction' => 'asc']],
        ],
        'is_active' => true,
        'is_public' => true,
    ]);
});

function projectionRows(string $format): array
{
    $response = AdvancedReports::render('projection', $format);

    if ($format === 'xlsx') {
        return \PhpOffice\PhpSpreadsheet\IOFactory::load($response->getFile()->getPathname())->getActiveSheet()->toArray(null, false, false);
    }

    ob_start();
    $response->sendContent();
    $csv = ltrim((string) ob_get_clean(), "\xEF\xBB\xBF");

    return array_map('str_getcsv', array_filter(explode("\n", $csv)));
}

it('projects rows to the report columns', function (string $format) {
    $rows = projectionRows($format);

    expect($rows[0])->toBe(['Customer', 'Order'])
        ->and($rows[1])->toBe(['Acme', 'SO-001'])
        ->and(collect($rows)->every(fn ($row) => count($row) === 2))->toBeTrue()
        ->and(json_encode($rows))->not->toContain('777.77');
})->with(['csv', 'xlsx']);

it('keeps hidden fields out of HTML and JSON', function () {
    expect(AdvancedReports::render('projection', 'html'))->not->toContain('777.77')
        ->and(json_encode(AdvancedReports::render('projection', 'json')))->not->toContain('777.77');
});

it('throws a clear exception when maatwebsite/excel is not installed', function () {
    $renderer = new ExcelRenderer(app(Formatter::class), 'Missing\\Maatwebsite\\Excel');

    expect(fn () => $renderer->render(AdvancedReports::run('projection')))->toThrow(MissingDependencyException::class);
});

it('loads the XLSX renderer without maatwebsite/excel classes', function () {
    // Implementing Maatwebsite interfaces on the renderer itself is a fatal error when the package is absent.
    $interfaces = array_filter(class_implements(ExcelRenderer::class), fn ($i) => str_starts_with($i, 'Maatwebsite\\'));

    expect($interfaces)->toBe([]);
});

it('limits JSON rows to the selected columns in render, run, export job and toArray', function () {
    $this->actingAsUser();
    $report = Report::where('code', 'projection')->first();
    $keys = ['customer_name', 'order_number'];

    expect(array_keys(AdvancedReports::render('projection', 'json')['rows'][0]))->toBe($keys)
        ->and(array_keys(AdvancedReports::run('projection')->toArray()['rows'][0]))->toBe($keys);

    $run = $this->postJson("/api/advanced-reports/reports/{$report->uuid}/run", ['format' => 'json'])->assertOk();
    expect(array_keys($run->json('rows.0')))->toBe($keys);

    \Illuminate\Support\Facades\Storage::fake('local');
    config()->set('advanced-reports.export.disk', 'local');
    $export = AdvancedReports::queueExport('projection', 'json')->fresh(); // sync queue: the job runs (also used by schedules)
    $stored = json_decode(\Illuminate\Support\Facades\Storage::disk('local')->get($export->file_path), true);

    expect(array_keys($stored['rows'][0]))->toBe($keys);
});

it('keeps fields referenced by drilldowns in JSON rows, but never hidden ones', function () {
    Report::where('code', 'projection')->first()->update(['definition' => [
        'name' => 'Projection',
        'data_source' => 'sales_orders',
        'columns' => [['field' => 'customer_name', 'label' => 'Customer']],
        'sorts' => [['field' => 'order_number', 'direction' => 'asc']],
        'drilldowns' => [[
            'trigger' => 'customer_name',
            'type' => 'url',
            'target' => '/orders',
            'parameters' => ['number' => '{{row.order_number}}', 'date' => '{{order_date}}', 'cost' => '{{row.internal_cost}}'],
        ]],
    ]]);

    $row = AdvancedReports::render('projection', 'json')['rows'][0];

    expect(array_keys($row))->toBe(['customer_name', 'order_number', 'order_date'])
        ->and($row['order_number'])->toBe('SO-001')
        ->and(array_keys(AdvancedReports::run('projection')->toArray()['rows'][0]))->toBe(['customer_name', 'order_number', 'order_date'])
        ->and(projectionRows('csv')[1])->toBe(['Acme']); // tabular exports stay limited to the columns
});
