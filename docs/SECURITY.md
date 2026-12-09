# Missivus — security review

The standing security document for Missivus for WordPress v0.1.5.

Two halves. The first is inherited: the Microsoft Graph transport under
`src/Vendor/Solvetus/Missivus/` is vendored **byte-for-byte unchanged** from
[missivus-matomo](https://github.com/Solvetus/missivus-matomo), whose
[security review](https://github.com/Solvetus/missivus-matomo/blob/main/docs/SECURITY.md)
(performed 2026-08-17 against its v0.1.1 tree, with finding 12 added 2026-08-18) covers it in
full — every finding below marked
*(inherited)* was fixed or verified there and arrives here by vendoring. The second half is the
WordPress-specific surface: the settings model, the admin page, the test-email endpoint and the
adapters, written against this tree.

Nothing in this document contains a credential.

---

## Summary

| # | Property | Status |
| --- | --- | --- |
| 1 | A base-URL override cannot aim credentials at another host | **Enforced** *(inherited)* |
| 2 | A mid-upload failure cannot leak the pre-authenticated upload URL | **Enforced** *(inherited)* |
| 3 | Secret redaction in logs and exceptions | **Enforced** *(inherited)*, tested here too |
| 3a | Endpoint override URLs never reach an error, the log, or the admin screen | **Fixed in 0.1.1** *(inherited)* |
| 3b | Microsoft's error text reaches nobody but the administrator running a test | **Fixed in 0.1.3** |
| 3c | Redirects are not followed with credentials | **Fixed in 0.1.3** |
| 4 | Secrets in HTML source, page output, or the browser | **Verified clean** |
| 5 | Capability and nonce on the test-email endpoint | **Verified** |
| 6 | Input validation on every setting; on Multisite only a network administrator sets the certificate path | **Enforced**, path rule since 0.1.4 |
| 7 | A constant-defined secret never touches the database | **Enforced** |
| 8 | The Graph access token is cached in a transient (hidden from /wp-admin/options.php since 0.1.4) | **Accepted, documented** |
| 9 | A superuser can send test mail to any address, unthrottled | **Accepted, documented** |
| 10 | A DB-stored client secret is stored in plaintext in wp_options | **Mitigated, not eliminated** |

---

## Inherited from the transport (and why it matters here)

### 1. Base URLs are refused unless they are bare https origins

`MISSIVUS_GRAPH_BASE_URL` and `MISSIVUS_LOGIN_BASE_URL` exist for sovereign clouds and the test
suite. Either one is a knob that could aim a client secret or a live bearer token at a host we
never meant to talk to — so `Endpoint::normalise()` refuses anything that is not a bare `https`
origin (no `http`, no embedded credentials, no query string, no malformed host) *before any request
is built*. The refusal follows the normal failure policy: logged, announced on `wp_mail_failed`,
never silent.

Until 0.1.1 that refusal repeated the rejected URL back verbatim, so a base URL carrying
credentials or a token could reach the PHP error log and the admin notice. See 3a.

### 2. The upload URL is treated as a credential

Graph's large-attachment upload URL is pre-authenticated: anyone holding it can write to that
draft. A transport failure mid-upload is converted into a redacted `GraphException` with the URL
masked out, and `Redactor` blanks any `uploadUrl` field in an echoed response body.

### 3. Redaction on the way to a log or an error

Every string Missivus logs or shows passes through `Redactor` first: the literal secrets we hold
are blanked wherever they appear (which catches Entra echoing a submitted value back), and shape
matching blanks `access_token` / `client_secret` / `client_assertion` / `uploadUrl` JSON fields,
secret-looking `name=value` parameters, credentials and fragments inside a URL, `Bearer` headers,
and bare JWTs. A `preg_replace` failure returns the
mask, not the input: it fails closed. `Auth\Credentials` additionally neuters `__toString()` and
`__debugInfo()`, so a `var_dump` or a stack trace renders `credential=redacted`.

The suite here re-tests this through the WordPress path: an Entra error body deliberately echoing
the configured secret reaches the log and the settings page with the secret masked
(`MailerTest::testAnEntraErrorEchoingTheSecretIsRedactedEverywhere`,
`TestEmailEndpointTest::testAFailedTestShowsTheMicrosoftErrorBodyRedacted`).

### 3a. Endpoint override URLs are never repeated back

*Reported against the Matomo plugin by [@textagroup](https://github.com/textagroup) (Kirk Mayo) as
[missivus-matomo#1](https://github.com/Solvetus/missivus-matomo/issues/1); fixed upstream in v0.1.4
and vendored here in 0.1.1.*

The refusal in finding 1 used to end its message with the rejected value verbatim, and that message
then travelled the ordinary failure path — `Mailer::handle_failure()` logged it and attached it to
`wp_mail_failed`, and `Admin\TestEmail` put it in the admin notice — with no final redaction pass.
`MISSIVUS_LOGIN_BASE_URL=https://user:password@host`, or a base URL with `?access_token=…`, would
therefore have been rejected correctly and then written out in full.

Three layers now, none relying on the other two:

1. `Endpoint` builds every message from scheme, host, port and path only. Userinfo, query string and
   fragment are never concatenated into a message at all; a value it cannot parse, or a host name it
   cannot accept, is reported by reason rather than by value.
2. `Redactor` blanks credentials inside a URL (anchored on `://`, so an ordinary mailbox address is
   untouched), any `name=value` on the `Redactor::SECRET_PARAMS` list, and URL fragments.
3. `Mailer::redact()` is the single final pass over every string the mailer logs, hands to
   `wp_mail_failed`, or throws, via `GraphException::redactedWith()`. `Admin\TestEmail` applies the
   same pass to the text it stores for the admin notice.

`tests/Unit/EndpointRedactionTest.php` holds it, including two tests that define a poisoned
`MISSIVUS_LOGIN_BASE_URL` / `MISSIVUS_GRAPH_BASE_URL` in their own PHP process and drive the real
failure path, asserting the credential appears in neither the log, the `wp_mail_failed` payload, nor
the admin notice — and that no HTTP request was built at all.

### 3b. A failed send tells the public nothing

Redacted is not the same as public. Until 0.1.3 the message and data of `wp_mail_failed` held
Microsoft's answer, up to 2,000 bytes, with the tenant ID, the application ID and the mailbox. Secrets
were masked, but only after the text was cut: a secret repeated across the cut-off kept its first
part. We know of no Microsoft error that repeats the secret. The transport now masks first.
Form plugins may show that message to visitors. WooCommerce 10.9 and later copies it into its log and
into order notes, which shop managers can read.

Everything that goes wrong during delivery, including an error in another plugin's filter, is now
caught in `Mailer::handle()` and split three ways:

| Where | What |
| --- | --- |
| `wp_mail_failed`, and so every other plugin | A generic message with a reference; the caller's own `wp_mail()` arguments, as in core; `missivus_reference` |
| The PHP error log | One line, written as if the log were public |
| The result of **Send test email** | Microsoft's full answer, secrets redacted. Shown in that response and stored nowhere |

A log line can contain: the reference, the HTTP status, the OAuth or Graph error code, the AADSTS
code, the step that failed, a local cURL error (host and port), the certificate path, a draft ID, the
position and file type of an attachment or an embedded image, the domain of a requested From address,
the name of a dropped header, and for an unexpected error its class, file name and line. It never
contains Microsoft's response, the tenant ID, the application ID, the sender mailbox, a secret, a
token, an upload URL, the name or path of an attachment or an embedded image, an image's Content-ID,
or a stack trace.

Embedded images (`embeds`, WordPress 6.9) are sent to Graph like attachments, inline under their
Content-ID. Two of their outcomes are warnings, not failures: an image that cannot be read is skipped,
as WordPress's own mailer does, and one of 3 MB or more is sent as an ordinary attachment. Each warning
names the image by position and file type only (`EmbedsTest`, and the gate's "Embedded images"
section).

An exception thrown by a *listener* of `wp_mail_failed` or `wp_mail_succeeded` is not caught, as in
core. It has seen only the public message.

`tests/gate/` proves this on a real WordPress with WooCommerce, with canaries in the secret, in
Microsoft's error text and in an attachment name. It fails on 0.1.2.

**Data written by older versions is not cleaned up.** WooCommerce logs, order notes, `debug.log` and
the records of mail-logging plugins may still hold the old text.

### 3c. Redirects are not followed

`Adapter\HttpClient` used WordPress's default of following up to five redirects. WordPress repeats
the request's headers and body to the new host, so a redirect from the token endpoint would have
passed on the client secret, and one from Graph the access token. Microsoft's endpoints do not
redirect these requests, and they are only ever contacted over verified TLS, so this needed a
compromised or misconfigured endpoint or proxy. A redirect is now a failed send.

---

## The WordPress surface

### 4. Secrets never reach the page

The client secret and certificate passphrase are **write-only**: the settings page renders their
`<input type="password">` with an empty `value` always — a stored secret shows only the placeholder
*"Saved — enter a new value to replace it"*, and a constant-supplied one shows *"Defined in
wp-config.php"*. The smoke run greps the rendered settings HTML for the configured secret and finds
zero occurrences. There is no JavaScript in the plugin at all, and no REST surface.

An empty submission keeps the stored value, so saving the page cannot blank a secret — and cannot
echo one either.

### 5. The test-email endpoint

A POST to the settings page itself, in order: `current_user_can( 'manage_options' )` (wp_die 403
otherwise), `check_admin_referer()` (nonce), `is_email()` on the recipient. The recipient travels
in the POST body; the result is rendered — escaped — in the same response, so the error body never
rides in a URL and is never stored. The settings page is registered with the `manage_options`
capability, so WordPress turns everybody else away before the handler runs.

The Graph error body is deliberately shown to the operator — it is the single most useful thing for
diagnosing a broken app registration — and only from behind that capability check, redacted first.
On Multisite, a subsite administrator sees it only when their own site's settings supply every value.
When any `MISSIVUS_*` constant is in play, the configuration is the network operator's: the subsite
administrator gets the reference, and a super administrator the full error.

### 6. Input validation

Applied in the option's sanitise callback, so nothing invalid is stored: tenant ID must be a GUID
or a DNS domain; client ID a GUID; sender mailbox an email address; certificate path absolute with
no NUL byte; a secret longer than 1024 bytes or carrying whitespace/control characters — always a
copy-paste accident, and miserable to diagnose when nothing may print the value back — is rejected
on entry. Emptiness is never an error: the master switch is off by default precisely so a
half-filled settings page is a legitimate state. At the point of use, the tenant ID and sender
mailbox are additionally `rawurlencode()`d into URL paths by the transport.

On Multisite only a network administrator (`manage_network_options`) can change the certificate
path. It names a file on a server every site shares: a subsite administrator who could set it might
point it at another site's key and sign in with it, or use the error messages to learn which files
exist. For them the field is disabled and a posted value is discarded; the rest of the form saves
(`SettingsTest::testASubsiteAdministratorCannotChangeTheCertificatePath`).

### 7. The constants tier keeps secrets out of the database

Any `MISSIVUS_*` constant wins over the stored option, the UI renders the field disabled without
its value, and the sanitise callback **discards** a posted value for any constant-backed key — a UI
submission cannot copy a wp-config-managed secret into `wp_options`
(`ConstantOverridesTest::testAConstantDefinedSecretIsNeverWrittenToTheDatabase`).

---

## Accepted, and not fully fixed

### 8. The access token is cached in a transient

The bearer token lives in a WordPress transient — the options table, or the object cache if the
site has one. Since 0.1.4 it is stored as an array (`array( 'token' => … )`), so WordPress's own
`/wp-admin/options.php`, which prints string options in full, shows it only as "SERIALIZED DATA". That
hides it from a screen; it is not encryption. A string cached by 0.1.3 is ignored and replaced on the
next send (`AdapterTest::testATokenFromAnOlderVersionIsIgnored`). Anyone who can read the store
itself can send as the shared mailbox until the token expires. Not fixed, deliberately: the alternatives are no cache at all (a token round-trip to
Microsoft on every single email) or inventing at-rest encryption whose key would live next to the
data. The mitigations are real: the token lives at most 55 minutes, Exchange Online limits it to
one mailbox (RBAC for Applications, or the legacy application access policy), and **anyone who can read wp_options can already read
`wp-config.php`**, which may hold the client secret itself — the token is not the weakest link in
that scenario.

### 9. Test emails are unthrottled

An administrator can click **Send test email** repeatedly, to any address. The subject and body are
fixed, the recipient is the only chosen part, and the actor must already hold `manage_options` —
who could in any case install any plugin or reconfigure mail outright. A nuisance vector, not a
privilege one; Exchange Online's outbound throttling is the backstop. Worth revisiting if the
plugin ever gains a non-admin path to sending.

### 10. A client secret stored in the database is stored in clear

If the operator enters the client secret in the settings page, it is stored in `wp_options` as
plain text — exactly as every SMTP plugin's password is. WordPress offers no at-rest secret
encryption, and inventing one here would be false comfort: the key would have to live next to the
data. Mitigated rather than eliminated: the `wp-config.php` constants tier exists precisely so the
secret need never touch the database, it takes precedence, and when present the UI refuses to
write a secret at all. Certificate authentication — where WordPress stores only a *path* — remains
the strongest option.

WordPress core announced a Secrets API for 7.2 and withdrew it on 17 November 2026; 7.2 shipped
without it. When core ships one, Missivus will store the secret and the passphrase through it,
rather than adding an encryption scheme of its own that the core API would replace.

---

## Not in scope, worth stating

- **Limiting the app to one mailbox in Exchange Online is what bounds the blast radius.** Every
  risk above is contained by it: even full compromise of the credential only permits sending as one
  shared mailbox. [docs/INSTALL.md](INSTALL.md) Part 5 treats it as a required step, with a
  verification command, for that reason: RBAC for Applications, or the legacy application access
  policy.
- **Transport security to Microsoft.** All requests go through the WordPress HTTP API, so the
  site's CA bundle and proxy configuration apply, TLS verification stays at WordPress's default
  (on), and after inherited finding 1 the scheme can never be anything but `https`.
- **Multisite.** Options and transients are per-site, so one site's credentials are as reachable to
  a super admin as everything else on a network is — which is the multisite trust model, not a
  property this plugin can change. Two things the plugin does change: only a network administrator
  can set the certificate path (finding 6), and uninstalling removes the settings from every site of
  the network, not only the current one, because what stays behind includes a working client secret.

## Reporting a vulnerability

Email <security@missivus.com> with the details. Please do not open a public issue for a security
problem until it has been fixed.
