<?php

/**
 * VENDORED from the Drupal module src/Embed/YouTubeHandler.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * YouTube embed handler.
 */

namespace PennOnetrust\Embed;

defined('ABSPATH') || exit;

/**
 * Detects YouTube embeds and rewrites them to youtube-nocookie.com.
 */
final class YouTubeHandler extends AbstractEmbedHandler {

  /**
   * Hosts that serve YouTube embeds and can be rewritten to the nocookie host.
   */
  private const REWRITABLE_HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com'];

  private const NOCOOKIE_HOSTS = ['youtube-nocookie.com', 'www.youtube-nocookie.com'];

  /**
   * {@inheritdoc}
   */
  public function getId(): string {
    return 'youtube';
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel(): string {
    return 'YouTube';
  }

  /**
   * {@inheritdoc}
   */
  public function supportsAutoFix(): bool {
    return TRUE;
  }

  /**
   * Rewrites a youtube.com embed URL to youtube-nocookie.com.
   *
   * Path, query string and fragment are preserved byte-for-byte.
   *
   * @return string|null
   *   The rewritten URL, or NULL when the URL needs no rewrite.
   */
  public function transformUrl(string $url): ?string {
    if (!preg_match('#^(https?://)((?:www\.|m\.)?youtube\.com)((?:/[^\s]*)?)$#i', $url, $m)) {
      return NULL;
    }
    $path = $m[3];
    // Only true embed endpoints are safe to swap; /watch and /shorts framed
    // directly behave unpredictably and need a human decision.
    if (!preg_match('#^/(embed|v)/#i', $path)) {
      return NULL;
    }
    return $m[1] . 'www.youtube-nocookie.com' . $path;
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
      if ($host === NULL) {
        continue;
      }

      if ($this->hostMatches($host, self::NOCOOKIE_HOSTS)) {
        $findings[] = new Finding(
          $this->getId(),
          Finding::STATUS_COMPLIANT,
          $url,
          'YouTube embed already using youtube-nocookie.com.',
          NULL,
          ''
        );
        $seen[$url] = TRUE;
      }
      elseif ($this->hostMatches($host, self::REWRITABLE_HOSTS) && $this->transformUrl($url) !== NULL) {
        $findings[] = new Finding(
          $this->getId(),
          Finding::STATUS_FIXABLE,
          $url,
          'YouTube embed can be rewritten to youtube-nocookie.com.',
          NULL,
          Finding::SEVERITY_BREAKS_CONTENT
        );
        $seen[$url] = TRUE;
      }
      elseif ($this->hostMatches($host, ['youtube.com', 'youtu.be'])) {
          $findings[] = new Finding(
            $this->getId(),
            Finding::STATUS_MANUAL,
            $url,
            'YouTube URL embedded on a path that is not a standard embed endpoint.',
            'Replace with the standard youtube-nocookie.com/embed/ URL, or move the embed behind consent.'
          );
          $seen[$url] = TRUE;
        }
    }

    foreach ($this->findTags($html, 'script') as $tag) {
      $url = $tag['url'];
      if ($url === '') {
        continue;
      }
      $host = $this->hostOf($url);
      if ($host !== NULL && $this->hostMatches($host, self::REWRITABLE_HOSTS)
          && preg_match('#/(iframe_api|player_api)#i', (string) parse_url($url, PHP_URL_PATH))) {
        $findings[] = new Finding(
          $this->getId(),
          Finding::STATUS_MANUAL,
          $url,
          'YouTube JavaScript API loaded directly.',
          'Wrap the player initialization in a consent callback so it only runs after cookie consent.',
          Finding::SEVERITY_BREAKS_CONTENT
        );
        $seen[$url] = TRUE;
      }
    }

    // Bare URLs, e.g. oEmbed media source fields. Tag URLs above win.
    foreach ($this->findBareUrls($html) as $url) {
      if (isset($seen[$url])) {
        continue;
      }
      $host = $this->hostOf($url);
      if ($host === NULL || !$this->hostMatches($host, self::REWRITABLE_HOSTS)) {
        continue;
      }
      $findings[] = new Finding(
        $this->getId(),
        Finding::STATUS_MANUAL,
        $url,
        'YouTube URL stored outside an embed tag (e.g. an oEmbed media source).',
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
    $result = new RemediationResult($html);

    // Replace closing/opening callbacks: walk tags, rewrite src and data-src.
    $updated = preg_replace_callback('/<iframe\b[^>]*>/is', function ($match) use ($result) {
      $tag = $match[0];
      foreach (['src', 'data-src'] as $attribute) {
        if (!preg_match('/' . $attribute . '\s*=\s*(["\'])(.*?)\1/is', $tag, $attr)) {
          continue;
        }
        $old = $attr[2];
        $new = $this->transformUrl($old);
        if ($new === NULL || $new === $old) {
          continue;
        }
        $tag = $this->replaceUrlInTag($tag, $attribute, $old, $new);
        $result->addChange(
          $this->getId(),
          $old,
          $new,
          'Rewrote YouTube embed to youtube-nocookie.com.'
        );
      }
      return $tag;
    }, $html);

    $result->setHtml((string) $updated);
    // Anything that remains manual is still reported.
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
    return 'YouTube JS API and non-standard embed URLs must be wrapped in a consent callback (OneTrust OnConsentChanged / OptanonWrapper) so the player only loads after the visitor consents.';
  }

}
