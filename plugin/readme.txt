=== Penn OneTrust Implementation & Remediation ===
Contributors: upenn
Author: Aous Abbas
Author Email: aous@nursing.upenn.edu
Tags: cookies, gdpr, privacy, onetrust, consent
Requires at least: 6.2
Requires PHP: 8.0
Tested up to: 7.1.1
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Injects OneTrust consent scripts, audits content for embeds affected by OneTrust auto-blocking, safely remediates eligible embeds, provisions Penn compliance footer navigation, and records auditable site and network activity.

== Description ==

Companion plugin to the University of Pennsylvania's OneTrust Implementation & Remediation Drupal module, sharing the same embed engine.

* Injects the OneTrust snippet at the earliest `wp_head` priority — with an honest limitation: scripts hard-coded in your theme's `header.php` before `wp_head()` still win. Use the built-in "Verify head order" check or manual injection mode.
* Supports single-site and multisite installations. Network administrators can define and lock network defaults, view a cross-site audit rollup, and run guarded bulk actions across the network.
* Audits posts, pages and public custom post types for Vimeo, YouTube, Google Maps, Wistia and Box embeds (Penn OneTrust → Site Audit Log).
* Auto-fixes the safe cases only: YouTube embeds are rewritten to `youtube-nocookie.com` and Vimeo embeds get the DNT parameter. Everything else is reported with manual guidance.
* Report-only by default; nothing changes until you switch to auto-fix.
* Bulk remediation with one click; WordPress revisions provide a second safety net.
* Every change is logged with its original value and can be rolled back individually.
* Provisions Penn standard compliance links and the university-required "Manage Cookies" trigger in footer navigation. On a single site, the initialized menu remains editable in Appearance > Menus. On multisite, super administrators manage a network source of truth, see per-link drift, and synchronize managed links without removing unrelated site-local menu items.
* Includes the `[penn_onetrust_cookie_settings]` shortcode and the Penn Footer Compliance block for custom footer layouts. The cookie trigger opens OneTrust preferences when the OneTrust SDK is available.
* Provides a separate operational Activity Log with CSV export and configurable retention policies: local to a single site, or network-wide for multisite super administrators. This retention is independent from the per-site rollback audit log, which keeps original content for reversal.
* Lets each site exclude selected paths and posts/pages from script injection, audits, and remediation.

== Installation ==

1. Copy the `penn-onetrust` folder to `wp-content/plugins/` and activate the plugin.
2. Open Settings → Penn OneTrust. The property ID ("domain script ID") is pre-filled with this site's default; edit it only if OneTrust issues a new one.
3. Click "Verify head order now" and address any warning.
4. Open Penn OneTrust → Site Audit Log and run the first scan.

== Administration notes ==

= Footer compliance navigation =

The plugin initializes a Penn Footer Compliance menu and uses an existing theme footer location when one is available; otherwise it registers a fallback location. Add the Penn Footer Compliance block to a block-theme footer template when a theme needs explicit placement.

In a single-site installation, use Penn OneTrust → Footer Compliance Links for a guided editor, or Appearance → Menus for advanced menu placement. In multisite, use Network Admin → Penn OneTrust → Footer Compliance Menu as the network source of truth. The OneTrust settings trigger is a separate checkbox and never replaces or locks a link URL, including `#`. Sync adds, updates, reorders, or removes only links managed by the plugin; unrelated site-local menu items remain in place. Reset restores the plugin's standard managed links across the network.

= Activity and retention records =

The Site Audit Log records embed rewrites and supports rollback. Its per-site retention setting is on General Settings. The operational Activity Log records administrative actions, such as settings, scans, exports, retention-policy changes, and network governance actions. Its retention policies are configured separately on Log Retention Policies. In a single-site installation the operational log is local; in multisite it is a network-wide super-administrator log.

= Developer notes =

The embed detection and remediation engine in `includes/embed` is shared with the companion Drupal module. Keep changes to provider detection and remediation behavior compatible across both platforms; replacing the shared handling with WordPress-only behavior requires equivalent cross-platform tests.

The plugin injects OneTrust with the earliest available `wp_head` priority, but WordPress cannot place a hooked script before code hard-coded in a theme's `header.php` above `wp_head()`. Use **Verify head order now** after enabling plugin injection. When OneTrust must be the literal first script in `<head>`, select Manual injection and place the generated snippet before every other script in the theme header.

== Caching and optimization plugins ==

The plugin's OneTrust markup is safe to page-cache: the OneTrust SDK reads each visitor's consent in the browser. Caches can, however, retain an old version of the page after the plugin is activated/deactivated or OneTrust settings/exclusions change.

The plugin automatically purges the current site's WP Rocket, LiteSpeed Cache, W3 Total Cache, or WP Super Cache page cache after those changes. Network settings changes purge each site's supported cache. For a host cache, CDN, or another cache plugin, connect its purge API to the `penn_onetrust_purge_page_cache` action and also clear its cache after plugin activation/deactivation.

Do not combine, defer, delay, or move these scripts below another script: `OtAutoBlock.js` and `otSDKStub.js` from `cdn.cookielaw.org`. Those optimizations can prevent OneTrust auto-blocking from running first. Exclude both URLs from JavaScript optimization and purge the page/CDN cache after changing that rule.

== Embed parser compatibility ==

The embed engine intentionally retains its shared, regex-based tag handling. `WP_HTML_Tag_Processor` is available in the minimum supported WordPress version, but replacing the engine would create WordPress-only behavior and diverge from the companion Drupal module. Revisit that change only with equivalent cross-platform detection and remediation tests.

== Test consent configuration ==

OneTrust serves a test version of the consent scripts when you append `-test` to the property ID, e.g. `019efefd-xxxx-test`. On a test/staging environment (such as a Pantheon multidev), enter the ID with the `-test` suffix in Settings → Penn OneTrust: the banner and cookie behavior run exactly as in production, but consent data is not recorded against the production property. Remove the `-test` suffix before going live.

== Changelog ==

= 2.0.0 =
* Added multisite network defaults, per-setting locks, audit rollup, and bulk actions.
* Added network-governed footer compliance navigation with per-link drift status, guarded synchronization and reset, and managed-link preservation.
* Added the Penn Footer Compliance block and hardened the Manage Cookies menu trigger.
* Added separate single-site and network operational Activity Logs, CSV export, and configurable retention-policy management.
* Added local path and content exclusions.
* Improved audit, rollback, export, and asset-loading safeguards.

= 1.0.0 =
* Initial release.
