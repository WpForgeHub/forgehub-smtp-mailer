=== ForgeHub SMTP Mailer ===
Contributors: wpforgehub
Tags: smtp, mailer, email, phpmailer, email log
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Route outgoing site emails through any custom SMTP server with one-click presets, encrypted credentials, live connection checks, and test emails.

== Description ==

**ForgeHub SMTP Mailer** ensures your contact form messages, password resets, and store notifications actually land in the inbox—with zero bloat, zero external SaaS lock-in, and full control over your SMTP server.

Default PHP `mail()` frequently fails silently or lands in spam folders because shared hosts lack proper SPF, DKIM, and authenticated SMTP relays. ForgeHub SMTP Mailer replaces unreliable server mail with clean, authenticated PHPMailer SMTP routing in under a minute.

### Key Features (Free Version)
* **Custom SMTP Routing (TLS / SSL / None)**: Connect to any SMTP relay with configurable host, port, encryption, Auto TLS, and connection timeout.
* **One-Click Provider Presets**: Instant host/port/encryption autofill for Gmail / Google Workspace, Amazon SES, Mailgun, Postmark, Brevo, SendGrid, Microsoft 365, and Zoho Mail—while keeping every field freely editable.
* **Encrypted Credential Storage**: SMTP passwords are encrypted at rest with AES-256-CBC using your site's auth salt, or can be defined via the `WPFH_SMTP_PASS` constant in `wp-config.php`.
* **Sender Identity Enforcement**: Configure From Email, From Name, Force From overrides across all plugins, and an optional default Reply-To address.
* **Live SMTP Connection Tester**: Test TCP/TLS reachability, latency, and SMTP server banner directly from the settings screen.
* **Built-In Test Email Diagnostics**: Send formatted HTML or plain-text test emails and inspect exact PHPMailer error messages immediately if delivery fails.

### Pro Features (Separate Commercial Plugin)
Need complete delivery visibility and automatic failover? The separate commercial Pro edition is available at [WPForgeHub](https://wpforgehub.com/product/smtp-mailer/) and is not bundled in this free plugin:
* **Complete Email Delivery Log**: Records sent, failed, and fallback-delivered emails in a dedicated local table with status badges and error traces.
* **One-Click Email Resend**: Retry any failed order confirmation, password reset, or contact form email directly from the dashboard.
* **Automatic Fallback SMTP Server**: Configure a secondary SMTP relay that automatically takes over if your primary SMTP server fails.
* **Configurable Retention & Automated Purge**: Retain logs for 7–365 days with automatic daily cleanup.

== Installation ==

1. Upload the `forgehub-smtp-mailer` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the **Plugins** menu.
3. Navigate to **Settings > SMTP Mailer**.
4. Pick a provider preset or enter your SMTP host, port, encryption, and credentials, enable **Custom SMTP Routing**, and click **Save SMTP Settings**.
5. Click **Test Connection** and **Send Test Email** to verify end-to-end delivery.

== Frequently Asked Questions ==

= Will activating this plugin break my existing emails immediately? =
No. Custom SMTP Routing is disabled by default on fresh installations so you can enter and verify your server details before turning it on.

= How are my SMTP passwords stored? =
Passwords are encrypted locally using AES-256-CBC keyed with your site's authentication salt and are never rendered back in plain text. You can also define `WPFH_SMTP_PASS` in `wp-config.php` to avoid database storage entirely.

= Does this plugin send my emails or credentials to any third-party service? =
No. ForgeHub SMTP Mailer runs 100% locally on your server and connects directly to the SMTP host you configure.

= Does it work with WooCommerce, Contact Form 7, and other form plugins? =
Yes. Because it hooks cleanly into WordPress `phpmailer_init`, `wp_mail_from`, and `wp_mail_from_name`, every plugin using `wp_mail()` automatically routes through your SMTP server.

== Screenshots ==

1. ForgeHub SMTP Mailer settings dashboard showing SMTP routing status, one-click provider presets, encrypted credentials, sender identity, and live test email diagnostics.

== Changelog ==

= 1.0.0 =
* Initial stable release with custom SMTP routing, one-click provider presets, AES-256-CBC encrypted credential storage, From/Reply-To enforcement, live SMTP connection tester, test email diagnostics, and Pro Email Log, One-Click Resend, and Fallback SMTP failover.
