<?php

declare(strict_types=1);

namespace Drupal\vale_ai_test\Plugin\AiProvider;

use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai_test\Plugin\AiProvider\EchoProvider;
use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\vale\CheckLimiter;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Answers each chat request with the next text a test queued.
 *
 * The texts are in the "vale_ai_test.answers" state, and each prompt is
 * added to "vale_ai_test.prompts". The text "FAIL" makes the request fail.
 * A text that starts with "BUSY:" takes every slot for running Vale, as
 * other requests would while the model answers, and is answered without
 * those five characters. The slots stay taken until a test lets go of them
 * with ScriptedProvider::$slots->releaseAll().
 */
#[AiProvider(
  id: 'vale_scripted',
  label: new TranslatableMarkup('Vale scripted'),
)]
class ScriptedProvider extends EchoProvider {

  /**
   * The state, which holds the answers and the prompts.
   */
  protected StateInterface $state;

  /**
   * The database, where the slots are locked.
   */
  protected Connection $database;

  /**
   * The lock backend that holds the slots a "BUSY:" answer took.
   */
  public static ?DatabaseLockBackend $slots = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->state = $container->get('state');
    $instance->database = $container->get('database');
    return $instance;
  }

  /**
   * Answers a chat request with the next queued text.
   *
   * @param array<int, mixed>|string|\Drupal\ai\OperationType\Chat\ChatInput $input
   *   The request.
   * @param string $model_id
   *   The model, which is not used.
   * @param string[] $tags
   *   The tags, which are not used.
   *
   * @return \Drupal\ai\OperationType\Chat\ChatOutput
   *   The answer.
   */
  public function chat(array|string|ChatInput $input, string $model_id, array $tags = []): ChatOutput {
    $prompts = $this->state->get('vale_ai_test.prompts', []);
    $prompts[] = $input instanceof ChatInput ? $input->getMessages()[0]->getText() : '';
    $this->state->set('vale_ai_test.prompts', $prompts);
    $answers = $this->state->get('vale_ai_test.answers', []);
    $answer = (string) array_shift($answers);
    $this->state->set('vale_ai_test.answers', $answers);
    if ($answer === 'FAIL') {
      throw new \RuntimeException('No credit.');
    }
    if (str_starts_with($answer, 'BUSY:')) {
      $answer = substr($answer, 5);
      self::$slots ??= new DatabaseLockBackend($this->database);
      for ($i = 0; $i < CheckLimiter::SLOTS; $i++) {
        if (!self::$slots->acquire('vale.check.' . $i)) {
          throw new \LogicException('Another request holds a Vale slot.');
        }
      }
    }
    return new ChatOutput(new ChatMessage('assistant', $answer), [], []);
  }

}
