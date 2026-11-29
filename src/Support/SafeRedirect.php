<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Support;

/**
 * Prevent open redirects: only same-origin relative paths.
 */
final class SafeRedirect
{
    /**
     * Allow only relative paths starting with a single slash (not //evil.com).
     */
    public static function path(?string $target, string $fallback = '/'): string
    {
        $target = trim((string) $target);
        if ($target === '' || $target[0] !== '/') {
            return $fallback;
        }
        // Protocol-relative and backslash tricks
        if (str_starts_with($target, '//') || str_starts_with($target, '/\\')) {
            return $fallback;
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $target) === 1) {
            return $fallback;
        }
        // Reject scheme-looking paths: /http:… or /\thttp:
        if (preg_match('#^/[a-z][a-z0-9+.-]*:#i', $target) === 1) {
            return $fallback;
        }

        return $target;
    }
}
