# Guide for server operators

This page is for the person who installs and runs DynDNS Server (Docker host, DNS ports, reverse proxy, SMTP).

## 1. Install and start

```bash
cd /path/to/dyndns-server
cp .env.example .env
# Set at least: APP_URL, APP_SECRET, ADMIN_EMAIL, ADMIN_PASSWORD (bcrypt hash!), DEFAULT_LOCALE
docker compose up -d --build
docker compose logs -f
```

Open `APP_URL` (default http://localhost:8080), sign in, change the admin password.

## 2. Put HTTPS in front

Do **not** enable TLS inside this container. In Nginx Proxy Manager (or Traefik/Caddy):

1. Create a proxy host for e.g. `dyndns.example.com`
2. Forward to `http://<docker-host>:8080` (or the Compose service name on a shared network)
3. Enable Let’s Encrypt
4. Set `APP_URL=https://dyndns.example.com` in `.env` and recreate the container

## 3. Expose DNS (port 53)

The container listens on DNS **53** internally. Compose publishes it to host port `DNS_PUBLISH_PORT` (default **53** — required for public NS delegation; other ports only work with `dig -p …`).

For a public nameserver:

1. Set `DNS_BIND_IP` to the public server IP (`ip -4 addr`), keep `DNS_PUBLISH_PORT=53`
2. Ensure nothing else binds host UDP/TCP 53 (disable `systemd-resolved` stub if needed)
3. Open firewall UDP+TCP 53 to this host
4. In **Settings → DNS** set:
   - **Nameserver hostname** — e.g. `ns1.example.com`
   - **Public DNS IPv4** — the public IP that receives port 53 (A record at the registrar + DNS check)

## 4. Mail (password reset)

In **Settings → Mail**:

1. Enable mail
2. Set DSN, e.g. `smtp://user:pass@smtp.example.com:587`
3. Set From address/name
4. Use **Send test** in the same section
5. Optionally edit texts under **E-mail templates**

## 5. Create the first domain pattern

1. **Domains →** create `*.dd.example.com` (or your choice)
2. Open the domain — create the two records (A + NS) from the table at your registrar
3. Click **Check DNS** on the same page — status per resolver
4. Create a host or let the first `/nic/update` auto-create it

## 6. Create users

**Users** (admin only): create accounts, roles `user` / `admin`, unlock by saving.

## 7. Translations

**Settings → Translations**: download `en`/`de`, edit YAML, upload for the same or a new locale. Overrides live in the data volume and are loaded immediately (no container restart).

## Checklist

- [ ] `APP_URL` matches the public HTTPS URL
- [ ] Admin password changed
- [ ] Nameserver hostname + public IP set
- [ ] NS + A for the nameserver host OK via domain page “Check DNS”
- [ ] Port 53 reachable from the internet (if authoritative)
- [ ] Mail test succeeds before relying on password reset
