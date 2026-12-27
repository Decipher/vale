<?php

declare(strict_types=1);

namespace Drupal\vale\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\vale\CheckLimiter;
use Drupal\vale\CheckRequestReader;
use Drupal\vale\FieldLinter;
use Drupal\vale\SentenceContext;
use Drupal\vale\ValeEnvironment;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Gives the findings in a piece of text, as validation would see them.
 *
 * Live checks while editing and the preview mode are built on this. The
 * request names a field and carries text. It never carries Vale
 * configuration: the field's settings and the codebase's .vale.ini decide
 * what is checked.
 */
final readonly class CheckController implements ContainerInjectionInterface {

  /**
   * Constructs a CheckController.
   *
   * @param \Drupal\vale\FieldLinter $fieldLinter
   *   The field linter.
   * @param \Drupal\vale\ValeEnvironment $valeEnvironment
   *   The Vale environment.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The current user.
   * @param \Drupal\vale\CheckLimiter $checkLimiter
   *   The limits on checks.
   * @param \Drupal\vale\CheckRequestReader $checkRequestReader
   *   The reader of a check's request.
   */
  public function __construct(
    private FieldLinter $fieldLinter,
    private ValeEnvironment $valeEnvironment,
    private ConfigFactoryInterface $configFactory,
    private AccountInterface $account,
    private CheckLimiter $checkLimiter,
    private CheckRequestReader $checkRequestReader,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get('vale.field_linter'),
      $container->get('vale.environment'),
      $container->get('config.factory'),
      $container->get('current_user'),
      $container->get('vale.check_limiter'),
      $container->get('vale.check_request_reader'),
    );
  }

  /**
   * Checks the text in a request.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request, whose JSON body names the entity type, bundle and field,
   *   and holds the text and its format. It may give the langcode of the
   *   text's translation, which is read in that language, as a save reads
   *   it. With no langcode, the text is read as English.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The findings, or an error.
   */
  public function check(Request $request): JsonResponse {
    if (!$this->checkLimiter->register($this->account)) {
      return new JsonResponse(['message' => 'Too many checks. Try again shortly.'], 429, ['Retry-After' => (string) $this->checkLimiter->window()]);
    }

    $check = $this->checkRequestReader->read($request, $this->account);
    if ($check instanceof JsonResponse) {
      return $check;
    }

    // Text in an editor changes with every check, so the result is not kept.
    // Each check runs Vale, so only a few run at once. A slot covers the
    // version and styles probes as well as the lint, because a probe that
    // failed is not cached and runs again.
    $slot = $this->checkLimiter->acquire();
    if ($slot === NULL) {
      return new JsonResponse(['message' => 'Vale is busy. Try again shortly.'], 503, ['Retry-After' => '1']);
    }
    try {
      $result = $this->fieldLinter->lintText($check->field, $check->text, $check->format, FALSE, $check->langcode);
    }
    finally {
      $this->checkLimiter->release($slot);
    }
    $rules = $result->alerts ? $this->valeEnvironment->rules() : [];
    $alerts = [];
    foreach ($result->alerts as $alert) {
      $alerts[] = [
        'description' => $alert->description !== '' ? $alert->description : ($rules[$alert->rule]['description'] ?? ''),
        'link' => $alert->link !== '' ? $alert->link : ($rules[$alert->rule]['link'] ?? ''),
        'sentence' => SentenceContext::around($check->text, $alert),
      ] + $alert->toArray();
    }

    // An error-level alert stops a save, or in publish-only mode only the
    // save that publishes.
    $response = [
      'checked' => $result->isChecked(),
      'publish_only' => (bool) $this->configFactory->get('vale.settings')->get('publish_only'),
      'alerts' => $alerts,
    ];
    // The reason can name server paths. The status report shows it to
    // administrators, and the runner logs failures.
    if (!$result->isChecked()) {
      $response['reason'] = 'Vale could not check the text.';
    }
    return new JsonResponse($response);
  }

}
