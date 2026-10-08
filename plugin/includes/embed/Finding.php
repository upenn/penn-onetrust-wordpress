<?php

/**
 * VENDORED from the Drupal module src/Embed/Finding.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * A single embed detected in a body of HTML or text.
 */

namespace PennOnetrust\Embed;

defined('ABSPATH') || exit;

/**
 * Immutable record describing one embed detection.
 */
final class Finding {

  public const STATUS_FIXABLE = 'fixable';

  public const STATUS_MANUAL = 'manual';

  public const STATUS_COMPLIANT = 'compliant';

  /**
   * Owner-facing severity buckets.
   *
   * These group manual findings by visitor impact, matching the university
   * compliance triage: what visibly breaks, what may break a workflow,
   * and what needs a human to identify the provider.
   */
  public const SEVERITY_BREAKS_CONTENT = 'breaks_content';

  public const SEVERITY_MAY_BREAK_WORKFLOW = 'may_break_workflow';

  public const SEVERITY_NEEDS_REVIEW = 'needs_review';

  /**
   * Constructs a finding.
   *
   * @param string $embedType
   *   The detector plugin ID, e.g. 'youtube'.
   * @param string $status
   *   One of the STATUS_* constants.
   * @param string $url
   *   The embed URL (empty for inline JS embeds).
   * @param string $detail
   *   Human-readable description of what was found.
   * @param string|null $suggestion
   *   Suggested manual fix, when the status is STATUS_MANUAL.
   * @param string $severity
   *   One of the SEVERITY_* constants; groups findings by visitor impact.
   */
  public function __construct(
    public readonly string $embedType,
    public readonly string $status,
    public readonly string $url,
    public readonly string $detail,
    public readonly ?string $suggestion = NULL,
    public readonly string $severity = self::SEVERITY_BREAKS_CONTENT,
  ) {}

  /**
   * Whether this finding can be fixed automatically.
   */
  public function isFixable(): bool {
    return $this->status === self::STATUS_FIXABLE;
  }

  /**
   * Returns a plain array representation for storage or serialization.
   */
  public function toArray(): array {
    return [
      'embed_type' => $this->embedType,
      'status' => $this->status,
      'severity' => $this->severity,
      'url' => $this->url,
      'detail' => $this->detail,
      'suggestion' => $this->suggestion,
    ];
  }

}
