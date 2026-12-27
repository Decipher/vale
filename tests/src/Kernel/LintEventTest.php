<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vale\Traits\ValeContentTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\field\Entity\FieldConfig;
use Drupal\node\Entity\Node;
use Drupal\vale\Alert;
use Drupal\vale\Controller\CheckController;
use Drupal\vale\Finding;
use Drupal\vale\LintResult;
use Drupal\vale_extend_test\EventSubscriber\FindingsSubscriber;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that other modules can change the findings of a value.
 *
 * The vale_extend_test module drops a finding in double quotes, adds an
 * Extend.Todo error for "TODO", and raises Demo.Really to a warning.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class LintEventTest extends KernelTestBase {

  use UserCreationTrait;
  use ValeContentTrait;
  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_reference_revisions',
    'field',
    'file',
    'filter',
    'node',
    'paragraphs',
    'system',
    'text',
    'user',
    'vale',
    'vale_extend_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('user');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'node', 'vale']);
    $this->setUpVale();
    $this->createValeContentModel();
    FindingsSubscriber::$texts = [];
    FindingsSubscriber::$fields = [];
    FindingsSubscriber::$flagTodo = TRUE;
  }

  /**
   * Gives the rule and level of each alert, as "<rule>:<level>".
   *
   * @param \Drupal\vale\Alert[] $alerts
   *   The alerts.
   *
   * @return string[]
   *   The rules and levels.
   */
  protected function rules(array $alerts): array {
    return array_map(static fn (Alert $alert): string => $alert->rule . ':' . $alert->level, $alerts);
  }

  /**
   * Gives the text field of the page.
   */
  protected function field(): FieldConfig {
    $field = FieldConfig::load('node.page.field_text');
    $this->assertInstanceOf(FieldConfig::class, $field);
    return $field;
  }

  /**
   * Gives the validation messages of an entity, keyed by property path.
   *
   * @return array<string, string[]>
   *   The messages.
   */
  protected function violations(ContentEntityInterface $entity): array {
    $messages = [];
    foreach ($entity->validate() as $violation) {
      $messages[$violation->getPropertyPath()][] = (string) $violation->getMessage();
    }
    return $messages;
  }

  /**
   * Tests that a save is checked with the changed findings.
   */
  public function testValidation(): void {
    $page = Node::create([
      'type' => 'page',
      'title' => 'A page',
      'field_text' => ['value' => "This is \"very\" good.\nWe really care. TODO", 'format' => 'plain_text'],
    ]);
    // The quoted "very" is dropped, and the added error stops the save.
    $this->assertSame(
      ['field_text.0.value' => ['Text: Extend.Todo: Finish this before you publish it. (line 2: "TODO")']],
      $this->violations($page),
    );
    // The raised suggestion is a warning, which does not stop the save.
    $collected = array_map(
      static fn (array $finding): string => $finding['field'] . ':' . $finding['alert']->rule . ':' . $finding['alert']->level,
      $this->container->get('vale.alert_collector')->alerts(),
    );
    $this->assertSame(['field_text:Demo.Really:warning'], $collected);
  }

  /**
   * Tests that the event fires once for each value a batched run lints.
   */
  public function testOncePerValue(): void {
    foreach (['First', 'Second'] as $title) {
      Node::create([
        'type' => 'page',
        'title' => $title,
        'field_text' => ['value' => "$title TODO", 'format' => 'plain_text'],
      ])->save();
    }
    FindingsSubscriber::$texts = [];
    $runs = count($this->valeRuns());

    $findings = $this->container->get('vale.content_walker')->bundle('node', 'page');
    $this->assertSame(
      ['First:Extend.Todo', 'Second:Extend.Todo'],
      array_map(static fn (Finding $finding): string => $finding->label . ':' . $finding->alert?->rule, $findings),
    );
    // Collecting the values to lint ahead fires nothing. Each value fires
    // once, after the one run that linted both.
    $this->assertSame(['First TODO', 'Second TODO'], FindingsSubscriber::$texts);
    $this->assertSame(['field_text', 'field_text'], FindingsSubscriber::$fields);
    $this->assertCount($runs + 1, $this->valeRuns());
  }

  /**
   * Tests that the field's settings apply to what subscribers report.
   */
  public function testSettingsApplyAfter(): void {
    $linter = $this->container->get('vale.field_linter');
    $field = $this->field();
    $text = 'We really care. TODO';

    // Demo.Really is a suggestion, but the subscriber raised it to a warning
    // before the minimum level was applied.
    $field->setThirdPartySetting('vale', 'min_level', Alert::WARNING)->save();
    $this->assertSame(['Demo.Really:warning', 'Extend.Todo:error'], $this->rules($linter->lintText($field, $text, 'plain_text')->alerts));

    // A rule a subscriber adds can be turned off or changed per field.
    $field->setThirdPartySetting('vale', 'disabled_rules', ['Extend.Todo'])
      ->setThirdPartySetting('vale', 'level_overrides', [['rule' => 'Demo.Really', 'level' => Alert::SUGGESTION]])
      ->save();
    $this->assertSame([], $linter->lintText($field, $text, 'plain_text')->alerts);
  }

  /**
   * Tests that a subscriber can tell one occurrence of a match from another.
   */
  public function testQuotedOccurrence(): void {
    $alerts = $this->container->get('vale.field_linter')->lintText($this->field(), 'It is very and "very".', 'plain_text')->alerts;
    // Only the "very" in quotes is dropped.
    $this->assertSame(
      ['Demo.Very:1:7:10'],
      array_map(static fn (Alert $alert): string => "$alert->rule:$alert->line:$alert->start:$alert->end", $alerts),
    );
  }

  /**
   * Tests that a subscriber's changes are not kept in the runner's cache.
   */
  public function testNotCached(): void {
    $linter = $this->container->get('vale.field_linter');
    $field = $this->field();
    $this->assertSame(['Demo.Very:error', 'Extend.Todo:error'], $this->rules($linter->lintText($field, 'Very. TODO', 'plain_text')->alerts));
    $runs = count($this->valeRuns());

    FindingsSubscriber::$flagTodo = FALSE;
    $this->assertSame(['Demo.Very:error'], $this->rules($linter->lintText($field, 'Very. TODO', 'plain_text')->alerts));
    // Vale's own result came from the cache.
    $this->assertCount($runs, $this->valeRuns());
    $this->assertSame(['Very. TODO', 'Very. TODO'], FindingsSubscriber::$texts);
  }

  /**
   * Tests that the event does not fire for text Vale did not check.
   */
  public function testUnchecked(): void {
    $result = $this->container->get('vale.field_linter')->lintText($this->field(), 'FAKE_CRASH TODO', 'plain_text');
    $this->assertSame(LintResult::FAILED, $result->status);
    $this->assertSame([], $result->alerts);
    $this->assertSame([], FindingsSubscriber::$texts);
  }

  /**
   * Tests that the check endpoint gives the changed findings.
   */
  public function testCheckEndpoint(): void {
    $this->setUpCurrentUser([], ['access content', 'create page content']);
    $body = ['entity_type' => 'node', 'bundle' => 'page', 'field' => 'field_text', 'format' => NULL, 'text' => 'It is "very" good. TODO'];
    $request = Request::create('/vale/check', 'POST', [], [], [], [], (string) json_encode($body));
    $response = CheckController::create($this->container)->check($request);
    $this->assertSame(200, $response->getStatusCode());
    $decoded = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($decoded);
    $this->assertSame(['Extend.Todo'], array_column($decoded['alerts'], 'rule'));
    $this->assertSame('TODO', $decoded['alerts'][0]['sentence']);
  }

  /**
   * Tests that the browser checks on the server while anything subscribes.
   *
   * The browser build cannot run a subscriber, so it would report findings
   * that the save does not.
   */
  public function testBrowserBuildOff(): void {
    $directory = 'public://vale';
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents($directory . '/vale.wasm', "\nmod\tgithub.com/vale-cli/vale/v3\tv3.28.1\n");
    file_put_contents($directory . '/wasm_exec.js', '');
    $this->setSetting('vale_wasm', $directory);

    // The build itself can be used, so only the subscriber turns it off.
    $this->assertNotNull($this->container->get('vale.environment')->wasmUrls());
    $urls = $this->container->get('vale.browser')->attachments($this->field())['drupalSettings']['vale']['browser'];
    $this->assertNull($urls['module']);
    $this->assertNull($urls['loader']);
    $this->assertStringEndsWith('/vale/check', $urls['check']);
  }

}
