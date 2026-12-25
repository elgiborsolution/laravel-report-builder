<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Support;

/** Link targets we allow in rendered reports: absolute http(s) or same-origin paths. */
final class SafeUrl
{
    public static function isSafe(mixed $url): bool
    {
        // Backslashes, whitespace and control chars are normalized differently by browsers (`/\evil.com`).
        if (! is_string($url) || $url === '' || preg_match('/[\\\\\s\x00-\x1f\x7f]/', $url)) {
            return false;
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return false;
        }

        if (isset($parts['scheme'])) {
            return in_array(strtolower($parts['scheme']), ['http', 'https'], true) && ! empty($parts['host']);
        }

        return str_starts_with($url, '/') && ! str_starts_with($url, '//') && ! isset($parts['host']);
    }
}
