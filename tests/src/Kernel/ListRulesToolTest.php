<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\tool\FailureCategory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the vale_list_rules tool through the Tool API runner.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class ListRulesToolTest extends KernelTestBase {

  use UserCreationTrait;
  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['serialization', 'system', 'tool', 'user', 'vale', 'vale_tools'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['vale']);
    // User 1 skips permission checks, so it is not used for a test account.
    $this->createUser();
    $this->setUpVale(getenv('VALE_BINARY') ?: NULL);
  }

  /**
   * Tests the rules and their levels.
   */
  public function testRules(): void {
    $account = $this->asAccount($this->createUser(['use vale check']));
    $result = $this->container->get('tool.runner')->run('vale_list_rules', account: $account)->getResult();
    $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
    $rules = array_column($result->getContextValues()['rules'], NULL, 'rule');
    $this->assertSame(['Demo.Delve', 'Demo.Really', 'Demo.Very'], array_keys($rules));
    $this->assertSame(['warning', 'suggestion', 'error'], array_column($rules, 'level'));
    $this->assertSame([
      'rule' => 'Demo.Very',
      'level' => 'error',
      'message' => "Avoid '%s'.",
      'description' => 'Intensifiers weaken prose.',
      'link' => 'https://example.com/very',
    ], $rules['Demo.Very']);
  }

  /**
   * Tests that the built-in rules are listed when the configuration runs them.
   */
  public function testBuiltInRules(): void {
    file_put_contents($this->valeDirectory . '/.vale.ini', "StylesPath = styles\n\n[*]\nBasedOnStyles = Vale, Demo\n");
    $this->container->get('cache.vale')->deleteAll();
    $account = $this->asAccount($this->createUser(['use vale check']));
    $result = $this->container->get('tool.runner')->run('vale_list_rules', account: $account)->getResult();
    $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
    $rules = array_column($result->getContextValues()['rules'], NULL, 'rule');
    $this->assertSame(['Demo.Delve', 'Demo.Really', 'Demo.Very', 'Vale.Repetition', 'Vale.Spelling'], array_keys($rules));
    $this->assertSame('error', $rules['Vale.Spelling']['level']);
  }

  /**
   * Tests access and a site where Vale is not set up.
   */
  public function testRefused(): void {
    $result = $this->container->get('tool.runner')->run('vale_list_rules', account: $this->asAccount($this->createUser([])))->getResult();
    $this->assertSame(FailureCategory::Access, $result->getFailureCategory());

    $this->setSetting('vale_binary', FALSE);
    $result = $this->container->get('tool.runner')->run('vale_list_rules', account: $this->asAccount($this->createUser(['use vale check'])))->getResult();
    $this->assertSame(FailureCategory::Runtime, $result->getFailureCategory());
    $this->assertSame('Vale is not available.', (string) $result->getMessage());
  }

}
