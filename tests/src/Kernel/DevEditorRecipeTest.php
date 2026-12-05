<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Recipe\Recipe;
use Drupal\Core\Recipe\RecipeRunner;
use Drupal\editor\Entity\Editor;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the recipe that adds the findings button to the development site.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class DevEditorRecipeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * The button is added once, and the rest of the toolbar is kept.
   */
  public function testRecipe(): void {
    // The Basic HTML editor of a site, here from core's recipe.
    $this->installConfig(['user']);
    RecipeRunner::processRecipe(Recipe::createFromDirectory($this->root . '/core/recipes/basic_html_format_editor'));
    $before = Editor::load('basic_html')->getSettings()['toolbar']['items'];

    // A second run, as on a site provisioned again, changes nothing.
    $path = $this->container->get('extension.list.module')->getPath('vale') . '/recipes/dev_editor';
    RecipeRunner::processRecipe(Recipe::createFromDirectory($path));
    RecipeRunner::processRecipe(Recipe::createFromDirectory($path));

    $items = Editor::load('basic_html')->getSettings()['toolbar']['items'];
    $this->assertSame([...$before, 'valeFindings'], $items);
  }

}
