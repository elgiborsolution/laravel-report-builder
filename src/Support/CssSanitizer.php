<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Support;

/**
 * Turns a user-defined style map (conditional formatting) into a safe inline
 * CSS declaration string. Only allow-listed properties survive, and values may
 * only contain plain tokens plus rgb()/hsl() colors, so no url(), expression(),
 * @import, javascript: or quote/semicolon breakouts reach HTML or the PDF engine.
 */
final class CssSanitizer
{
    private const PROPERTIES = [
        'color', 'background-color', 'font-weight', 'font-style', 'font-size',
        'text-align', 'text-decoration', 'border', 'border-color', 'padding',
    ];

    private const FUNCTIONS = ['rgb', 'rgba', 'hsl', 'hsla'];

    /** @param  array<string,mixed>  $style */
    public static function declarations(array $style): string
    {
        $out = [];
        foreach ($style as $property => $value) {
            $property = strtolower(str_replace('_', '-', (string) $property));
            if (! in_array($property, self::PROPERTIES, true) || ! is_scalar($value)) {
                continue;
            }
            $value = trim((string) $value);
            if ($value === '' || ! preg_match('/^[#a-zA-Z0-9\s.,%()-]+$/', $value)) {
                continue;
            }
            preg_match_all('/([a-zA-Z-]+)\s*\(/', $value, $fns);
            if (array_diff(array_map('strtolower', $fns[1]), self::FUNCTIONS) !== []) {
                continue;
            }
            $out[] = "{$property}: {$value}";
        }

        return implode('; ', $out);
    }
}
