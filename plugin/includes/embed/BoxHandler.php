<?php

/**
 * VENDORED from the Drupal module src/Embed/BoxHandler.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * Box embed handler.
 */

namespace PennOnetrust\Embed;

defined('ABSPATH') || exit;

/**
 * Flags Box file/PDF embeds, which require consent gating.
 */
final class BoxHandler extends AbstractFlagHandler {

  /**
   * {@inheritdoc}
   */
  public function getId(): string {
    return 'box';
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel(): string {
    return 'Box';
  }

  /**
   * {@inheritdoc}
   */
  protected function matchesUrl(string $url): bool {
    $host = $this->hostOf($url);
    if ($host === NULL || !$this->hostMatches($host, ['box.com'])) {
      return FALSE;
    }
    $path = (string) parse_url($url, PHP_URL_PATH);
    return (bool) preg_match('#^/embed(/|$)#i', $path);
  }

  /**
   * {@inheritdoc}
   */
  protected function iframeDetail(): string {
    return 'Box file/document embed (iframe).';
  }

  /**
   * {@inheritdoc}
   */
  protected function scriptDetail(): string {
    return 'Box embed script.';
  }

  /**
   * {@inheritdoc}
   */
  public function getManualGuidance(): string {
    return 'Box embeds may require Box cookies and authentication. Gate them behind cookie consent or replace with a direct link to the file.';
  }

}
