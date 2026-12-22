<?php

declare(strict_types=1);

namespace Drupal\vale_extend_test\EventSubscriber;

use Drupal\vale\Alert;
use Drupal\vale\Event\ValueLintedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Removes, adds and changes findings, for testing the lint event.
 *
 * It drops a finding whose match is in double quotes, adds an error for each
 * line with "TODO" on it, and raises Demo.Really to a warning.
 */
class FindingsSubscriber implements EventSubscriberInterface {

  /**
   * The texts the event fired for, in order.
   *
   * @var list<string>
   */
  public static array $texts = [];

  /**
   * The field names the event fired for, or NULL for no field, in order.
   *
   * @var list<string|null>
   */
  public static array $fields = [];

  /**
   * Whether "TODO" is flagged. A test turns it off to change the outcome.
   */
  public static bool $flagTodo = TRUE;

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [ValueLintedEvent::class => 'onValueLinted'];
  }

  /**
   * Changes the findings of a value.
   *
   * @param \Drupal\vale\Event\ValueLintedEvent $event
   *   The event.
   */
  public function onValueLinted(ValueLintedEvent $event): void {
    static::$texts[] = $event->text;
    static::$fields[] = $event->field?->getName();

    $lines = explode("\n", $event->text);
    $alerts = [];
    foreach ($event->getAlerts() as $alert) {
      // The span says which occurrence this is. Only one in quotes goes.
      $around = $alert->start < 2 ? '' : mb_substr($lines[$alert->line - 1] ?? '', $alert->start - 2, $alert->end - $alert->start + 3);
      if ($alert->match !== '' && $around === '"' . $alert->match . '"') {
        continue;
      }
      $alerts[] = $alert->rule === 'Demo.Really' ? $alert->withLevel(Alert::WARNING) : $alert;
    }
    if (static::$flagTodo) {
      foreach ($lines as $index => $line) {
        $column = mb_strpos($line, 'TODO');
        if ($column !== FALSE) {
          $alerts[] = new Alert('Extend.Todo', Alert::ERROR, 'Finish this before you publish it.', $index + 1, $column + 1, $column + 4, 'TODO');
        }
      }
    }
    $event->setAlerts($alerts);
  }

}
