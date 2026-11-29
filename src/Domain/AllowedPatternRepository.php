<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Domain;

use Baconfist\Dyndns\Database\Database;
use Baconfist\Dyndns\Support\AppError;
use Baconfist\Dyndns\Support\Hostname;

/**
 * Admin-configured wildcards that users may create concrete domains under.
 */
final class AllowedPatternRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(bool $activeOnly = false): array
    {
        $sql = 'SELECT * FROM allowed_patterns';
        if ($activeOnly) {
            $sql .= ' WHERE is_active = 1';
        }
        $sql .= ' ORDER BY pattern';

        return $this->db->fetchAll($sql);
    }

    public function findById(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM allowed_patterns WHERE id = :id', ['id' => $id]);
    }

    /**
     * @throws AppError
     * @return array<string, mixed>
     */
    public function create(string $pattern, string $description = ''): array
    {
        $pattern = Hostname::normalizePattern($pattern);
        if (!str_starts_with($pattern, '*.') || !Hostname::isValidPattern($pattern)) {
            throw AppError::create(
                'pattern.invalid',
                'Allowed patterns must be wildcards like *.dyn.example.com',
                [],
                ['Users then create concrete names such as foo.dyn.example.com'],
            );
        }
        $exists = $this->db->fetchOne('SELECT id FROM allowed_patterns WHERE pattern = :p', ['p' => $pattern]);
        if ($exists !== null) {
            throw AppError::create('pattern.duplicate', 'Pattern already exists', [], []);
        }
        $this->db->query(
            'INSERT INTO allowed_patterns (pattern, description) VALUES (:p, :d)',
            ['p' => $pattern, 'd' => $description],
        );

        return $this->findById((int) $this->db->lastInsertId()) ?? [];
    }

    public function update(int $id, string $description, bool $isActive): void
    {
        $this->db->query(
            'UPDATE allowed_patterns SET description = :d, is_active = :a, updated_at = datetime(\'now\') WHERE id = :id',
            ['d' => $description, 'a' => $isActive ? 1 : 0, 'id' => $id],
        );
    }

    public function delete(int $id): void
    {
        $this->db->query('DELETE FROM allowed_patterns WHERE id = :id', ['id' => $id]);
    }

    /**
     * Return the best matching active allowed pattern for a concrete hostname, or null.
     */
    public function findMatching(string $hostname): ?array
    {
        $hostname = Hostname::normalize($hostname);
        $patterns = $this->all(true);
        usort($patterns, static fn (array $a, array $b): int => strlen((string) $b['pattern']) <=> strlen((string) $a['pattern']));
        foreach ($patterns as $row) {
            if (Hostname::matchesPattern($hostname, (string) $row['pattern'])) {
                return $row;
            }
        }

        return null;
    }
}
