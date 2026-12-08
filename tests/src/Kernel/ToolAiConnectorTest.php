<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Composer\InstalledVersions;
use Drupal\Core\Executable\ExecutableInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\tool_ai_connector\Plugin\AiFunctionCall\ToolPluginBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the vale_tools tools reach the AI module through its connector.
 *
 * The AI module and tool_ai_connector turn each tool into a function call.
 * This calls the functions the way an agent's tool loop does. No model
 * provider is set up, so nothing is sent to one.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class ToolAiConnectorTest extends KernelTestBase {

  use UserCreationTrait;
  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'key',
    'serialization',
    'system',
    'tool',
    'tool_ai_connector',
    'user',
    'vale',
    'vale_tools',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // No AI release installs on every core that vale_tools supports, so a
    // build adds the AI module only where it can.
    if (!InstalledVersions::isInstalled('drupal/ai')) {
      $this->markTestSkipped('The AI module is not installed.');
    }
    // Drupal 12 adds an argument to ExecutableInterface::execute().
    // tool_ai_connector does not declare it yet, so PHP cannot load its
    // function calls there.
    if ((new \ReflectionMethod(ExecutableInterface::class, 'execute'))->getNumberOfParameters() > 0) {
      $this->markTestSkipped('tool_ai_connector does not load on this Drupal version: its ToolPluginBase::execute() lacks the $object argument.');
    }
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['vale']);
    // User 1 skips permission checks, so it is not used for a test account.
    $this->createUser();
    $this->setUpVale(getenv('VALE_BINARY') ?: NULL);
  }

  /**
   * Tests that each tool is a function an agent can call.
   */
  public function testFunctions(): void {
    $manager = $this->container->get('plugin.manager.ai.function_calls');
    $names = [];
    foreach (['vale_lint_text', 'vale_lint_field', 'vale_list_rules'] as $tool) {
      $definition = $manager->getDefinition('tool:' . $tool);
      $this->assertSame('tool', $definition['group']);
      $names[] = $this->functionCall($tool)->normalize()->getName();
    }
    $this->assertSame(['tool__vale_lint_text', 'tool__vale_lint_field', 'tool__vale_list_rules'], $names);

    // The model is told which markups it may give.
    $schema = $this->functionCall('vale_lint_text')->getInputSchema();
    $this->assertSame(['text'], $schema['required']);
    // The enum also holds NULL, as the input is optional.
    $this->assertSame(['html', 'md', 'txt'], array_values(array_filter($schema['properties']['markup']['enum'], is_string(...))));
  }

  /**
   * Tests calling the lint function as the current user.
   */
  public function testCall(): void {
    $this->setCurrentUser($this->asAccount($this->createUser(['use vale check'])));
    $call = $this->functionCall('vale_lint_text');
    $call->setContextValue('text', 'This is very good.');
    $call->setContextValue('markup', 'md');
    $call->execute();
    $output = $call->getStructuredOutput();
    $this->assertTrue($output['success'], $output['message']);
    $this->assertSame('checked', $output['outputs']['status']);
    $this->assertSame(['Demo.Very'], array_column($output['outputs']['alerts'], 'rule'));
    $this->assertStringContainsString('Demo.Very', $call->getReadableOutput());

    // An account without the permission gets no alerts.
    $this->setCurrentUser($this->asAccount($this->createUser([])));
    $call = $this->functionCall('vale_lint_text');
    $call->setContextValue('text', 'This is very good.');
    $call->execute();
    $output = $call->getStructuredOutput();
    $this->assertFalse($output['success']);
    $this->assertSame([], $output['outputs']);
  }

  /**
   * Makes the function call for a tool.
   */
  protected function functionCall(string $tool): ToolPluginBase {
    $call = $this->container->get('plugin.manager.ai.function_calls')->createInstance('tool:' . $tool);
    $this->assertInstanceOf(ToolPluginBase::class, $call);
    return $call;
  }

}
