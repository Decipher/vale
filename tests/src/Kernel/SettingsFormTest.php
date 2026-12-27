<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vale\Form\SettingsForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the form for the site settings.
 *
 * The functional SettingsFormTest submits the form over HTTP. This builds
 * and submits it directly.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class SettingsFormTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['field', 'filter', 'system', 'user', 'vale'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['vale']);
    FilterFormat::create(['format' => 'markdown', 'name' => 'Markdown'])->save();
  }

  /**
   * Submits the form with these values over its defaults.
   *
   * @param array<string, mixed> $values
   *   The values to change.
   *
   * @return array<string, mixed>
   *   The stored settings.
   */
  protected function submit(array $values): array {
    $form_state = (new FormState())->setValues($values + [
      'publish_only' => 0,
      'fail_closed' => 0,
      'default_extension' => 'html',
      'format_markdown' => '',
      'timeout' => 10,
      'check_limit' => 120,
      'check_window' => 60,
    ]);
    $this->container->get('form_builder')->submitForm(SettingsForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    return $this->config('vale.settings')->getRawData();
  }

  /**
   * Tests what the form holds.
   */
  public function testBuild(): void {
    $form = $this->container->get('form_builder')->getForm(SettingsForm::class);
    $this->assertArrayNotHasKey('overridden', $form);
    $this->assertSame('html', $form['extensions']['default_extension']['#default_value']);
    $this->assertArrayHasKey('format_markdown', $form['extensions']);
    $this->assertSame(10, $form['limits']['timeout']['#default_value']);
    // The workspace setting needs the Workspaces module.
    $this->assertArrayNotHasKey('workspace_mode', $form['saving']);

    $this->enableModules(['workspaces']);
    $form = $this->container->get('form_builder')->getForm(SettingsForm::class);
    $this->assertSame('advise', $form['saving']['workspace_mode']['#default_value']);
  }

  /**
   * Tests that only core's message names the settings that settings.php sets.
   */
  public function testOverridden(): void {
    $GLOBALS['config']['vale.settings']['timeout'] = 42;
    $this->container->get('config.factory')->reset('vale.settings');
    $form = $this->container->get('form_builder')->getForm(SettingsForm::class);
    $links = $form['config_override_status_messages']['message']['#message_list']['status'][0]['#links'];
    $this->assertSame(['Time limit for one Vale run'], array_map(static fn (array $link): string => (string) $link['title'], $links));
    $this->assertArrayNotHasKey('overridden', $form);
    // The form still edits the stored value.
    $this->assertSame(10, $form['limits']['timeout']['#default_value']);
  }

  /**
   * Tests saving the settings.
   */
  public function testSubmit(): void {
    $settings = $this->submit(['publish_only' => 1, 'format_markdown' => 'md', 'timeout' => 20]);
    $this->assertTrue($settings['publish_only']);
    $this->assertSame(['markdown' => 'md'], $settings['formats']);
    $this->assertSame(20, $settings['timeout']);

    // An empty box takes the format off the list.
    $this->assertSame([], $this->submit([])['formats']);
  }

}
