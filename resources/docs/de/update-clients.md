# Update-Clients

## Endpunkt

`GET/POST /nic/update` (Alias: `/update`)

## Authentifizierung

- Query-Parameter: `token=DEIN_UPDATE_TOKEN`
- Oder HTTP Basic: Benutzername = Konto-E-Mail, Passwort = Update-Token (oder Kontopasswort)

## Parameter

- `hostname` (oder `host`) — zu aktualisierende FQDN
- `myip` / `ipv4` — IPv4-Adresse
- `myip6` / `ipv6` — IPv6-Adresse
- Nur `myip` gesetzt → Adressfamilie wird automatisch erkannt
- Keine IP → verbindende Client-IP (bei Proxies auf `X-Forwarded-For` achten)

## Beispiel

```
curl "https://dyndns.example.com/nic/update?hostname=router.example.com&myip=203.0.113.10&myip6=2001:db8::1&token=TOKEN"
```

## Antworten

Klartext im DynDNS-Stil:

- `good …` — Adresse geändert
- `nochg …` — gleiche Adresse, Heartbeat ok
- `badauth` / `nohost` / `911` — Details hinter `#`, plus Hinweise in UI/Logs
