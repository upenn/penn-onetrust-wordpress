<?php

/**
 * VENDORED from the Drupal module src/Embed/RemediationResult.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * Outcome of running remediation over a body of HTML.
 */

namespace PennOnetrust\Embed;

defined('ABSPATH') || exit;

/**
 * Holds the remediated HTML plus a record of every change and residual finding.
 */
final class RemediationResult {

  /**
   * The HTML after remediation.
   *
   * @var string
   */
  private string $html;

  /**
   * Applied changes: each an array with embed_type, from, to and description.
   *
   * @var array[]
   */
  private array $changes = [];

  /**
   * Findings that remain after remediation (manual or compliant).
   *
   * @var \PennOnetrust\Embed\Finding[]
   */
  private array $findings = [];

  public function __construct(string $originalHtml) {
    $this->html = $originalHtml;
  }

  public function getHtml(): string {
    return $this->html;
  }

  public function setHtml(string $html): void {
    $this->html = $html;
  }

  public function getChanges(): array {
    return $this->changes;
  }

  public function hasChanges(): bool {
    return $this->changes !== [];
  }

  public function addChange(string $embedType, string $from, string $to, string $description): void {
    $this->changes[] = [
      'embed_type' => $embedType,
      'from' => $from,
      'to' => $to,
      'description' => $description,
    ];
  }

  /**
   * @return \PennOnetrust\Embed\Finding[]
   */
  public function getFindings(): array {
    return $this->findings;
  }

  public function addFinding(Finding $finding): void {
    $this->findings[] = $finding;
  }

}
