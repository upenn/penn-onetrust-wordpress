<?php

/**
 * VENDORED from the Drupal module src/Embed/ProviderCatalog.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * Data-driven catalog of embed providers, grouped by visitor impact.
 *
 * Categories and severity buckets follow a visitor-impact triage: flag
 * anything where OneTrust blocking would create a visible blank
 * area, missing media, or a broken user workflow; stay silent on pure
 * analytics/tagging unless it backs a user-facing embed.
 */

namespace PennOnetrust\Embed;

/**
 * Provider definitions for the catalog handler.
 */
final class ProviderCatalog {

  /**
   * Catalog entries, keyed by provider ID.
   *
   * Fields: label, category, severity, hosts (matched including subdomains),
   * optional path regex (entries with a path take precedence over host-only
   * entries on the same host), optional scripts (also match script tags),
   * optional guidance override.
   */
  public const ENTRIES = [
    // ------------------------------------------------------------- video.
    'panopto' => ['label' => 'Panopto', 'category' => 'video', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['panopto.com']],
    'brightcove' => ['label' => 'Brightcove', 'category' => 'video', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['brightcove.net', 'bcove.video'], 'scripts' => TRUE],
    'ted' => ['label' => 'TED', 'category' => 'video', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['ted.com']],
    'ustream' => ['label' => 'IBM/Ustream', 'category' => 'video', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['ustream.tv', 'ibm.tv']],
    'mediasite' => ['label' => 'Mediasite', 'category' => 'video', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['mediasite.com']],
    'kaltura' => ['label' => 'Kaltura', 'category' => 'video', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['kaltura.com']],
    'widen' => ['label' => 'Widen', 'category' => 'video', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['widen.net', 'widen.com']],

    // ------------------------------------------------------------- audio.
    'pippa' => ['label' => 'Pippa', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['pippa.io']],
    'soundcloud' => ['label' => 'SoundCloud', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['soundcloud.com', 'snd.sc']],
    'simplecast' => ['label' => 'Simplecast', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['simplecast.com']],
    'acast' => ['label' => 'Acast', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['acast.com']],
    'spotify' => ['label' => 'Spotify', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['spotify.com']],
    'libsyn' => ['label' => 'Libsyn', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['libsyn.com']],
    'buzzsprout' => ['label' => 'Buzzsprout', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['buzzsprout.com']],
    'podbean' => ['label' => 'Podbean', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['podbean.com']],
    'apple_podcasts' => ['label' => 'Apple Podcasts', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['podcasts.apple.com']],
    'megaphone' => ['label' => 'Megaphone', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['megaphone.fm']],
    'omny' => ['label' => 'Omny Studio', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['omny.fm']],
    'transistor' => ['label' => 'Transistor', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['transistor.fm']],
    'captivate' => ['label' => 'Captivate', 'category' => 'audio', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['captivate.fm']],

    // -------------------------------------------------- forms/surveys.
    'recaptcha' => [
      'label' => 'reCAPTCHA',
      'category' => 'form',
      'severity' => Finding::SEVERITY_MAY_BREAK_WORKFLOW,
      'hosts' => ['google.com', 'recaptcha.net'],
      'path' => '#/recaptcha#i',
      'scripts' => TRUE,
      'guidance' => 'If reCAPTCHA is blocked before consent, protected forms usually cannot be submitted. Test the no-consent path; forms that must always work need a consent-exempt treatment or a spam alternative that is not cookie-gated.',
    ],
    'pardot_forms' => ['label' => 'Pardot/Salesforce forms', 'category' => 'form', 'severity' => Finding::SEVERITY_MAY_BREAK_WORKFLOW, 'hosts' => ['pardot.com']],
    'salesforce_forms' => ['label' => 'Salesforce forms', 'category' => 'form', 'severity' => Finding::SEVERITY_MAY_BREAK_WORKFLOW, 'hosts' => ['salesforce.com', 'force.com']],
    'gravity_forms' => ['label' => 'Gravity Forms', 'category' => 'form', 'severity' => Finding::SEVERITY_MAY_BREAK_WORKFLOW, 'hosts' => ['gravityforms.com']],
    'google_forms' => [
      'label' => 'Google Forms',
      'category' => 'form',
      'severity' => Finding::SEVERITY_MAY_BREAK_WORKFLOW,
      'hosts' => ['docs.google.com'],
      'path' => '#/forms(/|$)#i',
    ],
    'wufoo' => ['label' => 'Wufoo', 'category' => 'form', 'severity' => Finding::SEVERITY_MAY_BREAK_WORKFLOW, 'hosts' => ['wufoo.com']],
    'qualtrics' => ['label' => 'Qualtrics', 'category' => 'form', 'severity' => Finding::SEVERITY_MAY_BREAK_WORKFLOW, 'hosts' => ['qualtrics.com']],
    'constant_contact' => ['label' => 'Constant Contact', 'category' => 'form', 'severity' => Finding::SEVERITY_MAY_BREAK_WORKFLOW, 'hosts' => ['constantcontact.com']],
    'hypemarks' => ['label' => 'Hypemarks', 'category' => 'form', 'severity' => Finding::SEVERITY_MAY_BREAK_WORKFLOW, 'hosts' => ['hypemarks.com']],

    // ------------------------------------------------- transactions.
    'eventbrite' => [
      'label' => 'Eventbrite',
      'category' => 'transaction',
      'severity' => Finding::SEVERITY_MAY_BREAK_WORKFLOW,
      'hosts' => ['eventbrite.com'],
      'guidance' => 'Blocked Eventbrite embeds break event registration. Gate behind consent or link out to the Eventbrite page.',
    ],
    'stripe_checkout' => ['label' => 'Stripe checkout', 'category' => 'transaction', 'severity' => Finding::SEVERITY_MAY_BREAK_WORKFLOW, 'hosts' => ['stripe.com'], 'path' => '#^/(pay|checkout|c/|m/)#i'],

    // ---------------------------------------------- maps/calendars/tours.
    'google_calendar' => ['label' => 'Google Calendar', 'category' => 'map_calendar', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['calendar.google.com']],
    'youvisit' => ['label' => 'YouVisit', 'category' => 'map_calendar', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['youvisit.com']],

    // ------------------------------------------------------------ social.
    'twitter' => ['label' => 'Twitter/X', 'category' => 'social', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['twitter.com', 'x.com']],
    'facebook' => ['label' => 'Facebook', 'category' => 'social', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['facebook.com'], 'path' => '#/plugins(/|$)#i'],
    'instagram' => ['label' => 'Instagram', 'category' => 'social', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['instagram.com'], 'path' => '#/embed(/|$)#i'],
    'addtoany' => ['label' => 'AddToAny', 'category' => 'social', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['addtoany.com'], 'scripts' => TRUE],
    'substack' => ['label' => 'Substack', 'category' => 'social', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['substack.com']],
    'everwall' => ['label' => 'Everwall', 'category' => 'social', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['everwall.com']],

    // ------------------------------------------------- documents/data.
    'google_docs' => ['label' => 'Google Docs/Sheets/Drive', 'category' => 'document', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['docs.google.com', 'drive.google.com']],
    'airtable' => ['label' => 'Airtable', 'category' => 'document', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['airtable.com']],
    'smartsheet' => ['label' => 'Smartsheet', 'category' => 'document', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['smartsheet.com']],
    'notion' => ['label' => 'Notion', 'category' => 'document', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['notion.so', 'notion.site']],
    'powerbi' => ['label' => 'Power BI', 'category' => 'document', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['powerbi.com', 'powerbigov.us']],
    'infogram' => ['label' => 'Infogram', 'category' => 'document', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['infogram.com']],
    'flipsnack' => ['label' => 'Flipsnack', 'category' => 'document', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['flipsnack.com']],
    'fliphtml5' => ['label' => 'FlipHTML5', 'category' => 'document', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['fliphtml5.com']],
    'speakerdeck' => ['label' => 'Speaker Deck', 'category' => 'document', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['speakerdeck.com']],

    // ------------------------------------------ interactive/support.
    'intercom' => ['label' => 'Intercom', 'category' => 'interactive', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['intercom.io', 'intercom.com'], 'scripts' => TRUE],
    'userway' => [
      'label' => 'UserWay',
      'category' => 'interactive',
      'severity' => Finding::SEVERITY_BREAKS_CONTENT,
      'hosts' => ['userway.org'],
      'guidance' => 'Accessibility widget. It should be EXEMPT from cookie blocking rather than gated behind consent: hiding an accessibility tool behind a cookie wall is itself an accessibility barrier. Confirm OneTrust categorization keeps it unblocked.',
    ],
    'padlet' => ['label' => 'Padlet', 'category' => 'interactive', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['padlet.com']],
    'skedda' => ['label' => 'Skedda', 'category' => 'interactive', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['skedda.com']],
    'knowledgeowl' => ['label' => 'KnowledgeOwl', 'category' => 'interactive', 'severity' => Finding::SEVERITY_BREAKS_CONTENT, 'hosts' => ['knowledgeowl.com']],
    'wharton_embeds' => [
      'label' => 'Wharton embed',
      'category' => 'interactive',
      'severity' => Finding::SEVERITY_NEEDS_REVIEW,
      'hosts' => ['wharton.upenn.edu'],
      'guidance' => 'Wharton-served content (e.g. MyMarcomm knowledge base). Confirm with the site owner what this embed shows and whether it must stay visible pre-consent.',
    ],
    'vercel_prototype' => ['label' => 'Vercel prototype', 'category' => 'interactive', 'severity' => Finding::SEVERITY_NEEDS_REVIEW, 'hosts' => ['vercel.app']],
    'code_preview' => ['label' => 'Code preview', 'category' => 'interactive', 'severity' => Finding::SEVERITY_NEEDS_REVIEW, 'hosts' => ['codepen.io', 'codesandbox.io', 'stackblitz.com', 'glitch.me']],
  ];

  /**
   * Pure analytics/tagging providers: deliberately not reported, to keep the
   * report focused on what visitors would visibly lose.
   *
   * Also includes helpers that only matter when they back a user-facing flow
   * already flagged elsewhere (Google OAuth relay, OneTrust itself).
   */
  public const ANALYTICS_IGNORE_HOSTS = [
    'googletagmanager.com',
    'doubleclick.net',
    '2mdn.net',
    'googlesyndication.com',
    'googleadservices.com',
    'adservice.google.com',
    'crazyegg.com',
    'licdn.com',
    'sc-static.net',
    'quantserve.com',
    'scorecardresearch.com',
    'chartbeat.com',
    'chartbeat.net',
    'hotjar.com',
    'hotjar.io',
    'fullstory.com',
    'clarity.ms',
    'newrelic.com',
    'nr-data.net',
    'optimizely.com',
    'criteo.com',
    'adnxs.com',
    'rubiconproject.com',
    'pubmatic.com',
    'casalemedia.com',
    'openx.net',
    'agkn.com',
    'bidswitch.net',
    'sharethrough.com',
    'taboola.com',
    'outbrain.com',
    'adsrvr.org',
    'amazon-adsystem.com',
    'moatads.com',
    'ads-twitter.com',
    'analytics.google.com',
    'accounts.google.com',
    'cookielaw.org',
    'onetrust.com',
  ];

  /**
   * Finds the catalog entry matching a URL, preferring path-aware entries.
   *
   * @return array|null
   *   The entry (with its ID under 'id'), or NULL.
   */
  public static function match(string $url): ?array {
    $host = parse_url($url, PHP_URL_HOST);
    if (!is_string($host)) {
      return NULL;
    }
    $host = strtolower($host);
    $path = (string) parse_url($url, PHP_URL_PATH);
    $hostOnlyMatch = NULL;

    foreach (self::ENTRIES as $id => $entry) {
      $matchedHost = FALSE;
      foreach ($entry['hosts'] as $domain) {
        if ($host === $domain || str_ends_with($host, '.' . $domain)) {
          $matchedHost = TRUE;
          break;
        }
      }
      if (!$matchedHost) {
        continue;
      }
      if (!isset($entry['path']) || preg_match($entry['path'], $path)) {
        $match = $entry + ['id' => $id];
        if (isset($entry['path'])) {
          return $match;
        }
        $hostOnlyMatch ??= $match;
      }
    }
    return $hostOnlyMatch;
  }

  /**
   * Whether a host is on the analytics/ignore list.
   */
  public static function isIgnoredHost(string $host): bool {
    $host = strtolower($host);
    foreach (self::ANALYTICS_IGNORE_HOSTS as $domain) {
      if ($host === $domain || str_ends_with($host, '.' . $domain)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
