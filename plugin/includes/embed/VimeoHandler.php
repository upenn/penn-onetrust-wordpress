<?php

/**
 * VENDORED from the Drupal module src/Embed/VimeoHandler.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * Vimeo embed handler.
 */

namespace PennOnetrust\Embed;

defined('ABSPATH') || exit;

/**
 * Detects Vimeo embeds and appends the DNT (do-not-track) parameter.
 */
final class VimeoHandler extends AbstractEmbedHandler {

  /**
   * The default value for the dnt parameter (Vimeo's documented form).
   */
  public const DEFAULT_DNT_VALUE = '1';

  /**
   * {@inheritdoc}
   */
  public function getId(): string {
    return 'vimeo';
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel(): string {
    return 'Vimeo';
  }

  /**
   * {@inheritdoc}
   */
  public function supportsAutoFix(): bool {
    return TRUE;
  }

  /**
   * Appends (or corrects) the dnt parameter on a Vimeo player URL.
   *
   * All other parameters, order and encoding are preserved byte-for-byte, and
   * the parameter is inserted before any fragment.
   *
   * @return string|null
   *   The rewritten URL, or NULL when the URL needs no change.
   */
  public function transformUrl(string $url, string $dntValue = self::DEFAULT_DNT_VALUE): ?string {
    $host = $this->hostOf($url);
    if ($host === NULL || !$this->hostMatches($host, ['vimeo.com', 'player.vimeo.com'])) {
      return NULL;
    }

    $fragment = '';
    $working = $url;
    if (($pos = strpos($url, '#')) !== FALSE) {
      $fragment = substr($url, $pos);
      $working = substr($url, 0, $pos);
    }

    // Normalize HTML-encoded ampersands so parameter detection and
    // idempotence work regardless of how the URL was stored.
    $hadEntities = str_contains($working, '&amp;');
    $normalized = str_replace('&amp;', '&', $working);

    if (preg_match('/([?&])dnt=([^&]*)/i', $normalized, $m, PREG_OFFSET_CAPTURE)) {
      if (self::isTruthyDnt($m[2][0])) {
        return NULL;
      }
      $replacement = $m[1][0] . 'dnt=' . $dntValue;
      $normalized = substr_replace($normalized, $replacement, $m[0][1], strlen($m[0][0]));
    }
    else {
      $normalized .= (str_contains($normalized, '?') ? '&' : '?') . 'dnt=' . $dntValue;
    }

    if ($hadEntities) {
      $normalized = str_replace('&', '&amp;', $normalized);
    }
    return $normalized . $fragment;
  }

  /**
   * Whether an existing dnt value already expresses "do not track".
   */
  public static function isTruthyDnt(string $value): bool {
    return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function detect(string $html): array {
    $findings = [];
    $seen = [];

    foreach ($this->findTags($html, 'iframe') as $tag) {
      $url = $tag['url'];
      if ($url === '') {
        continue;
      }
      $host = $this->hostOf($url);
      if ($host === NULL || !$this->hostMatches($host, ['vimeo.com', 'player.vimeo.com'])) {
        continue;
      }
      $fixable = $this->transformUrl($url) !== NULL;
      $findings[] = new Finding(
        $this->getId(),
        $fixable ? Finding::STATUS_FIXABLE : Finding::STATUS_COMPLIANT,
        $url,
        $fixable
          ? 'Vimeo embed without the DNT parameter.'
          : 'Vimeo embed already requests do-not-track (dnt).',
        NULL,
        $fixable ? Finding::SEVERITY_BREAKS_CONTENT : ''
      );
      $seen[$url] = TRUE;
    }

    foreach ($this->findTags($html, 'script') as $tag) {
      $url = $tag['url'];
      if ($url === '') {
        continue;
      }
      $host = $this->hostOf($url);
      if ($host !== NULL && str_ends_with($host, 'vimeo.com')
          && preg_match('#/player(\.min)?\.js#i', (string) parse_url($url, PHP_URL_PATH))) {
        $findings[] = new Finding(
          $this->getId(),
          Finding::STATUS_MANUAL,
          $url,
          'Vimeo Player SDK loaded directly.',
          'Initialize players with the dnt option enabled, and only after cookie consent.',
          Finding::SEVERITY_BREAKS_CONTENT
        );
        $seen[$url] = TRUE;
      }
    }

    foreach ($this->findBareUrls($html) as $url) {
      if (isset($seen[$url])) {
        continue;
      }
      $host = $this->hostOf($url);
      if ($host === NULL || !$this->hostMatches($host, ['vimeo.com', 'player.vimeo.com'])) {
        continue;
      }
      $findings[] = new Finding(
        $this->getId(),
        Finding::STATUS_MANUAL,
        $url,
        'Vimeo URL stored outside an embed tag (e.g. an oEmbed media source).',
        'Media embeds are rewritten automatically at render time; custom code embedding this URL must be gated behind consent.',
        Finding::SEVERITY_BREAKS_CONTENT
      );
      $seen[$url] = TRUE;
    }

    return $findings;
  }

  /**
   * {@inheritdoc}
   */
  public function remediateHtml(string $html, array $options = []): RemediationResult {
    $dntValue = (string) ($options['vimeo_dnt_value'] ?? self::DEFAULT_DNT_VALUE);
    $result = new RemediationResult($html);

    $updated = preg_replace_callback('/<iframe\b[^>]*>/is', function ($match) use ($result, $dntValue) {
      $tag = $match[0];
      foreach (['src', 'data-src'] as $attribute) {
        if (!preg_match('/' . $attribute . '\s*=\s*(["\'])(.*?)\1/is', $tag, $attr)) {
          continue;
        }
        $old = $attr[2];
        $new = $this->transformUrl($old, $dntValue);
        if ($new === NULL || $new === $old) {
          continue;
        }
        $tag = $this->replaceUrlInTag($tag, $attribute, $old, $new);
        $result->addChange(
          $this->getId(),
          $old,
          $new,
          'Added the DNT parameter to the Vimeo embed.'
        );
      }
      return $tag;
    }, $html);

    $result->setHtml((string) $updated);
    foreach ($this->detect($result->getHtml()) as $finding) {
      if (!$finding->isFixable()) {
        $result->addFinding($finding);
      }
    }
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function getManualGuidance(): string {
    return 'Vimeo Player SDK embeds must be initialized with dnt enabled and gated behind cookie consent.';
  }

}
