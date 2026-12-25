<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Tests\Feature;

use ElgiborSolution\AdvancedReports\Support\Permissions;
use ElgiborSolution\AdvancedReports\Tests\TestCase;

/**
 * An app that published config/advanced-reports.php before newer permission keys
 * existed: mergeConfigFrom() is shallow, so its `permissions` array lacks them.
 */
class LegacyPublishedConfigTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('advanced-reports.permissions', [
            'reports.view' => 'Custom.Reports.View', // renamed by the app
            'reports.create' => 'Reports.Reports.Create',
        ]);
    }

    public function test_boots_and_falls_back_to_package_permission_defaults(): void
    {
        $this->assertSame('Custom.Reports.View', Permissions::name('reports.view'));
        $this->assertSame('Reports.Schedules.View', Permissions::name('schedules.view'));
        $this->assertSame('Reports.Tenants.ViewAll', Permissions::name('tenants.view_all'));

        $route = app('router')->getRoutes()->getByName('advanced-reports.schedules.index');
        $this->assertContains('can:Reports.Schedules.View', $route->gatherMiddleware());

        $this->grantAllPermissions = false;
        $this->actingAsUser();
        $this->getJson('/api/advanced-reports/schedules')->assertForbidden();
    }
}
