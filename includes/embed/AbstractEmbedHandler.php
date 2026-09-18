<?php

/**
 * VENDORED from the Drupal module src/Embed/AbstractEmbedHandler.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * Shared tag/URL parsing for embed handlers.
 */

namespace PennOnetrust\Embed;

/**
 * Base class providing iframe, script and bare-URL discovery helpers.
 *
 * All matching is deliberately string-based rather than DOM-based: field values
 * are WYSIWYG fragments, and surgical string replacement preserves every other
 * byte of the original markup.
 */
abstract class AbstractEmbedHandler implements EmbedHandlerInterface {

  /**
   * Tag pattern groups: 1 = attribute name, 2 = quote, 3 = URL.
   */
  private const ATTRIBUTE_PATTERN = '(?P<name>src|data-src)\s*=\s*(?P<quote>["\'])(?P<url>.*?)(?P=quote)';

  /**
   * Finds iframe (or script) tags together with their source URL, if any.
   *
   * @param string $html
   *   The markup to search.
   * @param string $tagName
   *   Either 'iframe' or 'script'.
   *
   * @return array[]
   *   Each item: tag (full tag text), attribute (src or data-src), url. Items
   *   with no recognized source URL are still returned with url ''.
   */
  protected function findTags(string $html, string $tagName): array {
    $tags = [];
    if (preg_match_all('/<' . $tagName . '\b[^>]*>/is', $html, $matches, PREG_OFFSET_CAPTURE)) {
      foreach ($matches[0] as $match) {
        $tag = $match[0];
        if (preg_match('/' . self::ATTRIBUTE_PATTERN . '/is', $tag, $attr)) {
          $tags[] = [
            'tag' => $tag,
            'attribute' => strtolower($attr['name']),
            'url' => $attr['url'],
          ];
        }
        else {
          $tags[] = ['tag' => $tag, 'attribute' => '', 'url' => ''];
        }
      }
    }
    return $tags;
  }

  /**
   * Whether a tag is already gated by OneTrust category blocking.
   */
  protected function isConsentGatedTag(string $tag): bool {
    return preg_match('/\bdata-src\s*=/i', $tag) === 1
      && preg_match('/\bclass\s*=\s*(["\'])(?:(?!\1).)*\boptanon-category-C\d{4}\b(?:(?!\1).)*\1/is', $tag) === 1;
  }

  /**
   * Finds bare URLs in plain text (e.g. oEmbed media source fields).
   *
   * Complete tags are stripped first so URLs inside attributes (plain links,
   * iframe srcs already reported as tags) are not flagged.
   *
   * @return string[]
   *   Unique URLs, in order of first appearance.
   */
  protected function findBareUrls(string $text): array {
    $text = preg_replace('/<[^>]*>/s', ' ', $text) ?? $text;
    if (!preg_match_all('/https?:\/\/[^\s"\'<>]+/i', $text, $matches)) {
      return [];
    }
    return array_values(array_unique($matches[0]));
  }

  /**
   * Replaces one attribute value inside a single tag, preserving quote style.
   */
  protected function replaceUrlInTag(string $tag, string $attribute, string $oldUrl, string $newUrl): string {
    $escaped = preg_quote($oldUrl, '/');
    if (preg_match('/(' . $attribute . '\s*=\s*)(["\'])(' . $escaped . ')\2/is', $tag, $m, PREG_OFFSET_CAPTURE)) {
      return substr($tag, 0, $m[3][1]) . $newUrl . substr($tag, $m[3][1] + strlen($oldUrl));
    }
    return $tag;
  }

  /**
   * Returns the lowercased host of a URL, or NULL when unparseable.
   */
  protected function hostOf(string $url): ?string {
    $host = parse_url($url, PHP_URL_HOST);
    return $host === NULL || $host === FALSE ? NULL : strtolower($host);
  }

  /**
   * Whether a host equals or ends with one of the given domains.
   */
  protected function hostMatches(string $host, array $domains): bool {
    foreach ($domains as $domain) {
      if ($host === $domain || str_ends_with($host, '.' . $domain)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
