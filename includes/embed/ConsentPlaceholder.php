<?php

/**
 * VENDORED from the Drupal module src/Embed/ConsentPlaceholder.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * Builds OneTrust consent placeholders around blocked iframe embeds.
 */

namespace PennOnetrust\Embed;

/**
 * Rewrites manual iframe findings into OneTrust-gated placeholder blocks.
 */
final class ConsentPlaceholder {

  private const DEFAULT_CATEGORY = 'C0004';

  private const DEFAULT_HEADING = 'Content blocked by cookie preferences';

  private const DEFAULT_MESSAGE = 'Update your cookie preferences to view this embedded content.';

  private const DEFAULT_BUTTON_LABEL = 'Manage cookie preferences';

  /**
   * Providers that should not be hidden behind a consent prompt.
   */
  private const EXCLUDED_EMBED_TYPES = ['userway'];

  /**
   * Wraps eligible manual iframe findings in a placeholder block.
   *
   * @param string $html
   *   The field HTML.
   * @param \PennOnetrust\Embed\Finding[] $findings
   *   Findings detected in the field after other automatic fixes.
   * @param array $options
   *   Placeholder options.
   */
  public function wrap(string $html, array $findings, array $options = []): RemediationResult {
    $result = new RemediationResult($html);
    if (empty($options['add_consent_placeholders'])) {
      return $result;
    }

    $eligible = $this->eligibleFindings($findings, $options);
    if ($eligible === []) {
      return $result;
    }

    $category = $this->category($options);
    $updated = preg_replace_callback('/<iframe\b[^>]*(?:\/>|>.*?<\/iframe>)/is', function (array $match) use ($eligible, $category, $options, $result): string {
      $iframe = $match[0];
      $opening = $this->openingTag($iframe);
      if ($opening === NULL || $this->isAlreadyWrapped($iframe) || $this->isConsentGated($opening)) {
        return $iframe;
      }

      $url = $this->sourceUrl($opening);
      if ($url === NULL || !isset($eligible[$url])) {
        return $iframe;
      }

      $rewritten = $this->gateIframe($iframe, $opening, $url, $category);
      $wrapped = $this->buildWrapper($rewritten, $category, $options);
      $finding = $eligible[$url];
      $result->addChange(
        $finding->embedType,
        $url,
        'OneTrust-gated placeholder (' . $category . ')',
        'Added a visitor-facing OneTrust consent placeholder.'
      );
      return $wrapped;
    }, $html);

    $result->setHtml((string) $updated);
    return $result;
  }

  /**
   * @return array<string, \PennOnetrust\Embed\Finding>
   */
  private function eligibleFindings(array $findings, array $options): array {
    $severities = $options['placeholder_severities'] ?? [
      Finding::SEVERITY_BREAKS_CONTENT,
      Finding::SEVERITY_MAY_BREAK_WORKFLOW,
    ];
    $eligible = [];
    foreach ($findings as $finding) {
      if (!$finding instanceof Finding || $finding->status !== Finding::STATUS_MANUAL) {
        continue;
      }
      if ($finding->url === '' || parse_url($finding->url, PHP_URL_HOST) === NULL) {
        continue;
      }
      if (in_array($finding->embedType, self::EXCLUDED_EMBED_TYPES, TRUE)) {
        continue;
      }
      if (!in_array($finding->severity, $severities, TRUE)) {
        continue;
      }
      $eligible[$finding->url] ??= $finding;
    }
    return $eligible;
  }

  private function category(array $options): string {
    $category = (string) ($options['consent_placeholder_category'] ?? self::DEFAULT_CATEGORY);
    return preg_match('/^C\d{4}$/', $category) ? $category : self::DEFAULT_CATEGORY;
  }

  private function openingTag(string $iframe): ?string {
    if (preg_match('/^<iframe\b[^>]*>/is', $iframe, $match)) {
      return $match[0];
    }
    return NULL;
  }

  private function sourceUrl(string $opening): ?string {
    if (preg_match('/\bdata-src\s*=\s*(["\'])(.*?)\1/is', $opening, $match)) {
      return $match[2];
    }
    if (preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/is', $opening, $match)) {
      return $match[2];
    }
    return NULL;
  }

  private function isAlreadyWrapped(string $iframe): bool {
    return str_contains($iframe, 'data-penn-onetrust-placeholder');
  }

  private function isConsentGated(string $opening): bool {
    return preg_match('/\bdata-src\s*=/i', $opening) === 1
      && preg_match('/\bclass\s*=\s*(["\'])(?:(?!\1).)*\boptanon-category-C\d{4}\b(?:(?!\1).)*\1/is', $opening) === 1;
  }

  private function gateIframe(string $iframe, string $opening, string $url, string $category): string {
    $newOpening = $this->removeAttribute($opening, 'src');
    $newOpening = $this->setAttribute($newOpening, 'data-src', $url);
    $newOpening = $this->addClass($newOpening, 'optanon-category-' . $category);
    return $newOpening . substr($iframe, strlen($opening));
  }

  private function removeAttribute(string $tag, string $attribute): string {
    return preg_replace('/\s+' . preg_quote($attribute, '/') . '\s*=\s*(["\']).*?\1/is', '', $tag, 1) ?? $tag;
  }

  private function setAttribute(string $tag, string $attribute, string $value): string {
    $escaped = $this->attributeValue($value);
    if (preg_match('/\b' . preg_quote($attribute, '/') . '\s*=\s*(["\']).*?\1/is', $tag, $match, PREG_OFFSET_CAPTURE)) {
      return substr($tag, 0, $match[0][1]) . $attribute . '="' . $escaped . '"' . substr($tag, $match[0][1] + strlen($match[0][0]));
    }
    return preg_replace('/\s*\/?>$/', ' ' . $attribute . '="' . $escaped . '">', $tag, 1) ?? $tag;
  }

  private function attributeValue(string $value): string {
    return str_replace(
      ['"', '<', '>'],
      ['&quot;', '&lt;', '&gt;'],
      $value
    );
  }

  private function addClass(string $tag, string $class): string {
    if (preg_match('/\bclass\s*=\s*(["\'])(.*?)\1/is', $tag, $match, PREG_OFFSET_CAPTURE)) {
      $classes = preg_split('/\s+/', trim($match[2][0])) ?: [];
      if (!in_array($class, $classes, TRUE)) {
        $classes[] = $class;
      }
      $replacement = 'class=' . $match[1][0] . trim(implode(' ', $classes)) . $match[1][0];
      return substr($tag, 0, $match[0][1]) . $replacement . substr($tag, $match[0][1] + strlen($match[0][0]));
    }
    return preg_replace('/\s*\/?>$/', ' class="' . $class . '">', $tag, 1) ?? $tag;
  }

  private function buildWrapper(string $iframe, string $category, array $options): string {
    $heading = htmlspecialchars((string) ($options['consent_placeholder_heading'] ?? self::DEFAULT_HEADING), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $message = htmlspecialchars((string) ($options['consent_placeholder_message'] ?? self::DEFAULT_MESSAGE), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $button = htmlspecialchars((string) ($options['consent_placeholder_button_label'] ?? self::DEFAULT_BUTTON_LABEL), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $categoryEscaped = htmlspecialchars($category, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    return '<div class="penn-onetrust-placeholder" data-penn-onetrust-placeholder="true" data-onetrust-category="' . $categoryEscaped . '">'
      . '<div class="penn-onetrust-placeholder__message" role="status">'
      . '<p class="penn-onetrust-placeholder__heading">' . $heading . '</p>'
      . '<p class="penn-onetrust-placeholder__text">' . $message . '</p>'
      . '<button type="button" class="penn-onetrust-placeholder__button" data-penn-onetrust-preferences>' . $button . '</button>'
      . '</div>'
      . $iframe
      . '</div>';
  }

}
