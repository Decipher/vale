<?php

declare(strict_types=1);

namespace Drupal\vale\Hook;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Keeps the tabs of the settings page to the pages that exist.
 */
class ValeMenuHooks {

  public function __construct(protected ModuleHandlerInterface $moduleHandler) {}

  /**
   * Implements hook_local_tasks_alter().
   *
   * The Canvas page has a route only when Canvas is installed. A tab to a
   * missing route stops every tab of the page from being shown.
   *
   * @param array<string, array<string, mixed>> $local_tasks
   *   The tab definitions, keyed by plugin ID.
   */
  #[Hook('local_tasks_alter')]
  public function localTasksAlter(array &$local_tasks): void {
    if (!$this->moduleHandler->moduleExists('canvas')) {
      unset($local_tasks['vale.canvas_settings']);
    }
  }

}
