<?php

/**
 * @file
 * Standalone smoke test for the vendored embed engine, with emphasis on the
 * OneTrust consent-placeholder feature.
 *
 * The engine in includes/embed/ has no WordPress dependency, so this runs with
 * nothing but PHP — no WordPress bootstrap, no Composer, no PHPUnit:
 *
 *   php tests/consent-placeholder-smoke.php
 *
 * Run it after porting any change from the Drupal module; it is the cheapest
 * way to catch a vendoring mistake. Mirrors the module's PHPUnit coverage in
 * tests/src/Unit/Embed/ConsentPlaceholderTest.php plus end-to-end cases for the
 * way includes/admin.php actually calls the engine.
 */

declare(strict_types=1);

$base = dirname(__DIR__) . '/includes/embed/';
foreach ([
  'Finding.php', 'RemediationResult.php', 'EmbedHandlerInterface.php',
  'AbstractEmbedHandler.php', 'YouTubeHandler.php', 'VimeoHandler.php',
  'AbstractFlagHandler.php', 'GoogleMapsHandler.php', 'WistiaHandler.php',
  'BoxHandler.php', 'ProviderCatalog.php', 'CatalogHandler.php',
  'ConsentPlaceholder.php', 'EmbedEngine.php',
] as $file) {
  require_once $base . $file;
}

use PennOnetrust\Embed\ConsentPlaceholder;
use PennOnetrust\Embed\EmbedEngine;
use PennOnetrust\Embed\Finding;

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
// ConsentPlaceholder in isolation.
// ---------------------------------------------------------------------------

$html = '<iframe class="map" src="https://www.google.com/maps/embed?pb=x" width="600" height="450"></iframe>';
$finding = new Finding(
  'google_maps',
  Finding::STATUS_MANUAL,
  'https://www.google.com/maps/embed?pb=x',
  'Google Maps iframe embed.',
  'Gate behind consent.',
  Finding::SEVERITY_BREAKS_CONTENT
);
$result = (new ConsentPlaceholder())->wrap($html, [$finding], [
  'add_consent_placeholders' => TRUE,
  'consent_placeholder_category' => 'C0004',
]);
$out = $result->getHtml();
check('eligible iframe is changed', $result->hasChanges());
check('wrapper marker present', str_contains($out, 'data-penn-onetrust-placeholder="true"'));
check('category recorded on wrapper', str_contains($out, 'data-onetrust-category="C0004"'));
check('optanon class merged with existing class', str_contains($out, 'class="map optanon-category-C0004"'));
check('src moved to data-src', str_contains($out, 'data-src="https://www.google.com/maps/embed?pb=x"'));
check('live src removed', !str_contains($out, ' src="https://www.google.com/maps/embed?pb=x"'));

$boxHtml = '<iframe src="https://app.box.com/embed/s/abc"></iframe>';
$boxFinding = new Finding(
  'box',
  Finding::STATUS_MANUAL,
  'https://app.box.com/embed/s/abc',
  'Box file/document embed.',
  'Gate behind consent.',
  Finding::SEVERITY_BREAKS_CONTENT
);
$placeholder = new ConsentPlaceholder();
$first = $placeholder->wrap($boxHtml, [$boxFinding], ['add_consent_placeholders' => TRUE]);
$second = $placeholder->wrap($first->getHtml(), [$boxFinding], ['add_consent_placeholders' => TRUE]);
check('first wrap changes content', $first->hasChanges());
check('second wrap is a no-op', !$second->hasChanges());
check('second wrap leaves html identical', $first->getHtml() === $second->getHtml());

$skipHtml = '<iframe src="https://widgets.example.org/x"></iframe>'
  . '<iframe src="https://cdn.userway.org/widget"></iframe>';
$skipFindings = [
  new Finding('other_external', Finding::STATUS_MANUAL, 'https://widgets.example.org/x', 'Unknown.', NULL, Finding::SEVERITY_NEEDS_REVIEW),
  new Finding('userway', Finding::STATUS_MANUAL, 'https://cdn.userway.org/widget', 'UserWay.', NULL, Finding::SEVERITY_BREAKS_CONTENT),
];
$skipped = (new ConsentPlaceholder())->wrap($skipHtml, $skipFindings, ['add_consent_placeholders' => TRUE]);
check('needs-review and UserWay are not wrapped', !$skipped->hasChanges());
check('skipped html is byte-identical', $skipped->getHtml() === $skipHtml);

// ---------------------------------------------------------------------------
// End to end, the way includes/admin.php calls the engine.
// ---------------------------------------------------------------------------

$engine = new EmbedEngine();
$off = ['vimeo_dnt_value' => '1', 'add_consent_placeholders' => FALSE];
$on = [
  'vimeo_dnt_value' => '1',
  'add_consent_placeholders' => TRUE,
  'consent_placeholder_category' => 'C0004',
  'consent_placeholder_heading' => 'Content blocked by cookie preferences',
  'consent_placeholder_message' => 'Update your cookie preferences to view this embedded content.',
  'consent_placeholder_button_label' => 'Manage cookie preferences',
];

$post = '<p>Find us</p><iframe src="https://www.google.com/maps/embed?pb=abc" width="600"></iframe>';

$disabled = $engine->remediateHtml($post, $off);
check('disabled: content untouched', $disabled->getHtml() === $post);
check('disabled: still reported for a human', $disabled->getFindings() !== []);

$enabled = $engine->remediateHtml($post, $on);
check('enabled: content rewritten', $enabled->getHtml() !== $post);
check('enabled: wrapper added', str_contains($enabled->getHtml(), 'penn-onetrust-placeholder'));
check('enabled: src gated', str_contains($enabled->getHtml(), 'data-src="https://www.google.com/maps/embed?pb=abc"'));
check('enabled: category class applied', str_contains($enabled->getHtml(), 'optanon-category-C0004'));
check('enabled: change is logged for rollback', $enabled->getChanges() !== []);
check('enabled: surrounding markup preserved', str_contains($enabled->getHtml(), '<p>Find us</p>'));

$residualManual = array_filter(
  $enabled->getFindings(),
  static fn(Finding $f): bool => $f->status === Finding::STATUS_MANUAL
);
check('gated embed no longer needs attention', $residualManual === []);

$compliant = array_filter(
  $engine->detect($enabled->getHtml()),
  static fn(Finding $f): bool => $f->status === Finding::STATUS_COMPLIANT
);
check('re-scan reports the embed as compliant', $compliant !== []);

// The render-time filter runs on every request, so this must be stable.
$again = $engine->remediateHtml($enabled->getHtml(), $on);
check('engine is idempotent', $again->getHtml() === $enabled->getHtml());
check('idempotent run logs nothing', $again->getChanges() === []);

// Auto-fixable providers keep their URL rewrite and are never gated.
$youtube = $engine->remediateHtml('<iframe src="https://www.youtube.com/embed/abc123"></iframe>', $on);
check('youtube rewritten to nocookie', str_contains($youtube->getHtml(), 'youtube-nocookie.com'));
check('youtube not wrapped in a placeholder', !str_contains($youtube->getHtml(), 'penn-onetrust-placeholder'));

// A malformed category must not reach the markup.
$badCategory = $engine->remediateHtml($post, [
  'add_consent_placeholders' => TRUE,
  'consent_placeholder_category' => 'nonsense',
]);
check('malformed category falls back to C0004', str_contains($badCategory->getHtml(), 'optanon-category-C0004'));

// Operator-supplied strings are escaped, not trusted.
$hostile = $engine->remediateHtml($post, array_merge($on, [
  'consent_placeholder_heading' => '<script>alert(1)</script>',
]));
check('hostile heading is not emitted raw', !str_contains($hostile->getHtml(), '<script>alert(1)</script>'));
check('hostile heading is escaped', str_contains($hostile->getHtml(), '&lt;script&gt;'));

// Catalogued podcast players are eligible for placeholders.
$podcast = $engine->remediateHtml('<iframe src="https://play.libsyn.com/embed/episode/id/36397035/height/392"></iframe>', $on);
check('libsyn podcast is wrapped in a placeholder', str_contains($podcast->getHtml(), 'data-penn-onetrust-placeholder="true"'));
check('libsyn change is attributed to libsyn', array_column($podcast->getChanges(), 'embed_type') === ['libsyn']);

// ---------------------------------------------------------------------------

printf("%d assertion(s) passed\n", $passed);
if ($failures !== []) {
  printf("%d FAILED:\n  %s\n", count($failures), implode("\n  ", $failures));
  exit(1);
}
echo "OK\n";
exit(0);
