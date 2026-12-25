<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Bridge;

use ElgiborSolution\AdvancedReports\Contracts\ReportSourceContract;
use ElgiborSolution\AdvancedReports\Security\TenantScope;
use ElgiborSolution\AdvancedReports\Sources\ReportField;
use ElgiborSolution\AdvancedReports\Sources\ReportParameter;
use ESolution\DataSources\Models\DataSource;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Adapts a DataSource (from laravel-data-sources) into a ReportSource
 * consumable by the report engine. This is the bridge layer that allows
 * dynamically-registered data sources to participate in report definitions.
 */
final class DynamicDataSourceAdapter implements ReportSourceContract
{
    /** @var Collection<string, ReportField>|null */
    private ?Collection $resolvedFields = null;

    /** @var Collection<string, ReportParameter>|null */
    private ?Collection $resolvedParameters = null;

    public function __construct(
        private readonly DataSource $dataSource,
    ) {}

    public function key(): string
    {
        return "dynamic:{$this->dataSource->id}";
    }

    public function label(): string
    {
        return $this->dataSource->name;
    }

    public function description(): string
    {
        if ($this->dataSource->use_custom_query) {
            return "Dynamic source from custom query ({$this->dataSource->name})";
        }

        return "Dynamic source from table `{$this->dataSource->table_name}` ({$this->dataSource->name})";
    }

    /**
     * @return Collection<string, ReportField>
     */
    public function fields(): Collection
    {
        if ($this->resolvedFields !== null) {
            return $this->resolvedFields;
        }

        $columns = (array) ($this->dataSource->columns ?? []);

        $this->resolvedFields = collect($columns)
            ->mapWithKeys(function (string $column) {
                $type = $this->inferColumnType($column);

                $field = new ReportField(
                    key: $column,
                    label: $this->humanizeColumn($column),
                    type: $type,
                    sortable: true,
                    filterable: true,
                    aggregatable: in_array($type, ['integer', 'decimal'], true),
                    hidden: false,
                    selectExpr: null,
                    format: null,
                    description: null,
                );

                return [$column => $field];
            });

        return $this->resolvedFields;
    }

    /**
     * @return Collection<string, ReportParameter>
     */
    public function parameters(): Collection
    {
        if ($this->resolvedParameters !== null) {
            return $this->resolvedParameters;
        }

        $this->resolvedParameters = $this->dataSource->parameters()
            ->get()
            ->mapWithKeys(function ($param) {
                $parameter = new ReportParameter(
                    name: $param->param_name,
                    type: $this->mapParameterType($param->param_type),
                    required: (bool) $param->is_required,
                    default: $param->param_default_value,
                    allowedValues: null,
                    description: null,
                );

                return [$param->param_name => $parameter];
            });

        return $this->resolvedParameters;
    }

    /**
     * Build the base query builder for this data source.
     *
     * @param  array<string,mixed>  $parameters
     */
    public function query(array $parameters = []): Builder
    {
        if ($this->dataSource->use_custom_query && $this->dataSource->custom_query) {
            [$sql, $bindings] = $this->bindParameters($this->dataSource->custom_query, $parameters);

            return DB::query()->fromRaw('('.$sql.') as dynamic_source', $bindings);
        }

        return DB::table($this->dataSource->table_name);
    }

    /**
     * Get the underlying DataSource model.
     */
    public function getDataSource(): DataSource
    {
        return $this->dataSource;
    }

    /*
    |--------------------------------------------------------------------------
    | Internals
    |--------------------------------------------------------------------------
    */

    /**
     * Attempt to infer the column type from database schema metadata.
     * Falls back to 'string' if the table or column doesn't exist or schema
     * introspection fails (e.g., custom queries).
     */
    private function inferColumnType(string $column): string
    {
        if ($this->dataSource->use_custom_query || ! $this->dataSource->table_name) {
            return 'string';
        }

        try {
            $tableName = $this->dataSource->table_name;

            if (! Schema::hasTable($tableName)) {
                return 'string';
            }

            $columnType = Schema::getColumnType($tableName, $column);

            return $this->mapDatabaseType($columnType);
        } catch (\Throwable) {
            return 'string';
        }
    }

    /**
     * Map a database column type to a ReportField type.
     */
    private function mapDatabaseType(string $dbType): string
    {
        return match (true) {
            in_array($dbType, ['integer', 'bigint', 'smallint', 'tinyint', 'mediumint'], true) => 'integer',
            in_array($dbType, ['decimal', 'float', 'double', 'numeric', 'real'], true) => 'decimal',
            in_array($dbType, ['boolean', 'bool'], true) => 'boolean',
            in_array($dbType, ['date'], true) => 'date',
            in_array($dbType, ['datetime', 'timestamp', 'datetimetz'], true) => 'datetime',
            in_array($dbType, ['json', 'jsonb'], true) => 'json',
            default => 'string',
        };
    }

    /**
     * Map DataSourceParameter type to ReportParameter type.
     */
    private function mapParameterType(?string $paramType): string
    {
        if ($paramType === null) {
            return 'string';
        }

        return match (strtolower($paramType)) {
            'int', 'integer' => 'integer',
            'float', 'double', 'decimal' => 'decimal',
            'bool', 'boolean' => 'boolean',
            'date' => 'date',
            'datetime' => 'datetime',
            default => 'string',
        };
    }

    /**
     * Create a human-readable label from a column name.
     */
    private function humanizeColumn(string $column): string
    {
        return Str::of($column)
            ->replace(['_', '-'], ' ')
            ->title()
            ->toString();
    }

    /**
     * Turn `:param_name` placeholders in a custom SQL query into positional `?`
     * bindings. Values never enter the SQL string. Server-scoped placeholders
     * (config `security.server_parameters`) always get the server value; other
     * placeholders take caller input only when the data source declares them.
     * Anything else is left untouched (the query then fails closed).
     *
     * @param  array<string,mixed>  $parameters
     * @return array{0:string, 1:array<int,mixed>}
     */
    /** @return array<string,mixed> */
    private function serverParameters(): array
    {
        $values = [];
        foreach ((array) config('advanced-reports.security.server_parameters', []) as $name => $source) {
            $values[$name] = match ($source) {
                'tenant' => app(TenantScope::class)->resolveTenantId(),
                'user' => auth()->id(),
                default => null,
            };
        }

        return $values;
    }

    private function bindParameters(string $sql, array $parameters): array
    {
        $bindings = [];
        $server = $this->serverParameters();
        // Only parameters the data source declares may come from the caller.
        $declared = array_merge(
            $this->parameters()->keys()->all(),
            array_column((array) ($this->dataSource->custom_parameters ?? []), 'name'),
        );
        $sql = (string) preg_replace_callback(
            '/(?<![:\w]):([A-Za-z_][A-Za-z0-9_]*)/',
            function (array $m) use ($parameters, &$bindings, $server, $declared) {
                if (array_key_exists($m[1], $server)) {
                    $value = $server[$m[1]]; // server-scoped: request/definition input is ignored
                } elseif (in_array($m[1], $declared, true) && array_key_exists($m[1], $parameters)) {
                    $value = $parameters[$m[1]];
                } else {
                    return $m[0];
                }
                if (! is_scalar($value) && $value !== null && ! $value instanceof \DateTimeInterface) {
                    throw new \InvalidArgumentException("Parameter [{$m[1]}] must be a scalar value.");
                }
                $bindings[] = $value;

                return '?';
            },
            $sql,
        );

        return [$sql, $bindings];
    }
}
