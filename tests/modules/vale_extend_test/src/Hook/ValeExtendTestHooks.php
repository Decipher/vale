<?php

declare(strict_types=1);

namespace Drupal\vale_extend_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hooks for testing how modules extend Vale.
 */
class ValeExtendTestHooks {

  /**
   * Implements hook_field_info_alter().
   *
   * Tells Vale that the note field type holds plain text in its "note"
   * property.
   *
   * @param array<string, array<string, mixed>> $info
   *   The field type definitions, keyed by field type.
   */
  #[Hook('field_info_alter')]
  public function fieldInfoAlter(array &$info): void {
    if (isset($info['vale_extend_test_note'])) {
      $info['vale_extend_test_note']['vale'] = [
        'properties' => ['note'],
        'format' => NULL,
      ];
    }
  }

}
