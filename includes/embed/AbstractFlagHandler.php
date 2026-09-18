<?php

/**
 * VENDORED from the Drupal module src/Embed/AbstractFlagHandler.php — identical logic.
 * Keep in sync when the Drupal engine changes.
 */


/**
 * @file
 * Base class for embeds that can be detected but not auto-fixed.
 */

namespace PennOnetrust\Embed;

/**
 * Detect-only handler: every finding is flagged for manual attention.
 */
abstract class AbstractFlagHandler extends AbstractEmbedHandler {

  /**
   * {@inheritdoc}
   */
  public function supportsAutoFix(): bool {
    return FALSE;
  }

  /**
   * Whether an iframe/script URL belongs to this provider.
   */
  abstract protected function matchesUrl(string $url): bool;

  /**
   * Human description of an iframe occurrence.
   */
  abstract protected function iframeDetail(): string;

  /**
   * Human description of a JS SDK occurrence.
   */
  abstract protected function scriptDetail(): string;

  /**
   * {@inheritdoc}
   */
  public function detect(string $html): array {
    $findings = [];
    $seen = [];

    foreach ($this->findTags($html, 'iframe') as $tag) {
      $url = $tag['url'];
      if ($url !== '' && !isset($seen[$url]) && $this->matchesUrl($url)) {
        $findings[] = new Finding(
          $this->getId(),
          $this->isConsentGatedTag($tag['tag']) ? Finding::STATUS_COMPLIANT : Finding::STATUS_MANUAL,
          $url,
          $this->isConsentGatedTag($tag['tag'])
            ? $this->iframeDetail() . ' Already gated behind a OneTrust consent placeholder.'
            : $this->iframeDetail(),
          $this->isConsentGatedTag($tag['tag']) ? NULL : $this->getManualGuidance(),
          $this->isConsentGatedTag($tag['tag']) ? '' : Finding::SEVERITY_BREAKS_CONTENT
        );
        $seen[$url] = TRUE;
      }
    }

    foreach ($this->findTags($html, 'script') as $tag) {
      $url = $tag['url'];
      if ($url !== '' && !isset($seen[$url]) && $this->matchesUrl($url)) {
        $findings[] = new Finding(
          $this->getId(),
          Finding::STATUS_MANUAL,
          $url,
          $this->scriptDetail(),
          $this->getManualGuidance()
        );
        $seen[$url] = TRUE;
      }
    }

    return $findings;
  }

  /**
   * {@inheritdoc}
   */
  public function remediateHtml(string $html, array $options = []): RemediationResult {
    $result = new RemediationResult($html);
    foreach ($this->detect($html) as $finding) {
      $result->addFinding($finding);
    }
    return $result;
  }

}
