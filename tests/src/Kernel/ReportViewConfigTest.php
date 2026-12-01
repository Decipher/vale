<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the content report view that vale ships.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class ReportViewConfigTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'vale',
    'views',
  ];

  /**
   * Tests that the table style sets its CSS class.
   *
   * Drupal 11.2 added the class option, and Drupal 12 no longer adds it to a
   * view that leaves it out.
   */
  public function testTableClass(): void {
    $path = $this->container->get('extension.list.module')->getPath('vale') . '/config/optional';
    $shipped = (new FileStorage($path))->read('views.view.vale_findings');
    $this->assertIsArray($shipped);
    $this->assertSame('table', $shipped['display']['default']['display_options']['style']['type']);
    $this->assertSame('', $shipped['display']['default']['display_options']['style']['options']['class'] ?? NULL);

    // Installing Views' config installs the view. Strict schema checks it.
    $this->installConfig(['system', 'user', 'views']);
    $this->assertSame('', $this->config('views.view.vale_findings')->get('display.default.display_options.style.options.class'));
  }

  /**
   * Tests that the table style's class has a schema on every core version.
   *
   * Drupal 10 and 11.0 to 11.1 have no schema for it, so vale adds one.
   */
  public function testTableClassSchema(): void {
    $definition = $this->container->get('config.typed')->getDefinition('views.style.table');
    $this->assertSame('string', $definition['mapping']['class']['type']);
  }

}
