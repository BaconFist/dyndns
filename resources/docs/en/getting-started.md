# Getting started

## What this is

A self-hosted DynDNS server: clients push their current IPv4/IPv6 to an update URL, and this process answers DNS queries for those hostnames.

## Quick start

1. Copy `.env.example` to `.env` and set `APP_SECRET`, `ADMIN_EMAIL`, `ADMIN_PASSWORD`, `APP_URL`.
2. `ADMIN_PASSWORD` must be a **bcrypt hash** (not plaintext). Generate one:

   ```bash
   php -r 'echo password_hash("your-password", PASSWORD_BCRYPT, ["cost" => 12]), PHP_EOL;'
   ```

   Or https://bcrypt-generator.com (cost/rounds **12**). In `.env`, escape every `$` as `$$` (Docker Compose).
3. Run `docker compose up -d --build`.
4. Open the web UI on the published HTTP port (default `8080`).
5. Sign in with the bootstrap admin. To reset later: put a new bcrypt hash in `ADMIN_PASSWORD` and restart the container.
6. Create a domain pattern such as `*.example.com`.
7. Follow the DNS record hints on the domain page at your registrar.
8. Create a host (or let the first update auto-create it under a matching pattern).
9. Point a router/script at `/nic/update` with your profile update token.

## TLS

Do not terminate TLS in this container. Put **Nginx Proxy Manager**, Traefik or Caddy in front and proxy to the HTTP port.

## Logs

Everything important is written to stdout/stderr:

```
docker compose logs -f dyndns
```
