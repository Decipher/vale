<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Composer\InstalledVersions;
use Drupal\ai\Entity\AiGuardrail;
use Drupal\ai\Entity\AiGuardrailSet;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Guardrail\AiGuardrailInterface;
use Drupal\ai\Guardrail\NonStreamableGuardrailInterface;
use Drupal\ai\Guardrail\Result\GuardrailResultInterface;
use Drupal\ai\Guardrail\Result\PassResult;
use Drupal\ai\Guardrail\Result\RewriteOutputResult;
use Drupal\ai\Guardrail\Result\StopResult;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\OperationType\Chat\StreamedChatMessageIteratorInterface;
use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionInput;
use Drupal\ai\OperationType\Chat\Tools\ToolsInput;
use Drupal\ai\OperationType\Embeddings\EmbeddingsOutput;
use Drupal\Core\Form\FormState;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\vale_ai\Plugin\AiGuardrail\ValeGuardrail;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;

/**
 * Tests the Vale guardrail for the AI module.
 *
 * No model provider is set up. Each test hands the guardrail a response, as
 * the AI module does after a model answers.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class ValeGuardrailTest extends KernelTestBase implements LoggerInterface {

  use RfcLoggerTrait;
  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'key', 'system', 'user', 'vale', 'vale_ai'];

  /**
   * The messages logged to the vale channel.
   *
   * @var list<string>
   */
  private array $logged = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // No AI release installs on every core that vale supports, so a build
    // adds the AI module only where it can.
    if (!InstalledVersions::isInstalled('drupal/ai')) {
      $this->markTestSkipped('The AI module is not installed.');
    }
    parent::setUp();
    $this->installConfig(['vale']);
    $this->setUpVale(getenv('VALE_BINARY') ?: NULL);
    $this->container->get('logger.factory')->addLogger($this);
  }

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    if (($context['channel'] ?? '') === 'vale') {
      $this->logged[] = strtr((string) $message, array_map(strval(...), array_filter($context, is_scalar(...))));
    }
  }

  /**
   * Gives the guardrail with its settings.
   *
   * @param array<string, string> $settings
   *   The settings.
   */
  private function guardrail(array $settings = []): AiGuardrailInterface {
    return $this->container->get('plugin.manager.ai_guardrail')->createInstance('vale', $settings);
  }

  /**
   * Checks a response the way the AI module does, and stops it on alerts.
   *
   * @param string $text
   *   The response.
   * @param array<string, string> $settings
   *   The guardrail's settings. It stops a response unless they say more.
   */
  private function check(string $text, array $settings = []): GuardrailResultInterface {
    return $this->guardrail($settings + ['action' => 'stop'])->processOutput(new ChatOutput(new ChatMessage('assistant', $text), NULL, []));
  }

  /**
   * Checks a response with a model that gives the rewrites it is told to.
   *
   * @param string $text
   *   The response.
   * @param list<string|\Exception> $rewrites
   *   What the model answers to each request for a rewrite, in turn.
   * @param array<string, string> $settings
   *   The guardrail's settings.
   */
  private function checkWithModel(string $text, array $rewrites, array $settings = []): GuardrailResultInterface {
    // The AI module's test providers are not in every build.
    if (!$this->container->get('extension.list.module')->exists('ai_test')) {
      $this->markTestSkipped("The AI module's test provider is not in this build.");
    }
    if (!$this->container->get('module_handler')->moduleExists('vale_ai_test')) {
      $this->enableModules(['ai_test', 'vale_ai_test']);
      // Enabling a module makes a new container, without this logger.
      $this->container->get('logger.factory')->addLogger($this);
      $this->installConfig(['ai']);
      $this->config('ai.settings')->set('default_providers.chat', ['provider_id' => 'vale_scripted', 'model_id' => 'rewriter'])->save();
    }
    $state = $this->container->get('state');
    $state->set('vale_ai_test.answers', $rewrites);
    $state->set('vale_ai_test.prompts', []);
    return $this->guardrail($settings)->processOutput(new ChatOutput(new ChatMessage('assistant', $text), NULL, []));
  }

  /**
   * Gives the requests for a rewrite that the model was sent.
   *
   * @return list<string>
   *   The prompts, since the last checkWithModel().
   */
  private function prompts(): array {
    return array_values($this->container->get('state')->get('vale_ai_test.prompts', []));
  }

  /**
   * A model's rewrite takes the place of a response with alerts.
   */
  public function testRewrite(): void {
    $result = $this->checkWithModel('This is very good.', ['This is good.']);
    $this->assertInstanceOf(RewriteOutputResult::class, $result);
    $this->assertFalse($result->stop());
    $this->assertSame('This is good.', $result->getMessage());
    $this->assertSame([], $result->getContext()['alerts']);
    // A caller can read what the model first said.
    $this->assertSame('This is very good.', $result->getContext()['original']);
    // The log says a rewrite was made, so a clean one leaves a trace.
    $this->assertSame(['The Vale guardrail rewrote an AI response, and no alerts are left. Alerts fixed: 1.'], $this->logged);
    // The model is told the text, the alert and the markup to keep.
    $this->assertCount(1, $this->prompts());
    $this->assertStringContainsString("- \"very\": Avoid 'very'.", $this->prompts()[0]);
    $this->assertStringContainsString("The text:\nThis is very good.", $this->prompts()[0]);
    $this->assertStringContainsString('its Markdown markup', $this->prompts()[0]);

    // A rewrite with alerts is sent back once more, with its own alerts.
    $result = $this->checkWithModel('This is very good.', ['I delve into it.', 'This is good.'], ['markup' => 'txt']);
    $this->assertSame('This is good.', $result->getMessage());
    $this->assertCount(2, $this->prompts());
    $this->assertStringContainsString("The text:\nI delve into it.", $this->prompts()[1]);
    $this->assertStringContainsString("- \"delve\": 'delve' is an AI tell.", $this->prompts()[1]);
    $this->assertStringContainsString('its plain text markup', $this->prompts()[1]);

    // A response with no alerts is not sent to the model.
    $result = $this->checkWithModel('This is good.', ['Never used.']);
    $this->assertInstanceOf(PassResult::class, $result);
    $this->assertSame([], $this->prompts());
  }

  /**
   * Alerts that are left after two rewrites are handled as the setting says.
   */
  public function testRewriteLeftovers(): void {
    $text = 'It is very, very good.';
    // The rewrite with the fewest alerts is used, and the log says so.
    $result = $this->checkWithModel($text, ['It is very good.', 'It is very, very, very good.']);
    $this->assertInstanceOf(RewriteOutputResult::class, $result);
    $this->assertSame('It is very good.', $result->getMessage());
    $this->assertSame(['Demo.Very'], array_column($result->getContext()['alerts'], 'rule'));
    $this->assertCount(2, $this->prompts());
    $this->assertContains('The Vale guardrail rewrote an AI response, and some alerts are left. Alerts: 1.', $this->logged);

    // No rewrite is better, so the response passes as it was.
    $this->logged = [];
    $result = $this->checkWithModel($text, [$text, $text]);
    $this->assertInstanceOf(PassResult::class, $result);
    $this->assertContains('The Vale guardrail let an AI response through as it was, because no rewrite had fewer alerts. Alerts: 2.', $this->logged);

    // The other setting stops a response that still has alerts.
    $result = $this->checkWithModel($text, ['It is very good.', 'It is very good.'], ['action' => 'rewrite_stop']);
    $this->assertTrue($result->stop());
    $this->assertStringContainsString("Vale found 1 alert:\n\nErrors\n- Avoid 'very'.", $result->getMessage());
    // And lets a rewrite that Vale passes through.
    $result = $this->checkWithModel($text, ['It is good.'], ['action' => 'rewrite_stop']);
    $this->assertInstanceOf(RewriteOutputResult::class, $result);

    // A setting it does not know rewrites.
    $result = $this->checkWithModel($text, ['It is good.'], ['action' => 'nonsense']);
    $this->assertSame('It is good.', $result->getMessage());
  }

  /**
   * A response passes as it was when no model can rewrite it.
   */
  public function testRewriteFailures(): void {
    $text = 'This is very good.';
    // The site has no default chat model.
    $this->logged = [];
    $result = $this->guardrail()->processOutput(new ChatOutput(new ChatMessage('assistant', $text), NULL, []));
    $this->assertInstanceOf(PassResult::class, $result);
    $this->assertContains('The Vale guardrail could not rewrite an AI response, because the site has no default chat model.', $this->logged);

    // The model fails.
    $result = $this->checkWithModel($text, ['FAIL']);
    $this->assertInstanceOf(PassResult::class, $result);
    $this->assertContains('The Vale guardrail could not rewrite an AI response, because the model failed: No credit.', $this->logged);

    // The model answers with nothing.
    $result = $this->checkWithModel($text, ['  ']);
    $this->assertInstanceOf(PassResult::class, $result);
    $this->assertCount(1, $this->prompts());
    $this->assertContains('The Vale guardrail could not rewrite an AI response, because the model gave no text.', $this->logged);

    // A request that fails while its answer is checked is not left noted.
    $listener = static function (): never {
      throw new \RuntimeException('Broken.');
    };
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(PostGenerateResponseEvent::EVENT_NAME, $listener, 50);
    $result = $this->checkWithModel($text, ['It is good.']);
    $dispatcher->removeListener(PostGenerateResponseEvent::EVENT_NAME, $listener);
    $this->assertInstanceOf(PassResult::class, $result);
    $this->assertContains('The Vale guardrail could not rewrite an AI response, because the model failed: Broken.', $this->logged);
    $this->assertNull($this->container->get('vale_ai.guarded_request')->current());

    // Vale cannot check the rewrite, so the response passes as it was.
    $this->setUpVale();
    $this->logged = [];
    $result = $this->checkWithModel($text, ['FAKE_CRASH here.']);
    $this->assertInstanceOf(PassResult::class, $result);
    $this->assertContains('The Vale guardrail could not use a rewrite of an AI response, because Vale could not check it.', $this->logged);
    $this->assertNotContains('The Vale guardrail let an AI response through as it was, because no rewrite had fewer alerts. Alerts: 1.', $this->logged);

    // With the other setting, a response that could not be rewritten stops.
    $result = $this->checkWithModel($text, ['FAIL'], ['action' => 'rewrite_stop']);
    $this->assertTrue($result->stop());
  }

  /**
   * An error stops the response, and its message lists the alerts.
   */
  public function testStop(): void {
    $result = $this->check('This is very good.');
    $this->assertTrue($result->stop());
    // A caller that runs the guardrail itself adds up the scores, and a
    // stop counts as one whole point.
    $this->assertInstanceOf(StopResult::class, $result);
    $this->assertSame(1.0, $result->getScore());
    $this->assertContains('The Vale guardrail stopped an AI response. Alerts: 1.', $this->logged);
    $this->assertSame("This answer was stopped because it breaks the site's writing style. Vale found 1 alert:\n\nErrors\n- Avoid 'very'.\n\nAsk again for an answer that follows these rules.", $result->getMessage());
    $this->assertSame([['Demo.Very', 'error', 'very']], array_map(
      static fn (array $alert): array => [$alert['rule'], $alert['level'], $alert['match']],
      $result->getContext()['alerts'],
    ));
  }

  /**
   * The message lists each alert once, with a count, under its level.
   */
  public function testMessage(): void {
    $result = $this->check('It is very, very good. I really want to delve into it.', ['level' => 'suggestion']);
    $this->assertSame(implode("\n\n", [
      "This answer was stopped because it breaks the site's writing style. Vale found 4 alerts:",
      "Errors\n- Avoid 'very'. (2 times)",
      "Warnings\n- 'delve' is an AI tell.",
      "Suggestions\n- Consider removing 'really'.",
      'Ask again for an answer that follows these rules.',
    ]), $result->getMessage());
    // The alerts themselves are kept whole for a caller that reads them.
    $this->assertSame(['Demo.Very', 'Demo.Very', 'Demo.Really', 'Demo.Delve'], array_column($result->getContext()['alerts'], 'rule'));
  }

  /**
   * The level setting decides which alerts stop the response.
   */
  public function testLevel(): void {
    $text = 'I really want to delve into it.';
    // Warnings and errors stop a response unless the setting says otherwise.
    $warning = $this->check($text);
    $this->assertTrue($warning->stop());
    $this->assertSame(['Demo.Delve'], array_column($warning->getContext()['alerts'], 'rule'));

    $this->assertFalse($this->check($text, ['level' => 'error'])->stop());

    $any = $this->check($text, ['level' => 'suggestion']);
    $this->assertSame(['Demo.Really', 'Demo.Delve'], array_column($any->getContext()['alerts'], 'rule'));

    // A setting it does not know falls back to warnings and errors.
    $this->assertTrue($this->check($text, ['level' => 'nonsense'])->stop());
  }

  /**
   * Clean text, empty text and prompts pass.
   */
  public function testPass(): void {
    // Only the fake binary logs its runs.
    $this->setUpVale();
    $this->assertFalse($this->check('This is good.')->stop());
    $this->assertFalse($this->check("  \n")->stop());
    $prompt = new ChatInput([new ChatMessage('user', 'Write something very good.')]);
    $this->assertFalse($this->guardrail()->processInput($prompt)->stop());
    // A response with no chat message, such as embeddings, has no text.
    $this->assertFalse($this->guardrail()->processOutput(new EmbeddingsOutput([0.1, 0.2], NULL, []))->stop());
    // Only responses are checked, so Vale ran once.
    $this->assertCount(1, $this->valeRuns());
  }

  /**
   * A response Vale cannot check passes, and the log says why.
   */
  public function testUnchecked(): void {
    // Kernel tests use a lock backend that always grants the lock, so use
    // real locks.
    $this->container->set('lock', new DatabaseLockBackend($this->container->get('database')));
    // Only the fake binary crashes on request, and logs its runs.
    $this->setUpVale();

    $result = $this->check('FAKE_CRASH, and very good.');
    $this->assertFalse($result->stop());
    $this->assertStringContainsString('Vale could not check it', $result->getMessage());
    $this->assertContains('The Vale guardrail let an AI response through unchecked, because Vale could not check it.', $this->logged);

    // So does a response longer than the check endpoint takes. Vale does
    // not run for it.
    $runs = count($this->valeRuns());
    $long = $this->check(str_repeat('very ', 20001));
    $this->assertFalse($long->stop());
    $this->assertCount($runs, $this->valeRuns());
    $this->assertContains('The Vale guardrail let an AI response through unchecked, because it is longer than Vale checks.', $this->logged);

    // So does a response when another request holds every slot for running
    // Vale.
    $lock = new DatabaseLockBackend($this->container->get('database'));
    for ($i = 0; $i < 4; $i++) {
      $this->assertTrue($lock->acquire('vale.check.' . $i));
    }
    $runs = count($this->valeRuns());
    $busy = $this->check('This is very good.');
    $this->assertFalse($busy->stop());
    $this->assertCount($runs, $this->valeRuns());
    $this->assertContains('The Vale guardrail let an AI response through unchecked, because Vale was busy.', $this->logged);

    // A free slot is used, and given back.
    $lock->release('vale.check.2');
    $this->assertTrue($this->check('This is very good.')->stop());
    $this->assertTrue($lock->acquire('vale.check.2'));
    $lock->release('vale.check.2');

    // The log names the setting when Vale is not set up.
    $this->setSetting('vale_binary', FALSE);
    $this->assertFalse($this->check('This is very good.')->stop());
    $this->assertContains("The Vale guardrail let an AI response through unchecked, because Vale could not check it: The Vale binary is not set. Set \$settings['vale_binary'] in settings.php.", $this->logged);
  }

  /**
   * The settings form shows the settings, and saves what is submitted.
   */
  public function testForm(): void {
    $guardrail = $this->guardrail(['markup' => 'html', 'level' => 'warning', 'action' => 'stop']);
    $this->assertInstanceOf(ValeGuardrail::class, $guardrail);
    $form_state = new FormState();
    $form = $guardrail->buildConfigurationForm([], $form_state);
    $this->assertSame('html', $form['markup']['#default_value']);
    $this->assertSame('warning', $form['level']['#default_value']);
    $this->assertSame('stop', $form['action']['#default_value']);
    $this->assertSame(['rewrite', 'rewrite_stop', 'stop'], array_keys($form['action']['#options']));
    $this->assertSame(['md', 'html', 'txt'], array_keys($form['markup']['#options']));
    $this->assertSame(['error', 'warning', 'suggestion'], array_keys($form['level']['#options']));

    $form_state->setValues(['markup' => 'txt', 'level' => 'suggestion', 'action' => 'rewrite_stop']);
    $guardrail->validateConfigurationForm($form, $form_state);
    $this->assertFalse($form_state->hasAnyErrors());
    $guardrail->submitConfigurationForm($form, $form_state);
    $this->assertSame(['markup' => 'txt', 'level' => 'suggestion', 'action' => 'rewrite_stop'], $guardrail->getConfiguration());

    // A new guardrail's form shows the defaults.
    $default = $this->guardrail();
    $this->assertInstanceOf(ValeGuardrail::class, $default);
    $form = $default->buildConfigurationForm([], new FormState());
    $this->assertSame('md', $form['markup']['#default_value']);
    $this->assertSame('warning', $form['level']['#default_value']);
    $this->assertSame('rewrite', $form['action']['#default_value']);
  }

  /**
   * The guardrail is offered to guardrail sets, with settings that save.
   */
  public function testEntity(): void {
    $this->assertInstanceOf(NonStreamableGuardrailInterface::class, $this->guardrail());
    $entity = AiGuardrail::create([
      'id' => 'vale_style',
      'label' => 'Vale style',
      'description' => '',
      'guardrail' => 'vale',
      'guardrail_settings' => ['markup' => 'md', 'level' => 'warning', 'action' => 'rewrite'],
    ]);
    $entity->save();
    $this->assertSame(['markup' => 'md', 'level' => 'warning', 'action' => 'rewrite'], AiGuardrail::load('vale_style')->get('guardrail_settings'));
  }

  /**
   * Gives the AI module's test provider, which answers with its prompt.
   */
  private function echoProvider(): mixed {
    return $this->container->get('ai.provider')->createInstance('echoai');
  }

  /**
   * The AI module stops a whole answer, and lets a streamed one through.
   */
  public function testThroughTheAiModule(): void {
    // The AI module's test provider answers with the prompt it was sent.
    if (!$this->container->get('extension.list.module')->exists('ai_test')) {
      $this->markTestSkipped("The AI module's test provider is not in this build.");
    }
    $this->enableModules(['ai_test']);
    $this->installConfig(['ai']);
    $this->installEntitySchema('ai_mock_provider_result');
    AiGuardrail::create([
      'id' => 'vale_style',
      'label' => 'Vale style',
      'description' => '',
      'guardrail' => 'vale',
      'guardrail_settings' => ['markup' => 'txt', 'level' => 'error', 'action' => 'stop'],
    ])->save();
    AiGuardrailSet::create([
      'id' => 'vale_style',
      'label' => 'Vale style',
      'description' => '',
      'stop_threshold' => 0.8,
      'pre_generate_guardrails' => ['plugin_id' => []],
      'post_generate_guardrails' => ['plugin_id' => ['vale_style']],
    ])->save();
    $this->config('ai.settings')->set('global_guardrails', ['vale_style'])->save();
    // The provider is a proxy that passes chat() on, so it has no type that
    // says it can chat.
    $provider = $this->echoProvider();

    $answer = $provider->chat(new ChatInput([new ChatMessage('user', 'This is very good')]), 'test')->getNormalized();
    $this->assertInstanceOf(ChatMessage::class, $answer);
    $this->assertStringStartsWith('This answer was stopped', $answer->getText());

    // The AI module asks the guardrail before a streamed answer has any
    // text, so there is nothing to check and the answer passes.
    $input = new ChatInput([new ChatMessage('user', 'This is very good')]);
    $input->setStreamedOutput(TRUE);
    $stream = $provider->chat($input, 'test')->getNormalized();
    $this->assertInstanceOf(StreamedChatMessageIteratorInterface::class, $stream);
    $text = '';
    foreach ($stream as $part) {
      $text .= $part->getText();
    }
    $this->assertStringContainsString('This is very good', $text);
  }

  /**
   * The AI module gives the caller the rewrite in place of the answer.
   */
  public function testRewriteThroughTheAiModule(): void {
    if (!$this->container->get('extension.list.module')->exists('ai_test')) {
      $this->markTestSkipped("The AI module's test provider is not in this build.");
    }
    $this->globalSet('rewrite');
    // The model answers the caller first, then the guardrail.
    $state = $this->container->get('state');
    $state->set('vale_ai_test.answers', ['This is very good.', 'This is good.']);

    $provider = $this->container->get('ai.provider')->createInstance('vale_scripted');
    $answer = $this->chat($provider, 'Say something.');
    $this->assertSame('This is good.', $answer);
    // The request for a rewrite is not itself rewritten, so the model was
    // asked twice.
    $prompts = $state->get('vale_ai_test.prompts');
    $this->assertCount(2, $prompts);
    $this->assertSame('Say something.', $prompts[0]);
    $this->assertStringContainsString("The text:\nThis is very good.", $prompts[1]);
    $this->assertStringNotContainsString('<instructions>', $prompts[1]);

    // The model that rewrites is given the instructions the answer was
    // written to, which is where a site's guidance on style is.
    $state->set('vale_ai_test.answers', ['This is very good.', 'This is good.']);
    $state->set('vale_ai_test.prompts', []);
    $input = new ChatInput([new ChatMessage('user', 'Say something.')]);
    $input->setSystemPrompt('Write in British English.');
    $this->assertSame('This is good.', $this->chat($provider, $input));
    $this->assertStringContainsString("<instructions>\nWrite in British English.\n</instructions>\n\nThe text:\nThis is very good.", $state->get('vale_ai_test.prompts')[1]);

    // A module can run the guardrail itself. The AI module then checks the
    // answer to each request for a rewrite, and this guardrail lets its own
    // rewrites through, so the model is still asked twice.
    $state->set('vale_ai_test.answers', array_fill(0, 6, 'This is very good.'));
    $state->set('vale_ai_test.prompts', []);
    $this->guardrail(['markup' => 'txt', 'level' => 'error', 'action' => 'rewrite'])
      ->processOutput(new ChatOutput(new ChatMessage('assistant', 'This is very good.'), NULL, []));
    $this->assertCount(2, $state->get('vale_ai_test.prompts'));
  }

  /**
   * A rewrite that another guardrail stops is not used.
   */
  public function testRewriteStoppedByAnotherGuardrail(): void {
    if (!$this->container->get('extension.list.module')->exists('ai_test')) {
      $this->markTestSkipped("The AI module's test provider is not in this build.");
    }
    // This guardrail lets the caller's prompt through, and stops the request
    // for a rewrite, which quotes the answer.
    $this->globalSet('rewrite_stop', ['regexp_pattern' => '/very/', 'violation_message' => 'Request blocked.']);
    $this->container->get('logger.factory')->addLogger($this);
    $state = $this->container->get('state');
    $state->set('vale_ai_test.answers', ['This is very good.', 'This is good.']);

    $provider = $this->container->get('ai.provider')->createInstance('vale_scripted');
    $answer = $this->chat($provider, 'Say something.');
    $this->assertStringContainsString('This answer was stopped', $answer);
    $this->assertCount(1, $state->get('vale_ai_test.prompts'));
    $this->assertContains('The Vale guardrail could not rewrite an AI response, because another guardrail stopped the request: Request blocked.', $this->logged);
  }

  /**
   * A rewrite is used when another guardrail's result stops nothing.
   */
  public function testRewriteWithResultBelowStopLimit(): void {
    if (!$this->container->get('extension.list.module')->exists('ai_test')) {
      $this->markTestSkipped("The AI module's test provider is not in this build.");
    }
    // This guardrail finds the request for a rewrite, but the set's limit is
    // above its score, so the request goes on. Its message is the same as
    // the rewrite.
    $this->globalSet('rewrite_stop', ['regexp_pattern' => '/very/', 'violation_message' => 'This is good.']);
    AiGuardrailSet::load('vale_style')?->set('stop_threshold', 1.5)->save();
    $state = $this->container->get('state');
    $state->set('vale_ai_test.answers', ['This is very good.', 'This is good.']);

    $provider = $this->container->get('ai.provider')->createInstance('vale_scripted');
    $this->assertSame('This is good.', $this->chat($provider, 'Say something.'));
    $this->assertCount(2, $state->get('vale_ai_test.prompts'));
  }

  /**
   * A stop result is counted against the set of the guardrail that gave it.
   */
  public function testRewriteWithResultOfAnotherSet(): void {
    if (!$this->container->get('extension.list.module')->exists('ai_test')) {
      $this->markTestSkipped("The AI module's test provider is not in this build.");
    }
    // The AI module leaves the Vale guardrail out when it checks a rewrite,
    // so the only result there is from the second set, and it is below that
    // set's limit. It is above the limit of the first set.
    $this->globalSet('rewrite');
    AiGuardrail::create([
      'id' => 'pattern',
      'label' => 'Pattern',
      'description' => '',
      'guardrail' => 'regexp_guardrail',
      'guardrail_settings' => ['regexp_pattern' => '/good/', 'violation_message' => 'Answer blocked.'],
    ])->save();
    AiGuardrailSet::create([
      'id' => 'other',
      'label' => 'Other',
      'description' => '',
      'stop_threshold' => 1.5,
      'pre_generate_guardrails' => ['plugin_id' => []],
      'post_generate_guardrails' => ['plugin_id' => ['pattern']],
    ])->save();
    $this->config('ai.settings')->set('global_guardrails', ['vale_style', 'other'])->save();
    $state = $this->container->get('state');
    $state->set('vale_ai_test.answers', ['This is very good.', 'This is good.']);

    $provider = $this->container->get('ai.provider')->createInstance('vale_scripted');
    $this->assertSame('This is good.', $this->chat($provider, 'Say something.'));
  }

  /**
   * An answer to a request that offers Vale's tools is left alone.
   */
  public function testRequestWithValeTools(): void {
    if (!$this->container->get('extension.list.module')->exists('ai_test')) {
      $this->markTestSkipped("The AI module's test provider is not in this build.");
    }
    $this->globalSet('rewrite_stop');
    $state = $this->container->get('state');
    $provider = $this->container->get('ai.provider')->createInstance('vale_scripted');

    // The answer names an alert, as the Vale assistant's answers do.
    $report = "Vale found one alert: Avoid 'very'. The text is: This is very good.";
    $state->set('vale_ai_test.answers', [$report, 'Never used.']);
    $input = new ChatInput([new ChatMessage('user', 'Check this text.')]);
    $input->setChatTools(new ToolsInput([new ToolsFunctionInput('tool__vale_lint_text')]));
    $this->assertSame($report, $this->chat($provider, $input));
    $this->assertCount(1, $state->get('vale_ai_test.prompts'));

    // The same answer to a request with some other tool is checked.
    $state->set('vale_ai_test.prompts', []);
    $state->set('vale_ai_test.answers', [$report, 'This is good.']);
    $input = new ChatInput([new ChatMessage('user', 'Check this text.')]);
    $input->setChatTools(new ToolsInput([new ToolsFunctionInput('tool__entity_load')]));
    $this->assertSame('This is good.', $this->chat($provider, $input));
    $this->assertCount(2, $state->get('vale_ai_test.prompts'));

    // The request is forgotten once its answer is checked, so a guardrail
    // that is run on its own still checks.
    $guarded = $this->container->get('vale_ai.guarded_request');
    $this->assertNull($guarded->current());
    $this->assertTrue($this->check($report)->stop());

    // A request made while another is checked, as a rewrite is, does not
    // take its place for good. Nor does a request in another fiber.
    $guarded->enter($input);
    $guarded->enter(NULL);
    $this->assertNull($guarded->current());
    $guarded->leave();
    $this->assertSame($input, $guarded->current());
    $fiber = new \Fiber(static fn (): mixed => $guarded->current());
    $fiber->start();
    $this->assertNull($fiber->getReturn());
    $guarded->leave();
    $this->assertNull($guarded->current());
  }

  /**
   * In an answer that is JSON, the values are checked and the rest is kept.
   */
  public function testJson(): void {
    // A value of more than one word is prose, bare or in a code fence.
    $result = $this->check('{"title": "A very good day"}');
    $this->assertTrue($result->stop());
    $this->assertSame(['very'], array_column($result->getContext()['alerts'], 'match'));
    $this->assertTrue($this->check("```json\n[{\"value\": \"A very good day\"}]\n```")->stop());
    // Keys, and values of one word, are not.
    $this->assertInstanceOf(PassResult::class, $this->check('{"very good": "A good day", "very": ["very", 3, null, true]}'));
    // JSON with no text in it has nothing to check.
    $this->assertInstanceOf(PassResult::class, $this->check('[1, 2, {"very": 3}]'));
    $this->assertInstanceOf(PassResult::class, $this->check('[1, 2]'));
    // Prose is checked whole when it only looks like JSON, or has JSON in it.
    $this->assertTrue($this->check('[Note] This is very good.')->stop());
    $this->assertTrue($this->check("This is very good:\n```json\n{\"a\": 1}\n```")->stop());
    $this->assertTrue($this->check('"very good"')->stop());

    // Only the values with alerts are rewritten, each on its own, and the
    // JSON around them is kept.
    $result = $this->checkWithModel(
      '{"title": "A very good day", "tags": ["news"], "meta": {}, "body": "It is good.", "summary": "It is very good."}',
      ['A good day', 'It is good.'],
    );
    $this->assertInstanceOf(RewriteOutputResult::class, $result);
    $this->assertSame('{"title": "A good day", "tags": ["news"], "meta": {}, "body": "It is good.", "summary": "It is good."}', $result->getMessage());
    $this->assertCount(2, $this->prompts());
    $this->assertStringEndsWith("The text:\nA very good day", $this->prompts()[0]);
    $this->assertStringEndsWith("The text:\nIt is very good.", $this->prompts()[1]);

    // A code fence and line breaks are kept.
    $result = $this->checkWithModel("```json\n[\n    {\"value\": \"A very good day\"}\n]\n```", ['A good day']);
    $this->assertSame("```json\n[\n    {\"value\": \"A good day\"}\n]\n```", $result->getMessage());
    // The fence can name JSON in capitals.
    $this->assertTrue($this->check("```JSON\n[{\"value\": \"A very good day\"}]\n```")->stop());

    // The rest of the answer is kept as the model wrote it: a number that
    // PHP cannot hold, a key that reads as prose, and escaped text.
    $result = $this->checkWithModel(
      '{"id": 9223372036854775809, "ratio": 1.0, "big": 1e400, "very good": "A \u00e9 b", "text": "A very \"good\" day"}',
      ['A "good" day/night'],
    );
    $this->assertSame('{"id": 9223372036854775809, "ratio": 1.0, "big": 1e400, "very good": "A \u00e9 b", "text": "A \"good\" day/night"}', $result->getMessage());
    $this->assertStringEndsWith("The text:\nA very \"good\" day", $this->prompts()[0]);

    // The alerts that are left in any value stop the answer.
    $result = $this->checkWithModel('["It is very good.", "A very good day"]', ['It is good.', 'A very good day', 'A very good day'], ['action' => 'rewrite_stop']);
    $this->assertTrue($result->stop());
    $this->assertCount(1, $result->getContext()['alerts']);

    // An answer with more values than are checked passes, and the log says
    // so.
    $this->logged = [];
    $many = (string) json_encode(array_fill(0, 21, 'It is very good.'));
    $this->assertInstanceOf(PassResult::class, $this->check($many));
    $this->assertContains('The Vale guardrail let an AI response through unchecked, because it has more JSON values than Vale checks.', $this->logged);
  }

  /**
   * An answer that should be JSON and is not is left alone.
   */
  public function testRequestForJson(): void {
    if (!$this->container->get('extension.list.module')->exists('ai_test')) {
      $this->markTestSkipped("The AI module's test provider is not in this build.");
    }
    $this->globalSet('stop');
    $state = $this->container->get('state');
    $provider = $this->container->get('ai.provider')->createInstance('vale_scripted');
    $state->set('vale_ai_test.answers', ['title: A very good day']);
    $input = new ChatInput([new ChatMessage('user', 'Give me a title.')]);
    $input->setChatStructuredJsonSchema(['name' => 'title', 'schema' => ['type' => 'object']]);
    $this->assertSame('title: A very good day', $this->chat($provider, $input));
    // Its JSON is checked.
    $state->set('vale_ai_test.answers', ['{"title": "A very good day"}']);
    $this->assertStringStartsWith('This answer was stopped', $this->chat($provider, $input));
    // Without the request for JSON, the first answer is stopped.
    $state->set('vale_ai_test.answers', ['title: A very good day']);
    $this->assertStringStartsWith('This answer was stopped', $this->chat($provider, 'Give me a title.'));
  }

  /**
   * Puts a Vale guardrail in a set that runs on every request.
   *
   * @param string $action
   *   What the guardrail does with alerts.
   * @param array<string, string>|null $regexp
   *   Settings for a RegEx guardrail that checks each prompt, if any.
   */
  private function globalSet(string $action, ?array $regexp = NULL): void {
    $this->enableModules(['ai_test', 'vale_ai_test']);
    $this->installConfig(['ai']);
    AiGuardrail::create([
      'id' => 'vale_style',
      'label' => 'Vale style',
      'description' => '',
      'guardrail' => 'vale',
      'guardrail_settings' => ['markup' => 'txt', 'level' => 'error', 'action' => $action],
    ])->save();
    if ($regexp !== NULL) {
      AiGuardrail::create([
        'id' => 'pattern',
        'label' => 'Pattern',
        'description' => '',
        'guardrail' => 'regexp_guardrail',
        'guardrail_settings' => $regexp,
      ])->save();
    }
    AiGuardrailSet::create([
      'id' => 'vale_style',
      'label' => 'Vale style',
      'description' => '',
      'stop_threshold' => 0.8,
      // The AI module leaves the Vale guardrail out before a request for a
      // rewrite, so the pattern's result is the first one there.
      'pre_generate_guardrails' => ['plugin_id' => $regexp === NULL ? [] : ['vale_style', 'pattern']],
      'post_generate_guardrails' => ['plugin_id' => ['vale_style']],
    ])->save();
    $this->config('ai.settings')
      ->set('global_guardrails', ['vale_style'])
      ->set('default_providers.chat', ['provider_id' => 'vale_scripted', 'model_id' => 'rewriter'])
      ->save();
  }

  /**
   * Sends a prompt to a provider, and gives the text of its answer.
   *
   * The provider is a proxy that passes chat() on, so it has no type that
   * says it can chat.
   */
  private function chat(mixed $provider, string|ChatInput $prompt): string {
    $input = $prompt instanceof ChatInput ? $prompt : new ChatInput([new ChatMessage('user', $prompt)]);
    $answer = $provider->chat($input, 'test')->getNormalized();
    $this->assertInstanceOf(ChatMessage::class, $answer);
    return $answer->getText();
  }

}
