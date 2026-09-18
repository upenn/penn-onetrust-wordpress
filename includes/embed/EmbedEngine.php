<?php

/**
 * VENDORED from the Drupal module src/Embed/EmbedEngine.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * Facade that runs every handler over a body of HTML or text.
 */

namespace PennOnetrust\Embed;

/**
 * Runs the full set of embed handlers in one pass.
 *
 * This class is pure PHP so it can be reused verbatim by other platforms.
 */
final class EmbedEngine {

  /**
   * All handlers, keyed by handler ID.
   *
   * @var \PennOnetrust\Embed\EmbedHandlerInterface[]
   */
  private array $handlers;

  /**
   * @param \PennOnetrust\Embed\EmbedHandlerInterface[]|null $handlers
   *   Handlers to use; defaults to the full built-in set.
   */
  public function __construct(?array $handlers = NULL) {
    $this->handlers = $handlers ?? [
      'youtube' => new YouTubeHandler(),
      'vimeo' => new VimeoHandler(),
      'google_maps' => new GoogleMapsHandler(),
      'wistia' => new WistiaHandler(),
      'box' => new BoxHandler(),
      'provider_catalog' => new CatalogHandler(),
    ];
  }

  /**
   * @return \PennOnetrust\Embed\EmbedHandlerInterface[]
   */
  public function getHandlers(): array {
    return $this->handlers;
  }

  public function getHandler(string $id): ?EmbedHandlerInterface {
    return $this->handlers[$id] ?? NULL;
  }

  /**
   * Detects embeds across every handler.
   *
   * @param string[]|null $handlerIds
   *   Restrict to these handler IDs, or NULL for all.
   *
   * @return \PennOnetrust\Embed\Finding[]
   */
  public function detect(string $html, ?array $handlerIds = NULL): array {
    $findings = [];
    foreach ($this->handlers as $id => $handler) {
      if ($handlerIds !== NULL && !in_array($id, $handlerIds, TRUE)) {
        continue;
      }
      $findings = array_merge($findings, $handler->detect($html));
    }
    return $findings;
  }

  /**
   * Applies every auto-fix, in a single pass over the HTML.
   */
  public function remediateHtml(string $html, array $options = []): RemediationResult {
    $result = new RemediationResult($html);
    foreach ($this->handlers as $handler) {
      if (!$handler->supportsAutoFix()) {
        continue;
      }
      $partial = $handler->remediateHtml($result->getHtml(), $options);
      $result->setHtml($partial->getHtml());
      foreach ($partial->getChanges() as $change) {
        $result->addChange($change['embed_type'], $change['from'], $change['to'], $change['description']);
      }
    }
    // Residual findings: what still needs human attention after the fix pass,
    // including embed types this engine does not auto-fix.
    $findings = $this->detect($result->getHtml());
    if (!empty($options['add_consent_placeholders'])) {
      $placeholder = (new ConsentPlaceholder())->wrap($result->getHtml(), $findings, $options);
      if ($placeholder->hasChanges()) {
        $result->setHtml($placeholder->getHtml());
        foreach ($placeholder->getChanges() as $change) {
          $result->addChange($change['embed_type'], $change['from'], $change['to'], $change['description']);
        }
        $findings = $this->detect($result->getHtml());
      }
    }

    foreach ($findings as $finding) {
      if ($finding->status === Finding::STATUS_MANUAL) {
        $result->addFinding($finding);
      }
    }
    return $result;
  }

}
