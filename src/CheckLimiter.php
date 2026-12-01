<?php

declare(strict_types=1);

namespace Drupal\vale;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Limits the checks that run Vale on request.
 *
 * The check endpoint and the Tool API tools in vale_tools share these limits.
 * So a tool call counts as a request to /vale/check does.
 */
class CheckLimiter {

  /**
   * The longest text that is checked, in characters.
   */
  public const int MAX_LENGTH = 100000;

  /**
   * How many checks may run Vale at once, across the site.
   */
  public const int SLOTS = 4;

  /**
   * The flood event that counts checks.
   */
  private const string EVENT = 'vale.check';

  /**
   * Constructs a CheckLimiter.
   *
   * @param \Drupal\Core\Flood\FloodInterface $flood
   *   The flood service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Lock\LockBackendInterface $lockBackend
   *   The lock backend, which limits how many checks run at once.
   * @param \Drupal\vale\ValeEnvironment $valeEnvironment
   *   The Vale environment.
   */
  public function __construct(
    protected FloodInterface $flood,
    protected ConfigFactoryInterface $configFactory,
    protected LockBackendInterface $lockBackend,
    protected ValeEnvironment $valeEnvironment,
  ) {}

  /**
   * Counts a check for an account.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account that asks for the check.
   *
   * @return bool
   *   TRUE when the check may go ahead. FALSE when the account has made too
   *   many checks in the window. A refused check is not counted.
   */
  public function register(AccountInterface $account): bool {
    $limit = (int) ($this->configFactory->get('vale.settings')->get('check_limit') ?: 120);
    $window = $this->window();
    // Anonymous users share one account, so they are counted by IP address.
    $identifier = $account->isAnonymous() ? NULL : 'user:' . $account->id();
    if (!$this->flood->isAllowed(self::EVENT, $limit, $window, $identifier)) {
      return FALSE;
    }
    $this->flood->register(self::EVENT, $window, $identifier);
    return TRUE;
  }

  /**
   * Gives the window the check limit counts over.
   *
   * @return int
   *   The window, in seconds.
   */
  public function window(): int {
    return (int) ($this->configFactory->get('vale.settings')->get('check_window') ?: 60);
  }

  /**
   * Says whether a text is too long to check.
   *
   * @param string $text
   *   The text.
   *
   * @return bool
   *   TRUE when the text has more than MAX_LENGTH characters.
   */
  public function isTooLong(string $text): bool {
    return mb_strlen($text) > self::MAX_LENGTH;
  }

  /**
   * Takes one of the slots for running Vale.
   *
   * @return string|null
   *   The slot to give to release(), or NULL when every slot is taken.
   */
  public function acquire(): ?string {
    // A slot lasts as long as a check can: the version probe, the styles
    // listing and the lint, each bounded by the timeout. It outlives them by
    // a second, in case the release is missed.
    $timeout = 3 * (float) $this->valeEnvironment->timeout() + 1;
    for ($i = 0; $i < self::SLOTS; $i++) {
      if ($this->lockBackend->acquire(self::EVENT . '.' . $i, $timeout)) {
        return self::EVENT . '.' . $i;
      }
    }
    return NULL;
  }

  /**
   * Gives back a slot.
   *
   * @param string $slot
   *   The slot that acquire() gave.
   */
  public function release(string $slot): void {
    $this->lockBackend->release($slot);
  }

}
