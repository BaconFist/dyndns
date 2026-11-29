# Guide for end users

This page is for someone who already has a login and wants to keep a hostname updated with their current IP.

## 1. Sign in

Open the DynDNS web URL you received from your admin. Sign in with your e-mail and password. Enable 2FA under **Profile** if you want.

## 2. Get your update token

1. Open **Profile**
2. Copy the **Update token** (prefer this over your password in routers)
3. Copy the example update URL shown on that page

## 3. Create or use a hostname

Ask your admin which domain pattern you may use (e.g. `*.dd.example.com`).

Then either:

- **Hosts → Create host** — choose the domain, enter e.g. `home.dd.example.com`, or
- Send an update for that hostname; if the pattern matches and you own the domain, the host is created automatically

## 4. Configure your router / client

Use the update URL. Example:

```text
https://dyndns.example.com/nic/update?hostname=home.dd.example.com&myip=AUTO&myip6=AUTO&token=YOUR_TOKEN
```

Common options:

| Parameter | Meaning |
|-----------|---------|
| `hostname` | Your FQDN |
| `myip` / `ipv4` | IPv4 address, or omit to use the connecting address |
| `myip6` / `ipv6` | IPv6 address |
| `token` | Your update token from Profile |

HTTP Basic Auth also works: username = your e-mail, password = update token.

Many routers have a “Custom DynDNS” / “User defined” provider — paste the URL and map username/password/hostname fields as the router UI requires.

## 5. Verify

- On **Hosts**, check that IPv4/IPv6 and **Last update** change after the client runs
- From another network: `dig home.dd.example.com A` / `AAAA` against your DynDNS nameserver (or normal resolvers after NS delegation propagates)

## 6. Password reset

On the login page use **Forgot password**. This only works if the operator configured SMTP. You will get a link by e-mail.

## What you do *not* need to do

- You usually do **not** edit NS records at the registrar — that is the operator’s job for the whole zone
- You do **not** need to open port 53 on your home router for DynDNS *updates* (updates are HTTPS to the server)
