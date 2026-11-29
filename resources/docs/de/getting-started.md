# Erste Schritte

## Was ist das?

Ein selbst gehosteter DynDNS-Server: Clients melden ihre aktuelle IPv4/IPv6 per Update-URL, und dieser Dienst beantwortet DNS-Anfragen für diese Hostnamen.

## Schnellstart

1. `.env.example` nach `.env` kopieren und `APP_SECRET`, `ADMIN_EMAIL`, `ADMIN_PASSWORD`, `APP_URL` setzen.
2. `ADMIN_PASSWORD` muss ein **bcrypt-Hash** sein (kein Klartext). Erzeugen:

   ```bash
   php -r 'echo password_hash("dein-passwort", PASSWORD_BCRYPT, ["cost" => 12]), PHP_EOL;'
   ```

   Oder https://bcrypt-generator.com (cost/rounds **12**). In `.env` jedes `$` als `$$` schreiben (Docker Compose).
3. `docker compose up -d --build` ausführen.
4. Web-UI auf dem veröffentlichten HTTP-Port öffnen (Standard `8080`).
5. Mit dem Bootstrap-Admin anmelden. Passwort später ändern: neuen bcrypt-Hash in `ADMIN_PASSWORD` setzen und Container neu starten.
6. Domain-Pattern anlegen, z. B. `*.example.com`.
7. DNS-Hinweise auf der Domain-Seite beim Registrar umsetzen.
8. Host anlegen (oder beim ersten Update automatisch unter dem passenden Pattern erzeugen lassen).
9. Router/Skript auf `/nic/update` mit dem Update-Token aus dem Profil zeigen.

## TLS

TLS nicht in diesem Container terminieren. **Nginx Proxy Manager**, Traefik oder Caddy davor setzen und auf den HTTP-Port proxien.

## Logs

Alles Wichtige geht nach stdout/stderr:

```
docker compose logs -f dyndns
```
