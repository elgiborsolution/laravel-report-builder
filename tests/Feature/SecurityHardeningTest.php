<?php

declare(strict_types=1);

use ElgiborSolution\AdvancedReports\Exceptions\AdvancedReportException;
use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Security\ReportPolicy;
use ElgiborSolution\AdvancedReports\Security\TenantScope;
use ElgiborSolution\AdvancedReports\Support\SafeExpressionEvaluator;
use ElgiborSolution\AdvancedReports\Tests\Fixtures\SalesOrderReportSource;
use ElgiborSolution\AdvancedReports\Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    AdvancedReports::registerSource(SalesOrderReportSource::class);
    config()->set('advanced-reports.security.enforce_permissions', true);
    $this->grantAllPermissions = false;
    $this->grantedAbilities = ['Reports.Tenants.ViewAll']; // test users have no tenant
});

function securedReport(array $attributes = []): Report
{
    return Report::create(array_merge([
        'name' => 'Private Sales',
        'code' => 'private_sales_'.uniqid(),
        'data_source' => 'sales_orders',
        'definition' => [
            'name' => 'Private Sales',
            'data_source' => 'sales_orders',
            'columns' => [['field' => 'order_number', 'label' => 'Order'], ['field' => 'total_amount', 'label' => 'Amount']],
        ],
        'is_active' => true,
        'is_public' => false,
        'created_by' => 99,
    ], $attributes));
}

/* #2 preview / bridge authorization */

it('rejects unauthenticated API calls', function () {
    $this->postJson('/api/advanced-reports/reports/'.securedReport()->uuid.'/preview')->assertUnauthorized();
});

it('denies preview of a private report the user may not run', function () {
    $this->actingAsUser(1);

    $this->postJson('/api/advanced-reports/reports/'.securedReport()->uuid.'/preview')->assertForbidden();
});

it('allows the owner to preview their own report', function () {
    $this->actingAsUser(99);

    $this->postJson('/api/advanced-reports/reports/'.securedReport()->uuid.'/preview')
        ->assertOk()
        ->assertJsonPath('row_count', 3);
});

it('requires a permission for inline preview', function () {
    $this->actingAsUser(1);
    $payload = ['definition' => ['name' => 'x', 'data_source' => 'sales_orders', 'columns' => [['field' => 'order_number']]]];

    $this->postJson('/api/advanced-reports/reports/preview-inline', $payload)->assertForbidden();

    $this->grantedAbilities[] = 'Reports.Reports.Create';
    $this->postJson('/api/advanced-reports/reports/preview-inline', $payload)->assertOk();
});

it('never returns hidden or undeclared fields in previews', function () {
    $this->actingAsUser(99);

    $row = $this->postJson('/api/advanced-reports/reports/'.securedReport()->uuid.'/preview')->json('rows.0');

    expect(array_keys($row))->toBe(['order_number', 'total_amount']);
});

it('requires a permission to connect a data source', function () {
    $this->actingAsUser(1);

    $this->postJson('/api/advanced-reports/sources/connect', ['data_source_id' => 1])->assertForbidden();
});

it('requires a permission to list source schemas', function () {
    $this->actingAsUser(1);

    $this->getJson('/api/advanced-reports/sources/sales_orders/schema')->assertForbidden();

    $this->grantedAbilities[] = 'Reports.Sources.View';
    $this->getJson('/api/advanced-reports/sources/sales_orders/schema')->assertOk();
});

/* #5 policy */

it('lets creators export their own report and anyone export public reports', function () {
    $policy = new ReportPolicy();
    $owner = $this->actingAsUser(99);
    $other = $this->actingAsUser(1);

    expect($policy->export($owner, securedReport()))->toBeTrue()
        ->and($policy->export($other, securedReport()))->toBeFalse()
        ->and($policy->export($other, securedReport(['is_public' => true])))->toBeTrue();
});

it('lets a global Module.Resource.Action permission act on any report', function () {
    $policy = new ReportPolicy();
    $user = $this->actingAsUser(1);
    $report = securedReport();

    expect($policy->edit($user, $report))->toBeFalse();

    $this->grantedAbilities[] = 'Reports.Reports.Edit';
    expect($policy->edit($user, $report))->toBeTrue()
        ->and($policy->delete($user, $report))->toBeFalse();
});

/* #3 HTML / PDF escaping */

it('escapes and allow-lists conditional formatting styles in HTML output', function () {
    $report = securedReport(['is_public' => true, 'definition' => [
        'name' => 'Styled',
        'data_source' => 'sales_orders',
        'columns' => [['field' => 'total_amount', 'label' => 'Amount']],
        'conditional_formatting' => [[
            'field' => 'total_amount', 'operator' => '>', 'value' => 0,
            'style' => [
                'color' => 'red',
                'background_color' => 'url(http://169.254.169.254/latest)',
                'font_weight' => 'bold"><script>alert(1)</script>',
                'behavior' => 'expression(alert(1))',
                'border' => '1px solid #000',
            ],
        ]],
    ]]);

    $html = AdvancedReports::render($report, 'html');

    expect($html)->toContain('style="color: red; border: 1px solid #000"')
        ->not->toContain('url(')
        ->not->toContain('<script>')
        ->not->toContain('expression(');
});

it('drops javascript: drilldown URLs', function () {
    $report = securedReport(['is_public' => true, 'definition' => [
        'name' => 'Drill',
        'data_source' => 'sales_orders',
        'columns' => [['field' => 'order_number', 'label' => 'Order']],
        'drilldowns' => [['trigger' => 'order_number', 'type' => 'url', 'target' => 'javascript:alert(1)']],
    ]]);

    expect(AdvancedReports::render($report, 'html'))->not->toContain('javascript:');
});

/* #4 formula sandbox */

it('rejects constant() and matches in formulas', function () {
    $eval = new SafeExpressionEvaluator();

    expect(fn () => $eval->evaluate('constant("PHP_VERSION")', []))->toThrow(RuntimeException::class)
        ->and($eval->validate('constant("PHP_VERSION")', []))->not->toBeEmpty()
        ->and(fn () => $eval->evaluate('name matches "/(a+)+$/"', ['name' => 'aaaa']))->toThrow(RuntimeException::class)
        ->and($eval->validate('name matches "/a/"', ['name']))->not->toBeEmpty()
        ->and($eval->evaluate('round(a * 1.5)', ['a' => 3]))->toEqual(5);
});

/* #6 tenant scope */

it('removes only the tenant where clause and its binding', function () {
    config()->set('advanced-reports.security.enforce_tenant_scope', true);
    app()->instance('advanced-reports.tenant', 7);

    $builder = Report::withoutGlobalScopes()->where('code', 'a');
    (new TenantScope(app()))->apply($builder, new Report());
    $builder->where('name', 'b');
    expect($builder->getBindings())->toBe(['a', '7', 'b']);

    (new TenantScope(app()))->remove($builder, new Report());

    expect($builder->getBindings())->toBe(['a', 'b'])
        ->and($builder->toSql())->not->toContain('tenant_id');
});

/* #7 grouping row cap */

it('fails clearly when grouping exceeds the configured row cap', function () {
    config()->set('advanced-reports.performance.max_group_rows', 2);
    $report = securedReport(['is_public' => true, 'definition' => [
        'name' => 'Grouped',
        'data_source' => 'sales_orders',
        'columns' => [['field' => 'customer_name', 'label' => 'Customer']],
        'groups' => [['field' => 'customer_name']],
    ]]);

    expect(fn () => AdvancedReports::run($report))->toThrow(AdvancedReportException::class, 'more than 2 rows');
});

it('returns formula date helpers as scalars and rejects member access', function () {
    $eval = new SafeExpressionEvaluator();

    expect($eval->evaluate('now()', []))->toBeString()
        ->and($eval->evaluate('date("2026-01-02")', []))->toStartWith('2026-01-02T')
        ->and($eval->evaluate('total * 1.5', ['total' => 2]))->toEqual(3)
        ->and(fn () => $eval->evaluate('now().addDays(1)', []))->toThrow(RuntimeException::class)
        ->and(fn () => $eval->evaluate('d.timestamp', ['d' => new DateTime()]))->toThrow(RuntimeException::class)
        ->and(fn () => $eval->evaluate('d?.format("Y")', ['d' => new DateTime()]))->toThrow(RuntimeException::class)
        ->and($eval->validate('now().addDays(1)', []))->not->toBeEmpty()
        ->and($eval->evaluate('d', ['d' => new DateTime('2026-03-04')]))->toStartWith('2026-03-04T');
});

it('hides database error text from preview responses unless debugging', function () {
    $this->grantedAbilities[] = 'Reports.Reports.Create';
    $this->actingAsUser(1);
    AdvancedReports::registerSource(new class extends SalesOrderReportSource
    {
        public function key(): string { return 'broken'; }

        public function query(array $parameters = []): \Illuminate\Contracts\Database\Query\Builder
        {
            return \DB::table('no_such_table');
        }
    });
    $payload = ['definition' => ['name' => 'x', 'data_source' => 'broken', 'columns' => [['field' => 'order_number']]]];
    \Illuminate\Support\Facades\Log::spy();

    config()->set('app.debug', false);
    $response = $this->postJson('/api/advanced-reports/reports/preview-inline', $payload)->assertStatus(422);
    expect($response->json('message'))->toBe('Preview failed.')
        ->and($response->json('error_id'))->toBeString()
        ->and($response->getContent())->not->toContain('no_such_table')->not->toContain('SQLSTATE');
    \Illuminate\Support\Facades\Log::shouldHaveReceived('error')
        ->withArgs(fn ($msg, $ctx) => $ctx['error_id'] === $response->json('error_id'));

    config()->set('app.debug', true);
    expect($this->postJson('/api/advanced-reports/reports/preview-inline', $payload)->json('detail'))->toContain('no_such_table');
});

/* review follow-ups */

it('rejects range, power and over-long formulas', function () {
    $eval = new SafeExpressionEvaluator();

    expect(fn () => $eval->evaluate('x in 1..30000000', ['x' => 1]))->toThrow(RuntimeException::class)
        ->and(fn () => $eval->evaluate('x ** 999999', ['x' => 9]))->toThrow(RuntimeException::class)
        ->and(fn () => $eval->evaluate(str_repeat('1 + ', 200).'1', []))->toThrow(RuntimeException::class)
        ->and($eval->validate('x in 1..3', ['x']))->not->toBeEmpty();
});

it('never exposes hidden fields through formulas, groups or aggregates', function () {
    $hiddenFormula = securedReport(['is_public' => true, 'definition' => [
        'name' => 'Leak',
        'data_source' => 'sales_orders',
        'columns' => [['field' => 'order_number', 'label' => 'Order']],
        'formulas' => [['name' => 'leak', 'expression' => 'internal_cost']],
    ]]);
    expect(fn () => AdvancedReports::run($hiddenFormula))->toThrow(\ElgiborSolution\AdvancedReports\Exceptions\DefinitionInvalidException::class);

    \DB::table('sales_orders')->update(['internal_cost' => 777]);
    $result = AdvancedReports::run(securedReport(['is_public' => true]));
    expect($result->rows->first())->not->toHaveKey('internal_cost')
        ->and($result->rows->first())->not->toHaveKey('id');

    $grouped = securedReport(['is_public' => true, 'definition' => [
        'name' => 'G', 'data_source' => 'sales_orders',
        'columns' => [['field' => 'order_number']],
        'groups' => [['field' => 'internal_cost']],
    ]]);
    expect(fn () => AdvancedReports::run($grouped))->toThrow(\ElgiborSolution\AdvancedReports\Exceptions\DefinitionInvalidException::class);
});

it('rejects backslash and protocol-relative drilldown URLs', function () {
    foreach (['/\\evil.com', '//evil.com', 'javascript:alert(1)', 'https:/\\evil.com', " /x", 'http:///x'] as $bad) {
        expect(\ElgiborSolution\AdvancedReports\Support\SafeUrl::isSafe($bad))->toBeFalse($bad);
    }
    $report = securedReport(['is_public' => true, 'definition' => [
        'name' => 'Drill', 'data_source' => 'sales_orders',
        'columns' => [['field' => 'order_number', 'label' => 'Order']],
        'drilldowns' => [['trigger' => 'order_number', 'type' => 'url', 'target' => '/\\evil.com/{x}']],
    ]]);
    expect(AdvancedReports::render($report, 'html'))->not->toContain('href=');

    expect(\ElgiborSolution\AdvancedReports\Support\SafeUrl::isSafe('/reports/1?a=b'))->toBeTrue()
        ->and(\ElgiborSolution\AdvancedReports\Support\SafeUrl::isSafe('https://example.com/x'))->toBeTrue();
});

it('scopes public reports to the user tenant by default', function () {
    $report = securedReport(['is_public' => true, 'tenant_id' => 1]);

    $user = $this->actingAsUser(1);
    $user->forceFill(['tenant_id' => 2]);
    $this->postJson("/api/advanced-reports/reports/{$report->uuid}/preview")->assertNotFound();

    $user->forceFill(['tenant_id' => 1]);
    $this->postJson("/api/advanced-reports/reports/{$report->uuid}/preview")->assertOk();
});

it('runs API and web routes through the data source middleware', function () {
    \Illuminate\Support\Facades\Schema::create('data_sources', function ($t) {
        $t->id(); $t->string('name'); $t->string('table_name'); $t->boolean('use_custom_query')->default(false);
        $t->json('columns')->nullable(); $t->json('middlewares')->nullable(); $t->timestamps();
    });
    \Illuminate\Support\Facades\Schema::create('data_source_parameters', function ($t) {
        $t->id(); $t->foreignId('data_source_id'); $t->string('param_name'); $t->timestamps();
    });
    $ds = \ESolution\DataSources\Models\DataSource::create([
        'name' => 'Orders', 'table_name' => 'sales_orders', 'columns' => ['order_number'], 'middlewares' => ['blockit'],
    ]);
    app('router')->aliasMiddleware('blockit', fn ($request, $next) => response('blocked by data source', 403));
    $adapter = new \ElgiborSolution\AdvancedReports\Bridge\DynamicDataSourceAdapter($ds);
    AdvancedReports::registerSource($adapter, $adapter->key());

    config()->set('advanced-reports.routes.web.enabled', true);
    require __DIR__.'/../../routes/web.php';
    app('router')->getRoutes()->refreshNameLookups();

    $report = securedReport(['data_source' => $adapter->key(), 'definition' => [
        'name' => 'D', 'data_source' => $adapter->key(), 'columns' => [['field' => 'order_number']],
    ]]);
    $this->actingAsUser(99);

    $this->postJson("/api/advanced-reports/reports/{$report->uuid}/preview")->assertForbidden()->assertSee('blocked by data source');
    $this->get("/advanced-reports/reports/{$report->uuid}/preview")->assertForbidden()->assertSee('blocked by data source');
});

it('fails closed for users without a tenant unless they may view all tenants', function () {
    $report = securedReport(['is_public' => true, 'tenant_id' => 1]);
    $this->actingAsUser(1);

    $this->grantedAbilities = [];
    $this->postJson("/api/advanced-reports/reports/{$report->uuid}/preview")->assertNotFound();
    expect(Report::count())->toBe(0);

    $this->grantedAbilities = ['Reports.Tenants.ViewAll'];
    $this->postJson("/api/advanced-reports/reports/{$report->uuid}/preview")->assertOk();
});
