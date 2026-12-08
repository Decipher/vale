<?php

declare(strict_types=1);

namespace Drupal\vale\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Links the Canvas content list to the content report.
 *
 * Only Canvas invokes this hook, so it does nothing without Canvas.
 */
class ValeCanvasHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_canvas_content_operation().
   *
   * Canvas shows the operation only to a user who may open the report. It is
   * shown for every page, as Canvas keeps the list's cacheability from the
   * link's access alone. Hiding it for a page with no findings would go stale.
   *
   * @return array<string, array<string, mixed>>
   *   The operation, keyed by its name.
   */
  #[Hook('canvas_content_operation')]
  public function canvasContentOperation(EntityInterface $entity): array {
    return [
      'vale_findings' => [
        'title' => $this->t('Vale findings'),
        'url' => Url::fromRoute('view.vale_findings.page_1', [
          'arg_0' => $entity->getEntityTypeId(),
          'arg_1' => $entity->id(),
        ]),
        'weight' => 50,
      ],
    ];
  }

}
