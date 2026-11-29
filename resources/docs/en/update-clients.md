# Update clients

## Endpoint

`GET/POST /nic/update` (alias: `/update`)

## Authentication

- Query parameter: `token=YOUR_UPDATE_TOKEN`
- Or HTTP Basic: username = account e-mail, password = update token (or account password)

## Parameters

- `hostname` (or `host`) — FQDN to update
- `myip` / `ipv4` — IPv4 address
- `myip6` / `ipv6` — IPv6 address
- If only `myip` is set, the address family is detected automatically
- If no IP is passed, the connecting client IP is used (watch reverse proxies / `X-Forwarded-For`)

## Example

```
curl "https://dyndns.example.com/nic/update?hostname=router.example.com&myip=203.0.113.10&myip6=2001:db8::1&token=TOKEN"
```

## Responses

Plain text, DynDNS-style:

- `good …` — address changed
- `nochg …` — same address, heartbeat accepted
- `badauth` / `nohost` / `911` — see the message after `#` and the web UI / logs for help tips
