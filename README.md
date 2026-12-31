# LeadVault for Contact Form 7

> Never lose a Contact Form 7 lead again. Zero-loss custom DB storage, failed-mail auto-retry, follow-up reminders, 1-click reply templates, 30-day form reports, Slack/Discord/Zapier backup alerts, spam safety net, GDPR tools, and optional AI/MCP abilities.

![Version](https://img.shields.io/badge/version-1.4.7-0f766e)
![PHP](https://img.shields.io/badge/PHP-7.4%E2%80%938.4-777bb4)
![WordPress](https://img.shields.io/badge/WordPress-6.0%2B-21759b)
![License](https://img.shields.io/badge/license-GPLv2%2B-08171b)

## Why LeadVault?

By default, Contact Form 7 emails submissions and discards them. If SMTP fails, a server hiccups, or a spam filter flags a real customer, **that lead is gone forever**.

LeadVault upgrades Contact Form 7 into a calm, zero-loss lead vault and follow-up workspace — without bloating `wp_posts` or requiring external API keys.

## Key Features

- **Zero Lost Leads:** Captures every valid submission *before* `wp_mail()` runs in dedicated indexed tables (`wp_lvcf7_leads` + `wp_lvcf7_mail_logs`).
- **Auto-Retry Failed Emails:** Background exponential retry (`5m → 30m → 2h`) via WP-Cron, plus 1-click **Resend** and **Resend All** with original attachments.
- **Follow-Ups & Reports:** Actionable queue (**Overdue**, **Due Today**, **Waiting 24h+**, **Upcoming**), 1-click **Snooze** (`+1d`, `+3d`, `+1w`), pixel-accurate **30-Day Inquiry Report**, **Top Performing Forms**, reply rate %, best day, and peak hour insights.
- **Quick-Preview Drawer & Reply Templates:** Slide-over preview with 1-click reply templates sent straight from WordPress Admin (auto-logged in timeline and marked **Replied**).
- **Backup Alerts (Slack / Discord / Signed JSON):** SSRF-safe `wp_safe_remote_post()` alerts with optional HMAC-SHA256 signing and 1-click **Send Test Alert**.
- **Smart Local Scoring (0–100) & Auto-Tags:** Flags work vs disposable emails, brief depth, attachments, intent keywords, duplicates, and high link density locally — zero external APIs.
- **Spam Safety Net:** Soft-quarantines spam-flagged submissions with exact reasons and 1-click **Restore to Inbox**.
- **Protected Uploads & Safe CSV Export:** Randomized file storage blocked via `.htaccess`, `index.php`, and `web.config`; nonce/cap-protected downloads; UTF-8 BOM CSV export with formula-injection neutralization.
- **GDPR Privacy & Consent Receipts:** Snapshots exact acceptance checkbox wording, timestamps, and page URLs; exports and erases both Inbox and Quarantined leads via WordPress Privacy Tools.
- **Migration Importers & Status Monitor:** Duplicate-safe 1-click import from **Flamingo** or **CFDB7**, plus live per-form delivery health checks.
- **Optional AI / MCP Ready (10 Abilities):** Automatically exposes admin-only `leadvault/*` WordPress Abilities API tools (`list-forms`, `list-leads`, `get-lead`, `update-lead-status`, `resend-lead-mail`, `restore-quarantined`, `replay-webhook`, `get-stats`, `get-followups`, `get-reports`).

## Requirements

- WordPress **6.0+**
- PHP **7.4+** (tested on PHP 8.2)
- [Contact Form 7](https://wordpress.org/plugins/contact-form-7/) active

## Installation

1. Download `leadvault-for-contact-form-7-1.4.7.zip` from the **Releases** page (or zip this repository as `leadvault-for-contact-form-7.zip`).
2. In WordPress Admin, go to **Plugins → Add New → Upload Plugin**, upload the zip, and click **Activate**.
3. Open **LeadVault** in the sidebar. All new Contact Form 7 submissions are protected immediately.

## Security

- Strict `ABSPATH` direct-access guards in every PHP file
- Nonce verification and `manage_options` capability checks on every admin, AJAX, export, and download handler
- Prepared SQL queries across all database calls
- Escaped outputs and sanitized inputs (`http`/`https`-only SSRF-safe webhooks)
- Safe `unserialize(..., ['allowed_classes' => false])` on CFDB7 imports

## License

Licensed under the [GPLv2 or later](LICENSE).
