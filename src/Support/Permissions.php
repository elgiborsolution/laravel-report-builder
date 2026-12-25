<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Support;

/**
 * Permission names from config `advanced-reports.permissions`, falling back to the
 * package defaults: mergeConfigFrom() is shallow, so an older published config may
 * lack keys added later (e.g. schedules.*).
 */
final class Permissions
{
    /** @var array<string,string>|null */
    private static ?array $defaults = null;

    public static function name(string $key): string
    {
        // Keys contain dots, so read the array instead of config("...permissions.$key").
        $configured = config('advanced-reports.permissions');
        $name = is_array($configured) ? ($configured[$key] ?? null) : null;

        return is_string($name) && $name !== '' ? $name : (self::defaults()[$key] ?? throw new \InvalidArgumentException("Unknown advanced-reports permission [{$key}]."));
    }

    /** @return array<string,string> */
    private static function defaults(): array
    {
        return self::$defaults ??= (array) ((require __DIR__.'/../../config/advanced-reports.php')['permissions'] ?? []);
    }
}
