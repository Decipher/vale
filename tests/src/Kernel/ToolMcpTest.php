<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_server_tool_bridge\Entity\McpToolConfig;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\user\UserInterface;
use Mcp\Server\Transport\StdioTransport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that an MCP client lists and calls the vale_tools tools.
 *
 * MCP Server Tool Bridge offers a Tool API tool over MCP once a tool config
 * names it. This runs a whole MCP session over the stdio transport, so it
 * checks what a client receives.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class ToolMcpTest extends KernelTestBase {

  use UserCreationTrait;
  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'mcp_server',
    'mcp_server_tool_bridge',
    'serialization',
    'system',
    'tool',
    'user',
    'vale',
    'vale_tools',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['mcp_server', 'vale']);
    // User 1 skips permission checks, so it is not used for a test account.
    $this->createUser();
    $this->setUpVale(getenv('VALE_BINARY') ?: NULL);
    foreach (['vale_lint_text', 'vale_lint_field', 'vale_list_rules'] as $tool) {
      McpToolConfig::create(['id' => $tool, 'tool_id' => $tool, 'status' => TRUE])->save();
    }
  }

  /**
   * Tests that a client lists the tools and gets alerts from a call.
   */
  public function testSession(): void {
    $responses = $this->runSession($this->asAccount($this->createUser(['use vale check'])), [
      ['name' => 'tool_api__vale_lint_text', 'arguments' => ['text' => 'This is very good.', 'markup' => 'md']],
      ['name' => 'tool_api__vale_list_rules', 'arguments' => []],
    ]);

    $tools = array_column($responses[2]['result']['tools'], NULL, 'name');
    $this->assertArrayHasKey('tool_api__vale_lint_text', $tools);
    $this->assertArrayHasKey('tool_api__vale_lint_field', $tools);
    $this->assertArrayHasKey('tool_api__vale_list_rules', $tools);
    $this->assertSame(['text'], $tools['tool_api__vale_lint_text']['inputSchema']['required']);
    $this->assertSame('array', $tools['tool_api__vale_lint_text']['outputSchema']['properties']['alerts']['type']);

    $lint = $responses[3]['result'];
    $this->assertFalse($lint['isError'], $responses[3]['raw']);
    $this->assertSame('checked', $lint['structuredContent']['status']);
    $this->assertSame(['Demo.Very'], array_column($lint['structuredContent']['alerts'], 'rule'));

    $rules = $responses[4]['result'];
    $this->assertFalse($rules['isError'], $responses[4]['raw']);
    $this->assertSame(['Demo.Delve', 'Demo.Really', 'Demo.Very'], array_column($rules['structuredContent']['rules'], 'rule'));
  }

  /**
   * Tests that a client without the permission neither sees nor calls a tool.
   */
  public function testDenied(): void {
    $responses = $this->runSession($this->asAccount($this->createUser([])), [
      ['name' => 'tool_api__vale_lint_text', 'arguments' => ['text' => 'This is very good.']],
    ]);
    $names = array_column($responses[2]['result']['tools'], 'name');
    $this->assertNotContains('tool_api__vale_lint_text', $names);
    $this->assertNotContains('tool_api__vale_lint_field', $names);
    $this->assertNotContains('tool_api__vale_list_rules', $names);
    // The call gets an error, and no alerts.
    $this->assertTrue(isset($responses[3]['error']) || ($responses[3]['result']['isError'] ?? FALSE), $responses[3]['raw']);
    $this->assertArrayNotHasKey('structuredContent', $responses[3]['result'] ?? []);
    $this->assertSame([], $this->valeRuns());
  }

  /**
   * Runs initialize, tools/list and the given tools/call requests.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account the client acts as.
   * @param list<array{name: string, arguments: array<string, mixed>}> $calls
   *   The tools/call parameters.
   *
   * @return array<int, array<string, mixed>>
   *   The responses keyed by request id, each with its JSON under "raw".
   *   tools/list is 2 and the calls follow from 3.
   */
  private function runSession(UserInterface $account, array $calls): array {
    $requests = [
      [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
          'protocolVersion' => '2025-06-18',
          'capabilities' => [],
          'clientInfo' => ['name' => 'vale-test', 'version' => '1.0'],
        ],
      ],
      ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
      ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
    ];
    foreach ($calls as $i => $params) {
      // A call with no arguments sends an empty object. PHP writes an
      // empty array as a JSON list, which a server refuses.
      if ($params['arguments'] === []) {
        $params['arguments'] = new \stdClass();
      }
      $requests[] = ['jsonrpc' => '2.0', 'id' => 3 + $i, 'method' => 'tools/call', 'params' => $params];
    }
    // Plain files, because the transport waits for input with
    // stream_select(), which refuses memory streams.
    $stdin = tmpfile();
    $stdout = tmpfile();
    $this->assertIsResource($stdin);
    $this->assertIsResource($stdout);
    foreach ($requests as $request) {
      fwrite($stdin, json_encode($request, JSON_THROW_ON_ERROR) . "\n");
    }
    // Blank lines give the transport time to send the last response.
    fwrite($stdin, "\n\n\n");
    rewind($stdin);

    // The server closes the streams when it stops, so the output is read
    // before it does.
    $transport = new class($stdin, $stdout) extends StdioTransport {

      /**
       * What the server wrote before the streams closed.
       */
      public string $captured = '';

      /**
       * The output stream, kept because the parent's copy is private.
       *
       * @var resource
       */
      private $output;

      /**
       * Constructs the transport.
       *
       * @param resource $stdin
       *   The stream from the client.
       * @param resource $stdout
       *   The stream to the client.
       */
      public function __construct($stdin, $stdout) {
        parent::__construct($stdin, $stdout);
        $this->output = $stdout;
      }

      /**
       * {@inheritdoc}
       */
      public function close(): void {
        $this->captured = (string) stream_get_contents($this->output, offset: 0);
        parent::close();
      }

    };
    $switcher = $this->container->get('account_switcher');
    $switcher->switchTo($account);
    try {
      $this->container->get('mcp_server.server.factory')->create()->run($transport);
    }
    finally {
      $switcher->switchBack();
    }

    $responses = [];
    foreach (array_filter(explode("\n", $transport->captured)) as $line) {
      $message = json_decode($line, TRUE, 512, JSON_THROW_ON_ERROR);
      if (isset($message['id'])) {
        $responses[$message['id']] = $message + ['raw' => $line];
      }
    }
    for ($id = 2; $id < 3 + count($calls); $id++) {
      $this->assertArrayHasKey($id, $responses, $transport->captured);
    }
    return $responses;
  }

}
