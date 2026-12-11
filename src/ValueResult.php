<?php

declare(strict_types=1);

namespace Drupal\vale;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The result of linting one value of a field, with where the value is.
 *
 * Most fields hold one text per delta. A text field with a summary holds two
 * texts per delta, so the summary's result names the summary as its prop. A
 * Canvas component tree holds one component instance per delta, and each
 * instance can hold several props with text in them, so those values also
 * name the instance and the prop.
 */
final readonly class ValueResult {

  /**
   * The prop of the summary of a text field with a summary.
   *
   * It is the name of the field item's property that holds the summary.
   */
  public const string SUMMARY = 'summary';

  /**
   * Constructs a ValueResult.
   *
   * @param int $delta
   *   The field delta.
   * @param \Drupal\vale\LintResult $result
   *   The lint result.
   * @param string $component
   *   The UUID of the component instance, or an empty string.
   * @param string $prop
   *   The prop name, self::SUMMARY for a summary, or an empty string.
   * @param string $componentLabel
   *   The component instance's label, or an empty string.
   */
  public function __construct(
    public int $delta,
    public LintResult $result,
    public string $component = '',
    public string $prop = '',
    public string $componentLabel = '',
  ) {}

  /**
   * Gives the property path of the value, relative to its field.
   *
   * Canvas's review panel links an error to a component when the path holds
   * the instance's UUID, as Canvas's own errors do.
   *
   * @return string
   *   A path such as "0.value", "0.summary" or "3.inputs.<uuid>.heading".
   */
  public function path(): string {
    if ($this->component === '') {
      return $this->delta . '.' . ($this->isSummary() ? self::SUMMARY : 'value');
    }
    return implode('.', [$this->delta, 'inputs', $this->component, $this->prop]);
  }

  /**
   * Names where in the field the value is, for a message.
   *
   * @return string
   *   Such as "Hero > heading" or "Summary", or an empty string for an
   *   ordinary value.
   */
  public function place(): string {
    if ($this->isSummary()) {
      return (string) new TranslatableMarkup('Summary');
    }
    return $this->component === '' ? '' : $this->componentLabel . ' > ' . $this->prop;
  }

  /**
   * Says whether the value is the summary of a text field with a summary.
   *
   * @return bool
   *   TRUE for a summary.
   */
  public function isSummary(): bool {
    return $this->component === '' && $this->prop === self::SUMMARY;
  }

}
