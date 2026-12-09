<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vale\Traits\ValeContentTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\tool\FailureCategory;
use Drupal\tool\Tool\ToolRunner;
use Drupal\vale\Controller\CheckController;
use Drupal\vale_extend_test\EventSubscriber\FindingsSubscriber;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the vale_lint_text tool through the Tool API runner.
 *
 * The vale_tools tests sit here because the kernel suite only scans the
 * top-level module.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class LintTextToolTest extends KernelTestBase {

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
    // A real Vale is used when VALE_BINARY is set, else the fake one.
    $this->setUpVale(getenv('VALE_BINARY') ?: NULL);
  }

  /**
   * Gives the Tool API runner.
   */
  protected function runner(): ToolRunner {
    return $this->container->get('tool.runner');
  }

  /**
   * Tests that the tool is found and returns the alerts.
   */
  public function testLint(): void {
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('vale_lint_text');
    $this->assertSame('use vale check', $definition->get('permission'));

    $account = $this->asAccount($this->createUser(['use vale check']));
    $invocation = $this->runner()->run('vale_lint_text', ['text' => 'This is very good.', 'markup' => 'md'], account: $account);
    $result = $invocation->getResult();
    $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
    $values = $result->getContextValues();
    $this->assertSame('checked', $values['status']);
    $this->assertSame([['Demo.Very', 'error', "Avoid 'very'.", 1, 9, 12, 'very']], array_map(
      static fn (array $alert): array => [$alert['rule'], $alert['level'], $alert['message'], $alert['line'], $alert['start'], $alert['end'], $alert['match']],
      $values['alerts'],
    ));
    // Agent drafts are not stored in the content report.
    $this->assertSame(0, (int) \Drupal::database()->select('vale_finding')->countQuery()->execute()->fetchField());

    // The formatted result is what an AI or MCP caller is sent.
    $this->assertSame($values['alerts'], $invocation->getFormattedResult()->getContextValues()['alerts']);

    // Clean text gives no alerts.
    $result = $this->runner()->run('vale_lint_text', ['text' => 'Fine.'], account: $account)->getResult();
    $this->assertTrue($result->isSuccess());
    $this->assertSame([], $result->getContextValues()['alerts']);
  }

  /**
   * Tests that the tool needs the check permission.
   */
  public function testAccess(): void {
    $account = $this->asAccount($this->createUser([]));
    $result = $this->runner()->run('vale_lint_text', ['text' => 'This is very good.'], account: $account)->getResult();
    $this->assertFalse($result->isSuccess());
    $this->assertSame(FailureCategory::Access, $result->getFailureCategory());
    $this->assertSame([], $this->valeRuns());
  }

  /**
   * Tests the inputs the tool refuses.
   */
  public function testBadInput(): void {
    $account = $this->asAccount($this->createUser(['use vale check']));
    $refusals = [
      [['text' => 'Fine.', 'markup' => 'docx'], 'Markup must be'],
      [['text' => str_repeat('a', 100001)], '100000'],
      [['text' => 'Fine.', 'langcode' => 'xx'], 'not a language of the site'],
    ];
    foreach ($refusals as [$values, $message]) {
      $result = $this->runner()->run('vale_lint_text', $values, account: $account)->getResult();
      $this->assertFalse($result->isSuccess());
      $this->assertSame(FailureCategory::Input, $result->getFailureCategory());
      $this->assertStringContainsString($message, (string) $result->getMessage());
    }
    $this->assertSame([], $this->valeRuns());
  }

  /**
   * Tests a text Vale cannot check.
   */
  public function testUnchecked(): void {
    $account = $this->asAccount($this->createUser(['use vale check']));
    $this->setSetting('vale_binary', NULL);
    $result = $this->runner()->run('vale_lint_text', ['text' => 'Very.'], account: $account)->getResult();
    $this->assertFalse($result->isSuccess());
    $this->assertSame(FailureCategory::Runtime, $result->getFailureCategory());
    // The reason names no server paths.
    $this->assertSame('Vale could not check the text.', (string) $result->getMessage());
  }

  /**
   * Tests that tool calls and the check endpoint share one rate limit.
   */
  public function testRateLimit(): void {
    $this->createValeContentModel();
    $account = $this->setUpCurrentUser([], ['use vale check', 'access content', 'create page content']);
    $this->config('vale.settings')->set('check_limit', 1)->set('check_window', 30)->save();
    $this->assertTrue($this->runner()->run('vale_lint_text', ['text' => 'Fine.'], account: $account)->getResult()->isSuccess());

    // The tool used up the account's checks, so the endpoint refuses.
    $body = ['entity_type' => 'node', 'bundle' => 'page', 'field' => 'field_text', 'text' => 'Fine.'];
    $response = CheckController::create($this->container)->check(Request::create('/vale/check', 'POST', [], [], [], [], (string) json_encode($body)));
    $this->assertSame(429, $response->getStatusCode());

    $result = $this->runner()->run('vale_lint_text', ['text' => 'Fine.'], account: $account)->getResult();
    $this->assertFalse($result->isSuccess());
    $this->assertSame(FailureCategory::Runtime, $result->getFailureCategory());
    $this->assertSame('Too many checks. Try again in 30 seconds.', (string) $result->getMessage());
  }

  /**
   * Tests that tool calls take the check endpoint's slots.
   */
  public function testBusy(): void {
    $account = $this->asAccount($this->createUser(['use vale check']));
    // Kernel tests use a lock backend that always grants the lock, so use
    // real locks. Another request holds every slot.
    $this->container->set('lock', new DatabaseLockBackend($this->container->get('database')));
    $lock = new DatabaseLockBackend($this->container->get('database'));
    for ($i = 0; $i < 4; $i++) {
      $this->assertTrue($lock->acquire('vale.check.' . $i));
    }
    $result = $this->runner()->run('vale_lint_text', ['text' => 'Very.'], account: $account)->getResult();
    $this->assertFalse($result->isSuccess());
    $this->assertSame('Vale is busy. Try again shortly.', (string) $result->getMessage());
    $this->assertSame([], $this->valeRuns());

    $lock->release('vale.check.1');
    $this->assertTrue($this->runner()->run('vale_lint_text', ['text' => 'Very.'], account: $account)->getResult()->isSuccess());
    // The slot is free again after the call.
    $this->assertTrue($lock->acquire('vale.check.1'));
  }

  /**
   * Tests that subscribers change the tool's alerts, with no field.
   */
  public function testSubscriber(): void {
    $this->enableModules(['vale_extend_test']);
    FindingsSubscriber::$texts = [];
    FindingsSubscriber::$fields = [];
    $account = $this->asAccount($this->createUser(['use vale check']));
    $result = $this->runner()->run('vale_lint_text', ['text' => 'It is "very" good. TODO', 'markup' => 'txt'], account: $account)->getResult();
    $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
    $this->assertSame(['Extend.Todo'], array_column($result->getContextValues()['alerts'], 'rule'));
    $this->assertSame(['It is "very" good. TODO'], FindingsSubscriber::$texts);
    $this->assertSame([NULL], FindingsSubscriber::$fields);
  }

}
