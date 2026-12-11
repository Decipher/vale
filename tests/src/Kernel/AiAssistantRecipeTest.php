<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Composer\InstalledVersions;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Executable\ExecutableInterface;
use Drupal\Core\Recipe\Recipe;
use Drupal\Core\Recipe\RecipeRunner;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the recipe that gives the AI Chatbot an agent that uses Vale.
 *
 * No model provider is set up, so nothing is sent to one.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class AiAssistantRecipeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * The tools the agent is given.
   */
  private const array TOOLS = [
    'tool:vale_lint_text',
    'tool:vale_lint_field',
    'tool:vale_list_rules',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // A build adds AI Agents only where the AI module installs.
    if (!InstalledVersions::isInstalled('drupal/ai_agents')) {
      $this->markTestSkipped('AI Agents is not installed.');
    }
    // See ToolAiConnectorTest: tool_ai_connector cannot load on Drupal 12.
    if ((new \ReflectionMethod(ExecutableInterface::class, 'execute'))->getNumberOfParameters() > 0) {
      $this->markTestSkipped('tool_ai_connector does not load on this Drupal version: its ToolPluginBase::execute() lacks the $object argument.');
    }
    parent::setUp();
  }

  /**
   * The agent has Vale's tools, and the assistant runs the agent.
   */
  public function testRecipe(): void {
    $this->installConfig(['user']);
    $path = $this->container->get('extension.list.module')->getPath('vale') . '/recipes/vale_ai_assistant';
    RecipeRunner::processRecipe(Recipe::createFromDirectory($path));
    // A second run, as on a site that applies it again, changes nothing.
    RecipeRunner::processRecipe(Recipe::createFromDirectory($path));

    $storage = $this->container->get('entity_type.manager');
    $agent = $storage->getStorage('ai_agent')->load('vale_style_editor');
    $this->assertInstanceOf(ConfigEntityInterface::class, $agent);
    $this->assertSame(array_fill_keys(self::TOOLS, TRUE), $agent->get('tools'));
    // The chat window shows a table as plain text, so alerts are bullets.
    $this->assertStringContainsString('one bullet', $agent->get('system_prompt'));
    $this->assertStringContainsString('Do not use a table', $agent->get('system_prompt'));

    // Each tool is a function the AI module can call.
    $functions = $this->container->get('plugin.manager.ai.function_calls');
    foreach (self::TOOLS as $tool) {
      $this->assertTrue($functions->hasDefinition($tool), $tool);
    }

    $assistant = $storage->getStorage('ai_assistant')->load('vale_style_editor');
    $this->assertInstanceOf(ConfigEntityInterface::class, $assistant);
    $this->assertSame('vale_style_editor', $assistant->get('ai_agent'));
    // The site's default chat provider answers, whichever it is.
    $this->assertSame('__default__', $assistant->get('llm_provider'));
    $this->assertTrue($assistant->get('use_function_calling'));
  }

  /**
   * The development site's chatbot runs the assistant.
   */
  public function testDevRecipe(): void {
    $this->installConfig(['user']);
    // The chatbot goes in the site's admin theme, whichever it is.
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('admin', 'stark')->save();
    $path = $this->container->get('extension.list.module')->getPath('vale') . '/recipes/dev_ai_chatbot';
    RecipeRunner::processRecipe(Recipe::createFromDirectory($path));

    $block = $this->container->get('entity_type.manager')->getStorage('block')->load('vale_style_editor');
    $this->assertInstanceOf(ConfigEntityInterface::class, $block);
    $this->assertSame('stark', $block->get('theme'));
    $this->assertSame('content', $block->get('region'));
    $settings = $block->get('settings');
    $this->assertSame('ai_assistant_api_processor', $settings['chat_processor_plugin']);
    $this->assertSame('vale_style_editor', $settings['plugin_configuration']['assistant_id']);
  }

}
