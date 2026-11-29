# Configuration reference

## Layers (later wins)

1. `config/defaults.php` — built-in defaults
2. Environment / `.env` / `docker-compose.yml`
3. Database `settings` table — editable in the web UI

## Environment (Compose)

See comments in `docker-compose.yml` and `.env.example` for each variable:

- `APP_URL`, `APP_SECRET`, `APP_ENV`
- `ADMIN_EMAIL`, `ADMIN_PASSWORD` (bootstrap only; `ADMIN_PASSWORD` must be a bcrypt hash — see Getting started)
- `DEFAULT_LOCALE`, `LOG_LEVEL`, `TZ`
- `HTTP_PUBLISH_PORT`, `DNS_BIND_IP`, `DNS_PUBLISH_PORT`

## Web UI settings

Admins can change application name, default locale, DNS TTL, nameserver hostname, mail DSN, and login lockout policy. Every field has an inline description.

## Mail DSN examples

```
smtp://user:pass@smtp.example.com:587
smtps://user:pass@smtp.example.com:465
```

Enable mail, save, then use **Send test e-mail** before relying on password reset.
