<?php

/**
 * @file
 * Standalone smoke test for the non-production host matching behind banner
 * suppression.
 *
 * Ported from the Drupal module's tests/src/Unit/BannerSuppressorTest.php;
 * the semantics must stay identical so a site behaves the same on either
 * platform. Runs with nothing but PHP, like tests/consent-placeholder-smoke.php:
 *
 *   php tests/banner-suppressor-smoke.php
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/BannerSuppressor.php';

use PennOnetrust\BannerSuppressor;

$passed = 0;
$failures = [];

/**
 * Records one assertion.
 */
function check(string $label, bool $condition): void {
  global $passed, $failures;
  if ($condition) {
    $passed++;
  }
  else {
    $failures[] = $label;
  }
}

// ---------------------------------------------------------------------------
// Pattern parsing and host matching (the Drupal unit-test coverage).
// ---------------------------------------------------------------------------

// Bare patterns match only the exact host.
check('exact host matches', BannerSuppressor::hostMatches('dev.example.com', 'dev.example.com'));
check('different host does not match', !BannerSuppressor::hostMatches('dev.example.com', 'prod.example.com'));
check('bare domain does not match subdomain pattern', !BannerSuppressor::hostMatches('example.com', 'dev.example.com'));

// Wildcards match subdomains but never the bare domain.
check('pantheon dev subdomain matches wildcard', BannerSuppressor::hostMatches('dev-my-site.pantheonsite.io', '*.pantheonsite.io'));
check('pantheon test subdomain matches wildcard', BannerSuppressor::hostMatches('test-my-site.pantheonsite.io', '*.pantheonsite.io'));
check('bare pantheonsite.io does not match wildcard', !BannerSuppressor::hostMatches('pantheonsite.io', '*.pantheonsite.io'));

// A suffix match must respect the label boundary, not just the string end.
check('notdev.site is not *.dev.site', !BannerSuppressor::hostMatches('notdev.site', '*.dev.site'));
check('evil-example.com is not *.example.com', !BannerSuppressor::hostMatches('evil-example.com', '*.example.com'));

// Hosts and patterns are case-insensitive; whitespace and CRLF tolerated.
check('host case-insensitive', BannerSuppressor::hostMatches('DEV.Example.COM', 'dev.example.com'));
check('pattern case-insensitive with whitespace', BannerSuppressor::hostMatches('dev.example.com', '  Dev.Example.Com  '));
check('CRLF after wildcard tolerated', BannerSuppressor::hostMatches('x.lndo.site', "*.LNDO.site\r\n"));

// Leading-dot patterns behave like the explicit wildcard form.
check('leading dot matches subdomain', BannerSuppressor::hostMatches('a.example.com', '.example.com'));
check('leading dot does not match bare domain', !BannerSuppressor::hostMatches('example.com', '.example.com'));

// Blank lines and # comments are ignored.
$commented = "# local development\n\nlocalhost\n  # staging\n*.staging.example.com\n";
check('comments and blanks stripped from parse', BannerSuppressor::parsePatterns($commented) === ['localhost', '*.staging.example.com']);
check('localhost matches commented list', BannerSuppressor::hostMatches('localhost', $commented));
check('staging subdomain matches commented list', BannerSuppressor::hostMatches('v2.staging.example.com', $commented));
check('bare domain does not match commented list', !BannerSuppressor::hostMatches('example.com', $commented));

// Empty hosts and empty pattern lists never suppress.
check('empty host never matches', !BannerSuppressor::hostMatches('', 'localhost'));
check('empty pattern list never matches', !BannerSuppressor::hostMatches('localhost', ''));
check('whitespace-only comments never match', !BannerSuppressor::hostMatches('localhost', "   \n# only a comment\n"));
check('empty input parses to empty list', BannerSuppressor::parsePatterns('') === []);

// ---------------------------------------------------------------------------
// isSuppressed() — the option/host wiring around the matching.
// ---------------------------------------------------------------------------

$off = ['suppress_banner' => FALSE, 'suppress_banner_hosts' => '*.staging.example.com'];
$on = ['suppress_banner' => TRUE, 'suppress_banner_hosts' => '*.staging.example.com'];

check('option off never suppresses', !BannerSuppressor::isSuppressed($off, 'www.staging.example.com'));
check('matching host suppresses', BannerSuppressor::isSuppressed($on, 'www.staging.example.com'));
check('non-matching host does not suppress', !BannerSuppressor::isSuppressed($on, 'example.com'));
check('production host of a dev wildcard stays live', !BannerSuppressor::isSuppressed(
  ['suppress_banner' => TRUE, 'suppress_banner_hosts' => '*.example.com'],
  'example.com'
));

// The request host is used when none is passed explicitly; without one
// (e.g. WP-CLI) nothing is suppressed.
$previous_host = $_SERVER['HTTP_HOST'] ?? NULL;
$_SERVER['HTTP_HOST'] = 'www.staging.example.com';
check('request host is used by default', BannerSuppressor::isSuppressed($on));
check('missing request host never suppresses', (function () use ($on): bool {
  $host = $_SERVER['HTTP_HOST'] ?? NULL;
  unset($_SERVER['HTTP_HOST']);
  $result = BannerSuppressor::isSuppressed($on);
  if ($host !== NULL) {
    $_SERVER['HTTP_HOST'] = $host;
  }
  return !$result;
})());
if ($previous_host !== NULL) {
  $_SERVER['HTTP_HOST'] = $previous_host;
}
else {
  unset($_SERVER['HTTP_HOST']);
}

// ---------------------------------------------------------------------------

printf("%d assertion(s) passed\n", $passed);
if ($failures !== []) {
  printf("%d FAILED:\n  %s\n", count($failures), implode("\n  ", $failures));
  exit(1);
}
echo "OK\n";
exit(0);
