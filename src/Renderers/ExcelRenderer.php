<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Renderers;

use ElgiborSolution\AdvancedReports\Contracts\ReportRenderer;
use ElgiborSolution\AdvancedReports\Engine\ReportResult;
use ElgiborSolution\AdvancedReports\Exceptions\MissingDependencyException;
use ElgiborSolution\AdvancedReports\Renderers\Concerns\ProjectsColumns;
use ElgiborSolution\AdvancedReports\Renderers\Excel\ReportSheetExport;
use ElgiborSolution\AdvancedReports\Support\Formatter;

/**
 * Excel renderer powered by Laravel Excel (maatwebsite/excel, optional). Rows use the same
 * column projection as CSV; aggregates go in a footer row.
 */
final class ExcelRenderer implements ReportRenderer
{
    use ProjectsColumns;

    public function __construct(
        protected Formatter $formatter,
        protected string $excelFacade = \Maatwebsite\Excel\Facades\Excel::class, // ::class does not autoload
    ) {}

    public function format(): string
    {
        return 'xlsx';
    }

    public function render(ReportResult $result, array $options = []): mixed
    {
        if (! class_exists($this->excelFacade)) {
            throw MissingDependencyException::forPackage('maatwebsite/excel', 'Excel export');
        }

        $rows = [];
        foreach ($result->rows as $row) {
            $rows[] = $this->cellsFor($result, $row);
        }
        if ($result->aggregates) {
            $rows[] = $this->aggregateRowFor($result);
        }

        $filename = ($options['filename'] ?? 'report').'_'.now()->format('Y-m-d_His').'.xlsx';

        return $this->excelFacade::download(new ReportSheetExport($result, $this->headingsFor($result), $rows), $filename);
    }
}
