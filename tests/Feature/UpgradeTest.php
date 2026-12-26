<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Tests\Feature;

use ElgiborSolution\AdvancedReports\AdvancedReportsServiceProvider;
use ElgiborSolution\AdvancedReports\Tests\TestCase;
use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/** 3.0 breaks: removed keys fail loudly, flat routes config, install command. */
class UpgradeTest extends TestCase
{
    /** @param  string  $command  artisan command in argv (LegacyConfig only warns in maintenance commands) */
    private function bootProviderAgain(bool $console, string $command = 'package:discover'): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $before = [$property->getValue($this->app), $_SERVER['argv'] ?? null];
        $property->setValue($this->app, $console);
        $_SERVER['argv'] = ['artisan', $command];
        try {
            (new AdvancedReportsServiceProvider($this->app))->boot();
        } finally {
            $property->setValue($this->app, $before[0]);
            $_SERVER['argv'] = $before[1];
        }
    }

    public function test_untouched_old_values_are_inert(): void
    {
        config([
            'advanced-reports.routes.api' => ['enabled' => true, 'prefix' => 'api/advanced-reports', 'middleware' => ['api', 'auth:api']],
            'advanced-reports.security.tenant_resolver' => null,
        ]);

        $this->bootProviderAgain(console: false);
        $this->addToAssertionCount(1);
    }

    public function test_customized_removed_keys_fail_except_in_maintenance_commands(): void
    {
        config([
            'advanced-reports.routes.api' => ['enabled' => true, 'prefix' => 'reports-api', 'middleware' => ['api', 'auth:sanctum']],
            'advanced-reports.security.tenant_resolver' => fn () => 5,
            'advanced-reports.removed_env' => ['ADVANCED_REPORTS_API_ROUTES' => true],
        ]);

        try {
            $this->bootProviderAgain(console: false);
            $this->fail('expected LegacyConfigException');
        } catch (LegacyConfigException $e) {
            $this->assertStringContainsString('advanced-reports.routes.api: moved up', $e->getMessage());
            $this->assertStringContainsString('advanced-reports.security.tenant_resolver', $e->getMessage());
            $this->assertStringContainsString('env ADVANCED_REPORTS_API_ROUTES', $e->getMessage());
        }

        // Only our own install command warns: another package's *:install throws like any other command.
        foreach (['passport:install', 'approval:install', 'queue:work', 'route:cache', 'config:cache', 'advanced-reports:run-schedules'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'advanced-reports:install');
        $this->bootProviderAgain(console: true, command: 'package:discover');
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_old_published_routes_block_without_prefix_fails_route_cache(): void
    {
        // route:cache must not write a route table without the package routes (silent 404s in production).
        config(['advanced-reports.routes' => ['enabled' => true, 'web' => ['enabled' => false]]]);

        $this->expectException(LegacyConfigException::class);
        $this->bootProviderAgain(console: true, command: 'route:cache');
    }

    public function test_routes_prefix_and_middleware_are_flat_and_routes_can_be_disabled(): void
    {
        config(['advanced-reports.routes.prefix' => 'x/reports', 'advanced-reports.routes.middleware' => ['api', 'auth:sanctum']]);
        $this->bootProviderAgain(console: true);
        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'x/reports/reports' && in_array('GET', $r->methods(), true));
        $this->assertSame(['api', 'auth:sanctum'], $route->gatherMiddleware());
        $this->assertSame('advanced-reports', $route->getAction('elgibor_package'));

        $before = count(Route::getRoutes());
        config(['advanced-reports.routes.enabled' => false]);
        $this->bootProviderAgain(console: false);
        $this->assertSame($before, count(Route::getRoutes()));
    }

    public function test_install_is_idempotent_and_force_overwrites(): void
    {
        $config = config_path('advanced-reports.php');
        $views = resource_path('views/vendor/advanced-reports');
        File::delete($config);
        File::deleteDirectory($views);

        try {
            $this->artisan('advanced-reports:install')
                ->expectsOutputToContain('Reports.Reports.View')
                ->expectsOutputToContain('php artisan migrate')
                ->assertSuccessful();
            $this->assertFileExists($config);
            $this->assertDirectoryExists($views);
            $this->assertSame([], glob(database_path('migrations/*advanced_report*')) ?: [], 'migrations stay in the package');

            file_put_contents($config, "<?php return ['edited' => true];\n");
            $this->artisan('advanced-reports:install')->assertSuccessful();
            $this->assertStringContainsString('edited', (string) file_get_contents($config));

            $this->artisan('advanced-reports:install', ['--force' => true])->assertSuccessful();
            $this->assertStringNotContainsString('edited', (string) file_get_contents($config));
        } finally {
            File::delete($config);
            File::deleteDirectory($views);
        }
    }
}
