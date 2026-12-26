<?php

declare(strict_types=1);

use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Sources\ReportSource;
use ElgiborSolution\AdvancedReports\Tests\TestCase;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(TestCase::class);

class ExportAmountReportSource extends ReportSource
{
    public function key(): string
    {
        return 'export_amounts';
    }

    public function label(): string
    {
        return 'Export amounts';
    }

    protected function defineFields(): array
    {
        return [
            $this->field('ref', 'Ref', type: 'string'),
            $this->field('amount', 'Amount', type: 'decimal'),
            $this->field('price', 'Price', type: 'decimal'),
            $this->field('rate', 'Rate', type: 'decimal'),
        ];
    }

    public function query(array $parameters = []): Builder
    {
        return DB::table('export_amounts');
    }
}

beforeEach(function () {
    // Text columns: the driver returns the exact string on every engine (SQLite stores decimals as REAL).
    Schema::dropIfExists('export_amounts');
    Schema::create('export_amounts', function ($table) {
        $table->id();
        $table->string('ref');
        $table->string('amount');
        $table->string('price');
        $table->string('rate');
    });
    DB::table('export_amounts')->insert([
        ['ref' => 'BIG', 'amount' => '12345678901234567.01', 'price' => '12345678901234567.01', 'rate' => '12345678901234567.01'],
        ['ref' => 'NORMAL', 'amount' => '1234.5', 'price' => '1234.5', 'rate' => '12.5'],
    ]);

    AdvancedReports::registerSource(ExportAmountReportSource::class);
    Report::query()->where('code', 'export_amounts')->delete();
    Report::create([
        'name' => 'Export amounts',
        'code' => 'export_amounts',
        'data_source' => 'export_amounts',
        'definition' => [
            'name' => 'Export amounts',
            'data_source' => 'export_amounts',
            'columns' => [
                ['field' => 'ref', 'label' => 'Ref'],
                ['field' => 'amount', 'label' => 'Amount', 'format' => 'decimal'],
                ['field' => 'price', 'label' => 'Price', 'format' => 'currency'],
                ['field' => 'rate', 'label' => 'Rate', 'format' => 'percentage'],
            ],
            'sorts' => [['field' => 'ref', 'direction' => 'asc']],
        ],
        'is_active' => true,
        'is_public' => true,
    ]);
});

function exportCsv(): string
{
    $response = AdvancedReports::render('export_amounts', 'csv');
    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

it('keeps decimals past 14 digits exact in CSV', function () {
    expect(exportCsv())
        ->toContain('BIG,12345678901234567.01,"$12,345,678,901,234,567.01","12,345,678,901,234,567.01%"')
        ->toContain('NORMAL,1234.5,"$1,234.50",12.5%');
});

it('keeps decimals past 14 digits exact in HTML', function () {
    $html = AdvancedReports::render('export_amounts', 'html');

    expect($html)
        ->toContain('12345678901234567.01')
        ->toContain('$12,345,678,901,234,567.01')
        ->toContain('12,345,678,901,234,567.01%')
        ->toContain('1234.5')
        ->toContain('$1,234.50')
        ->toContain('12.5%')
        ->not->toContain('E+16')
        ->not->toContain('568');
});

it('keeps JSON decimal values as numbers', function () {
    $rows = collect(AdvancedReports::render('export_amounts', 'json')['rows'])->keyBy('ref');

    expect($rows['NORMAL']['amount'])->toBe(1234.5)
        ->and($rows['BIG']['amount'])->toBeFloat()
        ->and($rows['BIG']['price'])->toBe('$12,345,678,901,234,567.01');
});

it('writes decimals past float precision as XLSX text and keeps normal decimals numeric', function () {
    $this->app->register(\Maatwebsite\Excel\ExcelServiceProvider::class);
    $response = AdvancedReports::render('export_amounts', 'xlsx');
    $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

    // Row 1 = headings; rows sorted by ref: BIG, NORMAL. Column B = amount (decimal).
    expect($sheet->getCell('A2')->getValue())->toBe('BIG')
        ->and($sheet->getCell('B2')->getDataType())->toBe(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING)
        ->and($sheet->getCell('B2')->getValue())->toBe('12345678901234567.01')
        ->and($sheet->getCell('B3')->getDataType())->toBe(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC)
        ->and($sheet->getCell('B3')->getValue())->toEqual(1234.5);
});
