<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Console;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'advanced-reports:install
                            {--force : Overwrite already published files}';

    protected $description = 'Publish the Advanced Reports config and views and print the next setup steps.';

    public function handle(): int
    {
        // Migrations stay loaded from the package (publish them with --tag=advanced-reports-migrations only to edit them).
        $this->publishTags(['advanced-reports-config', 'advanced-reports-views']);

        $this->permissionsHint('advanced-reports');
        $this->nextSteps([
            'php artisan migrate (migrations are loaded from the package)',
            'Register your sources in a service provider: AdvancedReports::registerSource(SalesOrderReportSource::class); scaffold one with php artisan make:report-source SalesOrderReportSource',
            'Optional renderers: composer require barryvdh/laravel-dompdf (PDF) and/or maatwebsite/excel (XLSX)',
        ]);

        return self::SUCCESS;
    }
}
