<?php

declare(strict_types=1);

namespace Drupal\vale\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\vale\Alert;

/**
 * Fired after Vale linted a value, so a module can change its findings.
 *
 * It fires each time a value's findings are asked for, after Vale's result
 * is read from the cache or a run. So a change is never kept in the cache.
 * It fires only for text Vale checked. The field's settings apply after
 * every subscriber, so the minimum level, turned-off rules and changed
 * levels also apply to the findings a subscriber adds.
 *
 * A subscriber must give the same findings for the same text each time.
 * The same value can be linted more than once in a request.
 */
final class ValueLintedEvent extends Event {

  /**
   * The findings.
   *
   * @var list<\Drupal\vale\Alert>
   */
  protected array $alerts;

  /**
   * Constructs a ValueLintedEvent.
   *
   * @param string $text
   *   The text that was linted.
   * @param string $extension
   *   The extension it was linted as, such as "html", "md" or "txt".
   * @param string $name
   *   The name it was linted under, such as "node.page.field_text".
   * @param string|null $langcode
   *   The langcode of the text, or NULL for English.
   * @param \Drupal\Core\Field\FieldDefinitionInterface|null $field
   *   The field the text belongs to, or NULL for text with no field, as the
   *   vale_lint_text tool checks.
   * @param \Drupal\vale\Alert[] $alerts
   *   The findings Vale reported, at every level.
   */
  public function __construct(
    public readonly string $text,
    public readonly string $extension,
    public readonly string $name,
    public readonly ?string $langcode,
    public readonly ?FieldDefinitionInterface $field,
    array $alerts,
  ) {
    $this->setAlerts($alerts);
  }

  /**
   * Gives the findings.
   *
   * @return list<\Drupal\vale\Alert>
   *   The findings.
   */
  public function getAlerts(): array {
    return $this->alerts;
  }

  /**
   * Replaces the findings.
   *
   * @param \Drupal\vale\Alert[] $alerts
   *   The findings. Lines and columns refer to the text, as Vale's do.
   */
  public function setAlerts(array $alerts): void {
    $this->alerts = array_values($alerts);
  }

  /**
   * Adds a finding.
   *
   * @param \Drupal\vale\Alert $alert
   *   The finding.
   */
  public function addAlert(Alert $alert): void {
    $this->alerts[] = $alert;
  }

}
