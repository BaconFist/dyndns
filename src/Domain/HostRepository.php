<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Domain;

use Baconfist\Dyndns\Database\Database;
use Baconfist\Dyndns\Support\AppError;
use Baconfist\Dyndns\Support\Hostname;

/**
 * Concrete hostnames (FQDNs) that hold current A/AAAA addresses.
 */
final class HostRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allForUser(?int $userId, bool $isAdmin): array
    {
        if ($isAdmin) {
            return $this->db->fetchAll(
                'SELECT h.*, d.pattern AS domain_pattern, u.email AS owner_email
                 FROM hosts h
                 JOIN domains d ON d.id = h.domain_id
                 JOIN users u ON u.id = h.user_id
                 ORDER BY h.hostname',
            );
        }

        return $this->db->fetchAll(
            'SELECT h.*, d.pattern AS domain_pattern, u.email AS owner_email
             FROM hosts h
             JOIN domains d ON d.id = h.domain_id
             JOIN users u ON u.id = h.user_id
             WHERE h.user_id = :uid
             ORDER BY h.hostname',
            ['uid' => $userId],
        );
    }

    public function findById(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM hosts WHERE id = :id', ['id' => $id]);
    }

    public function findByHostname(string $hostname): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM hosts WHERE hostname = :h',
            ['h' => Hostname::normalize($hostname)],
        );
    }

    /**
     * Used by the authoritative DNS server.
     *
     * @return list<array<string, mixed>>
     */
    public function findActiveByHostname(string $hostname): array
    {
        $host = $this->db->fetchOne(
            'SELECT * FROM hosts WHERE hostname = :h AND is_active = 1',
            ['h' => Hostname::normalize($hostname)],
        );

        return $host === null ? [] : [$host];
    }

    /**
     * @throws AppError
     * @return array<string, mixed>
     */
    public function create(int $userId, int $domainId, string $hostname): array
    {
        $hostname = Hostname::normalize($hostname);
        if (!Hostname::isValidHostname($hostname)) {
            throw AppError::create(
                'host.invalid',
                'Invalid hostname: "{hostname}"',
                ['hostname' => $hostname],
                [
                    'Use a fully-qualified domain name, e.g. router.example.com',
                    'Do not include a trailing dot or protocol (https://)',
                ],
            );
        }

        $domain = $this->db->fetchOne('SELECT * FROM domains WHERE id = :id', ['id' => $domainId]);
        if ($domain === null) {
            throw AppError::create(
                'host.domain_missing',
                'Domain #{id} does not exist',
                ['id' => (string) $domainId],
                ['Create a domain pattern first, then add hosts under it'],
            );
        }

        if (!Hostname::matchesPattern($hostname, $domain['pattern'])) {
            throw AppError::create(
                'host.pattern_mismatch',
                'Hostname "{hostname}" does not match domain pattern "{pattern}"',
                ['hostname' => $hostname, 'pattern' => $domain['pattern']],
                [
                    'For pattern *.example.com use hosts like a.example.com or b.example.com',
                    'For an exact pattern, the hostname must equal the pattern',
                ],
            );
        }

        if ($this->findByHostname($hostname) !== null) {
            throw AppError::create(
                'host.duplicate',
                'Hostname "{hostname}" already exists',
                ['hostname' => $hostname],
                ['Open the existing host and update its addresses instead'],
            );
        }

        $this->db->query(
            'INSERT INTO hosts (domain_id, user_id, hostname) VALUES (:did, :uid, :h)',
            ['did' => $domainId, 'uid' => $userId, 'h' => $hostname],
        );

        return $this->findById((int) $this->db->lastInsertId()) ?? [];
    }

    public function delete(int $id): void
    {
        $this->db->query('DELETE FROM hosts WHERE id = :id', ['id' => $id]);
    }

    /**
     * Apply an IP update and bump counters / timestamps.
     *
     * @return array{host: array<string, mixed>, changed: bool, ipv4:?string, ipv6:?string}
     */
    public function applyUpdate(int $hostId, ?string $ipv4, ?string $ipv6, ?string $clientIp): array
    {
        $host = $this->findById($hostId);
        if ($host === null) {
            throw AppError::create('host.missing', 'Host not found', [], ['Re-create the hostname in the web UI']);
        }

        $changed = false;
        $newV4 = $host['ipv4'];
        $newV6 = $host['ipv6'];
        $v4Ts = $host['last_ipv4_update'];
        $v6Ts = $host['last_ipv6_update'];

        if ($ipv4 !== null && $ipv4 !== '' && $ipv4 !== $host['ipv4']) {
            $newV4 = $ipv4;
            $v4Ts = gmdate('Y-m-d H:i:s');
            $changed = true;
        }
        if ($ipv6 !== null && $ipv6 !== '' && $ipv6 !== $host['ipv6']) {
            $newV6 = $ipv6;
            $v6Ts = gmdate('Y-m-d H:i:s');
            $changed = true;
        }

        // Touch last_update even when unchanged (good for "still alive" monitoring)
        $this->db->query(
            'UPDATE hosts SET
                ipv4 = :v4,
                ipv6 = :v6,
                last_ipv4_update = :v4ts,
                last_ipv6_update = :v6ts,
                last_update_at = datetime(\'now\'),
                last_update_ip = :cip,
                update_count = update_count + 1,
                updated_at = datetime(\'now\')
             WHERE id = :id',
            [
                'v4' => $newV4,
                'v6' => $newV6,
                'v4ts' => $v4Ts,
                'v6ts' => $v6Ts,
                'cip' => $clientIp,
                'id' => $hostId,
            ],
        );

        return [
            'host' => $this->findById($hostId) ?? $host,
            'changed' => $changed,
            'ipv4' => $newV4,
            'ipv6' => $newV6,
        ];
    }

    public function count(): int
    {
        return (int) ($this->db->fetchOne('SELECT COUNT(*) AS c FROM hosts')['c'] ?? 0);
    }
}
