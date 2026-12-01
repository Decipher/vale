<?php

declare(strict_types=1);

namespace Drupal\vale\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\vale\CheckLimiter;
use Drupal\vale\FieldCheckAccess;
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
   * The keys a request may hold.
   */
  private const array KEYS = ['entity_type', 'bundle', 'id', 'field', 'format', 'langcode', 'text'];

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
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   * @param \Drupal\vale\CheckLimiter $checkLimiter
   *   The limits on checks.
   * @param \Drupal\vale\FieldCheckAccess $fieldCheckAccess
   *   The field lookup and its access check.
   */
  public function __construct(
    private FieldLinter $fieldLinter,
    private ValeEnvironment $valeEnvironment,
    private ConfigFactoryInterface $configFactory,
    private AccountInterface $account,
    private LanguageManagerInterface $languageManager,
    private CheckLimiter $checkLimiter,
    private FieldCheckAccess $fieldCheckAccess,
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
      $container->get('language_manager'),
      $container->get('vale.check_limiter'),
      $container->get('vale.field_check_access'),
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

    $body = json_decode($request->getContent(), TRUE);
    if (!is_array($body)) {
      return $this->error('The request body must be a JSON object.', 400);
    }
    if ($unknown = array_diff(array_keys($body), self::KEYS)) {
      return $this->error(sprintf('Unknown keys: %s. Only %s are accepted.', implode(', ', $unknown), implode(', ', self::KEYS)), 400);
    }
    foreach (['entity_type', 'bundle', 'field', 'text'] as $key) {
      if (!is_string($body[$key] ?? NULL)) {
        return $this->error(sprintf('"%s" must be a string.', $key), 400);
      }
    }
    $id = $body['id'] ?? NULL;
    if ($id !== NULL && !is_string($id) && !is_int($id)) {
      return $this->error('"id" must be a string, an integer or null.', 400);
    }
    $format = $body['format'] ?? NULL;
    if ($format !== NULL && !is_string($format)) {
      return $this->error('"format" must be a string or null.', 400);
    }
    $langcode = $body['langcode'] ?? NULL;
    if ($langcode !== NULL && !is_string($langcode)) {
      return $this->error('"langcode" must be a string or null.', 400);
    }
    if ($langcode !== NULL && $this->languageManager->getLanguage($langcode) === NULL) {
      return $this->error('"langcode" is not a language of the site.', 400);
    }
    if ($this->checkLimiter->isTooLong($body['text'])) {
      return $this->error(sprintf('"text" is longer than %d characters.', CheckLimiter::MAX_LENGTH), 400);
    }

    if (!$this->fieldCheckAccess->bundleExists($body['entity_type'], $body['bundle'])) {
      return $this->error('Unknown entity type or bundle.', 400);
    }
    // The editor must be able to make this content, or edit the entity named
    // by "id", and edit this field. So the endpoint gives no one a linter for
    // content they cannot write.
    if (!$this->fieldCheckAccess->access($body['entity_type'], $body['bundle'], $body['field'], $id, $this->account)->isAllowed()) {
      return $this->error(FieldCheckAccess::DENIED, 403);
    }
    $field = $this->fieldCheckAccess->field($body['entity_type'], $body['bundle'], $body['field']);
    if (!$field) {
      return $this->error('This field is not checked by Vale.', 400);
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
      $result = $this->fieldLinter->lintText($field, $body['text'], $format, FALSE, $langcode);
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
        'sentence' => SentenceContext::around($body['text'], $alert),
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

  /**
   * Makes an error response.
   *
   * @param string $message
   *   The message.
   * @param int $status
   *   The status code.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response.
   */
  private function error(string $message, int $status): JsonResponse {
    return new JsonResponse(['message' => $message], $status);
  }

}
