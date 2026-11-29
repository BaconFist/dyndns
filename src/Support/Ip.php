<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Support;

/**
 * IP address validation helpers.
 */
final class Ip
{
    public static function isValidV4(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    public static function isValidV6(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    public static function detectVersion(string $ip): ?int
    {
        if (self::isValidV4($ip)) {
            return 4;
        }
        if (self::isValidV6($ip)) {
            return 6;
        }

        return null;
    }

    /**
     * RFC 5737 documentation / TEST-NET ranges — fine in examples, useless as real glue.
     */
    public static function isDocumentationV4(string $ip): bool
    {
        $ip = trim($ip);
        if (!self::isValidV4($ip)) {
            return false;
        }

        return str_starts_with($ip, '203.0.113.')
            || str_starts_with($ip, '198.51.100.')
            || str_starts_with($ip, '192.0.2.');
    }

    /**
     * RFC 3849 documentation prefix 2001:db8::/32.
     */
    public static function isDocumentationV6(string $ip): bool
    {
        $ip = trim($ip);
        if (!self::isValidV6($ip)) {
            return false;
        }
        $packed = inet_pton($ip);
        $doc = inet_pton('2001:db8::');
        if ($packed === false || $doc === false) {
            return false;
        }

        return substr($packed, 0, 4) === substr($doc, 0, 4);
    }

    /**
     * Placeholder / example hostnames that must not be used as real NS targets.
     */
    public static function isExampleHostname(string $hostname): bool
    {
        $hostname = Hostname::normalize($hostname);
        if ($hostname === '') {
            return false;
        }

        return $hostname === 'example.com'
            || str_ends_with($hostname, '.example.com')
            || $hostname === 'example.org'
            || str_ends_with($hostname, '.example.org')
            || $hostname === 'example.net'
            || str_ends_with($hostname, '.example.net');
    }

    /**
     * True for IPs that must not be used as outbound DNS check resolvers (SSRF).
     * Blocks private, loopback, link-local, CGNAT, documentation, and multicast.
     */
    public static function isDisallowedResolver(string $ip): bool
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }
        // No private / reserved / loopback
        if (filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) === false) {
            return true;
        }
        if (self::isValidV4($ip)) {
            if (self::isDocumentationV4($ip) || self::isNonGlobalV4($ip)) {
                return true;
            }
            // AWS/GCP/Azure metadata commonly targeted via SSRF
            if ($ip === '169.254.169.254' || str_starts_with($ip, '169.254.')) {
                return true;
            }
        }
        if (self::isValidV6($ip)) {
            if (self::isDocumentationV6($ip)) {
                return true;
            }
            $packed = inet_pton($ip);
            if ($packed !== false) {
                // fe80::/10 link-local, ff00::/8 multicast, ::1 already reserved
                $b0 = ord($packed[0]);
                if ($b0 === 0xff || ($b0 === 0xfe && (ord($packed[1]) & 0xc0) === 0x80)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether $ip is in a list of trusted proxy addresses (exact match).
     *
     * @param list<string> $trusted
     */
    public static function isTrustedProxy(string $ip, array $trusted): bool
    {
        $ip = trim($ip);
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        foreach ($trusted as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (str_contains($entry, '/')) {
                if (self::ipInCidr($ip, $entry)) {
                    return true;
                }
                continue;
            }
            if ($ip === $entry) {
                return true;
            }
        }

        return false;
    }

    public static function ipInCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        if (count($parts) !== 2) {
            return false;
        }
        [$subnet, $bits] = $parts;
        if (!is_numeric($bits)) {
            return false;
        }
        $bits = (int) $bits;
        $ipBin = inet_pton($ip);
        $subnetBin = inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $len = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $len) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }
        if ($rem === 0) {
            return true;
        }
        $mask = (~((1 << (8 - $rem)) - 1)) & 0xff;

        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }

    /**
     * CGNAT / RFC1918 / link-local — typically not useful as a public A record (e.g. DS-Lite).
     */
    public static function isNonGlobalV4(string $ip): bool
    {
        $ip = trim($ip);
        if (!self::isValidV4($ip)) {
            return false;
        }
        if (filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) === false) {
            return true;
        }
        // RFC 6598 shared address space (CGNAT / DS-Lite carrier NAT)
        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }
        $cgnatStart = ip2long('100.64.0.0');
        $cgnatEnd = ip2long('100.127.255.255');

        return $cgnatStart !== false && $cgnatEnd !== false && $long >= $cgnatStart && $long <= $cgnatEnd;
    }

    /**
     * Fetch this host's egress public addresses (best-effort, short timeout).
     *
     * @return array{ipv4:?string,ipv6:?string,errors:list<string>}
     */
    public static function detectPublicAddresses(): array
    {
        $errors = [];
        $ipv4 = self::fetchIpService('https://api.ipify.org', 4, $errors);
        $ipv6 = self::fetchIpService('https://api6.ipify.org', 6, $errors);

        return [
            'ipv4' => $ipv4,
            'ipv6' => $ipv6,
            'errors' => $errors,
        ];
    }

    /**
     * @param list<string> $errors
     */
    private static function fetchIpService(string $url, int $expectVersion, array &$errors): ?string
    {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 3,
                'ignore_errors' => true,
                'header' => "Accept: text/plain\r\nUser-Agent: BaconDynDNS/1.0\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) {
            $errors[] = sprintf('Could not reach %s', $url);

            return null;
        }
        $ip = trim($raw);
        if ($expectVersion === 4 && self::isValidV4($ip) && !self::isDocumentationV4($ip)) {
            return $ip;
        }
        if ($expectVersion === 6 && self::isValidV6($ip) && !self::isDocumentationV6($ip)) {
            return $ip;
        }
        $errors[] = sprintf('Unexpected response from %s', parse_url($url, PHP_URL_HOST) ?: $url);

        return null;
    }
}
