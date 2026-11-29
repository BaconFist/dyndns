<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\User;

use Baconfist\Dyndns\Database\Database;
use Baconfist\Dyndns\Support\AppError;
use Psr\Log\LoggerInterface;

/**
 * User persistence and bootstrap admin creation.
 */
final class UserRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function db(): Database
    {
        return $this->db;
    }

    /**
     * True when $value is already a bcrypt hash (cost + 22-char salt + 31-char hash).
     */
    public static function isBcryptHash(string $value): bool
    {
        return (bool) preg_match('/^\$2[aby]?\$\d{2}\$[.\/A-Za-z0-9]{53}$/', $value);
    }

    public function ensureBootstrapAdmin(
        string $email,
        string $passwordHash,
        LoggerInterface $logger,
        string $locale = 'en',
    ): void {
        $count = (int) ($this->db->fetchOne('SELECT COUNT(*) AS c FROM users')['c'] ?? 0);
        if ($count > 0) {
            return;
        }

        if (!self::isBcryptHash($passwordHash)) {
            throw new \RuntimeException(
                'ADMIN_PASSWORD must be a bcrypt hash, not plaintext. '
                . 'Generate one with: php -r \'echo password_hash("your-password", PASSWORD_BCRYPT, ["cost" => 12]), PHP_EOL;\' '
                . 'or https://bcrypt-generator.com (cost 12). '
                . 'In .env / Docker Compose escape each $ as $$.',
            );
        }

        $this->create([
            'email' => $email,
            'password' => $passwordHash,
            'display_name' => 'Administrator',
            'role' => 'admin',
            'locale' => $locale,
        ]);
        $logger->warning('Bootstrap admin created for {email} — change the password immediately', [
            'email' => $email,
        ]);
    }

    /**
     * Apply ADMIN_PASSWORD from the environment to an existing admin (by ADMIN_EMAIL).
     * No-op when the hash already matches. Returns the user id when updated, otherwise null.
     */
    public function syncAdminPasswordFromEnv(
        string $email,
        string $passwordHash,
        LoggerInterface $logger,
    ): ?int {
        if (!self::isBcryptHash($passwordHash)) {
            throw new \RuntimeException(
                'ADMIN_PASSWORD must be a bcrypt hash, not plaintext. '
                . 'Generate one with: php -r \'echo password_hash("your-password", PASSWORD_BCRYPT, ["cost" => 12]), PHP_EOL;\' '
                . 'or https://bcrypt-generator.com (cost 12). '
                . 'In .env / Docker Compose escape each $ as $$.',
            );
        }

        $defaultHash = '$2a$12$tC3Zu17FU6eLgfjBCBZa2uAzraigj4nwbx3xZc24tby8X8R.l4cy6';
        if ($passwordHash === $defaultHash && getenv('ALLOW_DEFAULT_ADMIN') !== '1') {
            $logger->warning(
                'ADMIN_PASSWORD is still the default “changeme” hash — not applying to existing admin {email}',
                ['email' => $email],
            );

            return null;
        }

        $user = $this->findByEmail($email);
        if ($user === null) {
            $logger->warning('ADMIN_EMAIL {email} not found — password not synced from env', [
                'email' => $email,
            ]);

            return null;
        }
        if (($user['role'] ?? '') !== 'admin') {
            $logger->warning('ADMIN_EMAIL {email} exists but is not an admin — password not synced', [
                'email' => $email,
            ]);

            return null;
        }
        if (hash_equals((string) $user['password_hash'], $passwordHash)) {
            return null;
        }

        $id = (int) $user['id'];
        $this->update($id, [
            'password_hash' => $passwordHash,
            'failed_logins' => 0,
            'locked_until' => null,
        ]);
        $logger->warning('Admin password for {email} updated from ADMIN_PASSWORD (.env)', [
            'email' => $email,
        ]);

        return $id;
    }

    /**
     * @param array{email:string,password:string,display_name?:string,role?:string,locale?:string,is_active?:bool} $data
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $password = (string) $data['password'];
        // Bootstrap may pass a ready bcrypt hash; UI-created users send plaintext.
        $hash = self::isBcryptHash($password)
            ? $password
            : password_hash($password, PASSWORD_DEFAULT);

        $token = bin2hex(random_bytes(24));
        $this->db->query(
            'INSERT INTO users (email, password_hash, display_name, role, is_active, update_token, locale)
             VALUES (:email, :hash, :name, :role, :active, :token, :locale)',
            [
                'email' => strtolower(trim($data['email'])),
                'hash' => $hash,
                'name' => $data['display_name'] ?? '',
                'role' => $data['role'] ?? 'user',
                'active' => ($data['is_active'] ?? true) ? 1 : 0,
                'token' => $token,
                'locale' => $data['locale'] ?? 'en',
            ],
        );

        return $this->findById((int) $this->db->lastInsertId()) ?? [];
    }

    public function findById(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM users WHERE id = :id', ['id' => $id]);
    }

    public function findByEmail(string $email): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM users WHERE email = :email',
            ['email' => strtolower(trim($email))],
        );
    }

    public function findByUpdateToken(string $token): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM users WHERE update_token = :t AND is_active = 1',
            ['t' => $token],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db->fetchAll('SELECT * FROM users ORDER BY email');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): void
    {
        $fields = [];
        $params = ['id' => $id];
        $map = [
            'email' => 'email',
            'display_name' => 'display_name',
            'role' => 'role',
            'locale' => 'locale',
            'totp_secret' => 'totp_secret',
            'is_active' => 'is_active',
            'totp_enabled' => 'totp_enabled',
            'failed_logins' => 'failed_logins',
            'locked_until' => 'locked_until',
            'update_token' => 'update_token',
            'password_hash' => 'password_hash',
        ];
        foreach ($map as $key => $column) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $fields[] = "$column = :$key";
            $value = $data[$key];
            if (in_array($key, ['is_active', 'totp_enabled', 'failed_logins'], true) && is_bool($value)) {
                $value = $value ? 1 : 0;
            }
            if ($key === 'email' && is_string($value)) {
                $value = strtolower(trim($value));
            }
            $params[$key] = $value;
        }
        if ($fields === []) {
            return;
        }
        $fields[] = "updated_at = datetime('now')";
        $this->db->query('UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = :id', $params);
    }

    public function setPassword(int $id, string $password): void
    {
        $this->update($id, ['password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
    }

    public function regenerateUpdateToken(int $id): string
    {
        $token = bin2hex(random_bytes(24));
        $this->update($id, ['update_token' => $token]);

        return $token;
    }

    /**
     * @throws AppError
     */
    public function delete(int $id): void
    {
        $user = $this->findById($id);
        if ($user === null) {
            throw AppError::create('user.missing', 'User not found', [], [], 404);
        }
        if (($user['role'] ?? '') === 'admin') {
            throw AppError::create(
                'user.admin_delete',
                'Admin accounts cannot be deleted',
                [],
                ['Demote the user to role “user” first, or disable the account instead'],
                422,
            );
        }
        $this->db->query('DELETE FROM users WHERE id = :id', ['id' => $id]);
    }

    public function count(): int
    {
        return (int) ($this->db->fetchOne('SELECT COUNT(*) AS c FROM users')['c'] ?? 0);
    }
}
