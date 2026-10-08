<?php

/**
 * VENDORED from the Drupal module src/Embed/GoogleMapsHandler.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * Google Maps embed handler.
 */

namespace PennOnetrust\Embed;

defined('ABSPATH') || exit;

/**
 * Flags Google Maps embeds, which set cookies and need consent gating.
 */
final class GoogleMapsHandler extends AbstractFlagHandler {

  /**
   * {@inheritdoc}
   */
  public function getId(): string {
    return 'google_maps';
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel(): string {
    return 'Google Maps';
  }

  /**
   * {@inheritdoc}
   */
  protected function matchesUrl(string $url): bool {
    $host = $this->hostOf($url);
    if ($host === NULL) {
      return FALSE;
    }
    $path = (string) parse_url($url, PHP_URL_PATH);

    if ($this->hostMatches($host, ['google.com'])) {
      return (bool) preg_match('#^/maps(/|$)#i', $path);
    }
    return $this->hostMatches($host, ['maps.googleapis.com', 'maps.google.com'])
      || ($this->hostMatches($host, ['googleusercontent.com']) && str_contains($host, 'maps'));
  }

  /**
   * {@inheritdoc}
   */
  protected function iframeDetail(): string {
    return 'Google Maps iframe embed.';
  }

  /**
   * {@inheritdoc}
   */
  protected function scriptDetail(): string {
    return 'Google Maps JavaScript API.';
  }

  /**
   * {@inheritdoc}
   */
  public function getManualGuidance(): string {
    return 'Google Maps embeds load Google cookies. Move the embed behind a consent gate (OneTrust category block), or replace it with a static map image linked to Google Maps.';
  }

}
