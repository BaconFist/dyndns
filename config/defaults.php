<?php

declare(strict_types=1);

/**
 * Built-in defaults. Environment variables and database settings override these.
 * Every key that appears in the web UI also lives here so a fresh install boots cleanly.
 *
 * Override-Reihenfolge (später gewinnt):
 *   1. Diese Datei
 *   2. Umgebungsvariablen / .env / docker-compose
 *   3. Einträge in der Tabelle `settings` (Web-UI → Settings)
 */
return [
    // --- Allgemeine App-Metadaten -------------------------------------------
    'app' => [
        // Anzeigename (Browser-Titel, 2FA-Issuer, E-Mails)
        'name' => 'Bacon DynDNS',
        // production | development
        'env' => getenv('APP_ENV') ?: 'production',
        // Öffentliche Basis-URL ohne trailing slash
        'url' => rtrim(getenv('APP_URL') ?: 'http://localhost:8080', '/'),
        // Cookie-/Token-Geheimnis
        'secret' => getenv('APP_SECRET') ?: 'dev-insecure-secret-change-me',
        // Fallback-Locale wenn User keine eigene hat
        'default_locale' => getenv('DEFAULT_LOCALE') ?: 'en',
        // Bekannte Locales (Ordner unter resources/translations/{locale}/)
        'available_locales' => ['en', 'de'],
        'timezone' => getenv('TZ') ?: 'UTC',
        // Session-Gültigkeit in Sekunden (DB-Sessions)
        'session_lifetime' => 86400, // 24h
        // Gültigkeit von Passwort-Reset-Links
        'password_reset_ttl' => 3600, // 1h
    ],

    // --- ReactPHP HTTP-Server (Web-UI + /nic/update) ------------------------
    'http' => [
        'host' => getenv('HTTP_HOST') ?: '0.0.0.0',
        'port' => (int) (getenv('HTTP_PORT') ?: 8080),
    ],

    // --- Authoritativer DNS-Server ------------------------------------------
    'dns' => [
        'host' => getenv('DNS_HOST') ?: '0.0.0.0',
        'port' => (int) (getenv('DNS_PORT') ?: 53),
        // Standard-TTL für A/AAAA-Antworten (auch in Settings änderbar)
        'ttl' => 60,
        'soa_refresh' => 3600,
        'soa_retry' => 600,
        'soa_expire' => 86400,
        'soa_minimum' => 60,
        // Hostname des Nameservers, der in DNS-Setup-Hinweisen der UI erscheint
        // z. B. ns1.example.com — leer = Platzhalter in der UI
        'nameserver_hostname' => '',
    ],

    // --- Persistenz ---------------------------------------------------------
    'database' => [
        // SQLite-Pfad; unter Docker typisch /app/data/dyndns.sqlite
        'path' => getenv('DB_PATH') ?: dirname(__DIR__) . '/data/dyndns.sqlite',
    ],

    // --- Mail (Passwort vergessen / Testmail) — Feintuning in der Web-UI ----
    'mail' => [
        'enabled' => false,
        // Symfony Mailer DSN, z. B. smtp://user:pass@smtp.example.com:587
        'dsn' => 'smtp://localhost:25',
        'from_address' => 'noreply@example.com',
        'from_name' => 'Bacon DynDNS',
    ],

    // --- Sicherheit ---------------------------------------------------------
    'security' => [
        // Fehlversuche bis temporärer Lock
        'max_login_attempts' => 5,
        // Lock-Dauer in Sekunden
        'lockout_seconds' => 900,
        // Max. Update-Requests pro Minute und Token (Reserve für künftiges Rate-Limit)
        'update_rate_limit' => 60,
    ],

    // --- Bootstrap-Admin (nur bei leerer users-Tabelle) ---------------------
    // ADMIN_PASSWORD must be a bcrypt hash (default = hash of "changeme").
    // Generate: php -r 'echo password_hash("secret", PASSWORD_BCRYPT, ["cost"=>12]), PHP_EOL;'
    // Or https://bcrypt-generator.com — in .env escape $ as $$ for Docker Compose.
    'admin' => [
        'email' => getenv('ADMIN_EMAIL') ?: 'admin@example.com',
        'password' => (($p = getenv('ADMIN_PASSWORD')) !== false && $p !== '')
            ? $p
            : '$2a$12$tC3Zu17FU6eLgfjBCBZa2uAzraigj4nwbx3xZc24tby8X8R.l4cy6',
    ],

    // --- Logging (stdout = docker compose logs; file = UI system log) ------
    'logging' => [
        'level' => getenv('LOG_LEVEL') ?: 'info',
        'file' => getenv('LOG_FILE') ?: dirname(__DIR__) . '/data/app.log',
    ],
];
