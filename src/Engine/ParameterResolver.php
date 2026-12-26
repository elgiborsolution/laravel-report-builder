<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Engine;

use ElgiborSolution\AdvancedReports\Exceptions\DefinitionInvalidException;

/**
 * Resolves parameter values:
 *  - merges definition defaults with provided runtime values
 *  - substitutes {{token}} references using ValueResolver
 *  - applies type coercion (date, int, etc.)
 */
final class ParameterResolver
{
    public function __construct(protected \ElgiborSolution\AdvancedReports\Support\ValueResolver $resolver) {}

    /**
     * @param  array<int,array>  $declared
     * @param  array<string,mixed>  $provided
     * @return array<string,mixed>
     */
    public function resolve(array $declared, array $provided): array
    {
        $resolved = [];

        foreach ($declared as $param) {
            $name = $param['name'];
            $value = $provided[$name] ?? $param['default'] ?? null;

            $value = $this->resolver->setParams($provided)->resolve($value);
            $value = $this->coerce($value, $param['type'] ?? 'string', (string) $name);

            $resolved[$name] = $value;
        }

        return $resolved;
    }

    protected function coerce(mixed $value, string $type, string $name = ''): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'integer' => (int) $value,
            'decimal' => $this->plainDecimal($value, $name),
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value,
            'date', 'datetime' => $value instanceof \DateTimeInterface ? $value : \Carbon\Carbon::parse($value),
            'array' => is_array($value) ? $value : [$value],
            default => $value,
        };
    }

    /**
     * Plain decimal string (no exponent, separators, NaN/INF), bound as-is so no digit is lost
     * to float; MySQL and PostgreSQL compare it to decimal/numeric columns exactly.
     */
    protected function plainDecimal(mixed $value, string $name): string
    {
        $string = match (true) {
            is_int($value) => (string) $value,
            // JSON numbers arrive as float: fixed notation, never "1.0E+14"
            is_float($value) && is_finite($value) => rtrim(rtrim(sprintf('%.10F', $value), '0'), '.'),
            is_string($value) => trim($value),
            default => '',
        };

        if (! preg_match('/^-?\d+(\.\d+)?$/', $string)) {
            throw new DefinitionInvalidException(["Parameter [{$name}] must be a plain decimal number (e.g. 1234.50)."], 'Invalid report parameter');
        }

        return $string;
    }
}
