<?php

declare(strict_types=1);

namespace Drupal\vale_ai;

use Drupal\ai\OperationType\InputInterface;

/**
 * Knows the request whose answer the AI module's guardrails are checking.
 *
 * The AI module gives a guardrail an answer and not the request it answers.
 * The Vale guardrail needs the request, to leave some answers alone. A
 * subscriber tells this service when the checks of an answer start and end.
 */
final class GuardedRequest {

  /**
   * The requests being checked, innermost last, for each fiber.
   *
   * A guardrail can make a request of its own, whose answer is checked
   * before the first one is done. Agents can run in fibers, side by side.
   *
   * @var array<int|string, list<\Drupal\ai\OperationType\InputInterface|null>>
   */
  private array $inputs = [];

  /**
   * The requests for a rewrite, and what rewrite() was told of each.
   *
   * @var \WeakMap<\Drupal\ai\OperationType\InputInterface, array{own: bool, plain: bool}>|null
   */
  private ?\WeakMap $weakMap = NULL;

  /**
   * Notes that a request asks for a rewrite.
   *
   * @param \Drupal\ai\OperationType\InputInterface $input
   *   The request.
   * @param bool $own
   *   Whether the Vale guardrail makes the request.
   * @param bool $plain
   *   Whether the tags are taken out of the rewrite before it is used.
   */
  public function rewrite(InputInterface $input, bool $own, bool $plain = FALSE): void {
    $this->weakMap ??= new \WeakMap();
    $this->weakMap[$input] = ['own' => $own, 'plain' => $plain];
  }

  /**
   * Says whether a request asks for a rewrite.
   *
   * @param \Drupal\ai\OperationType\InputInterface $input
   *   The request.
   */
  public function isRewrite(InputInterface $input): bool {
    return isset($this->weakMap[$input]);
  }

  /**
   * Says whether the Vale guardrail asks for a rewrite with a request.
   *
   * @param \Drupal\ai\OperationType\InputInterface $input
   *   The request.
   */
  public function isOwnRewrite(InputInterface $input): bool {
    return $this->weakMap[$input]['own'] ?? FALSE;
  }

  /**
   * Says whether the tags are taken out of the rewrite a request asks for.
   *
   * @param \Drupal\ai\OperationType\InputInterface $input
   *   The request.
   */
  public function isPlainRewrite(InputInterface $input): bool {
    return $this->weakMap[$input]['plain'] ?? FALSE;
  }

  /**
   * Notes that the checks of an answer start.
   *
   * @param \Drupal\ai\OperationType\InputInterface|null $input
   *   The request the answer is for, when it is a request with an input.
   */
  public function enter(?InputInterface $input): void {
    $this->inputs[$this->fiber()][] = $input;
  }

  /**
   * Notes that the checks of an answer are done.
   */
  public function leave(): void {
    $fiber = $this->fiber();
    $inputs = $this->inputs[$fiber] ?? [];
    array_pop($inputs);
    if ($inputs === []) {
      unset($this->inputs[$fiber]);
    }
    else {
      $this->inputs[$fiber] = $inputs;
    }
  }

  /**
   * Counts the requests being checked in this fiber.
   */
  public function depth(): int {
    return count($this->inputs[$this->fiber()] ?? []);
  }

  /**
   * Forgets the requests noted after a count was taken.
   *
   * A request that fails while its answer is checked is never left, so the
   * code that made the request clears it away.
   *
   * @param int $depth
   *   The count to go back to.
   */
  public function restore(int $depth): void {
    $fiber = $this->fiber();
    $inputs = array_slice($this->inputs[$fiber] ?? [], 0, $depth);
    if ($inputs === []) {
      unset($this->inputs[$fiber]);
    }
    else {
      $this->inputs[$fiber] = $inputs;
    }
  }

  /**
   * Gives the request whose answer is being checked.
   *
   * @return \Drupal\ai\OperationType\InputInterface|null
   *   The request, or NULL when a guardrail is run by something other than
   *   the AI module's own checks, which does not say.
   */
  public function current(): ?InputInterface {
    $inputs = $this->inputs[$this->fiber()] ?? [];
    return $inputs === [] ? NULL : $inputs[array_key_last($inputs)];
  }

  /**
   * Gives a key for the fiber this code runs in.
   */
  private function fiber(): int|string {
    $fiber = \Fiber::getCurrent();
    return $fiber instanceof \Fiber ? spl_object_id($fiber) : 'main';
  }

}
