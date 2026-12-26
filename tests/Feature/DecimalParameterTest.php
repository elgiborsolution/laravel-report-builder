<?php

declare(strict_types=1);

use ElgiborSolution\AdvancedReports\Engine\ParameterResolver;
use ElgiborSolution\AdvancedReports\Exceptions\DefinitionInvalidException;
use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Sources\ReportSource;
use ElgiborSolution\AdvancedReports\Tests\TestCase;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Also run on PostgreSQL and MySQL in CI (DB_CONNECTION=pgsql|mysql): SQLite hides type issues.
uses(TestCase::class);

class LedgerAmountReportSource extends ReportSource
{
    public function key(): string
    {
        return 'ledger_amounts';
    }

    public function label(): string
    {
        return 'Ledger amounts';
    }

    protected function defineFields(): array
    {
        return [
            $this->field('ref', 'Ref', type: 'string'),
            $this->field('amount', 'Amount', type: 'decimal'),
            $this->field('qty', 'Qty', type: 'integer'),
        ];
    }

    public function query(array $parameters = []): Builder
    {
        return DB::table('ledger_amounts');
    }
}

beforeEach(function () {
    Schema::dropIfExists('ledger_amounts');
    Schema::create('ledger_amounts', function ($table) {
        $table->id();
        $table->string('ref');
        $table->decimal('amount', 20, 2);
        $table->integer('qty')->default(0);
    });
    DB::table('ledger_amounts')->insert([
        ['ref' => 'A', 'amount' => '123456789012345.67', 'qty' => 5],
        ['ref' => 'B', 'amount' => '123456789012345.66', 'qty' => 6],
        ['ref' => 'C', 'amount' => '0.30', 'qty' => 7],
    ]);

    AdvancedReports::registerSource(LedgerAmountReportSource::class);
    Report::query()->where('code', 'ledger_by_amount')->delete();
    Report::create([
        'name' => 'Ledger by amount',
        'code' => 'ledger_by_amount',
        'data_source' => 'ledger_amounts',
        'definition' => [
            'name' => 'Ledger by amount',
            'data_source' => 'ledger_amounts',
            'parameters' => [['name' => 'amount', 'type' => 'decimal', 'required' => true]],
            'columns' => [['field' => 'ref', 'label' => 'Ref']],
            'filters' => [['field' => 'amount', 'operator' => '=', 'value' => '{{amount}}']],
            'sorts' => [['field' => 'ref', 'direction' => 'asc']],
        ],
        'is_active' => true,
        'is_public' => true,
    ]);
});

it('matches a large decimal parameter exactly against a decimal column', function (string $amount, array $refs) {
    $result = AdvancedReports::run('ledger_by_amount', ['amount' => $amount]);

    expect($result->rows->pluck('ref')->all())->toBe($refs);
})->with([
    'large, last cent .67' => ['123456789012345.67', ['A']],
    'large, last cent .66' => ['123456789012345.66', ['B']],
    'small' => ['0.3', ['C']],
    'negative never matches' => ['-0.30', []],
]);

it('compares a decimal parameter with an integer column by value', function (string $operator, string $qty, array $refs) {
    Report::query()->where('code', 'ledger_by_qty')->delete();
    Report::create([
        'name' => 'Ledger by qty',
        'code' => 'ledger_by_qty',
        'data_source' => 'ledger_amounts',
        'definition' => [
            'name' => 'Ledger by qty',
            'data_source' => 'ledger_amounts',
            'parameters' => [['name' => 'qty', 'type' => 'decimal', 'required' => true]],
            'columns' => [['field' => 'ref', 'label' => 'Ref']],
            'filters' => [['field' => 'qty', 'operator' => $operator, 'value' => '{{qty}}']],
            'sorts' => [['field' => 'ref', 'direction' => 'asc']],
        ],
        'is_active' => true,
        'is_public' => true,
    ]);

    expect(AdvancedReports::run('ledger_by_qty', ['qty' => $qty])->rows->pluck('ref')->all())->toBe($refs);
})->with([
    '= 5.0 matches 5' => ['=', '5.0', ['A']],
    '= 5.5 matches nothing' => ['=', '5.5', []],
    '> 5.5' => ['>', '5.5', ['B', 'C']],
]);

it('compares beyond double precision on MySQL and PostgreSQL', function () {
    // Both values are the same IEEE double; only an exact decimal comparison tells them apart.
    DB::table('ledger_amounts')->insert([
        ['ref' => 'D', 'amount' => '12345678901234567.01'],
        ['ref' => 'E', 'amount' => '12345678901234567.02'],
    ]);

    $result = AdvancedReports::run('ledger_by_amount', ['amount' => '12345678901234567.01']);

    expect($result->rows->pluck('ref')->all())->toBe(['D']);
})->skip(fn () => DB::getDriverName() === 'sqlite', 'SQLite stores decimal columns as REAL');

it('keeps decimal parameters as exact plain strings', function () {
    $resolved = app(ParameterResolver::class)->resolve(
        [['name' => 'a', 'type' => 'decimal'], ['name' => 'b', 'type' => 'decimal'], ['name' => 'c', 'type' => 'decimal']],
        ['a' => ' 123456789012345.67 ', 'b' => 42, 'c' => '-0.10'],
    );

    expect($resolved)->toBe(['a' => '123456789012345.67', 'b' => '42', 'c' => '-0.10']);
});

it('rejects decimal parameters that are not plain numbers', function (mixed $value) {
    app(ParameterResolver::class)->resolve([['name' => 'amount', 'type' => 'decimal']], ['amount' => $value]);
})->throws(DefinitionInvalidException::class)->with([
    'exponent' => '1e5',
    'NaN' => 'NAN',
    'INF' => 'INF',
    'float INF' => INF,
    'thousands separator' => '1,000.00',
    'comma decimal' => '0,30',
    'underscore' => '1_000',
    'hex' => '0x1A',
    'empty' => '',
    'trailing dot' => '1.',
    'array' => [['1']],
]);
