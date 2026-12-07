<?php

declare(strict_types=1);

namespace Drupal\vale_ai\EventSubscriber;

use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\OperationType\InputInterface;
use Drupal\vale_ai\GuardedRequest;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Tells the Vale guardrail which request an answer is for.
 */
final readonly class GuardedRequestSubscriber implements EventSubscriberInterface {

  public function __construct(private GuardedRequest $guardedRequest) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // The AI module runs its guardrails at priority 0, between these two.
    return [
      PostGenerateResponseEvent::EVENT_NAME => [
        ['enter', 100],
        ['leave', -100],
      ],
    ];
  }

  /**
   * Notes the request before the guardrails check its answer.
   */
  public function enter(PostGenerateResponseEvent $event): void {
    $input = $event->getInput();
    $this->guardedRequest->enter($input instanceof InputInterface ? $input : NULL);
  }

  /**
   * Forgets the request after the guardrails have checked its answer.
   */
  public function leave(PostGenerateResponseEvent $event): void {
    $this->guardedRequest->leave();
  }

}
