<?php

/**
 * VENDORED from the Drupal module src/Embed/CatalogHandler.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * Catalog-driven detector for the wider provider universe.
 */

namespace PennOnetrust\Embed;

/**
 * Flags embeds from the provider catalog, unclear utility frames, and
 * unrecognized external frames — grouped by visitor impact.
 *
 * This handler never rewrites anything. Its findings power the three
 * owner-facing severity buckets in the report.
 */
final class CatalogHandler extends AbstractEmbedHandler {

  /**
   * Provider ID for frames with no usable source (about:blank, no-src,
   * relative/local sources).
   */
  public const UTILITY_FRAME = 'utility_frame';

  /**
   * Provider ID for external frames whose provider is not in the catalog.
   */
  public const OTHER_EXTERNAL = 'other_external';

  /**
   * Hosts with dedicated handlers elsewhere in the engine; excluded here to
   * avoid duplicate findings.
   */
  private const HANDLED_ELSEWHERE = [
    'youtube.com', 'youtube-nocookie.com', 'youtu.be',
    'vimeo.com',
    'wistia.com', 'wistia.net',
    'box.com',
    'maps.googleapis.com', 'maps.google.com',
  ];

  /**
   * {@inheritdoc}
   */
  public function getId(): string {
    return 'provider_catalog';
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel(): string {
    return 'Other providers';
  }

  /**
   * {@inheritdoc}
   */
  public function supportsAutoFix(): bool {
    return FALSE;
  }

  /**
   * Default guidance per severity bucket.
   */
  public static function guidanceFor(string $severity): string {
    return match ($severity) {
      Finding::SEVERITY_MAY_BREAK_WORKFLOW => 'If this only loads after consent, the form or transaction it supports may not work for visitors who decline cookies. Test the no-consent path; flows that must always work need a consent-exempt treatment.',
      Finding::SEVERITY_NEEDS_REVIEW => 'The provider or purpose of this frame is unclear from the URL alone. Confirm with the content owner what it does before OneTrust blocking is enforced.',
      default => 'With OneTrust auto-blocking on, visitors who decline cookies see a blank area or missing media here. Gate the embed behind consent, or replace it with a link out to the content.',
    };
  }

  /**
   * {@inheritdoc}
   */
  public function detect(string $html): array {
    $findings = [];
    $seen = [];

    foreach ($this->findTags($html, 'iframe') as $tag) {
      $url = $tag['url'];

      // No usable source: about:blank, no-src, or a relative/local frame.
      if ($url === '' || $url === 'about:blank' || str_starts_with($url, 'javascript:') || $this->hostOf($url) === NULL) {
        $key = 'utility:' . $url;
        if (!isset($seen[$key])) {
          $findings[] = new Finding(
            self::UTILITY_FRAME,
            Finding::STATUS_MANUAL,
            $url,
            $url === 'about:blank'
              ? 'about:blank helper frame (populated dynamically by page scripts).'
              : ($url === ''
                ? 'Hidden/no-src helper frame (populated dynamically by page scripts).'
                : 'Frame with a local or relative source.'),
            self::guidanceFor(Finding::SEVERITY_NEEDS_REVIEW),
            Finding::SEVERITY_NEEDS_REVIEW
          );
          $seen[$key] = TRUE;
        }
        continue;
      }

      $host = $this->hostOf($url);
      $path = (string) parse_url($url, PHP_URL_PATH);

      // Skip frames with dedicated handlers to avoid duplicate findings.
      $handledElsewhere = FALSE;
      foreach (self::HANDLED_ELSEWHERE as $domain) {
        if ($host === $domain || str_ends_with($host, '.' . $domain)) {
          $handledElsewhere = TRUE;
          break;
        }
      }
      // google.com hosts are shared: Maps has its own handler (path-based),
      // while other google.com paths flow to the catalog (reCAPTCHA, Forms).
      if (!$handledElsewhere && ($host === 'google.com' || str_ends_with($host, '.google.com'))) {
        $handledElsewhere = (bool) preg_match('#^/maps(/|$)#i', $path);
      }
      if ($handledElsewhere) {
        continue;
      }

      // Pure analytics/tagging: deliberately silent.
      if (ProviderCatalog::isIgnoredHost($host)) {
        continue;
      }

      // Known catalog provider?
      if ($entry = ProviderCatalog::match($url)) {
        $key = $entry['id'] . ':' . $url;
        if (!isset($seen[$key])) {
          $isGated = $this->isConsentGatedTag($tag['tag']);
          $findings[] = new Finding(
            $entry['id'],
            $isGated ? Finding::STATUS_COMPLIANT : Finding::STATUS_MANUAL,
            $url,
            $entry['label'] . ($isGated ? ' embed already gated behind a OneTrust consent placeholder.' : ' embed.'),
            $isGated ? NULL : ($entry['guidance'] ?? self::guidanceFor($entry['severity'])),
            $isGated ? '' : $entry['severity']
          );
          $seen[$key] = TRUE;
        }
        continue;
      }

      // External frame with a visible but unrecognized provider.
      $key = self::OTHER_EXTERNAL . ':' . $url;
      if (!isset($seen[$key])) {
        $isGated = $this->isConsentGatedTag($tag['tag']);
        $findings[] = new Finding(
          self::OTHER_EXTERNAL,
          $isGated ? Finding::STATUS_COMPLIANT : Finding::STATUS_MANUAL,
          $url,
          $isGated
            ? 'External embed already gated behind a OneTrust consent placeholder.'
            : 'External embed whose provider is not in the catalog.',
          $isGated ? NULL : self::guidanceFor(Finding::SEVERITY_NEEDS_REVIEW),
          $isGated ? '' : Finding::SEVERITY_NEEDS_REVIEW
        );
        $seen[$key] = TRUE;
      }
    }

    // Provider scripts that matter when they back a visible embed
    // (reCAPTCHA, Brightcove, AddToAny, Intercom…).
    foreach ($this->findTags($html, 'script') as $tag) {
      $url = $tag['url'];
      if ($url === '') {
        continue;
      }
      $host = $this->hostOf($url);
      if ($host === NULL || ProviderCatalog::isIgnoredHost($host)) {
        continue;
      }
      if ($entry = ProviderCatalog::match($url)) {
        if (!empty($entry['scripts'])) {
          $key = $entry['id'] . ':' . $url;
          if (!isset($seen[$key])) {
            $findings[] = new Finding(
              $entry['id'],
              Finding::STATUS_MANUAL,
              $url,
              $entry['label'] . ' script.',
              $entry['guidance'] ?? self::guidanceFor($entry['severity']),
              $entry['severity']
            );
            $seen[$key] = TRUE;
          }
        }
      }
    }

    return $findings;
  }

  /**
   * {@inheritdoc}
   */
  public function remediateHtml(string $html, array $options = []): RemediationResult {
    $result = new RemediationResult($html);
    foreach ($this->detect($html) as $finding) {
      $result->addFinding($finding);
    }
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function getManualGuidance(): string {
    return 'These embeds are reported by severity so owners can decide: gate behind consent, link out, or keep the embed unblocked.';
  }

}
