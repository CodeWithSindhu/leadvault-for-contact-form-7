=== LeadVault for Contact Form 7 ===
Contributors: kevalsindhu
Tags: contact form 7, cf7, lead management, follow-ups, webhook
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.9
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Never lose a Contact Form 7 lead. DB backup, failed-mail auto-retry, follow-up reminders, reply templates, 30-day reports, webhooks & GDPR tools.

== Description ==

**LeadVault for Contact Form 7** upgrades Contact Form 7 into a zero-loss lead protection and pipeline suite without bloating `wp_posts`.

= Key Features =

* **Zero Lost Leads:** Captures every valid submission *before* `wp_mail()` runs.
* **Auto-Retry Failed Mail Queue:** Exponential backoff retry (`5m → 30m → 2h`) via WP-Cron plus 1-click Resend with attachments.
* **Fallback Webhooks (Slack / Discord / Signed JSON):** Real-time or fail-only alerts via SSRF-safe `wp_safe_remote_post()` with HMAC-SHA256 signing and 1-click replay.
* **Smart Local Lead Scoring (0–100) & Auto-Tags:** Detects work vs disposable emails, brief depth, attachments, intent keywords, duplicates, and high link density locally with zero external API keys.
* **Spam Quarantine (Never Lose False Positives):** Soft-quarantines spam-flagged submissions with exact reasons and 1-click **Restore to Inbox**.
* **Follow-Ups & Reports:** Actionable queue (Overdue, Due Today, Waiting 24h+, Upcoming), 1-click Quick-Reply templates, 30-day volume chart, top performing forms, reply rate %, best day, and peak hour insights.
* **GDPR Consent Receipts & Privacy Tools:** Snapshots exact acceptance wording, timestamps, and page URLs; registers WordPress Personal Data Exporter/Eraser and daily auto-retention purge.
* **Protected Uploads & Safe CSV Export:** Randomized file storage blocked via `.htaccess`, `index.php`, and `web.config`, authenticated download route, and formula-injection-safe CSV export.
* **One-Click Migration Importer & Health Monitor:** Import existing leads from **Flamingo** or **Contact Form CFDB7** without duplicates, plus live per-form delivery-rate & security checks.
* **AI / MCP Ready (10 Abilities):** Automatically registers `leadvault/*` WordPress Abilities API endpoints when available.

== External Services ==

LeadVault works 100% locally by default with zero external API calls, tracking, or telemetry.

If — and only if — a site administrator manually configures a **Webhook URL** in **LeadVault → Settings → Backup Alerts**, the plugin sends an outbound HTTPS POST request (via `wp_safe_remote_post()`) to that administrator-chosen endpoint (such as Slack, Discord, Zapier, or a custom URL) when triggered (`Only when email fails`, `Every new inquiry`, or clicking **Send Test Alert**).

Data sent when a webhook is enabled:
* **Slack / Discord format:** Reference ID, form title, inquiry subject, lead score, mail status, sender name/email, and auto-tags.
* **JSON format:** Event name, site URL, reference ID, form ID/title, status, mail status/error, lead score, tags, contact name/email/subject, submitted form field values, and submission timestamp (optionally signed with `X-LeadVault-Signature` HMAC-SHA256).

== Screenshots ==

1. LeadVault Inbox with 7-day activity chart, today's action snapshot, smart filter chips, and lead quality scores.
2. Slide-over Quick-Preview Drawer with follow-up reminders, 1-click reply templates, and private team notes.
3. Follow-Ups & Reports view showing overdue/due queues, 30-day inquiry volume chart, and top performing forms.
4. Clean 2-column Settings screen with toggle switches, backup alerts (Slack, Discord, Zapier), and GDPR controls.

== Changelog ==

= 1.4.9 =
* Removed discouraged `load_plugin_textdomain()` call (WordPress.org auto-loads translations since WP 4.6).
* Unslashed and sanitized `$_POST['webhook_url']` and `$_GET['ok'|'bad'|'cnt']` read-only notice parameters.
* Prefixed all variables in `uninstall.php` with `$lvcf7_` and prepared the `lvcf7_seq_` option deletion query.

= 1.4.8 =
* **Security / Bug Fix:** Added `lvcf7_parse_emails()` so multi-recipient addresses (`owner@shop.com, sales@shop.com`) and `Name <email>` recipients are preserved safely on mail logs and retries instead of being concatenated by `sanitize_email()`.
* **Resend Fidelity:** Preserved allowed original mail headers (`Content-Type`, `Cc`, `Bcc`, `Reply-To`, `From`, `MIME-Version`) when resending or auto-retrying emails.
* **AI / MCP Hardening:** Changed `enable_mcp_abilities` default to `0` (opt-in) and removed arbitrary `recipient` input from `leadvault/resend-lead-mail`.
* **Webhook Safety:** Escaped Slack mrkdwn (`&`, `<`, `>`) and disabled Discord mentions (`allowed_mentions: { parse: [] }`) so visitor input cannot ping channels.
* **Quick Reply Accuracy:** Removed the `HTTP_HOST` localhost bypass — failed replies are honestly logged as failed and never falsely marked Replied.
* **Importers:** Paginated Flamingo and CFDB7 importers cleanly past 500 records.
* **Spam Retention:** Added automatic quarantined spam cleanup (`quarantine_retention_days`, default `30` days) configurable in Settings.
* **Compliance:** Updated `Contributors` to `kevalsindhu` and added `== External Services ==` webhook disclosure.

= 1.4.7 =
* Shortened and normalized the main plugin header (`Description` now <= 140 chars, single-space header formatting) for strict Plugin Check parser compatibility.
* Rebuilt release archive with POSIX forward-slash (`/`) paths for reliable extraction on Linux, WordPress Playground, and WordPress.org.

= 1.4.6 =
* Resolved WordPress.org automated plugin scan checks: updated `Tested up to: 7.2`, added missing translators comment for `_n()`, escaped `$g['tone']` attribute output, switched CSV streaming to pure RFC 4180 output (removing `fwrite()`/`fclose()`), replaced `unlink()`/`rmdir()` with `wp_delete_file()` and `WP_Filesystem::rmdir()`, and removed unused `Domain Path` header.

= 1.4.5 =
* Added custom vector LeadVault brand mark (`assets/img/leadvault-mark.svg`) and WordPress Admin sidebar SVG icon (`assets/img/menu-icon.svg`).
* Replaced `LICENSE` stub with the full GNU General Public License v2 text.
* Removed placeholder `Plugin URI` ahead of public WordPress.org / GitHub release and added `Screenshots` section to `readme.txt`.

= 1.4.4 =
* Fixed `LVCF7_DB::insert_lead()` silently dropping `follow_up_at` and `replied_at` on insert (ensuring new leads and sample leads retain scheduled follow-ups immediately), plus duplicate-reference retry safety.
* Fixed GDPR Personal Data Exporter and Eraser to include both Inbox and Spam Safety Net (quarantined) leads.
* Fixed UTC vs site-local timezone mismatch in duplicate detection, 7-day/30-day stats, form health velocity, and retention purge queries.
* Captured exact `wp_mail_failed` error messages inside Quick Reply, restricted webhook setting sanitization strictly to `http`/`https`, verified lead existence on AJAX restore, preserved the Quarantine tab on bulk restore, and shortened `readme.txt` description to <= 150 chars for WordPress.org compliance.

= 1.4.3 =
* Fixed KPI card icon alignment and color on **Follow-Ups & Reports** and **Status & Import**: scoped `.lv-fu-kpi` typography rules to `> div > *` so they no longer override `.lv-set-icon` flex centering or dashicon size/color.

= 1.4.2 =
* Fixed **30-Day Inquiry Report** chart geometry: locked Y-axis labels and dashed gridlines strictly to the bar canvas (no longer offset by the X-axis label row), anchored value labels cleanly above bars with zero top-edge overflow, guaranteed even integer Y-axis ticks, and added subtle zero-day baseline markers so all 30 days remain visible.
* Balanced **Follow-Ups & Reports** two-column layout (`1fr / 1.15fr`) with uniform card spacing and ellipsis protection on long form titles.
* Added missing flex spacing rules for **Quick-Preview Drawer** follow-up reminder pills (`.lv-fu-pills`) and reply template chips (`.lv-tpl-row`), plus instant `Replied ✓` button state update.
* Added scoped `box-sizing: border-box`, centered search icon, responsive horizontal table scroll on **Status & Import**, and consolidated duplicate `@media` breakpoints.

= 1.4.1 =
* Refined **Follow-Ups & Reports** layout with compact all-clear card, Top Performing Forms ranking badges, Y-axis 30-day chart, and cleaner Inbox search placeholder.

= 1.4.0 =
* Upgraded **Status & Import** with a 4-tile safety summary strip, plain-English protection checklist, and direct **View →** links per form.
* Added 1-click **Resend All** action on **Rescued Emails** when multiple emails failed.
* Strengthened typography contrast and readability (`#4b5e66` muted text, cleaner table spacing, clearer row hover states) across all screens.

= 1.3.0 =
* Replaced the Kanban board with **Follow-Ups & Reports** — an actionable queue showing Overdue, Due Today, Upcoming, and Unreplied (24h+) leads alongside 30-day trend charts, top performing forms, reply rate %, best day of week, and peak hour insights.
* Added **Quick-Reply Templates** (send replies straight from WordPress Admin inside the Quick-Preview Drawer or Lead Detail page, auto-logged in the timeline and marked Replied).
* Added **Follow-Up Reminders & Snooze** (`Tomorrow`, `+3 days`, `+1 week`) plus **Mark Replied** quick action.
* Added 2 new MCP abilities (`leadvault/get-followups`, `leadvault/get-reports`) — 10 total.

= 1.2.0 =
* Redesigned entire WordPress Admin workspace with a calm light SaaS aesthetic, plain-English labels, initials avatars, and human relative timestamps.
* Added 7-day activity bar chart and visual customer pipeline funnel on the Inbox screen.
* Added slide-over Quick-Preview Drawer with 1-click Reply (`mailto:`), Copy Email, inline status change, AJAX private notes, and 1-click Resend.
* Added smart quick-filter chips (`All`, `Unread`, `Hot (75+)`, `Needs Resend`, `Today`).
* Added 1-click **Send Test Alert** button for Slack, Discord, and Zapier backup alerts.

= 1.1.0 =
* Added exponential Auto-Retry Queue (5m / 30m / 2h) and global failed-mail WP Admin alert banner.
* Added SSRF-safe fallback webhooks (Signed JSON HMAC-SHA256, Slack, Discord) with 1-click replay.
* Added zero-API Smart Lead Scoring (0–100), auto-tags, duplicate & disposable email detection.
* Added soft Spam Quarantine tab with 1-click Restore to Inbox.
* Added GDPR Consent Receipts capturing acceptance checkbox text & UTC timestamp.
* Added Drag-and-Drop Kanban Pipeline Board and AJAX inline table actions.
* Added Form Health Monitor, Flamingo & CFDB7 one-click importers, and "+ Send Test Lead" self-test.
* Redesigned entire WP Admin UI with dark-pine SaaS header, tabbed navigation, KPI cards, score gauge, and toast notifications.
* Added 2 new MCP abilities (`leadvault/restore-quarantined`, `leadvault/replay-webhook`) — 8 total.

= 1.0.0 =
* Initial release: custom DB tables, pre-mail capture, failed-mail queue & 1-click resend, protected uploads, safe CSV export, GDPR exporter/eraser, and WordPress Abilities API.
