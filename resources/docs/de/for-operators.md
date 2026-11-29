# Anleitung für Server-Betreiber

Für die Person, die DynDNS Server installiert und betreibt (Docker-Host, DNS-Ports, Reverse-Proxy, SMTP).

## 1. Installieren und starten

```bash
cd /path/to/dyndns-server
cp .env.example .env
# Mindestens: APP_URL, APP_SECRET, ADMIN_EMAIL, ADMIN_PASSWORD (bcrypt-Hash!), DEFAULT_LOCALE
docker compose up -d --build
docker compose logs -f
```

`APP_URL` öffnen (Standard http://localhost:8080), anmelden, Admin-Passwort ändern.

## 2. HTTPS davor setzen

TLS **nicht** in diesem Container. In Nginx Proxy Manager (oder Traefik/Caddy):

1. Proxy-Host z. B. `dyndns.example.com`
2. Ziel `http://<docker-host>:8080`
3. Let’s Encrypt aktivieren
4. `APP_URL=https://dyndns.example.com` in `.env`, Container neu erstellen

## 3. DNS (Port 53) freigeben

Der Container lauscht intern auf DNS **53**. Compose mappt auf Host-Port `DNS_PUBLISH_PORT` (Standard **53** — nötig für öffentliche NS-Delegation; andere Ports nur mit `dig -p …`).

Für einen öffentlichen Nameserver:

1. `DNS_BIND_IP` auf die öffentliche Server-IP setzen (`ip -4 addr`), `DNS_PUBLISH_PORT=53`
2. Sicherstellen, dass nichts anderes Host-UDP/TCP 53 belegt (`systemd-resolved` Stub ggf. aus)
3. Firewall UDP+TCP 53 öffnen
4. Unter **Einstellungen → DNS**:
   - **Nameserver-Hostname** — z. B. `ns1.example.com`
   - **Öffentliche DNS-IPv4** — öffentliche IP, die Port 53 empfängt (für den A-Eintrag beim Registrar und DNS-Prüfung)

## 4. Mail (Passwort vergessen)

Unter **Einstellungen → Mail**:

1. Mail aktivieren
2. DSN setzen, z. B. `smtp://user:pass@smtp.example.com:587`
3. From-Adresse/Name setzen
4. **Test senden** in derselben Sektion
5. Texte optional unter **E-Mail-Vorlagen** anpassen

## 5. Erstes Domain-Pattern

1. **Domains →** z. B. `*.dd.example.com` anlegen
2. Domain öffnen — die Tabelle mit den beiden Einträgen (A + NS) beim Registrar umsetzen
3. **DNS prüfen** auf derselben Seite — Status pro Resolver
4. Host anlegen oder per erstem `/nic/update` erzeugen lassen

## 6. Benutzer

**Benutzer** (nur Admin): Konten anlegen, Rollen `user` / `admin`.

## 7. Übersetzungen

**Einstellungen → Übersetzungen**: Katalog herunterladen, YAML bearbeiten, hochladen. Overrides liegen im Daten-Volume und werden sofort geladen (kein Container-Neustart).

## Checkliste

- [ ] `APP_URL` = öffentliche HTTPS-URL
- [ ] Admin-Passwort geändert
- [ ] Nameserver-Hostname + öffentliche IP gesetzt
- [ ] NS + A (für den Nameserver-Host) beim Registrar
- [ ] Port 53 erreichbar (wenn authoritativ)
- [ ] Mail-Test ok vor Passwort-Reset
