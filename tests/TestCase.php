<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Tests;

use ElgiborSolution\AdvancedReports\AdvancedReportsServiceProvider;
use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;
use ElgiborSolution\AdvancedReports\Sources\ReportSource;
use ElgiborSolution\Support\SupportServiceProvider;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function getPackageProviders($app): array
    {
        return [SupportServiceProvider::class, AdvancedReportsServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['AdvancedReports' => AdvancedReports::class];
    }

    /**
     * Define environment for the test suite.
     *
     * @param  \Illuminate\Foundation\Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('database.default', 'testing');
        // DB_CONNECTION=pgsql|mysql runs against a real server (CI type checks); default is in-memory SQLite.
        $driver = env('DB_CONNECTION', 'sqlite');
        $app['config']->set('database.connections.testing', $driver === 'sqlite' ? [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ] : array_merge($app['config']->get("database.connections.{$driver}"), [
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT'),
            'database' => env('DB_DATABASE', 'testing'),
            'username' => env('DB_USERNAME'),
            'password' => env('DB_PASSWORD', ''),
        ]));

        // Package default route middleware is ['api', 'auth:api']: give tests an api guard.
        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('auth.defaults.guard', 'api');

        // Disable permission enforcement by default so unit tests can run without auth.
        $app['config']->set('advanced-reports.security.enforce_permissions', false);
    }

    /** When true, every Reports.* Gate ability is granted (route `can:` middleware passes). */
    protected bool $grantAllPermissions = true;

    /** @var array<int,string> Abilities granted when $grantAllPermissions is false. */
    protected array $grantedAbilities = [];

    protected function setUp(): void
    {
        parent::setUp();

        Gate::before(fn ($user, string $ability) => str_starts_with($ability, 'Reports.')
            && ($this->grantAllPermissions || in_array($ability, $this->grantedAbilities, true)) ? true : null);

        if (\DB::getDriverName() !== 'sqlite' && ! Schema::hasTable('users')) {
            // Real servers enforce the created_by foreign key (SQLite does not).
            Schema::create('users', fn ($table) => $table->id());
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        // Create a small sales_orders test table that the sample source reads from.
        if (! Schema::hasTable('sales_orders')) {
            Schema::create('sales_orders', function ($table) {
                $table->id();
                $table->string('order_number');
                $table->date('order_date');
                $table->decimal('total_amount', 12, 2);
                $table->decimal('internal_cost', 12, 2)->default(0); // hidden field
                $table->string('customer_name');
                $table->timestamps();
            });
        }

        // Seed sample data used across tests.
        \DB::table('sales_orders')->insert([
            ['order_number' => 'SO-001', 'order_date' => '2026-01-10', 'total_amount' => 1000, 'customer_name' => 'Acme', 'created_at' => now(), 'updated_at' => now()],
            ['order_number' => 'SO-002', 'order_date' => '2026-01-20', 'total_amount' => 5000, 'customer_name' => 'Acme', 'created_at' => now(), 'updated_at' => now()],
            ['order_number' => 'SO-003', 'order_date' => '2026-02-05', 'total_amount' => 2000, 'customer_name' => 'Globex', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    protected function actingAsUser(int $id = 1): \Illuminate\Foundation\Auth\User
    {
        $user = (new \Illuminate\Foundation\Auth\User)->forceFill(['id' => $id, 'name' => "User {$id}", 'email' => "u{$id}@example.com"]);
        $this->actingAs($user);

        return $user;
    }
}
