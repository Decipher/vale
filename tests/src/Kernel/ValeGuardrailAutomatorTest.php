<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Composer\InstalledVersions;
use Drupal\ai\Entity\AiGuardrail;
use Drupal\ai\Entity\AiGuardrailSet;
use Drupal\ai_automators\Entity\AiAutomator;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Vale guardrail on a field that AI Automators fills.
 *
 * AI Automators asks the model for a field's values as JSON, and fills the
 * field when the node is saved. The model is a test provider that gives the
 * answers a test queued.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class ValeGuardrailAutomatorTest extends KernelTestBase {

  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'field',
    'file',
    'filter',
    'key',
    'node',
    'system',
    'text',
    'user',
    'vale',
    'vale_ai',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // No AI release installs on every core that vale supports, so a build
    // adds the AI module only where it can. AI Automators needs Token.
    if (!InstalledVersions::isInstalled('drupal/ai') || !InstalledVersions::isInstalled('drupal/token')) {
      $this->markTestSkipped('The AI module and Token are not installed.');
    }
    parent::setUp();
    if (!$this->container->get('extension.list.module')->exists('ai_test')) {
      $this->markTestSkipped("The AI module's test provider is not in this build.");
    }
    $this->enableModules(['token', 'field_widget_actions', 'ai_automators', 'ai_test', 'vale_ai_test']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installConfig(['system', 'field', 'node', 'filter', 'ai', 'vale']);
    $this->setUpVale(getenv('VALE_BINARY') ?: NULL);
    $this->config('ai.settings')->set('default_providers.chat', ['provider_id' => 'vale_scripted', 'model_id' => 'rewriter'])->save();

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    // Node's own body field is another type on Drupal 10.
    FieldStorageConfig::create(['field_name' => 'field_text', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    FieldConfig::create(['field_name' => 'field_text', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Text'])->save();
  }

  /**
   * Fills the text field of a new article with the model's answers.
   *
   * @param string $action
   *   What the guardrail does with alerts.
   * @param list<string> $answers
   *   What the model answers, in turn.
   *
   * @return string|null
   *   The text, or NULL when the field was not filled.
   */
  private function fill(string $action, array $answers): ?string {
    foreach ([AiAutomator::load('node.article.field_text.default'), AiGuardrailSet::load('vale_style'), AiGuardrail::load('vale_style')] as $entity) {
      $entity?->delete();
    }
    AiGuardrail::create([
      'id' => 'vale_style',
      'label' => 'Vale style',
      'description' => '',
      'guardrail' => 'vale',
      'guardrail_settings' => ['markup' => 'txt', 'level' => 'error', 'action' => $action],
    ])->save();
    AiGuardrailSet::create([
      'id' => 'vale_style',
      'label' => 'Vale style',
      'description' => '',
      'stop_threshold' => 0.8,
      'pre_generate_guardrails' => ['plugin_id' => []],
      'post_generate_guardrails' => ['plugin_id' => ['vale_style']],
    ])->save();
    AiAutomator::create([
      'id' => 'node.article.field_text.default',
      'label' => 'Text',
      'rule' => 'llm_text_long',
      'input_mode' => 'base',
      'weight' => 10,
      'worker_type' => 'direct',
      'entity_type' => 'node',
      'bundle' => 'article',
      'field_name' => 'field_text',
      'edit_mode' => TRUE,
      'base_field' => 'title',
      'prompt' => 'Write about {{ context }}',
      'token' => '',
      'guardrail_set_id' => 'vale_style',
      'plugin_config' => [
        'automator_enabled' => 1,
        'automator_rule' => 'llm_text_long',
        'automator_mode' => 'base',
        'automator_base_field' => 'title',
        'automator_prompt' => 'Write about {{ context }}',
        'automator_token' => '',
        'automator_edit_mode' => 1,
        'automator_label' => 'Text',
        'automator_weight' => '10',
        'automator_worker_type' => 'direct',
        'automator_ai_provider' => 'vale_scripted',
        'automator_ai_model' => 'rewriter',
        'automator_guardrail_set_id' => 'vale_style',
      ],
    ])->save();

    $state = $this->container->get('state');
    $state->set('vale_ai_test.answers', $answers);
    $state->set('vale_ai_test.prompts', []);
    $node = Node::create(['type' => 'article', 'title' => 'Vale']);
    $node->save();
    return $node->get('field_text')->value;
  }

  /**
   * Gives the prompts the model was sent since the last fill().
   *
   * @return list<string>
   *   The prompts.
   */
  private function prompts(): array {
    return array_values($this->container->get('state')->get('vale_ai_test.prompts', []));
  }

  /**
   * The field gets the rewrite of a value that breaks the style rules.
   */
  public function testRewrite(): void {
    $text = $this->fill('rewrite', ['[{"value": "This is very good."}]', 'This is good.']);
    $this->assertSame('This is good.', $text);
    // The model was asked to rewrite the value, and not the JSON around it.
    $this->assertCount(2, $this->prompts());
    $this->assertStringEndsWith("The text:\nThis is very good.", $this->prompts()[1]);

    // A value that follows the rules is saved as it is.
    $this->assertSame('This is good.', $this->fill('rewrite', ['[{"value": "This is good."}]']));
    $this->assertCount(1, $this->prompts());
  }

  /**
   * The field is not filled when the guardrail stops the answer.
   */
  public function testStop(): void {
    $this->assertNull($this->fill('stop', ['[{"value": "This is very good."}]']));
    $this->assertCount(1, $this->prompts());

    // A rewrite that still breaks the rules stops it too.
    $this->assertNull($this->fill('rewrite_stop', ['[{"value": "This is very good."}]', 'It is very good.', 'It is very good.']));
    $this->assertCount(3, $this->prompts());

    $this->assertSame('This is good.', $this->fill('stop', ['[{"value": "This is good."}]']));
  }

  /**
   * A rewrite is given the context that Context Control Center added.
   *
   * Context Control Center's own code has deprecations on newer cores,
   * which are not for this test to report.
   */
  #[IgnoreDeprecations]
  public function testRewriteWithContextControlCenter(): void {
    if (!$this->container->get('extension.list.module')->exists('ai_context')) {
      $this->markTestSkipped('Context Control Center is not in this build.');
    }
    $this->enableModules(['options', 'taxonomy', 'ai_context']);
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('ai_context_item');
    $this->installEntitySchema('ai_context_usage');
    $this->installSchema('ai_context', ['ai_context_item_scope_index']);
    Vocabulary::create(['vid' => 'ai_context_tags', 'name' => 'AI Context Tags'])->save();

    // Context is selected for the user who runs the automator.
    $role = Role::create(['id' => 'context_viewer', 'label' => 'Context viewer']);
    $role->grantPermission('view ai context items');
    $role->grantPermission('access published ai context');
    $role->save();
    $user = User::create(['name' => 'author', 'status' => 1]);
    $user->addRole('context_viewer');
    $user->save();
    $this->container->get('current_user')->setAccount($user);

    // One context item, which the automator always gets.
    $item = $this->container->get('entity_type.manager')->getStorage('ai_context_item')->create([
      'uid' => $user->id(),
      'label' => 'House style',
      'status' => 1,
      'content' => 'Write to the reader as a mate would.',
    ]);
    $item->save();
    $this->container->get('config.storage')->write('ai_context.consumers', [
      'consumers' => [
        [
          'consumer_id' => 'automator:node.article.field_text.default',
          'type' => 'automator',
          'push_enabled' => TRUE,
          'always_include' => [(string) $item->id()],
          'selection_mode' => 'minimal',
        ],
      ],
    ]);
    $this->container->get('config.factory')->reset('ai_context.consumers');

    $text = $this->fill('rewrite', ['[{"value": "This is very good."}]', 'This is good.']);
    $this->assertSame('This is good.', $text);
    // The context reached the rewrite, as guidance on style.
    $this->assertCount(2, $this->prompts());
    $this->assertMatchesRegularExpression('#<instructions>.*Write to the reader as a mate would\\..*</instructions>#s', $this->prompts()[1]);
  }

}
