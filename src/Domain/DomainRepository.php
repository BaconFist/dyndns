<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Domain;

use Baconfist\Dyndns\Database\Database;
use Baconfist\Dyndns\Support\AppError;
use Baconfist\Dyndns\Support\Hostname;
use Baconfist\Dyndns\Support\Ip;

/**
 * User zones: exact FQDNs under admin-allowed wildcards (e.g. foo.dyn.example.com).
 */
final class DomainRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly AllowedPatternRepository $allowedPatterns,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allForUser(?int $userId, bool $isAdmin): array
    {
        // Hide legacy wildcard rows (promoted to allowed_patterns)
        $wildcardFilter = " AND d.pattern NOT LIKE '*.%'";
        if ($isAdmin) {
            return $this->db->fetchAll(
                'SELECT d.*, u.email AS owner_email
                 FROM domains d
                 JOIN users u ON u.id = d.user_id
                 WHERE 1=1' . $wildcardFilter . '
                 ORDER BY d.pattern',
            );
        }

        return $this->db->fetchAll(
            'SELECT d.*, u.email AS owner_email
             FROM domains d
             JOIN users u ON u.id = d.user_id
             WHERE d.user_id = :uid' . $wildcardFilter . '
             ORDER BY d.pattern',
            ['uid' => $userId],
        );
    }

    public function findById(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM domains WHERE id = :id', ['id' => $id]);
    }

    public function findByPattern(string $pattern): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM domains WHERE pattern = :p',
            ['p' => strtolower(trim($pattern))],
        );
    }

    /**
     * Exact zone match (user domain = hostname).
     */
    public function findByHostname(string $hostname): ?array
    {
        return $this->findByPattern($hostname);
    }

    /**
     * @throws AppError
     * @return array<string, mixed>
     */
    public function create(int $userId, string $name, string $description = ''): array
    {
        $name = Hostname::normalize($name);
        if (!Hostname::isValidHostname($name)) {
            throw AppError::create(
                'domain.invalid_name',
                'Invalid domain name: "{name}"',
                ['name' => $name],
                [
                    'Use a concrete FQDN such as foo.dyn.example.com',
                    'Wildcards are configured by an admin, not here',
                ],
            );
        }

        $allowed = $this->allowedPatterns->findMatching($name);
        if ($allowed === null) {
            $examples = array_map(
                static fn (array $p): string => (string) $p['pattern'],
                array_slice($this->allowedPatterns->all(true), 0, 5),
            );
            throw AppError::create(
                'domain.not_allowed',
                '"{name}" is not under an allowed pattern',
                ['name' => $name],
                $examples === []
                    ? ['Ask an admin to add a wildcard like *.dyn.example.com']
                    : ['Allowed examples: ' . implode(', ', $examples)],
            );
        }

        if ($this->findByPattern($name) !== null) {
            throw AppError::create(
                'domain.duplicate',
                'Domain "{name}" already exists',
                ['name' => $name],
                ['Open the existing domain instead'],
            );
        }

        $this->db->query(
            'INSERT INTO domains (user_id, pattern, description) VALUES (:uid, :p, :d)',
            ['uid' => $userId, 'p' => $name, 'd' => $description],
        );

        return $this->findById((int) $this->db->lastInsertId()) ?? [];
    }

    public function update(int $id, string $description, bool $isActive): void
    {
        $this->db->query(
            'UPDATE domains SET description = :d, is_active = :a, updated_at = datetime(\'now\') WHERE id = :id',
            ['d' => $description, 'a' => $isActive ? 1 : 0, 'id' => $id],
        );
    }

    public function delete(int $id): void
    {
        $this->db->query('DELETE FROM domains WHERE id = :id', ['id' => $id]);
    }

    /**
     * Apply DynDNS addresses. Null = leave unchanged; empty string = clear that family.
     * IPv6-only (DS-Lite) is supported: set ipv6 and clear ipv4 with "".
     *
     * @return array{domain: array<string, mixed>, changed: bool, ipv4:?string, ipv6:?string, warnings:list<string>}
     * @throws AppError
     */
    public function applyUpdate(int $domainId, ?string $ipv4, ?string $ipv6, ?string $clientIp): array
    {
        $domain = $this->findById($domainId);
        if ($domain === null) {
            throw AppError::create('domain.missing', 'Domain not found', [], []);
        }
        if ($ipv4 !== null && $ipv4 !== '' && !Ip::isValidV4($ipv4)) {
            throw AppError::create('domain.bad_ipv4', 'Invalid IPv4 address', [], []);
        }
        if ($ipv6 !== null && $ipv6 !== '' && !Ip::isValidV6($ipv6)) {
            throw AppError::create('domain.bad_ipv6', 'Invalid IPv6 address', [], []);
        }

        $changed = false;
        $warnings = [];
        $newV4 = $domain['ipv4'] ?? null;
        $newV6 = $domain['ipv6'] ?? null;
        $v4Ts = $domain['last_ipv4_update'] ?? null;
        $v6Ts = $domain['last_ipv6_update'] ?? null;

        if ($ipv4 !== null) {
            if ($ipv4 === '') {
                if ($newV4 !== null && $newV4 !== '') {
                    $newV4 = null;
                    $v4Ts = gmdate('Y-m-d H:i:s');
                    $changed = true;
                }
            } elseif ($ipv4 !== ($domain['ipv4'] ?? null)) {
                $newV4 = $ipv4;
                $v4Ts = gmdate('Y-m-d H:i:s');
                $changed = true;
            }
        }
        if ($ipv6 !== null) {
            if ($ipv6 === '') {
                if ($newV6 !== null && $newV6 !== '') {
                    $newV6 = null;
                    $v6Ts = gmdate('Y-m-d H:i:s');
                    $changed = true;
                }
            } elseif ($ipv6 !== ($domain['ipv6'] ?? null)) {
                $newV6 = $ipv6;
                $v6Ts = gmdate('Y-m-d H:i:s');
                $changed = true;
            }
        }

        if ($newV4 !== null && $newV4 !== '' && Ip::isNonGlobalV4((string) $newV4)) {
            $warnings[] = 'IPv4 looks private/CGNAT — inbound via A may fail (typical for DS-Lite); prefer AAAA-only';
        }

        $this->db->query(
            'UPDATE domains SET
                ipv4 = :v4,
                ipv6 = :v6,
                last_ipv4_update = :v4ts,
                last_ipv6_update = :v6ts,
                last_update_at = datetime(\'now\'),
                last_update_ip = :cip,
                update_count = COALESCE(update_count, 0) + 1,
                updated_at = datetime(\'now\')
             WHERE id = :id',
            [
                'v4' => $newV4,
                'v6' => $newV6,
                'v4ts' => $v4Ts,
                'v6ts' => $v6Ts,
                'cip' => $clientIp,
                'id' => $domainId,
            ],
        );

        return [
            'domain' => $this->findById($domainId) ?? $domain,
            'changed' => $changed,
            'ipv4' => $newV4 !== null && $newV4 !== '' ? (string) $newV4 : null,
            'ipv6' => $newV6 !== null && $newV6 !== '' ? (string) $newV6 : null,
            'warnings' => $warnings,
        ];
    }

}

