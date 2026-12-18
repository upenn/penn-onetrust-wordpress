=== Penn OneTrust Implementation & Remediation ===
Contributors: upenn
Tags: cookies, gdpr, privacy, onetrust, consent
Requires at least: 6.2
Requires PHP: 8.0
Tested up to: 6.7
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Injects the OneTrust cookie consent scripts, audits content for third-party embeds that set cookies before consent, and auto-remediates where a safe fix exists. Every change is logged and reversible.

== Description ==

Companion plugin to the University of Pennsylvania's OneTrust Implementation & Remediation Drupal module, sharing the same embed engine so a site behaves identically on either platform. Penn sites on Drupal 10/11 should use the module instead: https://github.com/upenn/penn-onetrust-drupal

Penn does not use OneTrust's script auto-blocking, so embeds already in your content load and set cookies whether or not the visitor has consented. Some providers have a privacy-friendly URL that avoids this; the rest need to be held back until consent or replaced with a link. This plugin puts the OneTrust scripts as early in the head as WordPress allows, then finds those embeds and fixes the safe cases — leaving anything that needs a human decision to a human.

**Report-only by default.** From activation until you switch to auto-fix mode, nothing on your site is modified.

* Injects the OneTrust snippet at the earliest `wp_head` priority — with an honest limitation: scripts hard-coded in your theme's `header.php` before `wp_head()` still win. Use the built-in "Verify head order" check or manual injection mode.
* Audits posts, pages and public custom post types (Tools → OneTrust audit), covering Vimeo, YouTube, Google Maps, Wistia and Box plus a catalog of 48 further providers.
* Labels every finding with a **severity** — *Breaks embedded content*, *May break a form or transaction*, or *Needs review* — so you can tell what a visitor would actually lose.
* Auto-fixes the safe cases only: YouTube embeds are rewritten to `youtube-nocookie.com` and Vimeo embeds get the DNT parameter.
* Optionally wraps blocked iframe embeds in **consent placeholders** (see below).
* Skips pure analytics and tagging on purpose — nothing visibly breaks when those are blocked, and reporting them buries the findings that matter.
* Bulk remediation with one click; every change is logged with its original value and can be rolled back individually. WordPress revisions are a second safety net.
* Ships the university-required "Manage Cookies" footer button (`ot-sdk-show-settings`) as a toggle or a `[penn_onetrust_cookie_settings]` shortcode.
* Optionally **hides the banner on non-production hostnames** (dev/staging), so the persistent consent banner never gets in the way of testing there.

= Blocked-content placeholders =

Off by default. When enabled **and** the plugin is in auto-fix mode, applying fixes wraps manual iframe findings from the *Breaks embedded content* and *May break a form or transaction* buckets in a OneTrust-gated placeholder: the iframe's `src` moves to `data-src`, the iframe gains the configured `optanon-category-C0004`-style class, and visitors see a local message with a button that opens the OneTrust preference center. Once the visitor consents to that category, the bundled script restores the `src` and hides the message without a page reload.

This follows OneTrust's custom common-HTML pattern, but the markup is generated, logged and reversible by the plugin instead of pasted in by hand.

UserWay accessibility widgets are deliberately skipped — an accessibility tool should be exempted from blocking, not hidden behind a cookie wall. *Needs review* findings are skipped too, since the provider has not been identified yet.

Note that placeholders are written into post content, so switching the setting back off does not remove existing placeholders — roll them back from the action log. The placeholder script stays loaded regardless of the setting for that reason: without it, already-gated iframes would never get their `src` restored.

== Installation ==

1. Download the latest release from https://github.com/upenn/penn-onetrust-wordpress/releases (the repository is public). Rename the unzipped folder to `penn-onetrust`, copy it to `wp-content/plugins/`, and activate the plugin.
2. Open Settings → Penn OneTrust. The property ID ("domain script ID") is pre-filled with the university-wide default; every site on the upenn.edu domain shares it, so change it only if OneTrust has issued your site its own ID.
3. Click "Verify head order now" and address any warning.
4. Open Tools → OneTrust audit and run the first scan.
5. Review the findings, click "Preview fixes" to see exact before/after URLs, then switch Mode to auto-fix when you are ready.

Both admin screens require the `manage_options` capability.

== Frequently Asked Questions ==

= Does it change my content as soon as I activate it? =

No. The plugin starts in report-only mode and only reads. Content is modified only after you switch Mode to auto-fix and click "Apply fixes" (or leave the render-time filter on, which rewrites output without touching the database).

= Can I undo a fix? =

Yes. Every applied change is in the action log at the bottom of Tools → OneTrust audit, with a Roll back button. If someone edited the post after the fix, rollback refuses rather than overwrite their work — restore from the post's revision history instead.

= Why is my reCAPTCHA / Google Form listed but not fixed? =

Those need a human decision: gating them behind consent can stop visitors submitting forms. They are reported with severity *May break a form or transaction* and guidance. Consent placeholders can gate them for you if that is the decision you want.

= Why is the plugin's script loading on pages with no placeholders? =

So that turning the placeholder setting off never strands already-gated embeds without the script that restores them. The script no-ops when there is nothing gated on the page.

= How do I test without affecting production consent records? =

Append `-test` to the property ID (e.g. `019efefd-…-test`). OneTrust then serves the test version of the consent scripts and banner, so nothing is recorded against production consent data. Remove the suffix before launch.

= How do I hide the banner on dev and staging sites? =

Enable "Hide the banner on non-production hostnames" on the settings page and list the hostnames. On those hosts the OneTrust scripts are not injected at all: no banner, and consent placeholders load their embeds unconditionally, so the site behaves as fully consented for testers. A pattern like `*.staging.example.com` matches subdomains only — never the bare domain — so production cannot be suppressed by a wildcard. On Pantheon, enter dev/test/multidev platform domains exactly (e.g. `dev-my-site.pantheonsite.io`) rather than a wildcard, which would also match your live environment. Never list a hostname that serves production.

= Where can I add another embed provider? =

`includes/embed/ProviderCatalog.php` is plain data. The engine in `includes/embed/` is vendored verbatim from the Drupal module (https://github.com/upenn/penn-onetrust-drupal) — make changes there first, then port them here so the two platforms cannot drift.

== Changelog ==

= 1.2.1 =
* Changed: the plugin no longer injects `OtAutoBlock.js`. Penn does not use OneTrust's script auto-blocking, so only `otSDKStub.js` and `OptanonWrapper` are added, by the plugin and in the manual snippet.
* "Verify head order" now checks that `otSDKStub.js` is the first script in the head (it previously checked for `OtAutoBlock.js`).
* Added Libsyn and other podcast hosts to the provider catalog.
* Settings page: clarified that the domain script ID is shared across upenn.edu.

= 1.2.0 =
* New: hide the consent banner on non-production hostnames (Settings → Penn OneTrust). On the listed hostnames the OneTrust scripts are not injected at all — no banner and no auto-blocking — and consent placeholders load their embeds unconditionally, so a dev or staging site behaves as fully consented for testers. The "Manage Cookies" button is hidden there too, since OneTrust is not loaded to open a preference center. Hostname matching follows the Drupal module exactly: one hostname per line, `#` comments allowed, `*.example.com` matches subdomains only (never the bare domain, so production is never suppressed by a wildcard). Off by default; seeded with common local dev hosts. On Pantheon, enter dev/test/multidev platform domains exactly rather than a wildcard. The "Verify head order" check treats a suppressed home host as a pass rather than a missing snippet.
* Added `tests/banner-suppressor-smoke.php`, a dependency-free smoke test for the hostname matching, ported from the Drupal module's unit tests.

= 1.1.0 =
* Added optional blocked-content placeholders: manual iframe findings in the *Breaks embedded content* and *May break a form or transaction* buckets can be wrapped in a OneTrust-gated placeholder, with the iframe `src` moved to `data-src` and restored on consent. Off by default; configurable category ID, heading, message and button label. UserWay widgets and *Needs review* findings are skipped.
* Embeds that are already consent-gated are now reported as compliant instead of needing attention, so re-scans stay clean.
* The audit's SQL prefilter now includes a generic `<iframe` match, so catalog providers (reCAPTCHA, Google Forms, Qualtrics, Eventbrite and the rest) are found in posts that do not also contain a YouTube/Vimeo/Maps/Wistia/Box URL. Previously those findings were only discovered incidentally.
* Added `tests/consent-placeholder-smoke.php`, a dependency-free smoke test for the vendored engine.
* Added a full README.md for the repository.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.2.1 =
Stops injecting OtAutoBlock.js. If you use manual mode, delete the OtAutoBlock.js script line from your theme's header.php; updating the plugin does not change your theme.

= 1.2.0 =
Adds an off-by-default option to hide the banner on non-production hostnames. Nothing changes on existing sites until you enable it on the settings page.

= 1.1.0 =
Adds optional consent placeholders for blocked iframe embeds, off by default. The audit now also finds catalog-provider embeds in posts without a video/map URL, so expect the first scan after upgrading to report more findings than before.
