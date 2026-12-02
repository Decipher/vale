<?php

declare(strict_types=1);

namespace Drupal\vale_tools;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\ExecutableResult;
use Drupal\tool\FailureCategory;
use Drupal\vale\Alert;
use Drupal\vale\CheckLimiter;
use Drupal\vale\LintResult;

/**
 * Runs a tool's check within the limits of the check endpoint.
 *
 * A tool call counts against the same rate limit as a request to
 * /vale/check, and takes one of the same slots for running Vale.
 */
trait LimitedCheckTrait {

  /**
   * The limits on checks.
   */
  protected CheckLimiter $checkLimiter;

  /**
   * Runs a check when the limits allow it.
   *
   * @param \Closure(): \Drupal\tool\ExecutableResult $check
   *   The check.
   *
   * @return \Drupal\tool\ExecutableResult
   *   The check's result, or a failure when a limit refuses it.
   */
  protected function withinLimits(\Closure $check): ExecutableResult {
    if (!$this->checkLimiter->register($this->currentUser)) {
      return ExecutableResult::failure(
        new TranslatableMarkup('Too many checks. Try again in @seconds seconds.', ['@seconds' => $this->checkLimiter->window()]),
        category: FailureCategory::Runtime,
      );
    }
    $slot = $this->checkLimiter->acquire();
    if ($slot === NULL) {
      return ExecutableResult::failure(new TranslatableMarkup('Vale is busy. Try again shortly.'), category: FailureCategory::Runtime);
    }
    try {
      return $check();
    }
    finally {
      $this->checkLimiter->release($slot);
    }
  }

  /**
   * Turns a lint result into a tool result.
   *
   * @param \Drupal\vale\LintResult $result
   *   The lint result.
   *
   * @return \Drupal\tool\ExecutableResult
   *   The status and alerts, or a failure when Vale did not check the text.
   */
  protected function alertsResult(LintResult $result): ExecutableResult {
    if (!$result->isChecked()) {
      // The reason can name server paths, so it is not passed on. The status
      // report shows it to administrators, and the runner logs failures.
      return ExecutableResult::failure(new TranslatableMarkup('Vale could not check the text.'), category: FailureCategory::Runtime);
    }
    $alerts = array_map(static fn (Alert $alert): array => $alert->toArray(), $result->alerts);
    return ExecutableResult::success(
      new TranslatableMarkup('Vale found @count alerts.', ['@count' => count($alerts)]),
      ['status' => $result->status, 'alerts' => $alerts],
    );
  }

}
