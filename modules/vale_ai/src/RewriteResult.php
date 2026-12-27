<?php

declare(strict_types=1);

namespace Drupal\vale_ai;

/**
 * The best version of a text after a model was asked to rewrite it.
 */
final readonly class RewriteResult {

  /**
   * Constructs a RewriteResult.
   *
   * @param string $text
   *   The version with the fewest alerts. It is the text as it was when no
   *   rewrite had fewer.
   * @param \Drupal\vale\Alert[] $alerts
   *   The alerts in that version.
   * @param \Drupal\vale_ai\RewriteException|null $failure
   *   Why the rewriting ended early, or NULL when it did not.
   */
  public function __construct(
    public string $text,
    public array $alerts,
    public ?RewriteException $failure = NULL,
  ) {}

}
