<?php

declare(strict_types=1);

namespace Drupal\vale;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\vale\Canvas\ComponentTreeProse;
use Drupal\vale\Event\ValueLintedEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Lints the values of a field, with that field's settings applied.
 *
 * Validation, the check endpoint, Drush and the workspace check all lint
 * through here, so a finding is the same wherever it is seen.
 */
class FieldLinter {

  /**
   * Field types in FieldSettings::FIELD_TYPES that hold plain text.
   *
   * Plain text is linted as "txt". An added field type with no format
   * property is plain text too.
   */
  public const array PLAIN_TYPES = ['string', 'string_long'];

  /**
   * How many failed runs are remembered for a request.
   */
  protected const int REMEMBERED = 50;

  /**
   * Results of Vale runs that failed in this request, keyed by their input.
   *
   * A successful result is cached by the runner, but a failed one is not. A
   * publish-only save checks some values twice, so this stops a failing Vale
   * running again for the same text in the same request.
   *
   * @var array<string, \Drupal\vale\LintResult>
   */
  protected array $failed = [];

  /**
   * The values asked for while prefetch() collects them, or NULL.
   *
   * @var array<string, array{text: string, extension: string, name: string, langcode: string|null}>|null
   */
  protected ?array $wanted = NULL;

  /**
   * Results that prefetch() linted ahead, keyed by their input.
   *
   * Each is used once. After that the runner's cache has it, or $failed
   * does.
   *
   * @var array<string, \Drupal\vale\LintResult>
   */
  protected array $prefetched = [];

  /**
   * Constructs a FieldLinter.
   *
   * @param \Drupal\vale\ValeRunnerInterface $runner
   *   The Vale runner.
   * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   * @param \Drupal\vale\Canvas\ComponentTreeProse|null $componentTreeProse
   *   The reader of Canvas component trees, when Canvas is installed.
   */
  public function __construct(
    protected ValeRunnerInterface $runner,
    protected EventDispatcherInterface $eventDispatcher,
    protected ?ComponentTreeProse $componentTreeProse = NULL,
  ) {}

  /**
   * Says whether a field is linted.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field
   *   The field.
   *
   * @return bool
   *   TRUE when the field has opted in.
   */
  public function isEnabled(FieldDefinitionInterface $field): bool {
    return FieldSettings::forField($field)->enabled;
  }

  /**
   * Lints ahead the values that some work will lint, in few Vale runs.
   *
   * The work is run once to find out which values it lints. Each lint call
   * then gives a result that is not checked, and nothing is linted. So the
   * work must have no effect but its lint calls, or be safe to run twice.
   * The values are then linted together, and the next lint call for each
   * value gets its result without running Vale again.
   *
   * @param callable(): mixed $collect
   *   The work, which calls lintText(), lint() or lintValues().
   */
  public function prefetch(callable $collect): void {
    $this->wanted = [];
    try {
      $collect();
      $wanted = $this->wanted;
    }
    finally {
      $this->wanted = NULL;
    }
    $this->prefetched = $this->runner->lintMany($wanted);
  }

  /**
   * Lints a piece of text as a value of a field.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field
   *   The field.
   * @param string $text
   *   The text.
   * @param string|null $format
   *   The text format, or NULL for a field without one.
   * @param bool $store
   *   Whether to cache the result.
   * @param string|null $langcode
   *   The langcode of the text, or NULL for English.
   *
   * @return \Drupal\vale\LintResult
   *   The result, with only the alerts the field's settings report.
   */
  public function lintText(FieldDefinitionInterface $field, string $text, ?string $format, bool $store = TRUE, ?string $langcode = NULL): LintResult {
    return $this->lintWith(FieldSettings::forField($field), $field, $text, $format, $store, langcode: $langcode);
  }

  /**
   * Lints text with a field's settings already read.
   *
   * @param \Drupal\vale\FieldSettings $settings
   *   The field's settings.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field
   *   The field.
   * @param string $text
   *   The text.
   * @param string|null $format
   *   The text format, or NULL for plain text.
   * @param bool $store
   *   Whether to cache the result.
   * @param bool $plain
   *   Whether the text is plain text, whatever the field type.
   * @param string|null $langcode
   *   The langcode of the text, or NULL for English.
   *
   * @return \Drupal\vale\LintResult
   *   The result.
   */
  protected function lintWith(FieldSettings $settings, FieldDefinitionInterface $field, string $text, ?string $format, bool $store = TRUE, bool $plain = FALSE, ?string $langcode = NULL): LintResult {
    $type = FieldSettings::fieldType($field->getType());
    $plain = $plain || ($type !== NULL && $type['format'] === NULL);
    $extension = $plain ? 'txt' : $this->runner->extensionForFormat($format);
    $name = $settings->name($field);
    $key = hash('sha256', $name . "\0" . $extension . "\0" . $langcode . "\0" . $text);
    if ($this->wanted !== NULL) {
      // prefetch() is collecting values. A result that is not kept, or a run
      // that failed in this request, is left to the lint call that follows.
      if ($store && !isset($this->failed[$key])) {
        $this->wanted[$key] = ['text' => $text, 'extension' => $extension, 'name' => $name, 'langcode' => $langcode];
      }
      return LintResult::unavailable('');
    }
    $result = $this->prefetched[$key] ?? $this->failed[$key] ?? $this->runner->lint($text, $extension, $name, $store, $langcode);
    unset($this->prefetched[$key]);
    if ($result->status === LintResult::FAILED) {
      $this->failed[$key] = $result;
      if (count($this->failed) > self::REMEMBERED) {
        array_shift($this->failed);
      }
    }
    $result = $this->dispatch($result, $text, $extension, $name, $langcode, $field);
    return $result->withAlerts($settings->filter($result->alerts));
  }

  /**
   * Lints text that belongs to no field, with no field's settings.
   *
   * The result is not cached, as the text is a draft.
   *
   * @param string $text
   *   The text.
   * @param string $extension
   *   The extension to lint it as, such as "html", "md" or "txt".
   * @param string|null $langcode
   *   The langcode of the text, or NULL for English.
   *
   * @return \Drupal\vale\LintResult
   *   The result, with every alert at every level.
   */
  public function lintWithoutField(string $text, string $extension = 'html', ?string $langcode = NULL): LintResult {
    return $this->dispatch($this->runner->lint($text, $extension, 'text', FALSE, $langcode), $text, $extension, 'text', $langcode);
  }

  /**
   * Lets other modules change the findings of text Vale checked.
   *
   * It runs after the runner's cache, so a change is never cached.
   *
   * @param \Drupal\vale\LintResult $result
   *   Vale's result.
   * @param string $text
   *   The text.
   * @param string $extension
   *   The extension it was linted as.
   * @param string $name
   *   The name it was linted under.
   * @param string|null $langcode
   *   The langcode of the text, or NULL for English.
   * @param \Drupal\Core\Field\FieldDefinitionInterface|null $field
   *   The field, or NULL for text with no field.
   *
   * @return \Drupal\vale\LintResult
   *   The result with the changed findings.
   */
  protected function dispatch(LintResult $result, string $text, string $extension, string $name, ?string $langcode, ?FieldDefinitionInterface $field = NULL): LintResult {
    if (!$result->isChecked()) {
      return $result;
    }
    $event = new ValueLintedEvent($text, $extension, $name, $langcode, $field, $result->alerts);
    $this->eventDispatcher->dispatch($event);
    return $result->withAlerts($event->getAlerts());
  }

  /**
   * Lints every value of a field.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   *   The field's values.
   *
   * @return array<int, \Drupal\vale\LintResult>
   *   The results, keyed by delta. Empty when the field has not opted in, or
   *   holds more than one text per delta, as a component tree does.
   */
  public function lint(FieldItemListInterface $items): array {
    $field = $items->getFieldDefinition();
    $settings = FieldSettings::forField($field);
    $type = FieldSettings::fieldType($field->getType());
    if (!$settings->enabled || $type === NULL) {
      return [];
    }
    // The main property, which is "value" for the field types Vale knows.
    $property = $type['properties'][0];
    $results = [];
    foreach ($items as $delta => $item) {
      $value = $item->get($property)->getValue();
      if (!is_string($value) || trim($value) === '') {
        continue;
      }
      $format = $type['format'] === NULL ? NULL : ($item->getProperties()[$type['format']] ?? NULL);
      $format = $format?->getValue();
      // Each value is read in the language of its translation.
      $results[$delta] = $this->lintWith($settings, $field, $value, is_string($format) ? $format : NULL, langcode: $items->getLangcode());
    }
    return $results;
  }

  /**
   * Lints every value of a field, with where each value is.
   *
   * Unlike lint(), this covers a Canvas component tree, where one delta can
   * hold several texts.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   *   The field's values.
   *
   * @return list<\Drupal\vale\ValueResult>
   *   The results. Empty when the field has not opted in.
   */
  public function lintValues(FieldItemListInterface $items): array {
    $field = $items->getFieldDefinition();
    if ($field->getType() !== FieldSettings::COMPONENT_TREE) {
      $results = [];
      $property = FieldSettings::fieldType($field->getType())['properties'][0] ?? 'value';
      foreach ($this->lint($items) as $delta => $result) {
        $results[] = new ValueResult($delta, $result, prop: $property === 'value' ? '' : $property);
      }
      return $results;
    }
    $settings = FieldSettings::forField($field);
    if (!$settings->enabled || !$this->componentTreeProse) {
      return [];
    }
    $results = [];
    foreach ($this->componentTreeProse->values($items, $settings->skippedProps) as $value) {
      // Text that may not be prose is not run through Vale. It is unchecked.
      $result = $value['known']
        ? $this->lintWith($settings, $field, $value['text'], $value['format'], plain: $value['format'] === NULL, langcode: $items->getLangcode())
        : LintResult::unavailable((string) new TranslatableMarkup('This component uses an older version, which does not say whether this prop holds text.'));
      $results[] = new ValueResult($value['delta'], $result, $value['uuid'], $value['prop'], $value['component']);
    }
    return $results;
  }

}
