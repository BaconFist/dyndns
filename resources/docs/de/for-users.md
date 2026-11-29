# Anleitung für Endnutzer

Für alle mit Login, die einen Hostnamen mit ihrer aktuellen IP aktuell halten wollen.

## 1. Anmelden

DynDNS-URL vom Admin öffnen, mit E-Mail/Passwort anmelden. Optional 2FA unter **Profil**.

## 2. Update-Token holen

1. **Profil** öffnen
2. **Update-Token** kopieren (besser als das Kontopasswort im Router)
3. Beispiel-Update-URL von der Profilseite übernehmen

## 3. Hostname anlegen / nutzen

Beim Admin nachfragen, welches Pattern erlaubt ist (z. B. `*.dd.example.com`).

Dann:

- **Hosts → Host anlegen** — Domain wählen, z. B. `home.dd.example.com`, oder
- Update für diesen Hostnamen senden; bei passendem Pattern wird der Host automatisch angelegt

## 4. Router / Client einrichten

Update-URL nutzen. Beispiel:

```text
https://dyndns.example.com/nic/update?hostname=home.dd.example.com&myip=AUTO&myip6=AUTO&token=DEIN_TOKEN
```

| Parameter | Bedeutung |
|-----------|-----------|
| `hostname` | Deine FQDN |
| `myip` / `ipv4` | IPv4, oder weglassen = verbindende Adresse |
| `myip6` / `ipv6` | IPv6 |
| `token` | Update-Token aus dem Profil |

HTTP Basic: Benutzername = E-Mail, Passwort = Update-Token.

Viele Router haben „Custom DynDNS“ — URL eintragen und Felder zuordnen.

## 5. Prüfen

- Unter **Hosts** IPv4/IPv6 und **Letztes Update** nach dem Client-Lauf prüfen
- Von außen: `dig home.dd.example.com A` / `AAAA`

## 6. Passwort vergessen

Login → **Passwort vergessen**. Funktioniert nur, wenn der Betreiber SMTP eingerichtet hat.

## Was du *nicht* brauchst

- In der Regel **keine** NS-Einträge beim Registrar (das macht der Betreiber für die Zone)
- Kein Port 53 auf dem Heimrouter für Updates (Updates gehen per HTTPS zum Server)
