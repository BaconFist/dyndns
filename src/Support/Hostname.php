<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Support;

/**
 * Hostname / pattern helpers shared by domain and update logic.
 */
final class Hostname
{
    public static function normalize(string $hostname): string
    {
        $hostname = strtolower(trim($hostname));
        $hostname = rtrim($hostname, '.');

        return $hostname;
    }

    public static function normalizePattern(string $pattern): string
    {
        return self::normalize($pattern);
    }

    public static function isValidHostname(string $hostname): bool
    {
        $hostname = self::normalize($hostname);
        if ($hostname === '' || strlen($hostname) > 253) {
            return false;
        }
        // Reject wildcards in concrete hostnames
        if (str_contains($hostname, '*')) {
            return false;
        }

        return (bool) preg_match(
            '/^(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/',
            $hostname,
        );
    }

    public static function isValidPattern(string $pattern): bool
    {
        $pattern = self::normalizePattern($pattern);
        if (str_starts_with($pattern, '*.')) {
            return self::isValidHostname(substr($pattern, 2));
        }

        return self::isValidHostname($pattern);
    }

    public static function matchesPattern(string $hostname, string $pattern): bool
    {
        $hostname = self::normalize($hostname);
        $pattern = self::normalizePattern($pattern);

        if ($pattern === $hostname) {
            return true;
        }

        if (!str_starts_with($pattern, '*.')) {
            return false;
        }

        $suffix = substr($pattern, 1); // ".example.com"
        if (!str_ends_with($hostname, $suffix)) {
            return false;
        }

        $prefix = substr($hostname, 0, -strlen($suffix));
        // "*.example.com" matches any subdomain depth (a.example.com, a.b.example.com)
        // but not the apex "example.com" itself.
        return $prefix !== '' && !str_starts_with($prefix, '.') && !str_ends_with($prefix, '.');
    }

    /**
     * Authoritative zone derived from a domain pattern (*.dyn.example.com → dyn.example.com).
     */
    public static function zoneFromPattern(string $pattern): string
    {
        $pattern = self::normalizePattern($pattern);
        if (str_starts_with($pattern, '*.')) {
            return substr($pattern, 2);
        }

        return $pattern;
    }

    /**
     * Parent zone for NS delegation hints.
     */
    public static function parentZone(string $zone): string
    {
        $zone = self::normalize($zone);
        $pos = strpos($zone, '.');
        if ($pos === false) {
            return '';
        }

        return substr($zone, $pos + 1);
    }

    /**
     * Build FQDN from zone + relative name (@ / empty = apex).
     */
    public static function fqdnFromRelative(string $zone, string $relative): string
    {
        $zone = self::normalize($zone);
        $relative = strtolower(trim($relative));
        $relative = rtrim($relative, '.');
        if ($relative === '' || $relative === '@') {
            return $zone;
        }

        return self::normalize($relative . '.' . $zone);
    }
}
