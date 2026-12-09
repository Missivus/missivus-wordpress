<p align="center">
  <a href="https://missivus.com"><img src=".github/mark.svg" alt="Missivus" width="40" height="41"></a>
</p>

# Missivus for WordPress

**Missivus for WordPress — send WordPress email through Microsoft Graph with application permissions
and a shared mailbox. No SMTP, no user login. Free, GPLv3.**

WordPress has no email API of its own. `wp_mail()` sends only through PHPMailer, over SMTP or
PHP's `mail()` — and `mail()` from a web server usually lands in spam regardless. For Microsoft
365 that means SMTP AUTH with basic authentication — a licensed user's password stored on your
server as a shared credential, on a path Microsoft is retiring: disabled by default for existing
tenants from the end of December 2026, unavailable to new tenants from 2027, with a final removal
date to be announced in the second half of 2027. PHPMailer can do the OAuth2 SMTP that replaces it, but WordPress
has no way to set that up. Sooner or later the password resets, order confirmations and form notifications stop.

Missivus short-circuits `wp_mail()` — through WordPress's own `pre_wp_mail` seam — into the
Microsoft Graph API, using **OAuth2 client credentials** and the **Mail.Send application
permission**, sending as one shared mailbox you nominate. Every email WordPress produces goes out
that way — there is nothing to switch over form by form.

### One shared mailbox, and nobody signs in

Missivus uses an app registration in your own tenant with an application permission. So:

- **Who sends:** a shared mailbox, not a named person's account.
- **Setup:** an administrator creates the app registration once. Nobody signs in, then or later.
- **Someone leaves the company:** nothing changes.
- **Mailbox licence:** none; a shared mailbox is free.
- **Scope:** one mailbox, enforced by Exchange Online.
- **Cost:** free, GPLv3.

The scoping is what makes this safe. Exchange Online limits the app registration to the single
shared mailbox, so the `Mail.Send` permission cannot touch any other mailbox in your tenant. The
install guide treats that step as required and gives a command to check that it took effect: RBAC
for Applications (recommended), or the legacy application access policy.

### What it does

- **What `wp_mail()` is given:** HTML or plain text, several recipients, Cc, Bcc, Reply-To,
  attachments, and images embedded with the `embeds` argument of WordPress 6.9 (inline under 3 MB
  each; larger ones go as ordinary attachments). Other headers and `phpmailer_init` changes do not
  carry over: see the [FAQ](docs/faq.md).
- **Large attachments.** Files under 3 MB go inline; each attachment of 3 MB or more is uploaded
  through a Graph upload session automatically. There is no setting for it.
- **Client secret or certificate.** A client secret is the quickest way in and is the default; a
  certificate is supported as optional hardening.
- **Secrets can stay out of the database.** Every value can come from a `MISSIVUS_*` constant in
  `wp-config.php`, which then wins over the settings UI and is never written to the options table.
- **Nothing fails silently.** A Graph failure is logged at error level, announced on
  `wp_mail_failed`, and — unless you explicitly turn on the fallback — reported as a failed send.
- **Visitors never see Microsoft's error.** They, and every other plugin, get a generic message with
  a reference. The log has the error codes under the same reference.
- **A test-email button** that shows you the exact error Microsoft returned.
- **No third-party runtime dependencies.** No Composer, no SDK, nothing beyond what WordPress
  already ships.

### What you need

- WordPress 6.9 or later, PHP 8.3 or later with the `openssl` and `json` extensions
- A Microsoft 365 tenant, and an administrator who can create an app registration, grant admin
  consent, and run a few Exchange Online PowerShell commands
- A shared mailbox to send from. It needs **no licence**

### Getting started

Install the plugin, then follow **[the installation guide](docs/INSTALL.md)** — it is written for
someone who has never opened Microsoft Entra, and every click is spelled out. Budget about an hour
for the Microsoft side. The [FAQ](docs/faq.md) answers the questions that come up most often, and
[docs/SECURITY.md](docs/SECURITY.md) is the standing security review.

Missivus is free and open source (GPLv3). If you would rather not do the Entra and Exchange setup
yourself, [Solvetus](https://solvetus.com) offers paid installation and support.

## Install

1. **Upload the plugin.** Either upload `missivus-<version>.zip` through
   **Plugins → Add New Plugin → Upload Plugin**, or unzip it into `wp-content/plugins/` so the
   plugin ends up at `wp-content/plugins/missivus/` with `missivus.php` directly inside it.

2. **Activate it.** Activating changes nothing on its own — Missivus starts switched off and
   WordPress keeps sending mail exactly as before.

3. **Configure it.** Go to **Settings → Missivus** and fill in:

   - **Directory (tenant) ID** and **Application (client) ID** — both from your app registration's
     Overview page in Microsoft Entra
   - **Authentication method** — leave it on **Client secret**
   - **Client secret** — the secret **Value** from Certificates & secrets
   - **Sender mailbox** — the shared mailbox WordPress should send from
   - Tick **Send email through Microsoft Graph**

   Click **Save Changes**, then press **Send test email**. The button stays disabled until the
   saved settings are complete, and tells you what is missing. If the send fails, the exact error
   Microsoft returned is shown on the page.

### Getting the Microsoft side ready

The plugin needs an app registration before any of the above will work. Full step-by-step
instructions are in **[docs/INSTALL.md](docs/INSTALL.md)**. In outline:

1. Create an app registration in Microsoft Entra.
2. Only if you will use the legacy application access policy: grant it the **Mail.Send**
   application permission — plus **Mail.ReadWrite** if an email's attachments can add up to 3 MB or more — and grant
   admin consent. With RBAC for Applications (step 5, recommended) skip this: Exchange grants the
   same permissions there, already limited to one mailbox, and a grant in Entra would cancel that
   limit.
3. Add a **client secret** (or a certificate, if you would rather — see the guide). Name it
   `missivus-wordpress-<your site hostname>`, so it stays identifiable among the other app
   registrations in your tenant.
4. Create the shared mailbox you want WordPress to send from. Make it a company-wide no-reply
   address — `noreply@yourcompany.com`, display name your company name — rather than a
   WordPress-specific one. Other tools can send from the same mailbox later: each gets its own app
   registration, limited to the same mailbox, so credentials stay separate while the sender
   address stays consistent.
5. Limit the app to that one mailbox in Exchange Online: **RBAC for Applications** (recommended), or
   the legacy application access policy. [docs/INSTALL.md](docs/INSTALL.md) Part 5 has both.

## Configuration

Everything is set in **Settings → Missivus**. Nothing below is required.

**Optionally**, any value can live in `wp-config.php` instead. This suits a site you deploy by
pulling code, where you would rather configuration travelled with your files than sat in the
database:

```php
define( 'MISSIVUS_TENANT_ID', '00000000-0000-0000-0000-000000000000' );
define( 'MISSIVUS_CLIENT_ID', '00000000-0000-0000-0000-000000000000' );
define( 'MISSIVUS_AUTH_METHOD', 'secret' );
define( 'MISSIVUS_CLIENT_SECRET', 'the Value from Certificates & secrets' );
define( 'MISSIVUS_SENDER', 'noreply@example.com' );
```

A constant wins over the settings page, the field shows *Defined in wp-config.php* instead of its
value, and a constant-defined secret is never written to the database. For a certificate instead,
swap the last two lines for `MISSIVUS_AUTH_METHOD` `'certificate'`, `MISSIVUS_CERTIFICATE_PATH`
and — if the key is encrypted — `MISSIVUS_CERTIFICATE_PASSPHRASE`.

Set your site's From address to the same shared mailbox. Application-only sending cannot use any
other From, so Missivus forces it either way — matching them just keeps a warning out of your log
(the requested address is preserved as Reply-To when they differ).

## Translations

Since 0.1.5 the plugin package carries no translations: WordPress.org delivers them from
translate.wordpress.org as language packs. Once Missivus is listed there, WordPress offers those packs
to every site whose plugin folder is `missivus`, whether it was installed from WordPress.org or from a
GitHub release. Until then Missivus is in English.

Portuguese, French, Spanish and Italian translations exist in [`languages/`](languages/), and will be
imported into translate.wordpress.org. To use one now, copy `languages/missivus-<locale>.mo` (for
example `missivus-fr_FR.mo`) into `wp-content/languages/plugins/`. WordPress looks there first, and a
plugin update leaves it alone.

## Security

[docs/SECURITY.md](docs/SECURITY.md) is the standing security review: how secrets are kept out of
logs, page source and the database, how the test-email endpoint is authenticated, and the risks
that were accepted rather than eliminated, with the reasoning for each.

Found a vulnerability? Email <security@missivus.com> rather than opening a public issue.

## Development

```
tests/check.sh static          # vendor manifest, version numbers, lint
tests/check.sh unit 8.4        # the unit suite — mocked Graph, no WordPress loaded
tests/check.sh phpcs           # WordPress Coding Standards
tests/gate/run.sh 8.4 latest   # real WordPress and WooCommerce: does any error leak?
./tools/build-zip.sh           # builds dist/missivus-<version>.zip
```

The tests need Docker and nothing else.

[PLAN.md](PLAN.md) documents the architecture, the `pre_wp_mail` seam, and — usefully before a
WordPress upgrade — the exact list of WordPress internals this plugin depends on.

The Microsoft Graph transport in [`src/Vendor/Solvetus/Missivus/`](src/Vendor/Solvetus/Missivus/)
is vendored **unchanged** from [missivus-matomo](https://github.com/Solvetus/missivus-matomo): it
depends only on `openssl`, `json`, a two-method HTTP interface and a three-method cache interface.
Fixes to it go upstream first, never here. `tools/vendor-manifest.txt` records the upstream tag and
the SHA-256 of every file, and CI checks it.

Release history is in [CHANGELOG.md](CHANGELOG.md).

## Licence

GPLv3 or later. See [LICENSE](LICENSE).

## Support

Missivus is free and open source. If you would rather not do the Entra and Exchange setup yourself,
[Solvetus](https://solvetus.com) offers paid installation and support.
