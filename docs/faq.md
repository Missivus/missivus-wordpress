# Frequently asked questions

## Does the shared mailbox need a Microsoft 365 licence?

No. An Exchange Online **shared mailbox** is free, up to 50 GB, and needs no licence assigned to it —
which is the point. Missivus authenticates as an *application*, not as the mailbox, so nobody has to
sign in as it and nothing has to be paid for it. (A licence is only required if you want to convert
it to a user mailbox, put it under litigation hold, or give it an archive.)

## Why not just use an SMTP plugin? There are dozens.

Because it is on borrowed time, and because of what it costs you today. Microsoft is retiring
basic-authentication SMTP AUTH for Microsoft 365: it is disabled by default for existing tenants
from the end of December 2026, unavailable to new tenants from 2027, and the final removal date
will be announced in the second half of 2027 (see Microsoft's
[announcement](https://techcommunity.microsoft.com/blog/exchange/exchange-online-to-retire-basic-auth-for-client-submission-smtp-auth/4114750)
and [updated timeline](https://techcommunity.microsoft.com/blog/exchange/updated-exchange-online-smtp-auth-basic-authentication-deprecation-timeline/4489835)).
What remains after that is SMTP AUTH with OAuth2. PHPMailer can speak it, but WordPress has no way
to set it up.
And even while it still works, SMTP means a licensed user account whose password sits on your
server as a shared credential, with no way to scope what it can do.

Graph with application permissions has neither problem: there is no password, no user, no licence,
and the credential is scoped by Exchange to one mailbox.

## Client secret or certificate — which should I use?

Start with a **client secret**. It is two clicks in Entra, there is nothing to manage on the
filesystem, and it is the documented route throughout the guide.

A **certificate** is stronger, because the secret never travels in a request body: Missivus signs a
short-lived assertion with the private key instead. Use it if your security policy asks for it, or if
you would rather rotate a file on disk than a value in a database. The trade is that you now have a
PEM file to keep readable by the web server and nobody else, and to replace before it expires.

Both are fully implemented and tested. You can switch between them at any time from the settings
page.

## How do I rotate the client secret?

Entra secrets expire — 24 months at most, and 6 months is the default. Rotation is deliberately
boring:

1. In your app registration, **Certificates & secrets → New client secret**. The old one keeps
   working until it expires, so there is no outage window.
2. Copy the new secret **Value** (not the Secret ID).
3. Paste it into **Settings → Missivus → Client secret** and click **Save Changes**. If you keep
   credentials in `wp-config.php` instead, change the constant there.
4. Press **Send test email** to confirm.
5. Delete the old secret in Entra.

Missivus caches the *access token*, not the secret, for at most 55 minutes — so the changeover is
immediate for new tokens and nothing needs restarting.

## What happens to the From address?

Application-only Graph sends as `/users/{sender}` and Exchange rejects a mismatched From, so the
configured shared mailbox always wins. When a plugin or theme asked for a different From — by
header or by the `wp_mail_from` filter — the requested address is kept as Reply-To (unless an
explicit Reply-To was set) and a warning with the requested domain goes to the log. Set your site's
From address to the shared mailbox and the warning goes away.

## What happens with attachments over 3 MB?

They still send. Graph's inline attachment limit is 3 MB, and the whole `sendMail` request is bounded
at 4 MB, so above that ceiling Missivus automatically switches to Graph's large-file path: it creates
a draft, uploads each large file in chunks through an upload session, then sends the draft. The
decision is made per message and is total-aware, so several medium files that add up also take the
safe path.

There is no setting for this and no way to configure it wrongly.

## My server can only reach allowed hosts. Which must I allow?

`login.microsoftonline.com` (the access token) and `graph.microsoft.com` (the email), always. For
attachments of 3 MB or more, also both upload hosts, `outlook.office365.com` and `outlook.office.com`.
Microsoft returns the upload address with each upload session: its documentation names
`outlook.office.com`, and a live send in December 2026 got `outlook.office365.com`. If an upload host is
blocked, ordinary email still goes out and only those large attachments fail, with the cause in the
log.

A national cloud (`MISSIVUS_LOGIN_BASE_URL`, `MISSIVUS_GRAPH_BASE_URL`) has its own hosts: allow those
instead.

## Why does the guide ask for Mail.ReadWrite as well as Mail.Send?

Only for that large-attachment path. Creating a draft message and opening an attachment upload
session are not covered by `Mail.Send`; Microsoft requires `Mail.ReadWrite` for them.

If your emails' attachments never reach 3 MB in total, you can grant `Mail.Send` alone. If they do and
`Mail.ReadWrite` is missing, the failure is loud and names the permission rather than being
mysterious.

Both permissions are limited to the one shared mailbox: with RBAC for Applications you assign the
`Application Mail.ReadWrite` role to the same mailbox scope; with the legacy access policy, the policy
covers every permission consented in Entra.

## Do I really have to limit the app to one mailbox?

Yes — treat it as part of the installation, not as hardening you might do later.

Without it, `Mail.Send` as an application permission means the app can send as **any mailbox in your
tenant**. Exchange Online narrows it to one. That single step is what turns "an app that can
impersonate everybody" into "an app that can send as noreply@". The guide gives you the exact
commands, and a test that must show another mailbox is out of reach before you go any further.

## RBAC for Applications or an application access policy?

RBAC for Applications in Exchange Online is the recommended method: it is Microsoft's current
mechanism and replaces application access policies, which Microsoft asks you not to create any more.
You grant the app the `Mail.Send` role in Exchange, already limited to one mailbox, instead of
consenting to it tenant-wide in Entra. The application access policy is the legacy alternative; it
still works and suits tenants that already use it. The install guide (Part 5) covers both. Do not
combine them for the same app: Exchange adds the grants together, so a tenant-wide `Mail.Send`
consent in Entra defeats an RBAC scope.

## The test email button is greyed out. What now?

The test sends with the settings that are **saved**, not with what is currently typed on screen, so
the button stays disabled until the stored configuration is complete and Missivus is switched on. The
note under the button says which of those is missing.

Fill in the fields, tick **Send email through Microsoft Graph**, and click **Save Changes**.

## Will Missivus break my email if I install it and do nothing?

No. It ships switched off. Activating the plugin changes nothing at all: `wp_mail()` keeps using
whatever WordPress was already using until you tick **Send email through Microsoft Graph**.
Deactivating the plugin restores the stock mailer with no cleanup.

The optional **fall back to the WordPress mailer** switch is also off by default, deliberately:
a failure you can see beats an email that quietly goes nowhere. Either way, every Graph failure is
written to the PHP error log at error level and announced on the `wp_mail_failed` action.

## What do visitors see when an email fails?

A generic message with a reference, if their form shows anything at all. Microsoft's error names your
tenant, your application and your mailbox, so since 0.1.3 it is shown only to an administrator who
presses **Send test email**. The PHP error log has the error codes under the same reference:
[how to look one up](INSTALL.md#looking-up-a-reference).

On Multisite, an administrator of a single site sees the full error only when that site's own
settings supply every value. If any of it comes from `wp-config.php`, they get the reference, and the
super administrator sees the error.

## Which PHP and WordPress versions do I need?

PHP 8.3 and WordPress 6.9, or later. On an older PHP the plugin does not run: administrators see a
notice, and WordPress sends email with its own mailer. **Tools → Site Health** tells you when your PHP
may lack the security fixes of November 2026 (older than 8.3.37, 8.4.28 or 8.5.13).

## Do embedded images work?

Yes. WordPress 6.9 added an `embeds` argument to `wp_mail()`: files keyed by a Content-ID, which the
HTML shows with `<img src="cid:…">`. Missivus sends each one to Graph as an inline attachment under
that Content-ID, and applies the `wp_mail_embed_args` filter as WordPress does.

Two limits. An image that cannot be read is left out with a warning in the log, and the rest of the
email is sent, as WordPress's own mailer does. (An unreadable *attachment* still fails the send.) And
an embedded image of 3 MB or more is sent as an ordinary attachment, with a warning: Microsoft takes
files that size in a separate upload, and Missivus cannot place those inline yet.

## Which emails go through Missivus? Do contact-form plugins work?

Anything that calls `wp_mail()` — which is password resets, new-user emails, comment notifications,
WooCommerce order email, and practically every form plugin (Contact Form 7, Gravity Forms, WPForms,
Ninja Forms all use it). Missivus takes over through WordPress's own `pre_wp_mail` seam, before
PHPMailer is even constructed. A plugin that opens its own SMTP connection instead of calling
`wp_mail()` is untouched — and if another mail plugin has already claimed `pre_wp_mail`, Missivus
leaves its answer alone rather than double-sending. Run one mailer plugin at a time.

## Headers my plugin sets — Cc, Bcc, Reply-To, HTML — do they survive?

Yes: From (display name kept, address forced), Reply-To, Cc, Bcc and Content-Type (HTML or plain
text) are all carried over. Missivus carries no other header (`List-Unsubscribe`, `X-…`); each one
it drops is named in a log line rather than silently vanishing.

WordPress's PHPMailer is not used at all, so whatever a plugin changes in the `phpmailer_init`
action — a plain-text alternative body, DKIM, its own SMTP server — has no effect.

## I got an error code from Microsoft. What does it mean?

The common ones, in full in the [installation guide's troubleshooting table](INSTALL.md#when-it-does-not-work):

| Code | Usually means |
| --- | --- |
| `AADSTS7000215` | Wrong client secret — often the Secret **ID** was copied instead of the **Value** |
| `AADSTS900023` | Wrong Directory (tenant) ID |
| `AADSTS700027` | The certificate WordPress is using is not the one uploaded to Entra |
| `ErrorAccessDenied` | The app's scope does not cover this mailbox, the permission was never granted, or a new RBAC assignment has not reached Exchange yet (up to 2 hours) |
| `ErrorAccessDenied` only on big attachments | `Mail.ReadWrite` is missing |
| `MailboxNotEnabledForRESTAPI` | The sender address is not a real Exchange Online mailbox |
| "mailbox is either inactive, soft-deleted…" | The mailbox has not finished provisioning — wait and retry |

Secrets are redacted before anything is logged or shown. The result of a test email still names your
tenant, application and mailbox, so remove those before you paste it into an issue.

## Does it work on multisite?

Yes, per site: each site has its own settings — or its own constants — and sends as its own
configured mailbox. Network activation works; there is no network-wide settings screen in this
version.

## Where do I report a bug, or a security problem?

Bugs and feature requests: the
[issue tracker](https://github.com/Missivus/missivus-wordpress/issues).

Security problems: email <security@missivus.com> instead, and please give us a chance to fix it
before it becomes public. [docs/SECURITY.md](SECURITY.md) documents what has already been reviewed.
