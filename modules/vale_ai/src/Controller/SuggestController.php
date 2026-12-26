<?php

declare(strict_types=1);

namespace Drupal\vale_ai\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\vale\Alert;
use Drupal\vale\CheckLimiter;
use Drupal\vale\CheckRequest;
use Drupal\vale\CheckRequestReader;
use Drupal\vale\FieldLinter;
use Drupal\vale\ValeEnvironment;
use Drupal\vale_ai\Rewriter;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Gives an AI rewrite of a sentence that has Vale findings.
 *
 * The request holds a field and a sentence, as a request to the check
 * endpoint does. It holds no alerts: Vale checks the sentence here, so the
 * model is sent only what the site's own rules found. Nothing is saved.
 */
final readonly class SuggestController implements ContainerInjectionInterface {

  /**
   * The longest text that is rewritten, in characters.
   */
  public const int MAX_LENGTH = 5000;

  /**
   * The flood event that counts rewrites.
   */
  private const string EVENT = 'vale_ai.suggest';

  /**
   * Constructs a SuggestController.
   *
   * @param \Drupal\vale\CheckRequestReader $checkRequestReader
   *   The reader of a check's request.
   * @param \Drupal\vale\FieldLinter $fieldLinter
   *   The field linter.
   * @param \Drupal\vale\CheckLimiter $checkLimiter
   *   The limits on checks.
   * @param \Drupal\vale\ValeEnvironment $valeEnvironment
   *   The Vale environment.
   * @param \Drupal\vale_ai\Rewriter $rewriter
   *   The rewriter.
   * @param \Drupal\Core\Flood\FloodInterface $flood
   *   The flood service.
   * @param \Drupal\Core\Lock\LockBackendInterface $lockBackend
   *   The lock backend.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The current user.
   * @param \Psr\Log\LoggerInterface $logger
   *   The Vale log channel.
   */
  public function __construct(
    private CheckRequestReader $checkRequestReader,
    private FieldLinter $fieldLinter,
    private CheckLimiter $checkLimiter,
    private ValeEnvironment $valeEnvironment,
    private Rewriter $rewriter,
    private FloodInterface $flood,
    private LockBackendInterface $lockBackend,
    private ConfigFactoryInterface $configFactory,
    private AccountInterface $account,
    private LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get('vale.check_request_reader'),
      $container->get('vale.field_linter'),
      $container->get('vale.check_limiter'),
      $container->get('vale.environment'),
      $container->get('vale_ai.rewriter'),
      $container->get('flood'),
      $container->get('lock'),
      $container->get('config.factory'),
      $container->get('current_user'),
      $container->get('logger.channel.vale'),
    );
  }

  /**
   * Gives a rewrite of the sentence in a request.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request, whose JSON body has the keys the check endpoint takes.
   *   Its text is the sentence to rewrite.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The suggestion and the alerts left in it. The suggestion is null, with
   *   a message, when there is none. An error otherwise.
   */
  public function suggest(Request $request): JsonResponse {
    $settings = $this->configFactory->get('vale_ai.settings');
    $limit = (int) ($settings->get('suggest_limit') ?: 20);
    $window = (int) ($settings->get('suggest_window') ?: 60);
    // Each rewrite can cost the site money, so a user gets only so many.
    // Anonymous users share one account, so they are counted by IP address.
    $identifier = $this->account->isAnonymous() ? NULL : 'user:' . $this->account->id();
    // Two requests at once could both pass the check before either is
    // counted. So one request at a time checks and counts, under a lock.
    // The lock is let go before Vale or the model runs.
    $lock = self::EVENT . ':' . ($identifier ?? $request->getClientIp());
    if (!$this->lockBackend->acquire($lock)) {
      $this->lockBackend->wait($lock, 1);
      if (!$this->lockBackend->acquire($lock)) {
        return new JsonResponse(['message' => (string) new TranslatableMarkup('Too many rewrites. Try again shortly.')], 429, ['Retry-After' => '1']);
      }
    }
    try {
      if (!$this->flood->isAllowed(self::EVENT, $limit, $window, $identifier)) {
        return new JsonResponse(['message' => (string) new TranslatableMarkup('Too many rewrites. Try again shortly.')], 429, ['Retry-After' => (string) $window]);
      }
      $this->flood->register(self::EVENT, $window, $identifier);
    }
    finally {
      $this->lockBackend->release($lock);
    }

    $check = $this->checkRequestReader->read($request, $this->account, self::MAX_LENGTH);
    if ($check instanceof JsonResponse) {
      return $check;
    }
    if (!$this->rewriter->hasModel()) {
      $this->logger->warning('Vale could not suggest a rewrite, because the site has no default chat model.');
      return $this->none(new TranslatableMarkup('AI rewrites are not set up on this site.'));
    }

    $busy = FALSE;
    $alerts = $this->alerts($check, $check->text, $busy);
    if ($alerts === NULL) {
      return $busy
        ? $this->busy()
        // The reason can name server paths, and the runner logs failures.
        : new JsonResponse(['message' => (string) new TranslatableMarkup('Vale could not check the text.')], 503);
    }
    if ($alerts === []) {
      return $this->none(new TranslatableMarkup('Vale finds nothing to fix in this sentence by itself.'));
    }

    $result = $this->rewriter->improve(
      $check->text,
      $alerts,
      $this->fieldLinter->extension($check->field, $check->format),
      function (string $rewritten) use ($check, &$busy): ?array {
        return $this->alerts($check, $rewritten, $busy);
      },
      ['vale_suggest'],
      // The AI module takes the address out of a link to a host the site
      // does not list. The hosts the author wrote are kept, so a rewrite
      // does not lose the sentence's links. A host the model adds is not.
      Rewriter::hostsIn($check->text),
    );
    // A provider's error can hold keys or addresses, so it goes to the log
    // and the author gets a plain reason.
    if ($result->failure) {
      $this->logger->warning('Vale could not suggest a rewrite, because @why', ['@why' => $result->failure->why()]);
    }
    if ($result->text === $check->text) {
      // Every slot was taken when a rewrite was to be checked. Waiting can
      // fix that, as it does for the first check.
      if ($busy) {
        return $this->busy();
      }
      return $this->none($result->failure
        ? new TranslatableMarkup('The AI model could not rewrite this sentence. Try again later.')
        : new TranslatableMarkup('The AI model gave no rewrite with fewer findings.'));
    }

    $rules = $result->alerts ? $this->valeEnvironment->rules() : [];
    return new JsonResponse([
      'suggestion' => $result->text,
      'alerts' => array_map(static fn (Alert $alert): array => [
        'description' => $alert->description !== '' ? $alert->description : ($rules[$alert->rule]['description'] ?? ''),
        'link' => $alert->link !== '' ? $alert->link : ($rules[$alert->rule]['link'] ?? ''),
      ] + $alert->toArray(), $result->alerts),
    ]);
  }

  /**
   * Gives the alerts in a text, as a value of the request's field.
   *
   * @param \Drupal\vale\CheckRequest $check
   *   The request.
   * @param string $text
   *   The text.
   * @param bool $busy
   *   Set to TRUE when every slot for running Vale was taken.
   *
   * @return \Drupal\vale\Alert[]|null
   *   The alerts, or NULL when Vale did not check the text.
   */
  private function alerts(CheckRequest $check, string $text, bool &$busy = FALSE): ?array {
    if ($this->checkLimiter->isTooLong($text)) {
      return NULL;
    }
    // A slot is held for the check only, not while the model answers.
    $slot = $this->checkLimiter->acquire();
    if ($slot === NULL) {
      $busy = TRUE;
      return NULL;
    }
    try {
      $result = $this->fieldLinter->lintText($check->field, $text, $check->format, FALSE, $check->langcode);
    }
    finally {
      $this->checkLimiter->release($slot);
    }
    return $result->isChecked() ? $result->alerts : NULL;
  }

  /**
   * Makes the response for a request that found Vale busy.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response.
   */
  private function busy(): JsonResponse {
    return new JsonResponse(['message' => (string) new TranslatableMarkup('Vale is busy. Try again shortly.')], 503, ['Retry-After' => '1']);
  }

  /**
   * Makes the response for a request that gets no suggestion.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $message
   *   Why there is none, for the author.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response.
   */
  private function none(TranslatableMarkup $message): JsonResponse {
    return new JsonResponse(['suggestion' => NULL, 'message' => (string) $message]);
  }

}
