<?php

declare(strict_types=1);

namespace Drupal\vale_extend_test\Plugin\Field\FieldWidget;

use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A widget that edits the "note" property of a note.
 */
#[FieldWidget(
  id: 'vale_extend_test_note',
  label: new TranslatableMarkup('Note'),
  field_types: ['vale_extend_test_note'],
)]
class NoteWidget extends WidgetBase {

  /**
   * Builds a text field for the "note" property.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\vale_extend_test\Plugin\Field\FieldType\NoteItem> $items
   *   The notes.
   * @param int $delta
   *   The delta of the note to build.
   * @param array<string, mixed> $element
   *   The element so far.
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the form.
   *
   * @return array<string, mixed>
   *   The element.
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state): array {
    $element['note'] = [
      '#type' => 'textfield',
      '#title' => $element['#title'] ?? NULL,
      '#default_value' => $items[$delta]->note ?? NULL,
    ];
    return $element;
  }

}
