=== Missivus ===
Contributors: missivus
Tags: email, microsoft 365, office 365, wp_mail
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.1.5
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Send WordPress email through Microsoft 365 from one shared mailbox, using the Microsoft Graph API. No SMTP and no user login.

== Description ==

Missivus sends every `wp_mail()` email through the Microsoft Graph API, as one Microsoft 365 shared mailbox. It signs in as an app registration in your own tenant, with the **Mail.Send** application permission, so nobody signs in as a person. Password resets, order confirmations and form notifications all go out that way, with nothing to switch over form by form.

Why not SMTP? Microsoft is retiring basic authentication for SMTP AUTH: disabled by default for existing tenants from the end of December 2026, unavailable to new tenants from 2027, with a final removal date to be announced in the second half of 2027. PHPMailer can do the OAuth2 SMTP that replaces it, but WordPress has no way to set that up.

= What makes Missivus different =

* **One shared mailbox, and nobody signs in.** A shared mailbox needs no licence. Nothing breaks when someone leaves the company or changes a password.
* **Limited to that one mailbox.** Exchange Online limits the app to the shared mailbox, so it cannot send as anyone else in your tenant. The install guide treats this as a required step and shows how to check it.
* **Attachments of 3 MB or more work.** They are uploaded through a Graph upload session automatically.
* **Every credential can live in `wp-config.php`** instead of the database.
* **All of it is free.** There is no paid version.

= What it does =

* HTML or plain text, several recipients, Cc, Bcc, Reply-To, attachments, and images embedded with the `embeds` argument that WordPress 6.9 added to `wp_mail()`.
* A client secret, or a certificate as optional hardening.
* Constants in `wp-config.php` (`MISSIVUS_TENANT_ID`, `MISSIVUS_CLIENT_ID`, `MISSIVUS_CLIENT_SECRET`, `MISSIVUS_SENDER` and others) win over the settings page and are never written to the database.
* Nothing fails silently. A failed send is logged, announced on the `wp_mail_failed` action and reported as failed, unless you turn on the fallback to WordPress's own mailer.
* Visitors and other plugins never see Microsoft's error. They get a short message with a reference; the PHP error log has Microsoft's error codes under the same reference.
* A **Send test email** button that shows administrators Microsoft's full answer.
* No Composer packages and no SDK.

= What you need =

* WordPress 6.9 or later; PHP 8.3 or later with the `openssl` and `json` extensions.
* A Microsoft 365 tenant, and an administrator who can create an app registration and run a few Exchange Online PowerShell commands.
* A shared mailbox to send from.

Missivus is free and open source (GPLv3), made by [Solvetus](https://solvetus.com). Translations come from translate.wordpress.org.

Missivus is not affiliated with, endorsed by or sponsored by Microsoft. Microsoft, Microsoft 365 and Outlook are trademarks of the Microsoft group of companies.

== External services ==

Missivus connects to Microsoft, and only when it sends email. Nothing is sent while the plugin is switched off, and nothing goes to Solvetus or anyone else.

* **login.microsoftonline.com** (Microsoft Entra ID), to get an access token. It receives your Directory (tenant) ID, Application (client) ID and credential: the client secret, or a token signed with your certificate. It returns an access token, which Missivus caches for up to 55 minutes.
* **graph.microsoft.com** (Microsoft Graph), to send the email. It receives the email: content, recipients, attachments and embedded images.
* **outlook.office365.com** or **outlook.office.com** (Exchange Online), for each attachment of 3 MB or more, which Microsoft requires to be uploaded on its own, to an address it returns. It receives the content of that attachment.

If you set `MISSIVUS_LOGIN_BASE_URL` or `MISSIVUS_GRAPH_BASE_URL` for a national cloud, those addresses replace the first two, and attachments go to the upload address that cloud's Graph returns.

These services are provided by Microsoft under the [Microsoft Product Terms](https://www.microsoft.com/licensing/terms/), the [Microsoft APIs Terms of Use](https://learn.microsoft.com/legal/microsoft-apis/terms-of-use) and the [Microsoft Privacy Statement](https://www.microsoft.com/privacy/privacystatement).

== Installation ==

1. Install and activate the plugin. That changes nothing yet: Missivus starts switched off, and WordPress sends email as before.
2. In Microsoft Entra, create an app registration and give it a client secret.
3. Create a shared mailbox to send from, and limit the app to it in Exchange Online. RBAC for Applications is the recommended way; it grants the **Mail.Send** permission already limited to that mailbox (add **Mail.ReadWrite** if an email's attachments can add up to 3 MB or more).
4. In WordPress, open **Settings → Missivus**. Fill in the Directory (tenant) ID, Application (client) ID, client secret and sender mailbox, tick **Send email through Microsoft Graph**, and save.
5. Click **Send test email**.

The [installation guide](https://github.com/Missivus/missivus-wordpress/blob/main/docs/INSTALL.md) spells out every click, for someone who has never opened Microsoft Entra.

== Frequently Asked Questions ==

= Does the shared mailbox need a licence? =

No. An Exchange Online shared mailbox is free up to 50 GB. Missivus signs in as the app, not as the mailbox, so nobody has to sign in as it.

= Will installing Missivus change my email if I do nothing? =

No. It ships switched off, and `wp_mail()` keeps working as before until you tick **Send email through Microsoft Graph**. Deactivating restores WordPress's own mailer.

= What does the From address become? =

The shared mailbox, always: Exchange refuses anything else. When something asked for a different From, that address becomes the Reply-To, and the log has a warning. Set your site's From address to the shared mailbox to silence it.

= What happens when Microsoft is down or the secret has expired? =

`wp_mail()` returns false, `wp_mail_failed` fires with a short message and a reference, and the PHP error log has Microsoft's error codes under that reference. **Send test email** shows the full answer. The fallback to WordPress's own mailer is off by default: a failure you can see beats an email that goes out the wrong way.

= Do embedded images work? =

Yes. Images passed with the `embeds` argument of `wp_mail()` (WordPress 6.9) are sent inline, so `<img src="cid:…">` in the HTML shows them, and the `wp_mail_embed_args` filter works as in WordPress. An image that cannot be read is left out, with a warning in the log. One of 3 MB or more is sent as an ordinary attachment, with a warning: Microsoft takes files that size in a separate upload, which Missivus cannot place inline yet.

= Does everything I pass to wp_mail() reach Microsoft? =

The recipients, subject, body, attachments and embedded images do. The From address is always the shared mailbox. Of the headers, From, Reply-To, Cc, Bcc and Content-Type are carried over; others, such as `List-Unsubscribe` or `X-…` headers, are dropped with a note in the log. WordPress's PHPMailer is not used, so changes made in the `phpmailer_init` action (a plain-text alternative body, for instance) have no effect.

= My server can only reach allowed hosts. Which must I allow? =

login.microsoftonline.com and graph.microsoft.com, and for attachments of 3 MB or more both upload hosts, outlook.office365.com and outlook.office.com.

= Does it work on Multisite? =

Yes, per site: each site has its own settings, or uses the network's constants. Only a network administrator can set the certificate path. Uninstalling removes the settings from every site.

= Where do I get help, or report a security problem? =

Ask in this plugin's support forum or write to support@missivus.com. Bugs can also go to [the issue tracker](https://github.com/Missivus/missivus-wordpress/issues). Security problems: write to security@missivus.com, not in public.

== Screenshots ==

1. The settings page, filled in and saved.
2. A failed test email, with Microsoft's error.
3. Settings defined in wp-config.php: the fields are locked and show where the value comes from.

== Changelog ==

= 0.1.5 =
* Images embedded with the `embeds` argument of `wp_mail()` (WordPress 6.9) are sent inline. One of 3 MB or more is sent as an ordinary attachment; one that cannot be read is left out, and the email is sent.
* The readme says exactly which parts of `wp_mail()` reach Microsoft.
* The settings page and this readme name both upload hosts for attachments of 3 MB or more: outlook.office365.com and outlook.office.com.
* The plugin no longer includes translations: they will come from translate.wordpress.org. Until then, Missivus is in English.

= 0.1.4 =
* The settings page and this readme name every Microsoft address Missivus contacts.
* Security: the cached access token no longer appears in plain text under Settings → All Settings.
* Security, Multisite: only a network administrator can change the certificate path, and uninstalling removes the settings from every site.
* Fixed: notices on the settings page appeared twice.

Earlier versions: see [CHANGELOG.md](https://github.com/Missivus/missivus-wordpress/blob/main/CHANGELOG.md).

== Upgrade Notice ==

= 0.1.5 =
Sends embedded images inline. Translations are no longer included and will come from translate.wordpress.org; until then Missivus is in English.

= 0.1.4 =
Hides the cached access token from Settings → All Settings, removes the settings from every site on Multisite uninstall, and lets only network administrators set the certificate path. Nothing to reconfigure.
