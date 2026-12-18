<?php

/**
 * Ported from the Drupal module src/BannerSuppressor.php — identical matching
 * semantics, so a site behaves the same on either platform. Only the surroundings
 * differ: WordPress options and the request host instead of injected services.
 * Keep in sync when the Drupal class changes.
 */

/**
 * @file
 * Decides whether the consent banner is suppressed for the current host.
 */

namespace PennOnetrust;

/**
 * Suppresses the OneTrust scripts on configured non-production hostnames.
 *
 * Site owners keep one configuration across environments; the host list is
 * what makes the same config behave differently per environment. Suppression
 * means the scripts are never injected: no banner, no consent gating, and the
 * placeholder JavaScript loads remediated embeds unconditionally so testing
 * still works.
 */
final class BannerSuppressor {

  /**
   * Whether the OneTrust scripts must not be injected for this request.
   *
   * Pass $options and $host explicitly in tests; defaults read the saved
   * options and the request host. With no request host (e.g. WP-CLI) nothing
   * is suppressed, mirroring the Drupal behavior for console requests.
   */
  public static function isSuppressed(?array $options = NULL, ?string $host = NULL): bool {
    $options ??= options();
    if (empty($options['suppress_banner'])) {
      return FALSE;
    }
    if ($host === NULL) {
      $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    }
    return self::hostMatches($host, (string) ($options['suppress_banner_hosts'] ?? ''));
  }

  /**
   * Splits a host-pattern list into cleaned, lowercased patterns.
   *
   * @return string[]
   *   Non-empty lines with comments removed and leading-dot forms
   *   normalized to the equivalent "*." wildcard.
   */
  public static function parsePatterns(string $patterns): array {
    $parsed = [];
    foreach (preg_split('/\R/', $patterns) ?: [] as $line) {
      $line = strtolower(trim($line));
      if ($line === '' || str_starts_with($line, '#')) {
        continue;
      }
      if (str_starts_with($line, '.') && !str_starts_with($line, '*.')) {
        $line = '*' . $line;
      }
      $parsed[] = $line;
    }
    return $parsed;
  }

  /**
   * Whether a host matches a newline-separated list of host patterns.
   *
   * A bare pattern matches only that exact host; "*.example.com" matches any
   * subdomain of example.com but not example.com itself, so a production
   * domain is never suppressed by a wildcard intended for its dev sites.
   */
  public static function hostMatches(string $host, string $patterns): bool {
    $host = strtolower(trim($host));
    if ($host === '') {
      return FALSE;
    }
    foreach (self::parsePatterns($patterns) as $pattern) {
      if (str_starts_with($pattern, '*.')) {
        if (str_ends_with($host, substr($pattern, 1))) {
          return TRUE;
        }
      }
      elseif ($host === $pattern) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
