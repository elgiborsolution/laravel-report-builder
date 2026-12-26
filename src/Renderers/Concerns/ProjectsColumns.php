<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Renderers\Concerns;

use ElgiborSolution\AdvancedReports\Engine\ReportResult;

/**
 * Positional form of {@see ReportResult::project()} for tabular exports (CSV, XLSX): the report's columns in
 * declared order, then formula columns, formatted for display. Source fields that are not
 * selected (or hidden) never reach a cell, and every row has the header's width.
 * Requires a `$formatter` property ({@see \ElgiborSolution\AdvancedReports\Support\Formatter}).
 */
trait ProjectsColumns
{
    /** @return array<int, string> */
    protected function headingsFor(ReportResult $result): array
    {
        return array_merge(
            array_map(fn ($col) => (string) ($col['label'] ?? ucfirst((string) ($col['field'] ?? $col['name'] ?? ''))), $result->columns),
            array_map(fn ($f) => (string) ($f['label'] ?? $f['name'] ?? ''), $result->formulas),
        );
    }

    /** @return array<int, mixed> */
    protected function cellsFor(ReportResult $result, array $row): array
    {
        $cells = [];

        foreach ($result->columns as $col) {
            $field = $col['field'] ?? $col['name'] ?? null;
            $cells[] = $this->formatter->display($field !== null ? data_get($row, $field) : null, $col['format'] ?? $col['type'] ?? null);
        }

        foreach ($result->formulas as $f) {
            $name = $f['name'] ?? null;
            $cells[] = $this->formatter->display($name !== null ? ($row[$name] ?? null) : null, $f['format'] ?? null);
        }

        return $cells;
    }

    /** Aggregate values in the last cells of a header-wide row ('' elsewhere). */
    protected function aggregateRowFor(ReportResult $result): array
    {
        $width = count($result->columns) + count($result->formulas);
        $values = array_values($result->aggregates);
        $footer = array_fill(0, $width, '');

        foreach ($values as $i => $value) {
            $idx = $width - count($values) + $i;
            if ($idx >= 0) {
                $footer[$idx] = $value;
            }
        }

        return $footer;
    }
}
