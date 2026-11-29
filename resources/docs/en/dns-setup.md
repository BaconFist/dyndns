# DNS setup

Exact records and live checks live on the **domain page** in the web UI — not in this document.

## Short path

1. Under **Settings → DNS** set:
   - **Nameserver hostname** (e.g. `ns1.example.com`)
   - **Public DNS IPv4** (IP that receives port 53)
2. Under **Domains** create a pattern (e.g. `*.dd.example.com`) and open it
3. Create the shown table rows (usually **A** + **NS**) at your registrar in the **parent zone**
4. Click **Check DNS** — the UI shows which resolvers already see the records

Dynamic A/AAAA for hostnames are **not** created at the registrar; this server answers them after `/nic/update`.

## Operator checklist

- Compose: `DNS_BIND_IP=<public server IP>` and `DNS_PUBLISH_PORT=53`
  (bind only on that address, not `127.0.0.1`; IP must appear in `ip -4 addr`)
- Firewall/NAT: UDP+TCP 53 to the Docker host
- Direct test: `dig @YOUR_IP home.dd.example.com A`
