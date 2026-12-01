<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vale\Traits\ValeContentTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\tool\FailureCategory;
use Drupal\tool\ToolResultInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the vale_lint_field tool through the Tool API runner.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class LintFieldToolTest extends KernelTestBase {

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
    'serialization',
    'system',
    'text',
    'tool',
    'user',
    'vale',
    'vale_tools',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('user');
    $this->installConfig(['filter', 'node', 'vale']);
    // User 1 skips permission checks, so it is not used for a test account.
    $this->createUser();
    $this->setUpVale(getenv('VALE_BINARY') ?: NULL);
    $this->createValeContentModel();
  }

  /**
   * Runs the tool.
   *
   * @param array<string, mixed> $values
   *   The values that differ from a check of the page's text field.
   * @param \Drupal\user\UserInterface $account
   *   The account to run as.
   *
   * @return \Drupal\tool\ToolResultInterface
   *   The result.
   */
  protected function lint(array $values, UserInterface $account): ToolResultInterface {
    $values += ['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'field_text'];
    return $this->container->get('tool.runner')->run('vale_lint_field', $values, account: $account)->getResult();
  }

  /**
   * Tests that the field's settings decide the alerts.
   */
  public function testFieldSettings(): void {
    $account = $this->asAccount($this->createUser(['use vale check', 'access content', 'create page content']));
    $text = "Fine.\nIt is very good! We delve. Really.";

    $result = $this->lint(['text' => $text], $account);
    $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
    $this->assertSame('checked', $result->getContextValues()['status']);
    $this->assertSame([['Demo.Very', 'error'], ['Demo.Delve', 'warning'], ['Demo.Really', 'suggestion']], $this->rules($result));

    $field = FieldConfig::load('node.page.field_text');
    $this->assertInstanceOf(FieldConfig::class, $field);
    $field->setThirdPartySetting('vale', 'disabled_rules', ['Demo.Very'])
      ->setThirdPartySetting('vale', 'min_level', 'warning')
      ->setThirdPartySetting('vale', 'level_overrides', [['rule' => 'Demo.Delve', 'level' => 'error']])
      ->save();
    $result = $this->lint(['text' => $text], $account);
    $this->assertSame([['Demo.Delve', 'error']], $this->rules($result));
    // Each alert is Alert::toArray().
    $this->assertSame(['rule', 'level', 'message', 'line', 'start', 'end', 'match', 'description', 'link'], array_keys($result->getContextValues()['alerts'][0]));
    // A draft is not stored in the content report.
    $this->assertSame(0, (int) \Drupal::database()->select('vale_finding')->countQuery()->execute()->fetchField());
  }

  /**
   * Tests the access the tool asks for.
   */
  public function testAccess(): void {
    // The permission alone is not enough: the account must make pages.
    $account = $this->asAccount($this->createUser(['use vale check', 'access content']));
    $result = $this->lint(['text' => 'Very.'], $account);
    $this->assertSame(FailureCategory::Access, $result->getFailureCategory());
    $this->assertStringContainsString('You may not check text for this bundle.', (string) $result->getMessage());

    // Nor is the right to make pages without the permission.
    $account = $this->asAccount($this->createUser(['access content', 'create page content']));
    $this->assertSame(FailureCategory::Access, $this->lint(['text' => 'Very.'], $account)->getFailureCategory());

    // An unknown bundle is refused before any access handler is asked.
    $account = $this->asAccount($this->createUser(['use vale check', 'access content', 'create page content']));
    $result = $this->lint(['bundle' => 'nope', 'text' => 'Very.'], $account);
    $this->assertSame(FailureCategory::Access, $result->getFailureCategory());
    $this->assertStringContainsString('Unknown entity type or bundle.', (string) $result->getMessage());
    $result = $this->lint(['entity_type' => 'nope', 'text' => 'Very.'], $account);
    $this->assertStringContainsString('Unknown entity type or bundle.', (string) $result->getMessage());
    $this->assertSame([], $this->valeRuns());
  }

  /**
   * Tests checking text for an entity that exists.
   */
  public function testExistingEntity(): void {
    $this->enableModules(['vale_test']);
    $owner = $this->asAccount($this->createUser(['use vale check', 'access content', 'edit own page content']));
    $page = Node::create(['type' => 'page', 'title' => 'Mine', 'uid' => $owner->id()]);
    $page->save();
    // Editing an existing page needs no right to make pages.
    $this->assertTrue($this->lint(['id' => (string) $page->id(), 'text' => 'Very.'], $owner)->isSuccess());
    $this->assertSame(FailureCategory::Access, $this->lint(['text' => 'Very.'], $owner)->getFailureCategory());

    // Another account may not edit the page.
    $other = $this->asAccount($this->createUser(['use vale check', 'access content', 'edit own page content']));
    $this->assertSame(FailureCategory::Access, $this->lint(['id' => (string) $page->id(), 'text' => 'Very.'], $other)->getFailureCategory());
    // An id that does not exist gets the same answer.
    $result = $this->lint(['id' => '99', 'text' => 'Very.'], $owner);
    $this->assertStringContainsString('You may not check text for this bundle.', (string) $result->getMessage());

    // Field access sees the entity's values.
    $locked = Node::create(['type' => 'page', 'title' => 'Locked', 'uid' => $owner->id()]);
    $locked->save();
    $this->assertSame(FailureCategory::Access, $this->lint(['id' => (string) $locked->id(), 'text' => 'Very.'], $owner)->getFailureCategory());
  }

  /**
   * Tests the inputs the tool refuses.
   */
  public function testBadInput(): void {
    $account = $this->asAccount($this->createUser(['use vale check', 'access content', 'create page content']));
    $refusals = [
      [['field_name' => 'field_code', 'text' => 'Very.'], 'This field is not checked by Vale.'],
      [['field_name' => 'field_nope', 'text' => 'Very.'], 'This field is not checked by Vale.'],
      [['text' => 'Very.', 'langcode' => 'xx'], 'not a language of the site'],
      [['text' => str_repeat('a', 100001)], '100000'],
    ];
    foreach ($refusals as [$values, $message]) {
      $result = $this->lint($values, $account);
      $this->assertSame(FailureCategory::Input, $result->getFailureCategory(), (string) $result->getMessage());
      $this->assertStringContainsString($message, (string) $result->getMessage());
    }
    $this->assertSame([], $this->valeRuns());
  }

  /**
   * Gives the rule and level of each alert.
   *
   * @return array<array{mixed, mixed}>
   *   The rules and levels.
   */
  protected function rules(ToolResultInterface $result): array {
    return array_map(static fn (array $alert): array => [$alert['rule'], $alert['level']], $result->getContextValues()['alerts']);
  }

}
