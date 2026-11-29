# DynDNS Server

Self-hosted DynDNS with a **ReactPHP** HTTP + authoritative DNS server, SQLite storage, and a configuration web UI (EN/DE).

TLS is expected from an external reverse proxy (e.g. Nginx Proxy Manager).

## Features

- Update IPv4 and IPv6 via `/nic/update` (token or HTTP Basic)
- Domain patterns: `*.example.com`, `*.dd.example.com`, or exact FQDNs
- DNS setup hints in the UI when creating a domain
- Login, TOTP 2FA, password reset (SMTP via Symfony Mailer DSN)
- Admin user CRUD
- Statistics dashboard (updates, errors, stale hosts)
- Settings UI with descriptions for every option
- Rustc-style errors with actionable help tips
- i18n via Symfony Translation YAML catalogues (EN + DE, extensible)
- In-app documentation
- Logs on stdout → `docker compose logs -f` (same stream in the UI under Logs → System)

## Quick start

```bash
cp .env.example .env
# edit APP_SECRET, ADMIN_*, APP_URL
# ADMIN_PASSWORD must be a bcrypt hash (see .env.example). Generate:
#   php -r 'echo password_hash("secret", PASSWORD_BCRYPT, ["cost"=>12]), PHP_EOL;'
# In .env escape $ as $$ for Docker Compose. Default hash = password "changeme".
# Changing ADMIN_PASSWORD and restarting the container resets that admin's login.

docker compose up -d --build
docker compose logs -f
```

Open `http://localhost:8080` (or your `APP_URL`) and sign in with the bootstrap admin.

## Update URL example

```bash
curl "http://localhost:8080/nic/update?hostname=router.example.com&myip=203.0.113.10&myip6=2001:db8::1&token=YOUR_TOKEN"
```

## Project layout

| Path | Purpose |
|------|---------|
| `bin/server.php` | Process entrypoint |
| `config/defaults.php` | Built-in defaults (commented) |
| `src/` | Application code (PSR-4 `Baconfist\Dyndns\`) |
| `frontend/` | Vue UI |
| `resources/translations/` | YAML locales (API/docs; UI strings live in `frontend/src/locales/`) |
| `resources/docs/` | In-app markdown docs |
| `docker-compose.yml` | Runtime wiring (commented) |

## Development without Docker

Requires PHP 8.2+ with `pdo_sqlite`, Composer, and permission to bind the configured DNS port.

```bash
composer install
cp .env.example .env
HTTP_PORT=8080 DNS_PORT=5353 php bin/server.php
```

## License

MIT
