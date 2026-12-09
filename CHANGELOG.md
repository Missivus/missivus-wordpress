# Changelog

All notable changes to Missivus for WordPress are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[semantic versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.1.5] — 2026-12-09

Answers the WordPress.org pre-review of 0.1.4.

### Added

- **Embedded images.** The `embeds` argument WordPress 6.9 added to `wp_mail()` is supported: each
  image goes to Graph as an inline attachment under its Content-ID (the array key, as in WordPress),
  so `<img src="cid:…">` resolves, and the `wp_mail_embed_args` filter is applied as WordPress does.
  Until now embeds were dropped with a warning. Two limits, each with one warning naming the image
  by position and file type only:
  - an image that cannot be read is skipped and the rest is sent, as WordPress's own mailer does (an
    unreadable *attachment* still fails the send);
  - an image of 3 MB or more is sent as an ordinary attachment. Graph uploads files that size
    separately, and the vendored transport does not yet give that upload a Content-ID; the fix goes
    to missivus-matomo first.

### Changed

- **The plugin package carries no translations.** WordPress.org delivers them from
  translate.wordpress.org. `languages/` stays in the repository as the source to import there; the
  `Domain Path` header is removed, and `tools/build-release.sh` refuses a package with translation
  files. A site that needs one before the language packs exist can copy the `.mo` file into
  `wp-content/languages/plugins/` (README, "Translations").
- **Both upload hosts are disclosed.** A live send uploaded a 3.5 MB attachment to
  `outlook.office365.com`; Microsoft's documentation, and since 0.1.4 the readme and the settings
  page, name only `outlook.office.com`. The settings page, readme.txt and the FAQ now name both. The
  string changed in the `.pot` and in the four `.po` files (host names only), and the `.mo` files are
  recompiled. A new FAQ lists the hosts an outbound allowlist must permit.
- readme.txt says exactly what reaches Microsoft: which headers are carried over, and that
  `phpmailer_init` has no effect. It no longer claims "everything `wp_mail()` supports". To stay
  under 10 kB, its 0.1.3 entries moved out and its 0.1.4 entry is shorter; both remain in full below.

### Fixed

- Docs: `Mail.ReadWrite` is needed when an email's attachments add up to 3 MB or more, not only when
  one file is that size. The draft path is chosen on the total.

## [0.1.4] — 2026-12-09

Prepared for the WordPress.org plugin directory.

### Security

- **The cached access token is no longer shown in plain text on Settings → All Settings**
  (`/wp-admin/options.php`). It is now stored as an array, which that page shows as "SERIALIZED
  DATA". A token cached by 0.1.3 is ignored and replaced on the next send. Not encryption: finding 8
  in [docs/SECURITY.md](docs/SECURITY.md).
- **Multisite: only a network administrator can change the certificate path.** The path names a
  file on a server every site shares; a subsite administrator could point it at another site's key.
  For them the field is disabled, and a posted value is discarded.
- **Multisite: uninstalling removes the settings from every site**, not only the current one. What
  stayed behind included a working client secret.

### Fixed

- Notices on the settings page appeared twice: WordPress already prints them on Settings pages.
- The test recipient is sanitised where it is read; an array is refused.

### Changed

- The settings page and the readme name all three Microsoft addresses Missivus contacts:
  `login.microsoftonline.com`, `graph.microsoft.com`, and `outlook.office.com`, which receives each
  attachment of 3 MB or more. They link Microsoft's terms and privacy statement.
- The plugin no longer calls `load_plugin_textdomain()`: WordPress 6.8 and later load the shipped
  translations through the `Domain Path` header.
- Header: Plugin URI `https://missivus.com/en/wordpress`; a shorter description (WordPress.org allows
  140 characters).
- readme.txt rewritten for WordPress.org: contributor `missivus`, under 10 kB, an External services
  section, no claims about other plugins. `tools/verify-release.sh` checks the size.
- Docs: RBAC for Applications is the recommended way to limit the app to one mailbox (install guide
  Part 5, ported from missivus-nextcloud). The application access policy is documented as legacy.
- Translations (es_ES, fr_FR, it_IT, pt_PT): the new and changed strings.

## [0.1.3] — 2026-12-08

### Security

- **Microsoft's error text no longer reaches visitors, other plugins or the log.** The message and
  data of `wp_mail_failed` held the full answer, with the tenant ID, the application ID and the
  mailbox. Form plugins can show it, and WooCommerce 10.9+ copies it into its log and order notes.
  The hook now gets a generic message with a reference. The log gets one line with that reference,
  the HTTP status and Microsoft's error codes. Only **Send test email** shows the full answer, and
  it is no longer stored in a transient. Finding 3b in [docs/SECURITY.md](docs/SECURITY.md).
- The log no longer names the tenant, the application, the sender mailbox, a visitor's address, or an
  attachment's name or path.
- Redirects are no longer followed. WordPress would have repeated the client secret or the access
  token to the new host. Finding 3c.
- Any `Throwable` during delivery is a failed send, not a fatal error.
- Multisite: a subsite administrator no longer sees error detail that comes from the network's
  `wp-config.php`.
- From the transport: error bodies are redacted before they are shortened. Until now, a secret repeated
  across the 2,000-byte cut-off kept its first part, in the log and in `wp_mail_failed`. We know of no
  Microsoft error that repeats the secret.

### Changed

- **Requires PHP 8.3** (was 7.2) **and WordPress 6.9** (was 5.7). WordPress 5.7 does not support
  PHP 8.3; 6.9 is the first version that supports PHP 8.3, 8.4 and 8.5. On an older PHP the plugin
  stays inactive, shows administrators a notice, and leaves `wp_mail()` alone.
- **`wp_mail_failed` data:** `graph_status` and `graph_body` are gone; `missivus_reference` is new.
- The vendored transport is resynced from
  [missivus-matomo](https://github.com/Solvetus/missivus-matomo) **v0.1.7**, byte for byte.
- The repository moved to the Missivus GitHub organisation; links updated (the old address redirects).
- ci: the release workflow creates the Release with GitHub's own gh CLI instead of the third-party
  softprops/action-gh-release (supply-chain hardening).
- ci: GitHub builds the release zip and attaches it to the Release with its SHA-256.

### Fixed

- Microsoft's AADSTS code is no longer masked in the error link of a test result.

### Added

- Site Health warns when PHP is older than 8.3.37, 8.4.28 or 8.5.13.
- A warning in the log when `wp_mail()` was given `embeds` (WordPress 6.9). They are not supported yet;
  the rest of the email is sent.
- `tools/vendor-manifest.txt` and `tools/verify-vendor.sh`: where the transport comes from, checked.
- CI, all in Docker: lint, PHPUnit, WPCS, and a gate that looks for leaked errors on a real WordPress
  with WooCommerce.

## [0.1.2] — 2026-08-19

### Fixed

- docs: correct SMTP retirement timeline; contact addresses; stale version strings.

## [0.1.1] — 2026-08-18

### Security

- **Endpoint override URLs are no longer repeated back into errors, the log, or the admin notice.**
  `Endpoint::normalise()` refused an unsafe `MISSIVUS_GRAPH_BASE_URL` / `MISSIVUS_LOGIN_BASE_URL`
  correctly, but ended its message with the rejected value verbatim — and that message was then
  logged by `Mailer`, attached to `wp_mail_failed`, and shown by the test-email screen with no final
  redaction pass. A base URL carrying credentials (`https://user:password@host`) or a token
  (`?access_token=…`) could therefore reach the PHP error log and the WordPress admin. Fixed in
  three independent layers:
  - `Endpoint` builds every message from scheme, host, port and path only — userinfo, query string
    and fragment are never assembled into a message at all — and reports a value it cannot parse, or
    a host name it cannot accept, by reason rather than by value.
  - `Redactor` gained URL patterns: credentials inside a URL, any `name=value` on the new
    `Redactor::SECRET_PARAMS` list (`access_token`, `client_secret`, `code`, `password`,
    `signature`, `sas`, …), and URL fragments. An ordinary mailbox address is deliberately left
    alone.
  - `Mailer::redact()` is now the single final pass on every string the mailer logs, hands to
    `wp_mail_failed`, or throws, and `Admin\TestEmail` applies the same pass to the admin notice.

  Reported against the Matomo plugin by [@textagroup](https://github.com/textagroup) (Kirk Mayo) —
  [missivus-matomo#1](https://github.com/Solvetus/missivus-matomo/issues/1). Thank you. Written up
  as finding 3a in [docs/SECURITY.md](docs/SECURITY.md).

### Changed

- The vendored transport under `src/Vendor/Solvetus/Missivus/` is resynced from
  [missivus-matomo](https://github.com/Solvetus/missivus-matomo) **v0.1.4**, and remains
  byte-for-byte identical to it.

### Added

- `tests/Unit/EndpointRedactionTest.php` — eleven tests covering URLs with userinfo, with
  `access_token` / `client_secret` / `code` query parameters, and with fragments, asserted absent
  from exception messages, from the log, from the `wp_mail_failed` payload, and from the admin
  notice. Two of them define a poisoned base-URL constant in their own PHP process and drive the
  real failure path. 57 tests in total, all passing; PHPCS clean.

## [0.1.0] — 2026-08-17

Initial release.

- Routes every `wp_mail()` call through Microsoft Graph `sendMail`, using OAuth2 client
  credentials and the `Mail.Send` application permission, through WordPress's own `pre_wp_mail`
  short-circuit (WP ≥ 5.7).
- The Graph transport is vendored **unchanged** from
  [missivus-matomo](https://github.com/Solvetus/missivus-matomo) v0.1.3: client secret and
  certificate authentication (PS256, with an RS256 escape hatch), token caching with a five-minute
  refresh margin, one retry on a 401, and secret redaction on every string that reaches a log.
- HTML and plaintext bodies, multiple recipients, Cc, Bcc, Reply-To, and attachments —
  automatically switching to the draft → upload session → send path above 3 MB so a big file never
  fails on size.
- Forced From: application-only Graph can only send as the nominated shared mailbox, so it always
  wins; a differing requested From is kept as Reply-To and warned about, never dropped silently.
- Settings → Missivus with write-only secrets, a `wp-config.php` constants tier
  (`MISSIVUS_TENANT_ID`, `MISSIVUS_CLIENT_ID`, `MISSIVUS_AUTH_METHOD`, `MISSIVUS_CLIENT_SECRET`,
  `MISSIVUS_CERTIFICATE_PATH`, `MISSIVUS_CERTIFICATE_PASSPHRASE`, `MISSIVUS_SENDER`) that wins over
  the UI and is never written to the database, and a test-email button gated on the saved
  configuration being able to send.
- Optional fallback to the stock WordPress mailer, off by default; every failure is logged at error
  level and announced on `wp_mail_failed` with the exact (redacted) Microsoft error attached.
  Nothing is swallowed.
- i18n: PT-PT, FR, ES and IT translations shipped (AI-produced, human-reviewed).
- 46 PHPUnit tests against a mocked Graph; PHPCS with WordPress-Coding-Standards clean; the
  official Plugin Check passing; `php -l` clean under PHP 7.2, WordPress's floor.

[0.1.5]: https://github.com/Missivus/missivus-wordpress/releases/tag/v0.1.5
[0.1.4]: https://github.com/Missivus/missivus-wordpress/releases/tag/v0.1.4
[0.1.3]: https://github.com/Missivus/missivus-wordpress/releases/tag/v0.1.3
[0.1.2]: https://github.com/Missivus/missivus-wordpress/releases/tag/v0.1.2
[0.1.1]: https://github.com/Missivus/missivus-wordpress/releases/tag/v0.1.1
[0.1.0]: https://github.com/Missivus/missivus-wordpress/releases/tag/v0.1.0
