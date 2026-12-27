<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the form for the site settings.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class SettingsFormTest extends BrowserTestBase {

  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['filter', 'vale'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('entity_type.manager')->getStorage('filter_format')
      ->create(['format' => 'markdown', 'name' => 'Markdown'])
      ->save();
  }

  /**
   * Gives the stored site settings.
   *
   * @return array<string, mixed>
   *   The settings, without overrides.
   *
   * @phpstan-impure
   */
  protected function stored(): array {
    // The form saved in another request, so read the settings again.
    $this->container->get('config.factory')->reset('vale.settings');
    $data = $this->config('vale.settings')->getRawData();
    unset($data['_core']);
    return $data;
  }

  /**
   * Tests who may open the form.
   */
  public function testAccess(): void {
    $this->drupalLogin($this->asAccount($this->drupalCreateUser(['access administration pages'])));
    $this->drupalGet('admin/config/content/vale');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->asAccount($this->drupalCreateUser(['administer vale', 'access administration pages'])));
    $this->drupalGet('admin/config/content');
    $this->assertSession()->linkByHrefExists('admin/config/content/vale');
    $this->clickLink('Vale');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('settings.php');
    // The workspace setting needs the Workspaces module.
    $this->assertSession()->fieldNotExists('workspace_mode');
    $this->submitForm([], 'Save configuration');
    $this->assertSame('advise', $this->stored()['workspace_mode']);
  }

  /**
   * Tests saving the settings.
   */
  public function testSave(): void {
    $this->container->get('module_installer')->install(['workspaces']);
    $this->drupalLogin($this->asAccount($this->drupalCreateUser(['administer vale'])));
    $this->drupalGet('admin/config/content/vale');
    // The form opens on the stored values.
    $this->assertSession()->checkboxNotChecked('publish_only');
    $this->assertSession()->fieldValueEquals('workspace_mode', 'advise');
    $this->assertSession()->fieldValueEquals('default_extension', 'html');
    $this->assertSession()->fieldValueEquals('format_markdown', '');
    $this->assertSession()->fieldValueEquals('timeout', '10');

    $this->submitForm([
      'publish_only' => TRUE,
      'fail_closed' => TRUE,
      'workspace_mode' => 'block',
      'default_extension' => 'txt',
      'format_markdown' => 'md',
      'timeout' => '20',
      'check_limit' => '30',
      'check_window' => '90',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $this->assertSame([
      'formats' => ['markdown' => 'md'],
      'default_extension' => 'txt',
      'timeout' => 20,
      'publish_only' => TRUE,
      'fail_closed' => TRUE,
      'workspace_mode' => 'block',
      'check_limit' => 30,
      'check_window' => 90,
    ], $this->stored());
    $this->assertSession()->fieldValueEquals('format_markdown', 'md');

    // An empty box takes the format off the list.
    $this->submitForm(['format_markdown' => ''], 'Save configuration');
    $this->assertSame([], $this->stored()['formats']);
  }

  /**
   * Tests that a value the schema refuses is not saved.
   */
  public function testValidation(): void {
    $this->drupalLogin($this->asAccount($this->drupalCreateUser(['administer vale'])));
    $this->drupalGet('admin/config/content/vale');
    $this->submitForm(['format_markdown' => 'm d', 'default_extension' => 'h.tml'], 'Save configuration');
    $this->assertSession()->pageTextNotContains('The configuration options have been saved.');
    $this->assertSession()->pageTextContains('An extension holds only letters and digits.');
    $this->assertSession()->elementExists('css', '[name="format_markdown"].error');
    $this->assertSession()->elementExists('css', '[name="default_extension"].error');
    $this->assertSame([], $this->stored()['formats']);
    $this->assertSame('html', $this->stored()['default_extension']);
  }

  /**
   * Tests that only core's message names the settings that settings.php sets.
   */
  public function testOverridden(): void {
    $settings['config']['vale.settings']['timeout'] = (object) ['value' => 42, 'required' => TRUE];
    $settings['config']['vale.settings']['fail_closed'] = (object) ['value' => TRUE, 'required' => TRUE];
    $this->writeSettings($settings);

    $this->drupalLogin($this->asAccount($this->drupalCreateUser(['administer vale'])));
    $this->drupalGet('admin/config/content/vale');
    $this->assertSession()->pageTextContainsOnce('These values are overridden.');
    $this->assertSession()->linkExists('Time limit for one Vale run');
    $this->assertSession()->linkExists('Refuse a save when Vale cannot check its text');
    $this->assertSession()->pageTextNotContains('These settings are set in settings.php');
    // The form still edits the stored value.
    $this->assertSession()->fieldValueEquals('timeout', '10');
  }

}
