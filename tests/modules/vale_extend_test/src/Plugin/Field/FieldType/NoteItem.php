<?php

declare(strict_types=1);

namespace Drupal\vale_extend_test\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;

/**
 * A field type that keeps its text in a property that is not "value".
 */
#[FieldType(
  id: 'vale_extend_test_note',
  label: new TranslatableMarkup('Note'),
  description: new TranslatableMarkup('A note, for testing Vale.'),
  default_widget: 'vale_extend_test_note',
  default_formatter: 'string',
)]
class NoteItem extends FieldItemBase {

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    $properties['note'] = DataDefinition::create('string')->setLabel(new TranslatableMarkup('Note'));
    return $properties;
  }

  /**
   * {@inheritdoc}
   */
  public static function mainPropertyName(): string {
    return 'note';
  }

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    return ['columns' => ['note' => ['type' => 'text', 'size' => 'big']]];
  }

  /**
   * {@inheritdoc}
   */
  public function isEmpty(): bool {
    $note = $this->get('note')->getValue();
    return !is_string($note) || $note === '';
  }

}
