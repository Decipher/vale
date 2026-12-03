<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Recipe\Recipe;
use Drupal\Core\Recipe\RecipeRunner;
use Drupal\field\Entity\FieldConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the recipe that gives the development site a field to check.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class DevContentRecipeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * The recipe applies on every core, and checks the Page body with Vale.
   */
  public function testRecipe(): void {
    $path = $this->container->get('extension.list.module')->getPath('vale') . '/recipes/dev_content';
    RecipeRunner::processRecipe(Recipe::createFromDirectory($path));

    $this->assertNotNull(NodeType::load('page'));

    $field = FieldConfig::loadByName('node', 'page', 'body');
    $this->assertNotNull($field);
    $this->assertSame('text_long', $field->getType());
    $this->assertTrue($field->getThirdPartySetting('vale', 'enabled'));
    $this->assertSame('suggestion', $field->getThirdPartySetting('vale', 'min_level'));

    $display = EntityFormDisplay::load('node.page.default');
    $this->assertNotNull($display);
    $this->assertSame('text_textarea', $display->getComponent('body')['type'] ?? NULL);
  }

}
