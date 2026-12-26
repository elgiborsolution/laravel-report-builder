<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Renderers\Excel;

use ElgiborSolution\AdvancedReports\Engine\ReportResult;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Laravel Excel export for {@see \ElgiborSolution\AdvancedReports\Renderers\ExcelRenderer}. Kept in its
 * own class so the renderer loads without maatwebsite/excel; rows arrive already projected.
 */
final class ReportSheetExport implements FromArray, WithHeadings, WithTitle, WithColumnFormatting, WithStyles, WithCustomValueBinder
{
    /**
     * @param  array<int, string>  $headings
     * @param  array<int, array<int, mixed>>  $rows
     */
    public function __construct(
        protected ReportResult $result,
        protected array $headings,
        protected array $rows,
    ) {}

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return $this->headings;
    }

    public function title(): string
    {
        return $this->result->report->name ?? 'Report';
    }

    public function columnFormats(): array
    {
        $formats = [];
        $columns = $this->result->columns; // formula columns follow, General format

        foreach ($columns as $index => $col) {
            $format = $col['format'] ?? $col['type'] ?? 'string';
            // PHPExcel column letters: A, B, C, ...
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);

            $formats[$letter] = match ($format) {
                'currency' => '#,##0.00',
                'decimal' => '#,##0.00',
                'integer' => '#,##0',
                'percentage' => '0.00%',
                'date' => 'YYYY-MM-DD',
                'datetime' => 'YYYY-MM-DD HH:MM:SS',
                default => \PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_GENERAL,
            };
        }

        return $formats;
    }

    /**
     * Excel numbers hold 15 significant digits: a plain decimal string with more (an exact value from
     * Formatter::display()) is written as text so no digit is lost; everything else binds as usual,
     * so normal decimals stay numeric and summable.
     */
    public function bindValue(Cell $cell, $value)
    {
        if (is_string($value) && preg_match('/^-?(\d+)(?:\.(\d+))?$/', $value, $m)
            && strlen(ltrim($m[1].($m[2] ?? ''), '0')) > 15) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return (new DefaultValueBinder)->bindValue($cell, $value);
    }

    public function styles(Worksheet $sheet): void
    {
        $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(
            count($this->headings)
        );
        $lastRow = $sheet->getHighestRow();

        // Header styling
        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        // Borders
        $sheet->getStyle("A1:{$lastCol}{$lastRow}")
            ->applyFromArray([
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                    ],
                ],
            ]);

        // Auto-width
        foreach (range(1, count($this->headings)) as $i) {
            $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);
        }
    }
}
