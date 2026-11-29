<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Settings;

use Baconfist\Dyndns\Database\Database;

/**
 * Key/value settings persisted in SQLite and editable from the web UI.
 */
final class SettingsRepository
{
    /** @var array<string, string>|null */
    private ?array $cache = null;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, string> $defaults
     */
    public function seedDefaults(array $defaults): void
    {
        foreach ($defaults as $key => $value) {
            $exists = $this->db->fetchOne('SELECT key FROM settings WHERE key = :k', ['k' => $key]);
            if ($exists === null) {
                $this->db->query(
                    'INSERT INTO settings (key, value) VALUES (:k, :v)',
                    ['k' => $key, 'v' => (string) $value],
                );
            }
        }
        $this->cache = null;
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $all = $this->all();

        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $value = $this->get($key);
        if ($value === null) {
            return $default;
        }

        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    public function getInt(string $key, int $default = 0): int
    {
        $value = $this->get($key);

        return $value === null || $value === '' ? $default : (int) $value;
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $rows = $this->db->fetchAll('SELECT key, value FROM settings ORDER BY key');
        $out = [];
        foreach ($rows as $row) {
            $out[$row['key']] = $row['value'];
        }
        $this->cache = $out;

        return $out;
    }

    public function set(string $key, string $value): void
    {
        $this->db->query(
            'INSERT INTO settings (key, value, updated_at) VALUES (:k, :v, datetime(\'now\'))
             ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
            ['k' => $key, 'v' => $value],
        );
        $this->cache = null;
    }

    /**
     * @param array<string, string> $values
     */
    public function setMany(array $values): void
    {
        $this->db->transaction(function () use ($values): void {
            foreach ($values as $key => $value) {
                $this->set($key, $value);
            }
        });
    }
}
