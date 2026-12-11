<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Functional;

use Composer\InstalledVersions;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the help topics of the Vale AI submodule.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class GuardrailHelpTest extends BrowserTestBase {

  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['help'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // A build adds the AI module only where it installs.
    if (!InstalledVersions::isInstalled('drupal/ai')) {
      $this->markTestSkipped('The AI module is not installed.');
    }
    parent::setUp();
    $this->container->get('module_installer')->install(['vale_ai']);
  }

  /**
   * Tests that the topics render.
   */
  public function testTopic(): void {
    $this->drupalLogin($this->asAccount($this->drupalCreateUser(['access help pages'])));
    $this->drupalGet('admin/help/topic/vale_ai.guardrail');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains("Have an answer from the AI module rewritten, or stopped, when it breaks the site's Vale style rules.");
    $this->assertSession()->pageTextContains('Post generate Guardrails');

    $this->drupalGet('admin/help/topic/vale_ai.rewrites');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Let authors get an AI rewrite of the sentence a Vale finding is in, while they edit.');
    $this->assertSession()->pageTextContains('Get AI rewrites for Vale findings');
  }

}
