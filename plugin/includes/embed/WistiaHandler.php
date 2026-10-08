<?php

/**
 * VENDORED from the Drupal module src/Embed/WistiaHandler.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * Wistia embed handler.
 */

namespace PennOnetrust\Embed;

defined('ABSPATH') || exit;

/**
 * Flags Wistia video embeds, which need privacy mode plus consent gating.
 */
final class WistiaHandler extends AbstractFlagHandler {

  /**
   * {@inheritdoc}
   */
  public function getId(): string {
    return 'wistia';
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel(): string {
    return 'Wistia';
  }

  /**
   * {@inheritdoc}
   */
  protected function matchesUrl(string $url): bool {
    $host = $this->hostOf($url);
    return $host !== NULL && $this->hostMatches($host, ['wistia.com', 'wistia.net']);
  }

  /**
   * {@inheritdoc}
   */
  protected function iframeDetail(): string {
    return 'Wistia video iframe embed.';
  }

  /**
   * {@inheritdoc}
   */
  protected function scriptDetail(): string {
    return 'Wistia player script (E-v1.js).';
  }

  /**
   * {@inheritdoc}
   */
  public function getManualGuidance(): string {
    return 'Enable Wistia privacy mode ("Remove cookies"/GDPR setting) on the Wistia account or project, and gate the embed behind cookie consent.';
  }

}
