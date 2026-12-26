<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Engine;

use ElgiborSolution\AdvancedReports\Contracts\ReportSourceContract;
use ElgiborSolution\AdvancedReports\Support\Operators;
use ElgiborSolution\AdvancedReports\Support\ValueResolver;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Applies declared filters to the base query. Operator mapping is defined
 * in {@see Operators}; values are resolved through {@see ValueResolver} so
 * that {{param.x}} tokens are substituted.
 */
final class FilterResolver
{
    public function __construct(protected ValueResolver $resolver) {}

    /**
     * @param  ReportSourceContract  $source
     * @param  Builder  $query
     * @param  array<int,array>  $filters
     * @param  array<string,mixed>  $parameters
     */
    public function apply(ReportSourceContract $source, Builder $query, array $filters, array $parameters): Builder
    {
        foreach ($filters as $f) {
            $field = $f['field'] ?? null;
            $operator = strtolower((string) ($f['operator'] ?? '='));
            $value = $f['value'] ?? null;

            if (! $field || ! $source->fields()->has($field)) {
                continue; // Defensive: validator should have caught this.
            }

            $definition = $source->fields()->get($field);
            $qualified = $definition->selectExpr ?? $field;
            $resolved = $this->resolver->setParams($parameters)->resolve($value);
            $this->applyOperator($query, $qualified, $operator, $resolved, in_array($definition->type, ['integer', 'decimal'], true));
        }

        return $query;
    }

    protected function applyOperator(Builder $query, string $column, string $operator, mixed $value, bool $numeric = false): void
    {
        $normalized = Operators::MAPPING[$operator] ?? $operator;

        if ($numeric && $this->applyNumericCast($query, $column, $normalized, $value)) {
            return;
        }

        // Null operators ignore $value
        if (in_array($normalized, ['Null', 'NotNull'], true)) {
            match ($normalized) {
                'Null' => $query->whereNull($column),
                'NotNull' => $query->whereNotNull($column),
            };

            return;
        }

        // Array-style operators expect a list value
        if (in_array($normalized, ['In', 'NotIn', 'Between', 'NotBetween'], true)) {
            $list = is_array($value) ? array_values($value) : [$value];

            match ($normalized) {
                'In' => $query->whereIn($column, $list),
                'NotIn' => $query->whereNotIn($column, $list),
                'Between' => $query->whereBetween($column, [ $list[0] ?? null, $list[1] ?? null ]),
                'NotBetween' => $query->whereNotBetween($column, [ $list[0] ?? null, $list[1] ?? null ]),
            };

            return;
        }

        // Special date operators
        if (in_array($normalized, ['Date', 'Month', 'Year'], true)) {
            match ($normalized) {
                'Date' => $query->whereDate($column, $value),
                'Month' => $query->whereMonth($column, $value),
                'Year' => $query->whereYear($column, $value),
            };

            return;
        }

        // LIKE / NOT LIKE / ILIKE
        if (in_array($normalized, ['LIKE', 'NOT LIKE', 'ILIKE'], true)) {
            $query->where($column, $normalized, $value);

            return;
        }

        // Standard comparison
        $query->where($column, $normalized, $value);
    }

    /**
     * PostgreSQL types an untyped string parameter after the column, so a decimal string such as
     * "5.0" against an integer column fails (22P02). Binding CAST(? AS numeric) compares integer and
     * numeric columns by value. MySQL/SQLite already do; only pgsql with plain decimal strings is handled.
     */
    protected function applyNumericCast(Builder $query, string $column, string $operator, mixed $value): bool
    {
        $base = method_exists($query, 'toBase') ? $query->toBase() : $query;
        $values = is_array($value) ? array_values($value) : [$value];

        if ($base->getConnection()->getDriverName() !== 'pgsql' || $values === []) {
            return false;
        }
        foreach ($values as $v) {
            if (! is_string($v) || ! preg_match('/^-?\d+(\.\d+)?$/', $v)) {
                return false;
            }
        }

        $wrapped = $base->getGrammar()->wrap($column);
        $cast = 'CAST(? AS numeric)';

        $placeholders = implode(', ', array_fill(0, count($values), $cast));
        $sql = match (true) {
            in_array($operator, ['=', '!=', '<', '>', '<=', '>='], true) && ! is_array($value) => "{$wrapped} {$operator} {$cast}",
            $operator === 'In' => "{$wrapped} in ({$placeholders})",
            $operator === 'NotIn' => "{$wrapped} not in ({$placeholders})",
            $operator === 'Between' && count($values) === 2 => "{$wrapped} between {$cast} and {$cast}",
            $operator === 'NotBetween' && count($values) === 2 => "{$wrapped} not between {$cast} and {$cast}",
            default => null,
        };

        if ($sql === null) {
            return false;
        }

        $query->whereRaw($sql, $values);

        return true;
    }
}
