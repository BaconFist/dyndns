# DNS-Einrichtung

Die genauen Einträge und die Prüfung liegen auf der **Domain-Seite** in der Web-UI — nicht in dieser Doku.

## Kurz

1. Unter **Einstellungen → DNS** setzen:
   - **Nameserver-Hostname** (z. B. `ns1.example.com`)
   - **Öffentliche DNS-IPv4** (IP, die Port 53 empfängt)
2. Unter **Domains** Pattern anlegen (z. B. `*.dd.example.com`) und öffnen
3. Die angezeigte Tabelle (meist **A** + **NS**) beim Registrar in der **Parent-Zone** anlegen
4. **DNS prüfen** klicken — die UI zeigt, welche Resolver die Einträge schon sehen

Dynamische A/AAAA für Hostnamen kommen **nicht** vom Registrar, sondern von diesem Server nach `/nic/update`.

## Infrastruktur (Betreiber)

- Compose: `DNS_BIND_IP=<öffentliche Server-IP>` und `DNS_PUBLISH_PORT=53`
  (nur an der Server-IP binden, nicht an `127.0.0.1`; IP muss in `ip -4 addr` stehen)
- Firewall/NAT: UDP+TCP 53 auf den Docker-Host
- Test gegen den Server selbst: `dig @DEINE_IP home.dd.example.com A`
