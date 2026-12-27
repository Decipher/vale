<?php

declare(strict_types=1);

namespace Drupal\vale;

use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reads a request that holds a text of a field, and refuses a bad one.
 *
 * The check endpoint and the rewrite endpoint in vale_ai share this. So both
 * take the same body, and both give text only for content the account may
 * write.
 */
class CheckRequestReader {

  /**
   * The keys a request may hold.
   */
  public const array KEYS = ['entity_type', 'bundle', 'id', 'field', 'format', 'langcode', 'text'];

  /**
   * Constructs a CheckRequestReader.
   *
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   * @param \Drupal\vale\FieldCheckAccess $fieldCheckAccess
   *   The field lookup and its access check.
   */
  public function __construct(
    protected LanguageManagerInterface $languageManager,
    protected FieldCheckAccess $fieldCheckAccess,
  ) {}

  /**
   * Reads a request.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request, whose JSON body holds the entity type, bundle and field,
   *   the text and its format. It may give the id of the entity, and the
   *   langcode of the text's translation.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account that sent it.
   * @param int $max_length
   *   The longest text that is taken, in characters.
   *
   * @return \Drupal\vale\CheckRequest|\Symfony\Component\HttpFoundation\JsonResponse
   *   What the request holds, or the error to answer it with.
   */
  public function read(Request $request, AccountInterface $account, int $max_length = CheckLimiter::MAX_LENGTH): CheckRequest|JsonResponse {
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
    if (mb_strlen($body['text']) > $max_length) {
      return $this->error(sprintf('"text" is longer than %d characters.', $max_length), 400);
    }

    if (!$this->fieldCheckAccess->bundleExists($body['entity_type'], $body['bundle'])) {
      return $this->error('Unknown entity type or bundle.', 400);
    }
    // The editor must be able to make this content, or edit the entity named
    // by "id", and edit this field. So the endpoint gives no one a linter for
    // content they cannot write.
    if (!$this->fieldCheckAccess->access($body['entity_type'], $body['bundle'], $body['field'], $id, $account)->isAllowed()) {
      return $this->error(FieldCheckAccess::DENIED, 403);
    }
    $field = $this->fieldCheckAccess->field($body['entity_type'], $body['bundle'], $body['field']);
    if (!$field) {
      return $this->error('This field is not checked by Vale.', 400);
    }
    return new CheckRequest($field, $body['text'], $format, $langcode);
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
  protected function error(string $message, int $status): JsonResponse {
    return new JsonResponse(['message' => $message], $status);
  }

}
