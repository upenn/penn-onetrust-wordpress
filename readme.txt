=== Penn OneTrust Implementation & Remediation ===
Contributors: upenn-webcompliance
Tags: cookies, gdpr, privacy, onetrust, consent
Requires at least: 6.2
Requires PHP: 8.0
Tested up to: 6.7
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Injects the OneTrust cookie consent scripts, audits content for embeds affected by OneTrust auto-blocking, and auto-remediates where a safe fix exists. Every change is logged and reversible.

== Description ==

Companion plugin to the University of Pennsylvania's OneTrust Implementation & Remediation Drupal module, sharing the same embed engine.

* Injects the OneTrust snippet at the earliest `wp_head` priority — with an honest limitation: scripts hard-coded in your theme's `header.php` before `wp_head()` still win. Use the built-in "Verify head order" check or manual injection mode.
* Audits posts, pages and public custom post types for Vimeo, YouTube, Google Maps, Wistia and Box embeds (Tools → OneTrust audit).
* Auto-fixes the safe cases only: YouTube embeds are rewritten to `youtube-nocookie.com` and Vimeo embeds get the DNT parameter. Everything else is reported with manual guidance.
* Report-only by default; nothing changes until you switch to auto-fix.
* Bulk remediation with one click; WordPress revisions provide a second safety net.
* Every change is logged with its original value and can be rolled back individually.
* Ships the university-required "Manage Cookies" footer button (`ot-sdk-show-settings`) as a toggle or a `[penn_onetrust_cookie_settings]` shortcode.

== Installation ==

1. Copy the `penn-onetrust` folder to `wp-content/plugins/` and activate the plugin.
2. Open Settings → Penn OneTrust. The property ID ("domain script ID") is pre-filled with this site's default; edit it only if OneTrust issues a new one.
3. Click "Verify head order now" and address any warning.
4. Open Tools → OneTrust audit and run the first scan.

== Testing with the test script ==

OneTrust serves a test version of the consent scripts when you append `-test` to the property ID, e.g. `019efefd-xxxx-test`. On a test/staging environment (such as a Pantheon multidev), enter the ID with the `-test` suffix in Settings → Penn OneTrust: the banner and cookie behavior run exactly as in production, but consent data is not recorded against the production property. Remove the `-test` suffix before going live.

== Changelog ==

= 1.0.0 =
* Initial release.
