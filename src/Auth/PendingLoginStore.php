<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Auth;

use Baconfist\Dyndns\Database\Database;
use Baconfist\Dyndns\Security\Secret;

/**
 * Short-lived 2FA challenges stored in SQLite (user id only — never the password).
 */
final class PendingLoginStore
{
    private const TTL_SECONDS = 300;

    public function __construct(
        private readonly Database $db,
        private readonly Secret $secret,
    ) {
    }

    public function create(int $userId): string
    {
        $this->gc();
        $token = bin2hex(random_bytes(24));
        $this->db->query(
            'INSERT INTO pending_logins (token_hash, user_id, expires_at) VALUES (:h, :uid, :exp)',
            [
                'h' => $this->secret->hashToken($token),
                'uid' => $userId,
                'exp' => gmdate('Y-m-d H:i:s', time() + self::TTL_SECONDS),
            ],
        );

        return $token;
    }

    public function consume(string $token): ?int
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }

        $hash = $this->secret->hashToken($token);
        $row = $this->db->fetchOne(
            'SELECT * FROM pending_logins WHERE token_hash = :h AND expires_at > datetime(\'now\')',
            ['h' => $hash],
        );
        if ($row === null) {
            return null;
        }

        $this->db->query('DELETE FROM pending_logins WHERE token_hash = :h', ['h' => $hash]);

        return (int) $row['user_id'];
    }

    public function gc(): void
    {
        $this->db->query('DELETE FROM pending_logins WHERE expires_at <= datetime(\'now\')');
    }
}
