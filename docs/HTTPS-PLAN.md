# Plan: HTTPS on the LAN

**Status:** proposed, 2026-11-30. Nothing is built yet. Backlog item "HTTPS on the LAN" in [TASKS.md](TASKS.md).

## Why

Today every till talks to the shop PC over plain `http://`. Anyone on the shop's Wi-Fi (a customer on the password they were given, a cheap camera, a compromised phone) can read what crosses it: staff passwords and till PINs at sign-in, the session cookie that *is* the signed-in user, and every figure on every page. With the session cookie they can act as the owner without knowing a password.

HTTPS encrypts that traffic and proves to each device that it is talking to the shop PC.

## Who has to trust it

The owner's answer: **the shop PC itself, other Windows PCs, and phones or tablets.** That last group is what decides the approach. A phone cannot use a `hosts` file, and getting a phone to trust a private certificate takes a few taps the owner has to do on each one.

| Device | How it reaches NunaBooks today | Over HTTPS |
|---|---|---|
| Shop PC | `http://nunabooks.local/` (hosts file → 127.0.0.1) | `https://nunabooks.local/` |
| Other Windows PC | `http://<SHOP-PC>/` | `https://<SHOP-PC>/` |
| Phone / tablet | `http://<SHOP-PC>/` or the IP, if it resolves at all | `https://<shop PC's fixed IP>/` or `https://<SHOP-PC>.local/` |

## The approach: a private certificate authority made by the installer

Recommended. It needs no domain, no internet and no account anywhere, which suits a shop PC that must trade offline.

1. **The installer makes a small certificate authority (CA) for this shop.** It uses `openssl.exe`, which ships in Laragon's Apache `bin` folder beside `mod_ssl.so`, so nothing new is installed. Name-constrained to the shop's own names and private IP ranges, so even if its key leaked it could not vouch for a real bank's website on the browsers that enforce the constraint. Valid 10 years.
2. **It issues the server certificate** for `nunabooks.local`, `<SHOP-PC>`, `<SHOP-PC>.local`, `localhost` and the PC's LAN IP, with `serverAuth` usage. Valid **825 days**, the most iPhones and iPads accept.
3. **Apache listens on 443** with `mod_ssl`, in the same generated `nunabooks.conf`. Port 80 stays open for one reason: to hand out the CA certificate (`/nunabooks-ca.cer`) to a new device. Every other request on 80 is redirected to `https://`.
4. **The shop PC trusts the CA automatically** (the installer adds it to the machine's Trusted Root store), so the desktop shortcut just works.
5. **Each other device trusts it once**, by downloading `http://<SHOP-PC>/nunabooks-ca.cer` and installing it:
   - **Windows:** open it → Install Certificate → Local Machine → Trusted Root Certification Authorities. Edge and Chrome use that store. Firefox uses it too if `security.enterprise_roots.enabled` is on (the default on Windows); otherwise import it in Firefox's own settings.
   - **Android:** Settings → Security → Encryption & credentials → Install a certificate → CA certificate (needs a screen lock). Chrome honours it. Firefox needs "Use third party CA certificates" switched on.
   - **iPhone / iPad:** open the link in Safari → install the profile in Settings → then **also** switch it on under Settings → General → About → Certificate Trust Settings. iOS ignores it without that second step.
   - The Health page shows the CA's fingerprint, so the owner can check the downloaded file is the real one before trusting it.
6. **The app follows:** `APP_URL=https://...`, `SESSION_SECURE_COOKIE=true`, and the shortcut points at `https://`. PHP runs under Apache through FastCGI, so Laravel sees the request as secure with no proxy configuration.

### The alternative, if phone setup is too much

A real domain (about USD 10 a year) and a free Let's Encrypt certificate issued by DNS challenge, with the domain's DNS pointing at the shop PC's private IP. No device needs to trust anything. But it needs a domain the shop pays for, a DNS provider's API key stored on the shop PC, internet access every 60 to 90 days to renew, and a router that doesn't block DNS answers pointing at private addresses (many do). One outage or an expired card and every till shows a certificate error. For an offline-first shop the private CA is the safer choice.

## Things the shop needs regardless

- **A fixed IP for the shop PC.** Reserve its address in the router (DHCP reservation). If it changes, phones lose their way and the certificate no longer names the address. The installer can't do this; it's a router setting.
- **No HSTS at first.** HSTS tells a browser never to try `http://` again. If the certificate ever breaks, a till with HSTS cached can't reach the shop at all until it's fixed. Turn it on only after the setup has run for some weeks.

## Work, in order

| # | Change | Where | Proof |
|---|---|---|---|
| 1 | `-Https` switch: make the CA (once) and the server cert, write the 443 vhost and the port-80 redirect plus the `.cer` download, trust the CA on this PC, set `APP_URL` and `SESSION_SECURE_COOKIE`, open 443 in the firewall with `-Firewall`, shortcut to `https://` | `scripts/install.ps1` | `PowerShellScriptsTest` structural checks, plain ASCII, parses; a run on a spare Windows PC or VM |
| 2 | Renew the server cert on any installer run once it has under 60 days left, reusing the CA, so devices need no new trust | `scripts/install.ps1` | same, with a backdated cert |
| 3 | Preflight check "The HTTPS certificate is current": warn 60 days before expiry, fail once expired or when it doesn't name this PC's current IP | `PreflightService` | `tests/Services/PreflightTest` with test certificates |
| 4 | Health page: CA fingerprint, the `.cer` link, and the device steps above | `Settings\Health` + view | `tests/Feature/Settings` screen test |
| 5 | Feature test: under HTTPS the session cookie is `Secure`, and generated links are `https://` | `tests/Feature` | new test |
| 6 | INSTALL.md: a "Turn on HTTPS" step with the per-device instructions and the router reservation; in-app help to match | docs | review |
| 7 | Rehearsal on real devices: the shop PC, one Windows till, one Android phone, one iPhone | | screenshots in `screenshots/` |

Rough size: the installer work (1 and 2) is most of it, because it can only really be proven on a Windows machine. The rest is small.

## Decisions for the owner

1. **Keep the CA's private key on the shop PC, or throw it away after use?** Keeping it (in a folder only Administrators and SYSTEM can open, as the app already is) lets the server certificate renew every two years with no device touched again. Throwing it away is safer if the PC is ever compromised, but then every device must trust a new CA at each renewal. **Recommended: keep it**, name-constrained.
2. **Default on, or opt in?** Recommended: `-Https` is opt in for the first release, then becomes the default once one real shop has run it for a month.
3. **Fixed IP:** can the owner set a DHCP reservation in the shop's router, or does someone need to do it for them?

## Risks

- **Certificate expiry is an outage.** If the server certificate lapses, every till shows a full-page warning. Mitigated by the 825-day life, the 60-day preflight warning on the Health page and the dashboard, and renewal on any installer run.
- **A device that was never set up** shows a certificate warning. Staff may learn to click through it, which defeats the point. The Health page and INSTALL.md must make trusting the CA part of adding a till.
- **Old Android versions** (before 7) or locked-down work phones may not allow user CAs at all. Those devices would need the domain approach or must stay off NunaBooks.
