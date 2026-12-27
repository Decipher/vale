<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Composer\InstalledVersions;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vale\Alert;
use Drupal\vale_ai\RewriteException;
use Drupal\vale_ai\Rewriter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the service that has a model rewrite a text.
 *
 * The rewrites come from the scripted provider in vale_ai_test, so no real
 * model is called. Vale does not run: each test gives the alerts itself.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class RewriterTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'key', 'system', 'user', 'vale', 'vale_ai'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // No AI release installs on every core that vale supports, so a build
    // adds the AI module only where it can.
    if (!InstalledVersions::isInstalled('drupal/ai')) {
      $this->markTestSkipped('The AI module is not installed.');
    }
    parent::setUp();
  }

  /**
   * Gives the rewriter.
   */
  private function rewriter(): Rewriter {
    return $this->container->get('vale_ai.rewriter');
  }

  /**
   * Sets up the scripted model, and what it answers.
   *
   * @param list<string> $answers
   *   What the model answers to each request, in turn.
   */
  private function script(array $answers): void {
    // The AI module's test providers are not in every build.
    if (!$this->container->get('extension.list.module')->exists('ai_test')) {
      $this->markTestSkipped("The AI module's test provider is not in this build.");
    }
    if (!$this->container->get('module_handler')->moduleExists('vale_ai_test')) {
      $this->enableModules(['ai_test', 'vale_ai_test']);
      $this->installConfig(['ai']);
      $this->config('ai.settings')->set('default_providers.chat', ['provider_id' => 'vale_scripted', 'model_id' => 'rewriter'])->save();
    }
    $state = $this->container->get('state');
    $state->set('vale_ai_test.answers', $answers);
    $state->set('vale_ai_test.prompts', []);
  }

  /**
   * Gives the prompts the model was sent since the last script().
   *
   * @return list<string>
   *   The prompts.
   */
  private function prompts(): array {
    return array_values($this->container->get('state')->get('vale_ai_test.prompts', []));
  }

  /**
   * Gives an alert for each word given.
   *
   * @return list<\Drupal\vale\Alert>
   *   The alerts.
   */
  private function alerts(string ...$words): array {
    return array_map(static fn (string $word): Alert => new Alert('Demo.Word', Alert::ERROR, "Avoid '$word'.", 1, 1, 2, $word), array_values($words));
  }

  /**
   * Gives a check that finds an alert for each "very" in a text.
   *
   * @return \Closure(string): (list<\Drupal\vale\Alert>|null)
   *   The check. It cannot check a text that holds "CRASH".
   */
  private function check(): \Closure {
    return fn (string $text): ?array => str_contains($text, 'CRASH') ? NULL : $this->alerts(...array_fill(0, substr_count($text, 'very'), 'very'));
  }

  /**
   * Catches the failure of a call.
   *
   * @param callable(): mixed $call
   *   The call.
   */
  private function failure(callable $call): RewriteException {
    try {
      $call();
    }
    catch (RewriteException $e) {
      return $e;
    }
    $this->fail('The call did not fail.');
  }

  /**
   * The model is sent the text, its alerts and the markup to keep.
   */
  public function testRewrite(): void {
    $this->script(['  This is good.  ']);
    $this->assertTrue($this->rewriter()->hasModel());
    $alerts = [...$this->alerts('very', 'very'), new Alert('Demo.Long', Alert::WARNING, 'Too long.', 1, 1, 2)];
    $this->assertSame('This is good.', $this->rewriter()->rewrite('This is very, very good.', $alerts, 'html'));
    $prompt = implode("\n\n", [
      'Rewrite the text below so that it follows the style rules it breaks. Keep its meaning, its language and its HTML markup. Reply with the rewritten text only.',
      "The rules it breaks:\n- \"very\": Avoid 'very'.\n- Too long.",
      "The text:\nThis is very, very good.",
    ]);
    $this->assertSame([$prompt], $this->prompts());

    // Vale reads "htm" as HTML too.
    $this->script(['Again.']);
    $this->rewriter()->rewrite('Very.', $this->alerts('very'), 'htm');
    $this->assertStringContainsString('its HTML markup', implode('', $this->prompts()));

    // A markup it does not know is read as plain text.
    $this->script(['Again.']);
    $this->rewriter()->rewrite('Very.', $this->alerts('very'), 'rtf');
    $this->assertStringContainsString('its plain text markup', implode('', $this->prompts()));
  }

  /**
   * A code fence that a model puts around its whole answer is left out.
   */
  public function testFence(): void {
    foreach (["```\nGood.\n```", "```markdown\nGood.\n```\n", "~~~~ md\r\nGood.\r\n~~~~", "```\nGood.\n````", "```\nGood.\n  ```"] as $answer) {
      $this->script([$answer]);
      $this->assertSame('Good.', $this->rewriter()->rewrite('Very.', $this->alerts('very'), 'md'));
    }
    $this->script(["```\n\n```"]);
    $this->assertSame(RewriteException::EMPTY, $this->failure(fn (): string => $this->rewriter()->rewrite('Very.', $this->alerts('very'), 'md'))->reason);
    // One inside the answer stays, and so do two that start and end it.
    foreach (["Good.\n```\na\n```", "```\na\n```\nGood.\n```\nb\n```", "```\na\n  ```\nGood.\n  ```\nb\n```", "```\na\n~~~"] as $answer) {
      $this->script([$answer]);
      $this->assertSame($answer, $this->rewriter()->rewrite('Very.', $this->alerts('very'), 'md'));
    }
    // A line with a word after the fence closes nothing, so it is content.
    $this->script(["```\nGood.\n```js\na\n```"]);
    $this->assertSame("Good.\n```js\na", $this->rewriter()->rewrite('Very.', $this->alerts('very'), 'md'));
    // So does one that the text has.
    $this->script(["```\ngood\n```"]);
    $this->assertSame("```\ngood\n```", $this->rewriter()->rewrite("```\nvery\n```", $this->alerts('very'), 'md'));
  }

  /**
   * Tags are taken out of HTML the way the editing form takes them out.
   *
   * The cases are those of withoutTags() in tests/js/vale-text.test.js.
   */
  public function testWithoutTags(): void {
    foreach ([
      'This is good.' => 'This is good.',
      '<p>This is <em>good</em>.</p>' => 'This is good.',
      'This is good.</div><!-- a > b -->' => 'This is good.',
      'This <a title="0 > 1">is</a> good.' => 'This is good.',
      'This is <<b>p>good.' => 'This is good.',
      'This is good.<p title="' => 'This is good.',
      'Is 0 < 1 &amp; 2 > 1?' => 'Is 0 < 1 &amp; 2 > 1?',
    ] as $html => $expected) {
      $this->assertSame($expected, Rewriter::withoutTags($html));
    }
    // Tags nested deeper than text ever is give nothing to use.
    $this->assertSame('', Rewriter::withoutTags(str_repeat('<', 30) . 'b>' . str_repeat('p>', 30) . 'good'));
  }

  /**
   * The hosts of a text's web addresses are found.
   */
  public function testHostsIn(): void {
    $this->assertSame([], Rewriter::hostsIn('No address here. Not/this//.'));
    $this->assertSame(
      ['example.com', 'cdn.example.org', 'localhost'],
      Rewriter::hostsIn('<a href="https://Example.com/a?b=1">a</a> http://example.com:8080/ <img src="//cdn.example.org/x.png"> https://localhost/ https://*.evil.test'),
    );
    // A "//" inside a path on this site, or inside another address, is not
    // the start of an address.
    $this->assertSame([], Rewriter::hostsIn('<a href="/guides//example.net/">a</a> [b](/a//example.org) /c//example.com'));
    $this->assertSame(['example.com'], Rewriter::hostsIn('<a href="https://example.com/r?to=https://evil.test/">a</a>'));
    // The host is the one after any user name.
    $this->assertSame(['example.com'], Rewriter::hostsIn('[a](https://user@example.com/) (//example.com)'));
  }

  /**
   * The AI module keeps a link only to a host it is given or has listed.
   */
  public function testHosts(): void {
    $alerts = $this->alerts('very');
    $answer = 'Go <a href="https://example.com/a">here</a> or <a href="https://other.test/">there</a>.';
    // With no hosts, the AI module's own list decides, and it is empty.
    $this->script([$answer, $answer, $answer]);
    $rewrite = $this->rewriter()->rewrite('<p>Very.</p>', $alerts, 'html');
    $this->assertStringNotContainsString('example.com', $rewrite);
    $this->assertStringNotContainsString('other.test', $rewrite);
    // A host that is given is kept, and so is a host on the list.
    $rewrite = $this->rewriter()->rewrite('<p>Very.</p>', $alerts, 'html', hosts: ['example.com']);
    $this->assertStringContainsString('href="https://example.com/a"', $rewrite);
    $this->assertStringNotContainsString('other.test', $rewrite);
    $this->config('ai.settings')->set('allowed_hosts', ['other.test'])->save();
    $rewrite = $this->rewriter()->rewrite('<p>Very.</p>', $alerts, 'html', hosts: ['example.com']);
    $this->assertSame($answer, $rewrite);

    // The AI module can show the address of a link to another host as its
    // text, and keep the link. Given hosts, even none, it takes the address
    // out.
    $this->config('ai.settings')->set('allowed_hosts', [])->set('allowed_hosts_rewrite_links', TRUE)->save();
    $this->script([$answer, $answer]);
    $rewrite = $this->rewriter()->rewrite('<p>Very.</p>', $alerts, 'html', hosts: []);
    $this->assertStringNotContainsString('example.com', $rewrite);
    $this->assertStringNotContainsString('other.test', $rewrite);
    $this->assertStringContainsString('here', $rewrite);
    // With no hosts given, the AI module's settings decide.
    $rewrite = $this->rewriter()->rewrite('<p>Very.</p>', $alerts, 'html');
    $this->assertStringContainsString('href="https://other.test/"', $rewrite);
  }

  /**
   * A rewrite that cannot be had fails with its reason.
   */
  public function testRewriteFailures(): void {
    // The site has no default chat model.
    $this->assertFalse($this->rewriter()->hasModel());
    $failure = $this->failure(fn (): string => $this->rewriter()->rewrite('Very.', $this->alerts('very'), 'txt'));
    $this->assertSame(RewriteException::NO_MODEL, $failure->reason);
    $this->assertSame('the site has no default chat model.', $failure->why());

    $this->script(['FAIL', " \n"]);
    $failure = $this->failure(fn (): string => $this->rewriter()->rewrite('Very.', $this->alerts('very'), 'txt'));
    $this->assertSame([RewriteException::MODEL_FAILED, 'No credit.'], [$failure->reason, $failure->detail]);
    $this->assertSame('the model failed: No credit.', $failure->why());
    $this->assertInstanceOf(\RuntimeException::class, $failure->getPrevious());

    $failure = $this->failure(fn (): string => $this->rewriter()->rewrite('Very.', $this->alerts('very'), 'txt'));
    $this->assertSame(RewriteException::EMPTY, $failure->reason);
    $this->assertSame('the model answered with no text.', $failure->why());

    // The other reasons have their own words.
    $this->assertSame('another guardrail stopped the request: Blocked.', (new RewriteException(RewriteException::STOPPED, 'Blocked.'))->why());
    $this->assertSame('Vale could not check the rewrite.', (new RewriteException(RewriteException::UNCHECKED))->why());
  }

  /**
   * The best of up to two rewrites is kept.
   */
  public function testImprove(): void {
    $text = 'It is very, very good.';
    $first = $this->alerts('very', 'very');

    // A rewrite with no alerts ends the rewriting.
    $this->script(['It is good.', 'Never used.']);
    $result = $this->rewriter()->improve($text, $first, 'txt', $this->check());
    $this->assertSame(['It is good.', [], NULL], [$result->text, $result->alerts, $result->failure]);
    $this->assertCount(1, $this->prompts());

    // A rewrite with alerts is sent back with its own alerts, and the one
    // with the fewest is kept.
    $this->script(['It is very good.', 'It is very, very, very good.', 'Never used.']);
    $result = $this->rewriter()->improve($text, $first, 'txt', $this->check());
    $this->assertSame('It is very good.', $result->text);
    $this->assertCount(1, $result->alerts);
    $this->assertNull($result->failure);
    $this->assertCount(2, $this->prompts());
    $this->assertStringContainsString("The text:\nIt is very good.", $this->prompts()[1]);

    // The text decides whether a rewrite keeps its tags, not the rewrite that
    // was sent back.
    foreach (['<p>It is very, very good.</p>' => '<p>It is good.</p>', $text => 'It is good.'] as $html => $expected) {
      $this->script(['It is very good.', '<p>It is good.</p>']);
      $this->assertSame($expected, $this->rewriter()->improve($html, $first, 'html', $this->check())->text);
      $this->assertCount(2, $this->prompts());
    }

    // No rewrite is better, so the text is as it was.
    $this->script([$text, $text]);
    $result = $this->rewriter()->improve($text, $first, 'txt', $this->check());
    $this->assertSame([$text, $first, NULL], [$result->text, $result->alerts, $result->failure]);

    // A text with no alerts is not sent.
    $this->script(['Never used.']);
    $result = $this->rewriter()->improve('It is good.', [], 'txt', $this->check());
    $this->assertSame('It is good.', $result->text);
    $this->assertSame([], $this->prompts());
  }

  /**
   * The rewriting ends early when a rewrite fails or cannot be checked.
   */
  public function testImproveFailures(): void {
    $text = 'It is very, very good.';
    $first = $this->alerts('very', 'very');

    // The model fails the second time, and the first rewrite is kept.
    $this->script(['It is very good.', 'FAIL']);
    $result = $this->rewriter()->improve($text, $first, 'txt', $this->check());
    $this->assertSame('It is very good.', $result->text);
    $this->assertSame(RewriteException::MODEL_FAILED, $result->failure?->reason);

    // A rewrite that cannot be checked is not used, and no more are had.
    $this->script(['CRASH', 'Never used.']);
    $result = $this->rewriter()->improve($text, $first, 'txt', $this->check());
    $this->assertSame([$text, $first], [$result->text, $result->alerts]);
    $this->assertSame(RewriteException::UNCHECKED, $result->failure?->reason);
    $this->assertCount(1, $this->prompts());
  }

}
