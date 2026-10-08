<?php

/**
 * VENDORED from the Drupal module src/Embed/EmbedHandlerInterface.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * Contract implemented by every embed handler.
 */

namespace PennOnetrust\Embed;

defined('ABSPATH') || exit;

/**
 * A pure-PHP, framework-agnostic embed detector/remediator.
 *
 * Implementations must not depend on any CMS API so that the same logic can be
 * unit-tested standalone and vendored into other platforms.
 */
interface EmbedHandlerInterface {

  /**
   * The handler ID, e.g. 'youtube'.
   */
  public function getId(): string;

  /**
   * The human label, e.g. 'YouTube'.
   */
  public function getLabel(): string;

  /**
   * Whether this handler can rewrite embeds automatically.
   */
  public function supportsAutoFix(): bool;

  /**
   * Detects embeds in a body of HTML or text.
   *
   * @param string $html
   *   Markup or plain text (e.g. a media source field value).
   *
   * @return \PennOnetrust\Embed\Finding[]
   *   One finding per detected embed occurrence.
   */
  public function detect(string $html): array;

  /**
   * Rewrites the HTML where safe.
   *
   * @param string $html
   *   The markup to remediate.
   * @param array $options
   *   Handler options, e.g. ['vimeo_dnt_value' => '1'].
   *
   * @return \PennOnetrust\Embed\RemediationResult
   *   The result carries the new HTML, applied changes, and residual findings.
   */
  public function remediateHtml(string $html, array $options = []): RemediationResult;

  /**
   * Guidance shown to site owners for embeds that cannot be auto-fixed.
   */
  public function getManualGuidance(): string;

}
