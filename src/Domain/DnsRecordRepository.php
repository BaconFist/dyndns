<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Domain;

use Baconfist\Dyndns\Database\Database;
use Baconfist\Dyndns\Support\AppError;
use Baconfist\Dyndns\Support\Hostname;
use Baconfist\Dyndns\Support\Ip;

/**
 * Static DNS records for a delegated zone (MX, TXT, CNAME, fixed A/AAAA, NS).
 */
final class DnsRecordRepository
{
    public const TYPES = ['A', 'AAAA', 'MX', 'TXT', 'CNAME', 'NS'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forDomain(int $domainId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM dns_records WHERE domain_id = :id ORDER BY type, name, priority, id',
            ['id' => $domainId],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forFqdn(string $fqdn, ?string $type = null): array
    {
        $fqdn = Hostname::normalize($fqdn);
        if ($type === null) {
            return $this->db->fetchAll(
                'SELECT * FROM dns_records WHERE fqdn = :f ORDER BY type, priority, id',
                ['f' => $fqdn],
            );
        }

        return $this->db->fetchAll(
            'SELECT * FROM dns_records WHERE fqdn = :f AND type = :t ORDER BY priority, id',
            ['f' => $fqdn, 't' => strtoupper($type)],
        );
    }

    public function findById(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM dns_records WHERE id = :id', ['id' => $id]);
    }

    /**
     * @throws AppError
     * @return array<string, mixed>
     */
    public function create(
        int $domainId,
        string $zone,
        string $name,
        string $type,
        string $content,
        ?int $priority = null,
        int $ttl = 300,
    ): array {
        $type = strtoupper(trim($type));
        if (!in_array($type, self::TYPES, true)) {
            throw AppError::create(
                'dns.bad_type',
                'Unsupported record type: {type}',
                ['type' => $type],
                ['Allowed: ' . implode(', ', self::TYPES)],
            );
        }

        $name = $this->normalizeRelativeName($name);
        $content = trim($content);
        $fqdn = Hostname::fqdnFromRelative($zone, $name);
        $ttl = max(60, min(86400, $ttl));

        $this->validateContent($type, $content, $priority);

        if ($type === 'MX') {
            $priority = $priority ?? 10;
            $content = Hostname::normalize($content);
        } elseif (in_array($type, ['CNAME', 'NS'], true)) {
            $content = Hostname::normalize($content);
            $priority = null;
        } elseif ($type === 'TXT') {
            $priority = null;
        } else {
            $priority = null;
        }

        $this->db->query(
            'INSERT INTO dns_records (domain_id, name, fqdn, type, content, priority, ttl)
             VALUES (:did, :n, :f, :t, :c, :p, :ttl)',
            [
                'did' => $domainId,
                'n' => $name,
                'f' => $fqdn,
                't' => $type,
                'c' => $content,
                'p' => $priority,
                'ttl' => $ttl,
            ],
        );

        return $this->findById((int) $this->db->lastInsertId()) ?? [];
    }

    public function delete(int $id): void
    {
        $this->db->query('DELETE FROM dns_records WHERE id = :id', ['id' => $id]);
    }

    private function normalizeRelativeName(string $name): string
    {
        $name = strtolower(trim($name));
        $name = rtrim($name, '.');
        if ($name === '' || $name === '@') {
            return '@';
        }
        // Allow underscore labels (DKIM/DMARC) and wildcards in left-most label only for static? keep simple
        if (!preg_match('/^(?:\*?|(?:_?[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?))(?:\.(?:_?[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?))*$/', $name)) {
            throw AppError::create(
                'dns.bad_name',
                'Invalid record name: {name}',
                ['name' => $name],
                [
                    'Use @ for the zone apex',
                    'Or a relative name like mail, _dmarc, or default._domainkey',
                ],
            );
        }

        return $name;
    }

    private function validateContent(string $type, string $content, ?int $priority): void
    {
        if ($content === '') {
            throw AppError::create('dns.empty_content', 'Record value must not be empty', [], []);
        }

        match ($type) {
            'A' => Ip::isValidV4($content) || throw AppError::create(
                'dns.bad_a',
                'A records need an IPv4 address',
                [],
                ['Example: 203.0.113.10'],
            ),
            'AAAA' => Ip::isValidV6($content) || throw AppError::create(
                'dns.bad_aaaa',
                'AAAA records need an IPv6 address',
                [],
                ['Example: 2001:db8::1'],
            ),
            'MX' => Hostname::isValidHostname($content) || throw AppError::create(
                'dns.bad_mx',
                'MX target must be a hostname',
                [],
                ['Example: mail.dyn.example.com — also create an A/AAAA (host or static) for that name'],
            ),
            'CNAME', 'NS' => Hostname::isValidHostname($content) || throw AppError::create(
                'dns.bad_hostname',
                'Value must be a hostname',
                [],
                [],
            ),
            'TXT' => strlen($content) <= 2048 || throw AppError::create(
                'dns.txt_long',
                'TXT value is too long (max 2048 characters)',
                [],
                [],
            ),
            default => null,
        };

        if ($type === 'MX' && $priority !== null && ($priority < 0 || $priority > 65535)) {
            throw AppError::create('dns.bad_priority', 'MX priority must be 0–65535', [], []);
        }
    }
}
