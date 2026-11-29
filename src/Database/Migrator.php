<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Database;

use Psr\Log\LoggerInterface;

/**
 * Idempotent schema bootstrap for SQLite.
 */
final class Migrator
{
    public function __construct(
        private readonly Database $db,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function migrate(): void
    {
        $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS schema_migrations (
    version INTEGER PRIMARY KEY,
    applied_at TEXT NOT NULL DEFAULT (datetime('now'))
);
SQL);

        $migrations = [
            1 => $this->v1(...),
            2 => $this->v2(...),
            3 => $this->v3(...),
            4 => $this->v4(...),
        ];

        foreach ($migrations as $version => $callback) {
            $exists = $this->db->fetchOne(
                'SELECT version FROM schema_migrations WHERE version = :v',
                ['v' => $version],
            );
            if ($exists !== null) {
                continue;
            }
            $this->logger->info('Applying migration v{version}', ['version' => $version]);
            $this->db->transaction(function () use ($callback, $version): void {
                $callback();
                $this->db->query(
                    'INSERT INTO schema_migrations (version) VALUES (:v)',
                    ['v' => $version],
                );
            });
        }
    }

    private function v1(): void
    {
        $this->db->exec(<<<'SQL'
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL UNIQUE COLLATE NOCASE,
    password_hash TEXT NOT NULL,
    display_name TEXT NOT NULL DEFAULT '',
    role TEXT NOT NULL DEFAULT 'user' CHECK (role IN ('admin', 'user')),
    is_active INTEGER NOT NULL DEFAULT 1,
    totp_secret TEXT NULL,
    totp_enabled INTEGER NOT NULL DEFAULT 0,
    update_token TEXT NOT NULL UNIQUE,
    locale TEXT NOT NULL DEFAULT 'en',
    failed_logins INTEGER NOT NULL DEFAULT 0,
    locked_until TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE sessions (
    id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    data TEXT NOT NULL DEFAULT '{}',
    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE password_resets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash TEXT NOT NULL UNIQUE,
    expires_at TEXT NOT NULL,
    used_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE domains (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    pattern TEXT NOT NULL UNIQUE COLLATE NOCASE,
    description TEXT NOT NULL DEFAULT '',
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE hosts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id INTEGER NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    hostname TEXT NOT NULL UNIQUE COLLATE NOCASE,
    ipv4 TEXT NULL,
    ipv6 TEXT NULL,
    last_ipv4_update TEXT NULL,
    last_ipv6_update TEXT NULL,
    last_update_at TEXT NULL,
    last_update_ip TEXT NULL,
    update_count INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE update_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    host_id INTEGER NULL REFERENCES hosts(id) ON DELETE SET NULL,
    user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    hostname TEXT NOT NULL,
    ipv4 TEXT NULL,
    ipv6 TEXT NULL,
    status TEXT NOT NULL,
    message TEXT NOT NULL DEFAULT '',
    client_ip TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE settings (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX idx_hosts_domain ON hosts(domain_id);
CREATE INDEX idx_hosts_user ON hosts(user_id);
CREATE INDEX idx_domains_user ON domains(user_id);
CREATE INDEX idx_update_logs_created ON update_logs(created_at);
CREATE INDEX idx_sessions_expires ON sessions(expires_at);
SQL);
    }

    /**
     * Runtime state that previously lived on disk (pending 2FA, i18n overrides, rate limits).
     */
    private function v2(): void
    {
        $this->db->exec(<<<'SQL'
CREATE TABLE pending_logins (
    token_hash TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE translation_catalogs (
    locale TEXT PRIMARY KEY,
    content TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE rate_limits (
    bucket_key TEXT PRIMARY KEY,
    hits INTEGER NOT NULL DEFAULT 0,
    window_start TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX idx_pending_logins_expires ON pending_logins(expires_at);
CREATE INDEX idx_rate_limits_window ON rate_limits(window_start);
SQL);
    }

    /**
     * Static zone records (MX/TXT/CNAME/…) answered by the authoritative DNS server.
     */
    private function v3(): void
    {
        $this->db->exec(<<<'SQL'
CREATE TABLE dns_records (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id INTEGER NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    fqdn TEXT NOT NULL COLLATE NOCASE,
    type TEXT NOT NULL CHECK (type IN ('A', 'AAAA', 'MX', 'TXT', 'CNAME', 'NS')),
    content TEXT NOT NULL,
    priority INTEGER NULL,
    ttl INTEGER NOT NULL DEFAULT 300,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX idx_dns_records_domain ON dns_records(domain_id);
CREATE INDEX idx_dns_records_fqdn ON dns_records(fqdn);
CREATE INDEX idx_dns_records_fqdn_type ON dns_records(fqdn, type);
SQL);
    }

    /**
     * Allowed wildcards (admin) + DynDNS IPs on user domains (merged hosts workflow).
     */
    private function v4(): void
    {
        $this->db->exec(<<<'SQL'
CREATE TABLE allowed_patterns (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    pattern TEXT NOT NULL UNIQUE COLLATE NOCASE,
    description TEXT NOT NULL DEFAULT '',
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX idx_allowed_patterns_active ON allowed_patterns(is_active);
SQL);

        // SQLite: add IP columns to domains (idempotent-ish — ignore if re-run fails via migration version)
        foreach ([
            'ALTER TABLE domains ADD COLUMN ipv4 TEXT NULL',
            'ALTER TABLE domains ADD COLUMN ipv6 TEXT NULL',
            'ALTER TABLE domains ADD COLUMN last_ipv4_update TEXT NULL',
            'ALTER TABLE domains ADD COLUMN last_ipv6_update TEXT NULL',
            'ALTER TABLE domains ADD COLUMN last_update_at TEXT NULL',
            'ALTER TABLE domains ADD COLUMN last_update_ip TEXT NULL',
            'ALTER TABLE domains ADD COLUMN update_count INTEGER NOT NULL DEFAULT 0',
        ] as $sql) {
            try {
                $this->db->exec($sql);
            } catch (\Throwable) {
                // column may already exist on partial upgrades
            }
        }

        // Promote existing wildcard domains to allowed patterns, then deactivate them
        $wildcards = $this->db->fetchAll(
            "SELECT pattern, description FROM domains WHERE pattern LIKE '*.%'",
        );
        foreach ($wildcards as $row) {
            $this->db->query(
                'INSERT OR IGNORE INTO allowed_patterns (pattern, description) VALUES (:p, :d)',
                ['p' => $row['pattern'], 'd' => $row['description'] ?? ''],
            );
        }
        $this->db->exec("UPDATE domains SET is_active = 0 WHERE pattern LIKE '*.%'");

        // Copy host IPs onto matching exact domains (pattern = hostname)
        $this->db->exec(<<<'SQL'
UPDATE domains
SET
    ipv4 = (SELECT h.ipv4 FROM hosts h WHERE h.hostname = domains.pattern LIMIT 1),
    ipv6 = (SELECT h.ipv6 FROM hosts h WHERE h.hostname = domains.pattern LIMIT 1),
    last_ipv4_update = (SELECT h.last_ipv4_update FROM hosts h WHERE h.hostname = domains.pattern LIMIT 1),
    last_ipv6_update = (SELECT h.last_ipv6_update FROM hosts h WHERE h.hostname = domains.pattern LIMIT 1),
    last_update_at = (SELECT h.last_update_at FROM hosts h WHERE h.hostname = domains.pattern LIMIT 1),
    last_update_ip = (SELECT h.last_update_ip FROM hosts h WHERE h.hostname = domains.pattern LIMIT 1),
    update_count = COALESCE((SELECT h.update_count FROM hosts h WHERE h.hostname = domains.pattern LIMIT 1), 0)
WHERE EXISTS (SELECT 1 FROM hosts h WHERE h.hostname = domains.pattern)
SQL);
    }
}
