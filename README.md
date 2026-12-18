# Penn OneTrust Implementation & Remediation (WordPress)

A WordPress plugin for the University of Pennsylvania. Companion to the [Drupal module of the same name](https://github.com/upenn/penn-onetrust-drupal) — both share the same embed engine, so a site behaves identically on either platform.

**What problem does it solve?** Penn does not use OneTrust's script auto-blocking, so third-party embeds already on a page (videos, maps, forms, podcasts) load and set cookies whether or not the visitor has consented. Some providers have a privacy-friendly URL that avoids this; the rest need to be held back until consent or replaced with a link. This plugin (1) puts the OneTrust consent scripts as early in the page `<head>` as WordPress allows, and (2) finds those embeds, fixes the safe cases, and reports the rest, without touching anything a human should decide.

Written for **site owners and site administrators** — no coding is needed for anything described below. A section for developers is at the end.

---

## What it does

1. **Injects the OneTrust cookie consent scripts** (banner and preference center) at the earliest `wp_head` priority.
2. **Audits your content** for third-party embeds that set cookies before consent — posts, pages and public custom post types.
3. **Automatically fixes the two safe cases**, and, if you enable it, holds iframe embeds behind consent placeholders.
4. **Reports everything it will not fix**, with plain-language guidance for each item.
5. **Logs every action** (what changed, where, when, and by whom) with one-click rollback.
6. **Optionally hides the banner on non-production hostnames** (dev/staging) so testing there is never interrupted by the consent banner.

**Report-only by default.** From activation until you explicitly switch to auto-fix mode, the plugin changes nothing on your site. It only reads and reports.

---

## What is fixed automatically vs. what needs a person

Every finding carries two labels: a **status** (whether the plugin can fix it) and a **severity** (what a visitor would lose if OneTrust blocks it before consent). The severity buckets answer the question owners actually care about: *"Will visitors lose something visible or functional?"*

| Severity bucket | What lands here |
|---|---|
| **Breaks embedded content** | Blocked embeds leave a visible blank area or missing media: video (YouTube, Vimeo, Panopto, Brightcove, Kaltura, Mediasite, TED), audio/podcast (SoundCloud, Spotify, Simplecast, Acast, Libsyn, Buzzsprout, Podbean, Apple Podcasts, Megaphone, Omny Studio, Transistor, Captivate), social (Twitter/X, Facebook, Instagram, Substack), documents/data (Google Docs/Sheets/Drive, Box, Airtable, Smartsheet, Notion, Power BI, Infogram), maps/tours/calendars (Google Maps, YouVisit, Google Calendar), and interactive widgets (Intercom, Padlet, Skedda, Wistia) |
| **May break a form or transaction** | The embed backs a workflow: reCAPTCHA (blocked reCAPTCHA usually means forms cannot be submitted), Pardot/Salesforce forms, Gravity Forms, Google Forms, Wufoo, Qualtrics, Constant Contact, Eventbrite registration, Stripe embedded checkout |
| **Needs review — provider unclear** | Frames the URL alone can't explain: `about:blank` and no-src helper frames, local/relative frames, and external embeds not yet in the catalog |

**Automatic fixes remain only the two safe URL rewrites**: YouTube embeds → `youtube-nocookie.com`, and Vimeo embeds → the DNT parameter. Everything else is reported with severity-specific guidance for a human decision — gate behind consent, link out, or keep the embed unblocked.

**Analytics and pure tagging are deliberately not reported** (Google Tag Manager noscript, DoubleClick/Floodlight, CrazyEgg, Snapchat pixels, SODAR, Trade Desk, and similar). Nothing visibly breaks when they're blocked, and reporting them would bury the findings owners need to act on. Two exceptions worth knowing: **UserWay** (accessibility widget) is flagged with guidance to *exempt* it from blocking rather than consent-gate it — hiding an accessibility tool behind a cookie wall is itself an accessibility barrier — and OneTrust's own scripts are never flagged.

---

## Blocked-content placeholders (optional)

Off by default. When you enable it **and** the plugin is in auto-fix mode, applying fixes wraps manual iframe findings from the *Breaks embedded content* and *May break a form or transaction* buckets in a OneTrust-gated placeholder:

- the iframe's `src` moves to `data-src`, so the frame cannot load before consent;
- the iframe gains the configured `optanon-category-C0004`-style class;
- visitors see a local message with a button that opens the OneTrust preference center.

This follows OneTrust's custom common-HTML pattern, but the markup is generated, logged and reversible by the plugin rather than pasted in by hand. Once a visitor consents to the category, the bundled script restores each iframe's `src` and hides the message — no page reload.

Configure the category ID and the three visitor-facing strings under **Settings → Penn OneTrust → Blocked-content placeholders**. The category must be in OneTrust's `C0004` form; the plugin refuses to save anything else, because a bogus category would gate embeds behind a group that does not exist.

**UserWay accessibility widgets are deliberately skipped** — they should be exempted from blocking, not gated behind consent. Findings in the *Needs review* bucket are skipped too: the provider is unidentified, so there is nothing to make an informed decision about yet.

> **Before turning this off again:** placeholders are written into post content, so disabling the setting does not remove existing placeholders — roll the changes back from the action log first. The placeholder script stays loaded regardless of the setting for exactly this reason: without it, already-gated iframes would never get their `src` back and would stay blank.

---

## Installation

Requires WordPress 6.2+ and PHP 8.0+.

1. Get the plugin into `wp-content/plugins/penn-onetrust/`. The repository is public, so no GitHub account or token is needed.
   - **Download:** get the source code zip for the latest release from [Releases](https://github.com/upenn/penn-onetrust-wordpress/releases). It unzips to a folder named `penn-onetrust-wordpress-<version>`; rename it to `penn-onetrust` and copy it into `wp-content/plugins/`. Keep the `penn-onetrust` name so later updates replace the same plugin instead of installing a second copy.
   - **Git:** `git clone --branch 1.2.1 https://github.com/upenn/penn-onetrust-wordpress.git wp-content/plugins/penn-onetrust` (use the latest release tag).

   Then activate **Penn OneTrust Implementation & Remediation** under **Plugins**.
2. Open **Settings → Penn OneTrust**. The **domain script ID** is pre-filled with the university-wide OneTrust property; every site on the upenn.edu domain shares it, so change it only if OneTrust has issued your site its own ID.
3. Click **Verify head order now** and address any warning (see below).
4. Open **Tools → OneTrust audit** and run the first scan.

Both admin screens require the `manage_options` capability.

**Updating:** download the new release the same way and replace the contents of `wp-content/plugins/penn-onetrust/`, or run `git fetch --tags && git checkout <new-tag>` in that folder. Settings and the action log are kept. Check the release notes for anything to do by hand; for example, 1.2.1 asks manual-mode sites to remove `OtAutoBlock.js` from `header.php`.

## Your first audit

1. Open **Tools → OneTrust audit** and click **Run first scan**.
2. Read the dashboard: summary cards for auto-fixable count plus the three severity buckets, then the findings table with an *Edit* link straight to each post.
3. Use **Export CSV** to share the list with content owners.
4. Click **Preview fixes** and expand *Planned change* on any finding to see the exact before/after URLs. Nothing is modified.

## Turning on automatic fixes

1. Review the preview, then set **Mode** to *Auto-fix* on the settings page. If you want visitor-facing placeholders, enable **Blocked-content placeholders** and confirm the category ID (usually `C0004`).
2. On the audit page, click **Apply fixes** and confirm.
3. Every change is written to the **action log** at the bottom of the audit page, and each entry can be **rolled back** individually. If someone edited the post after the fix, the rollback refuses rather than overwrite their work — restore from the post's revision history instead.

## The "Manage Cookies" link

The university requires a cookie-preferences link on every page. Either:

- toggle **"Manage Cookies" button** on the settings page to print it in the footer, or
- place the `[penn_onetrust_cookie_settings]` shortcode in a menu, widget or footer block. It accepts a `label` attribute: `[penn_onetrust_cookie_settings label="Cookie settings"]`.

Both render a `button.ot-sdk-show-settings`, which OneTrust wires up to the preference center.

---

## The script-ordering requirement (please read this one)

The OneTrust SDK (`otSDKStub.js`) should be the **first script** in the page `<head>`, so the banner and consent state load before anything else runs. Non-script tags before it (`<meta charset>`, `<title>`) are fine.

The plugin does **not** inject `OtAutoBlock.js`. Penn does not use OneTrust's script auto-blocking, so only the SDK stub and the `OptanonWrapper` function are added.

**What this plugin guarantees:** the OneTrust tags are printed on `wp_head` at priority `-9999`, so they come before every script added by WordPress core, by other plugins, and by your theme's `functions.php`.

**What no plugin can guarantee:** `wp_head` only runs where the theme calls it. A `<script>` tag hard-coded in `header.php` *above* `wp_head()` still loads first, and nothing a plugin does can change that.

So the plugin ships two safeguards:

1. **Verify head order** (settings page) — fetches your home page over HTTP and reports the first `<script>` it actually finds in the `<head>`, so you are checking real output rather than assuming.
2. **Manual injection mode** — switch injection to *Manual* and paste the provided snippet (your ID already filled in) at the very top of your theme's `header.php`, above everything else. That is the hard guarantee. Use a child theme so a parent-theme update cannot revert it.

## Testing against OneTrust's test script

Append `-test` to the property ID (e.g. `019efefd-…-test`) and OneTrust serves the test version of the consent scripts. The banner and cookie behavior run exactly as in production, but consent is not recorded against the production property — useful on a staging or multidev environment. **Remove the `-test` suffix before going live.**

## Hiding the banner on non-production sites

The persistent consent banner gets in the way when clients are testing a dev or staging site. Settings → Penn OneTrust has a **"Hide the banner on non-production hostnames"** option with a hostname list. On a matching host the OneTrust scripts are not injected at all: no banner, and consent placeholders load their embeds unconditionally, so the site under test behaves as fully consented. The "Manage Cookies" button is hidden there too, since OneTrust is not loaded for it to open a preference center.

Hostname matching follows the Drupal module exactly:

- One hostname per line; lines starting with `#` are comments.
- A bare hostname (`dev.example.com`) matches only that exact host.
- `*.example.com` matches any subdomain but **never** `example.com` itself, so production is never suppressed by a wildcard intended for its dev sites.
- A leading dot (`.example.com`) behaves like the wildcard form.

Because settings are normally deployed unchanged to every environment, list only hostnames that do not serve production — never your production hostname. On Pantheon, enter dev/test/multidev platform domains exactly (e.g. `dev-my-site.pantheonsite.io`) rather than a wildcard, which would also match the live environment. The option is off by default; when enabled it applies to plugin injection only — in manual mode, remove the snippet from your theme on those sites instead.

---

## Drupal companion module

**→ [upenn/penn-onetrust-drupal](https://github.com/upenn/penn-onetrust-drupal)**

Penn sites on Drupal 10/11 use the companion module instead of this plugin. The two are deliberately kept at feature parity: the same embed engine (shared verbatim — see [For developers](#for-developers)), the same severity buckets, the same report-only-first model, the same optional consent placeholders, the same non-production banner suppression, the same action log with rollback, and the same university "Manage Cookies" requirement.

Where the platforms differ:

| | WordPress (this plugin) | [Drupal module](https://github.com/upenn/penn-onetrust-drupal) |
|---|---|---|
| Audit | Tools → OneTrust audit | Reports → OneTrust embed audit |
| Settings | Settings → Penn OneTrust | Configuration → System → Penn OneTrust |
| Scanned content | `post_content` of posts, pages, public CPTs | nodes, custom blocks, media (incl. *Remote video*) |
| Scan scope | SQL prefilter on `post_content` | every entity with a scannable field — no prefilter |
| Bulk runs | one-click apply | Batch API with a progress bar, plus Drush commands |
| Undo | action log rollback + post revisions | action log rollback + a new labelled revision |
| "Manage Cookies" | footer toggle or `[penn_onetrust_cookie_settings]` | footer toggle or the *Manage Cookies (OneTrust)* block |
| Script ordering | can't beat scripts above `wp_head()` in `header.php` | can't beat scripts hard-coded in `html.html.twig` |
| Access control | `manage_options` | three granular permissions |

If you maintain both, note that **changes to the shared engine belong in the Drupal module first** and are then ported here.

---

## Limitations (known and deliberate)

- **Only Vimeo and YouTube are ever auto-rewritten.** Google Maps, Wistia and Box embeds need human decisions and are reported, never silently changed.
- **Scanned content** is `post_content` for posts, pages and public custom post types. Embeds that live in theme templates, page-builder or block metadata, widgets, custom fields, or that a third-party plugin injects at render time are not rewritten — they will not appear in the audit.
- **The audit uses a SQL prefilter** (`SCAN_HOST_PATTERNS` in `includes/admin.php`) to avoid loading every post on large sites. It matches the known provider hosts plus any `<iframe`, which covers everything the placeholder feature can act on. A provider embedded purely as a `<script>` tag in a post with no iframe is the one case it can miss. The Drupal module has no prefilter, so this is the only place the two platforms differ in scan coverage.
- **Placeholders apply to iframes only.** Script-based embeds are reported, not wrapped.
- **No account identifiers are secret.** The pre-filled domain script ID is the public university-wide OneTrust property; override it with the `penn_onetrust_default_domain_script` filter.
- **Uninstalling drops the action-log table** (see `uninstall.php`). Export or roll back anything you need first.
- The plugin makes no third-party requests of its own beyond `cdn.cookielaw.org` and the one home-page fetch behind **Verify head order**.

## For developers

- `includes/embed/` is a **pure-PHP engine with no WordPress APIs**, vendored verbatim from `src/Embed/` in [upenn/penn-onetrust-drupal](https://github.com/upenn/penn-onetrust-drupal). Every file carries a `VENDORED from …` header. **Keep the two copies in sync** — changes belong in the Drupal module first, then get ported here with only the namespace changed (`Drupal\penn_onetrust\Embed` → `PennOnetrust\Embed`). Every file in `includes/embed/` should stay byte-identical to its Drupal counterpart apart from that namespace and the header; if a diff shows anything else, one side has drifted.
- `assets/placeholders.js` and `assets/placeholders.css` are likewise vendored from the module's `js/` and `css/`. The script's only platform difference is where it reads its settings: `window.pennOnetrustPlaceholders` here, `drupalSettings.pennOnetrust.placeholders` on Drupal.
- Because the engine has no framework dependency, it runs standalone. `tests/consent-placeholder-smoke.php` exercises the placeholder feature end to end with no WordPress, no Composer and no PHPUnit:

  ```sh
  php tests/consent-placeholder-smoke.php
  ```

  Run it after any engine port; it is the cheapest way to catch a sync mistake.
- Filters and extension points: `penn_onetrust_default_domain_script` (the pre-filled property ID). New providers are plain data in `includes/embed/ProviderCatalog.php`; new embed types are a handler class in `includes/embed/` registered in `EmbedEngine::__construct()`.
- Options live in a single `penn_onetrust` option (see `default_options()` in `penn-onetrust.php`); `handler_options()` is the one place that shapes them for the engine, mirroring `Scanner::handlerOptions()` on Drupal.

---

*University of Pennsylvania. Questions: contact your site administrator.*
