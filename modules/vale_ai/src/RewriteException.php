<?php

declare(strict_types=1);

namespace Drupal\vale_ai;

/**
 * Says why there is no rewrite of a text.
 *
 * The caller words its own log entry or answer from the reason. The detail
 * can hold a provider's error text, so it goes to the log only.
 */
final class RewriteException extends \RuntimeException {

  /**
   * The site has no default chat model.
   */
  public const string NO_MODEL = 'no_model';

  /**
   * The model failed.
   */
  public const string MODEL_FAILED = 'model_failed';

  /**
   * Another guardrail stopped the request.
   */
  public const string STOPPED = 'stopped';

  /**
   * The model answered with no text.
   */
  public const string EMPTY = 'empty';

  /**
   * The rewrite could not be checked.
   */
  public const string UNCHECKED = 'unchecked';

  /**
   * Constructs a RewriteException.
   *
   * @param string $reason
   *   One of the constants of this class.
   * @param string $detail
   *   The model's error or the other guardrail's message, if any.
   * @param \Throwable|null $previous
   *   The error that led to this one, if any.
   */
  public function __construct(
    public readonly string $reason,
    public readonly string $detail = '',
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($reason . ($detail === '' ? '' : ': ' . $detail), 0, $previous);
  }

  /**
   * Gives the reason as part of a sentence, for a log entry.
   *
   * @return string
   *   Such as "the model failed: No credit." It has no full stop of its own
   *   when it ends with the detail, which is given as it came.
   */
  public function why(): string {
    return match ($this->reason) {
      self::NO_MODEL => 'the site has no default chat model.',
      self::MODEL_FAILED => 'the model failed: ' . $this->detail,
      self::STOPPED => 'another guardrail stopped the request: ' . $this->detail,
      self::EMPTY => 'the model answered with no text.',
      default => 'Vale could not check the rewrite.',
    };
  }

}
