<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Http;

use Baconfist\Dyndns\Database\Database;

/**
 * Database-backed sessions (ReactPHP has no PHP session module lifecycle).
 */
final class SessionStore
{
    public function __construct(
        private readonly Database $db,
        private readonly int $lifetimeSeconds,
    ) {
    }

    /**
     * @return array{id:string,user_id:int,data:array<string,mixed>}|null
     */
    public function load(string $sessionId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM sessions WHERE id = :id AND expires_at > datetime(\'now\')',
            ['id' => $sessionId],
        );
        if ($row === null) {
            return null;
        }

        /** @var array<string, mixed> $data */
        $data = json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR);

        return [
            'id' => $row['id'],
            'user_id' => (int) $row['user_id'],
            'data' => $data,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(int $userId, array $data = []): string
    {
        $id = bin2hex(random_bytes(32));
        $expires = gmdate('Y-m-d H:i:s', time() + $this->lifetimeSeconds);
        $this->db->query(
            'INSERT INTO sessions (id, user_id, data, expires_at) VALUES (:id, :uid, :data, :exp)',
            [
                'id' => $id,
                'uid' => $userId,
                'data' => json_encode($data, JSON_THROW_ON_ERROR),
                'exp' => $expires,
            ],
        );

        return $id;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function save(string $sessionId, array $data): void
    {
        $expires = gmdate('Y-m-d H:i:s', time() + $this->lifetimeSeconds);
        $this->db->query(
            'UPDATE sessions SET data = :data, expires_at = :exp WHERE id = :id',
            [
                'data' => json_encode($data, JSON_THROW_ON_ERROR),
                'exp' => $expires,
                'id' => $sessionId,
            ],
        );
    }

    public function destroy(string $sessionId): void
    {
        $this->db->query('DELETE FROM sessions WHERE id = :id', ['id' => $sessionId]);
    }

    public function destroyForUser(int $userId): void
    {
        $this->db->query('DELETE FROM sessions WHERE user_id = :uid', ['uid' => $userId]);
    }

    public function gc(): void
    {
        $this->db->query('DELETE FROM sessions WHERE expires_at <= datetime(\'now\')');
    }
}
