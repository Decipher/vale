<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Menu\LocalTaskManagerInterface;
use Drupal\Core\Menu\MenuLinkManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the links to the settings pages on a site without Canvas.
 *
 * CanvasPageTest has the test with Canvas.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class SettingsLinksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'vale'];

  /**
   * The Canvas page has no tab, as it has no route.
   */
  public function testTabs(): void {
    $tabs = $this->container->get(LocalTaskManagerInterface::class)->getDefinitions();
    $this->assertArrayHasKey('vale.settings', $tabs);
    $this->assertArrayNotHasKey('vale.canvas_settings', $tabs);
  }

  /**
   * The Canvas page has no link in the administration menu.
   */
  public function testMenuLinks(): void {
    $links = $this->container->get(MenuLinkManagerInterface::class);
    $links->rebuild();
    $this->assertTrue($links->hasDefinition('vale.settings'));
    $this->assertFalse($links->hasDefinition('vale.canvas_settings'));
  }

}
