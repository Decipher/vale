<?php

declare(strict_types=1);

namespace Drupal\vale;

use Drupal\Core\Field\FieldDefinitionInterface;

/**
 * What a request to check a text of a field holds, once it is read.
 *
 * CheckRequestReader makes it. The field is one Vale checks, and the account
 * may write to it.
 */
final readonly class CheckRequest {

  /**
   * Constructs a CheckRequest.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field
   *   The field the text is a value of.
   * @param string $text
   *   The text.
   * @param string|null $format
   *   The text format, or NULL for a field without one.
   * @param string|null $langcode
   *   The langcode of the text, or NULL for English.
   */
  public function __construct(
    public FieldDefinitionInterface $field,
    public string $text,
    public ?string $format,
    public ?string $langcode,
  ) {}

}
