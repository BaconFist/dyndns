# Konfigurationsreferenz

## Schichten (später gewinnt)

1. `config/defaults.php` — eingebaute Defaults
2. Umgebung / `.env` / `docker-compose.yml`
3. Datenbanktabelle `settings` — in der Web-UI editierbar

## Umgebung (Compose)

Kommentare in `docker-compose.yml` und `.env.example` erklären jede Variable:

- `APP_URL`, `APP_SECRET`, `APP_ENV`
- `ADMIN_EMAIL`, `ADMIN_PASSWORD` (nur Bootstrap; `ADMIN_PASSWORD` = bcrypt-Hash, kein Klartext — siehe Getting Started)
- `DEFAULT_LOCALE`, `LOG_LEVEL`, `TZ`
- `HTTP_PUBLISH_PORT`, `DNS_BIND_IP`, `DNS_PUBLISH_PORT`

## Web-UI-Einstellungen

Admins ändern u. a. App-Name, Standardsprache, DNS-TTL, Nameserver-Hostname, Mail-DSN und Login-Lockout. Jedes Feld hat eine Beschreibung.

## Mail-DSN-Beispiele

```
smtp://user:pass@smtp.example.com:587
smtps://user:pass@smtp.example.com:465
```

Mail aktivieren, speichern, dann **Test-E-Mail senden**, bevor Passwort-Reset genutzt wird.
