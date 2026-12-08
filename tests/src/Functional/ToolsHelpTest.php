<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the help topic of the Vale tools submodule.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class ToolsHelpTest extends BrowserTestBase {

  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['help', 'vale_tools'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests that the topic renders.
   */
  public function testTopic(): void {
    $this->drupalLogin($this->asAccount($this->drupalCreateUser(['access help pages'])));
    $this->drupalGet('admin/help/topic/vale_tools.tools');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Let an AI agent or an MCP client check its text with Vale before it saves');
    $this->assertSession()->pageTextContains('vale_lint_field');
  }

}
