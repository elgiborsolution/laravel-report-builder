<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Support;

use Carbon\Carbon;
use Illuminate\Support\Number;

/**
 * Centralized value formatting for all renderers. Each format maps to a
 * callback that takes the raw value + optional options. Custom callbacks
 * can be registered via config('advanced-reports.formats').
 */
final class Formatter
{
    /** @var array<string,callable> */
    protected array $custom = [];

    /** @param array<string,callable> $custom */
    public function __construct(array $custom = [])
    {
        $this->custom = $custom;
    }

    /**
     * Like format(), for text exports (CSV, HTML/PDF, XLSX): a `decimal` value whose float form
     * would print rounded is returned as its exact string. JSON keeps format() (float) types.
     */
    public function display(mixed $value, ?string $format, array $options = []): mixed
    {
        if ($format === 'decimal' && ! isset($this->custom[$format]) && ($exact = $this->exactIfLossy($value)) !== null) {
            return $exact;
        }

        return $this->format($value, $format, $options);
    }

    public function format(mixed $value, ?string $format, array $options = []): mixed
    {
        if ($format === null || $format === '') {
            return $value;
        }

        if (isset($this->custom[$format])) {
            return ($this->custom[$format])($value, $options);
        }

        return match ($format) {
            'string' => $value === null ? '' : (string) $value,
            'integer' => $value === null ? null : (int) $value,
            'decimal' => $value === null ? null : (float) $value,
            'currency' => $this->currency($value, $options),
            'percentage' => $this->percentage($value, $options),
            'date' => $this->date($value, $options),
            'datetime' => $this->datetime($value, $options),
            'boolean' => $this->boolean($value),
            default => $value,
        };
    }

    protected function currency(mixed $value, array $options): ?string
    {
        if ($value === null) {
            return null;
        }
        $currency = $options['currency'] ?? config('advanced-reports.formats.currency.code', 'USD');

        $exact = $this->exactIfLossy($value);

        try {
            return $exact === null
                ? Number::currency((float) $value, $currency)
                : $this->localized($exact, fn (float $n) => Number::currency($n, $currency), null);
        } catch (\Throwable) {
            return $currency.' '.($exact === null ? number_format((float) $value, 2) : $this->plainNumber($exact, 2, ',', '.'));
        }
    }

    protected function percentage(mixed $value, array $options): ?string
    {
        if ($value === null) {
            return null;
        }
        $decimals = $options['decimals'] ?? 2;

        $exact = $this->exactIfLossy($value);

        try {
            return $exact === null
                ? Number::percentage((float) $value, maxPrecision: $decimals)
                : $this->localized($exact, fn (float $n) => Number::percentage($n, maxPrecision: $decimals), (int) $decimals);
        } catch (\Throwable) {
            return ($exact === null ? number_format((float) $value, $decimals) : $this->plainNumber($exact, (int) $decimals, ',', '.')).'%';
        }
    }

    /**
     * The plain decimal string of $value when (string) (float) would not reproduce it exactly
     * (PHP prints floats with `precision`, 14 digits); null when the float path is exact.
     */
    protected function exactIfLossy(mixed $value): ?string
    {
        $plain = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : null);
        if ($plain === null || ! preg_match('/^-?\d+(\.\d+)?$/', $plain)) {
            return null;
        }

        return $this->canonical((string) (float) $plain) === $this->canonical($plain) ? null : $plain;
    }

    /** Strip leading/trailing zeros so equal values compare equal ("-0" stays distinct only as "0"). */
    private function canonical(string $number): string
    {
        $negative = str_starts_with($number, '-');
        [$int, $frac] = array_pad(explode('.', ltrim($number, '-'), 2), 2, '');
        $result = (ltrim($int, '0') ?: '0').(rtrim($frac, '0') === '' ? '' : '.'.rtrim($frac, '0'));

        return $negative && $result !== '0' ? '-'.$result : $result;
    }

    /**
     * Format an exact decimal string with the same locale output as $intl gives for normal values:
     * separators, symbol and sign layout are read from $intl(±1000.25), the digits come from $exact.
     * $fraction null = use the template's fraction digit count (currency); else round to it and trim zeros.
     */
    private function localized(string $exact, callable $intl, ?int $fraction): string
    {
        $negative = str_starts_with($exact, '-');
        $template = $intl($negative ? -1000.25 : 1000.25);

        if (! preg_match('/1(\D*?)000(?:(\D+)(\d+))?/u', $template, $m, PREG_OFFSET_CAPTURE)) {
            throw new \RuntimeException('Unrecognized number format.');
        }

        $digits = $fraction ?? strlen($m[3][0] ?? '');
        $number = $this->plainNumber(ltrim($exact, '-'), $digits, $m[1][0], $m[2][0] ?? '.', $fraction !== null);

        return substr_replace($template, $number, $m[0][1], strlen($m[0][0]));
    }

    /** Round half-up to $digits and group thousands, on the digit string (no float). */
    private function plainNumber(string $exact, int $digits, string $group, string $point, bool $trimZeros = false): string
    {
        $negative = str_starts_with($exact, '-');
        [$int, $frac] = array_pad(explode('.', ltrim($exact, '-'), 2), 2, '');
        $frac = str_pad($frac, $digits + 1, '0');
        $kept = $int.substr($frac, 0, $digits);

        if ($frac[$digits] >= '5') {
            for ($i = strlen($kept) - 1; $i >= 0 && $kept[$i] === '9'; $i--) {
                $kept[$i] = '0';
            }
            $kept = $i < 0 ? '1'.$kept : substr_replace($kept, (string) ((int) $kept[$i] + 1), $i, 1);
        }

        $int = ltrim(substr($kept, 0, strlen($kept) - $digits), '0') ?: '0';
        $frac = substr($kept, strlen($kept) - $digits, $digits);
        if ($trimZeros) {
            $frac = rtrim($frac, '0');
        }

        $grouped = ltrim(strrev(chunk_split(strrev($int), 3, "\0")), "\0");
        $result = str_replace("\0", $group, $grouped).($frac === '' ? '' : $point.$frac);

        return $negative && trim($result, '0.,'.$group.$point) !== '' ? '-'.$result : $result;
    }

    protected function date(mixed $value, array $options): ?string
    {
        if ($value === null) {
            return null;
        }
        $format = $options['date_format']
            ?? config('advanced-reports.formats.date', 'Y-m-d');

        return $this->asCarbon($value)->format($format);
    }

    protected function datetime(mixed $value, array $options): ?string
    {
        if ($value === null) {
            return null;
        }
        $format = $options['datetime_format']
            ?? config('advanced-reports.formats.datetime', 'Y-m-d H:i:s');

        return $this->asCarbon($value)->format($format);
    }

    protected function boolean(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $value ? 'Yes' : 'No';
    }

    protected function asCarbon(mixed $value): Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        return Carbon::parse($value);
    }
}
