<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the module's help page and help topics.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class HelpTest extends BrowserTestBase {

  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['help', 'vale'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests that the help page and each topic render.
   */
  public function testHelp(): void {
    $this->drupalLogin($this->asAccount($this->drupalCreateUser(['access help pages', 'administer vale'])));

    $this->drupalGet('admin/help/vale');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('The Vale module checks the prose in text fields');
    $this->assertSession()->linkByHrefExists('https://www.drupal.org/project/vale');

    // The overview is listed with the other top-level topics.
    $this->drupalGet('admin/help');
    $this->assertSession()->linkExists('Checking prose with Vale');

    $topics = [
      'vale.overview' => 'What happens to a finding?',
      'vale.field' => 'Open Prose checks and check Check with Vale.',
      'vale.canvas' => 'Check the text in the components of Canvas pages',
      'vale.report' => 'List the findings in content that is already saved.',
      'vale.settings' => 'Choose when a save is refused',
    ];
    foreach ($topics as $id => $text) {
      $this->drupalGet('admin/help/topic/' . $id);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->pageTextContains($text);
    }

    // The settings topic links to the form that the user may open.
    $this->assertSession()->linkByHrefExists('admin/config/content/vale');
  }

}
