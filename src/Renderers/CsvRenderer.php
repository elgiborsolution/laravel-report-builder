<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Renderers;

use ElgiborSolution\AdvancedReports\Contracts\ReportRenderer;
use ElgiborSolution\AdvancedReports\Engine\ReportResult;
use ElgiborSolution\AdvancedReports\Support\Formatter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV renderer. Streams rows to a Symfony StreamedResponse for memory-safe
 * handling of large datasets.
 */
final class CsvRenderer implements ReportRenderer
{
    use Concerns\ProjectsColumns;

    public function __construct(protected Formatter $formatter) {}

    public function format(): string
    {
        return 'csv';
    }

    public function render(ReportResult $result, array $options = []): mixed
    {
        $filename = ($options['filename'] ?? 'report').'_'.now()->format('Y-m-d_His').'.csv';
        $delimiter = $options['delimiter'] ?? ',';
        $enclosure = $options['enclosure'] ?? '"';
        $escape = $options['escape'] ?? '\\';
        $bom = (bool) ($options['bom'] ?? true);

        // Callback writes to php://output (streamed).
        $writeRow = function (array $row) use ($delimiter, $enclosure, $escape) {
            $fp = fopen('php://output', 'w');
            fputcsv($fp, $row, $delimiter, $enclosure, $escape);
            fclose($fp);
        };

        return new StreamedResponse(function () use ($result, $writeRow, $bom, $options) {
            $handle = fopen('php://output', 'w');
            if (! $handle) {
                return;
            }

            // BOM for Excel UTF-8 compatibility.
            if ($bom) {
                fwrite($handle, "\xEF\xBB\xBF");
            }

            fputcsv($handle, $this->headingsFor($result));

            foreach ($result->rows as $row) {
                fputcsv($handle, $this->cellsFor($result, $row));
            }

            if ($result->aggregates && ($options['include_aggregates'] ?? true)) {
                fputcsv($handle, $this->aggregateRowFor($result));
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
