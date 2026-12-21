<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\vale\Alert;
use Drupal\vale\Hook\ValeRequirements;
use Drupal\vale\LintResult;
use Drupal\vale\ValeEnvironment;
use Drupal\vale\ValeRunner;
use Drupal\vale\ValeRunnerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Tests running Vale and reading its results.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class ValeRunnerTest extends KernelTestBase {

  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['vale'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['vale']);
    $this->setUpVale();
  }

  /**
   * Gives the runner service.
   */
  protected function runner(): ValeRunnerInterface {
    return $this->container->get('vale.runner');
  }

  /**
   * Tests that alerts carry the rule, level, message and span.
   */
  public function testAlerts(): void {
    $result = $this->runner()->lint("This is very good.\nWe delve, really.", 'md', 'node.page.field_text');

    $this->assertTrue($result->isChecked());
    $this->assertSame(['node.page.field_text.md'], $this->valeRuns());
    $this->assertSame([
      ['Demo.Very', Alert::ERROR, "Avoid 'very'.", 1, 9, 12, 'very'],
      ['Demo.Delve', Alert::WARNING, "'delve' is an AI tell.", 2, 4, 8, 'delve'],
      ['Demo.Really', Alert::SUGGESTION, "Consider removing 'really'.", 2, 11, 16, 'really'],
    ], array_map(static fn (Alert $alert): array => [
      $alert->rule,
      $alert->level,
      $alert->message,
      $alert->line,
      $alert->start,
      $alert->end,
      $alert->match,
    ], $result->alerts));
    $this->assertSame('Intensifiers weaken prose.', $result->alerts[0]->description);

    // HTML is wrapped in a document, and the lines still match the text.
    $result = $this->runner()->lint("<p>Fine.</p>\nThis is <em>very</em> good.", 'html');
    $this->assertSame([[2, 13, 16]], array_map(static fn (Alert $alert): array => [$alert->line, $alert->start, $alert->end], $result->alerts));

    // Columns count characters, not bytes.
    $result = $this->runner()->lint('Café, naïve and very.');
    $this->assertSame([17, 20], [$result->alerts[0]->start, $result->alerts[0]->end]);
    $this->assertSame('https://example.com/very', $result->alerts[0]->link);
  }

  /**
   * Tests that empty text is a pass without running Vale.
   */
  public function testEmptyText(): void {
    $result = $this->runner()->lint("  \n ");
    $this->assertTrue($result->isChecked());
    $this->assertSame([], $result->alerts);
    $this->assertSame([], $this->valeRuns());
  }

  /**
   * Tests that the extension comes from the text format.
   */
  public function testFormatMapping(): void {
    $this->config('vale.settings')
      ->set('formats', ['docs_markdown' => 'md', 'broken' => 'm d'])
      ->save();
    $runner = $this->runner();

    $this->assertSame('md', $runner->extensionForFormat('docs_markdown'));
    $this->assertSame('html', $runner->extensionForFormat('basic_html'));
    $this->assertSame('html', $runner->extensionForFormat(NULL));
    $this->assertSame('html', $runner->extensionForFormat('broken'));

    $this->config('vale.settings')->set('default_extension', 'txt')->save();
    $this->assertSame('txt', $this->runner()->extensionForFormat('basic_html'));

    $this->runner()->lint('Very.', 'md', 'node.page.field_text');
    $this->runner()->lint('Very.', '../../etc', 'node.page.field_text');
    $this->assertSame(['node.page.field_text.md', 'node.page.field_text.html'], $this->valeRuns());
  }

  /**
   * Tests that text and names reach Vale as data, not as commands.
   */
  public function testMetacharacters(): void {
    $marker = $this->valeDirectory . '/ran';
    $text = "Very \$(touch $marker) `touch $marker` ; touch $marker && echo 'x' \"y\"";
    $result = $this->runner()->lint($text, 'md', "node; touch $marker");

    $this->assertTrue($result->isChecked());
    $this->assertCount(1, $result->alerts);
    $this->assertFileDoesNotExist($marker);
    $this->assertSame(['node__touch_' . str_replace('/', '_', $marker) . '.md'], $this->valeRuns());
  }

  /**
   * Tests that a run past the time limit is a failure, not a pass.
   */
  public function testTimeout(): void {
    $this->config('vale.settings')->set('timeout', 1)->save();
    $result = $this->runner()->lint('FAKE_TIMEOUT');

    $this->assertFalse($result->isChecked());
    $this->assertSame(LintResult::FAILED, $result->status);
    $this->assertStringContainsString('ran out of time', $result->reason);
  }

  /**
   * Tests that a run killed by a signal is a failure, not a pass.
   */
  public function testKilled(): void {
    $result = $this->runner()->lint('FAKE_KILLED');

    $this->assertSame(LintResult::FAILED, $result->status);
    $this->assertStringStartsWith('Vale could not be run:', $result->reason);
  }

  /**
   * Tests that a failed run and unreadable output are failures.
   */
  public function testFailures(): void {
    $crash = $this->runner()->lint('FAKE_CRASH');
    $this->assertSame(LintResult::FAILED, $crash->status);
    $this->assertStringContainsString('Fake failure.', $crash->reason);

    $garbage = $this->runner()->lint('FAKE_GARBAGE');
    $this->assertSame(LintResult::FAILED, $garbage->status);
    $this->assertStringContainsString('could not be read', $garbage->reason);

    // Failures are never cached.
    $this->runner()->lint('FAKE_CRASH');
    $this->assertCount(3, $this->valeRuns());
  }

  /**
   * Tests that results are cached until the configuration changes.
   */
  public function testCache(): void {
    $first = $this->runner()->lint('This is very good.', 'md', 'node.page.field_text');
    $second = $this->runner()->lint('This is very good.', 'md', 'node.page.field_text');
    $this->assertEquals($first, $second);
    $this->assertCount(1, $this->valeRuns());

    // A result that is not stored is linted again next time.
    $this->runner()->lint('Not kept.', 'md', 'node.page.field_text', FALSE);
    $this->runner()->lint('Not kept.', 'md', 'node.page.field_text', FALSE);
    $this->assertCount(3, $this->valeRuns());

    // Another name or another extension is another result.
    $this->runner()->lint('This is very good.', 'md', 'node.page.field_callout');
    $this->runner()->lint('This is very good.', 'html', 'node.page.field_text');
    $this->assertCount(5, $this->valeRuns());

    // A changed style file changes the fingerprint. The fingerprint is
    // worked out once per request, so new services stand in for a new
    // request.
    file_put_contents($this->valeDirectory . '/styles/Demo/Very.yml', "\n# Edited.\n", FILE_APPEND);
    $this->freshRunner()->lint('This is very good.', 'md', 'node.page.field_text');
    $this->assertCount(6, $this->valeRuns());

    // So does a changed .vale.ini.
    file_put_contents($this->valeDirectory . '/.vale.ini', "\n# Edited.\n", FILE_APPEND);
    $this->freshRunner()->lint('This is very good.', 'md', 'node.page.field_text');
    $this->assertCount(7, $this->valeRuns());

    // An unchanged configuration still hits the cache in a new request.
    $this->freshRunner()->lint('This is very good.', 'md', 'node.page.field_text');
    $this->assertCount(7, $this->valeRuns());
  }

  /**
   * Tests the results when Vale is not set up.
   */
  public function testUnavailable(): void {
    $this->setSetting('vale_binary', NULL);
    $result = $this->runner()->lint('Very.');
    $this->assertSame(LintResult::UNAVAILABLE, $result->status);
    $this->assertStringContainsString('vale_binary', $result->reason);

    $this->setSetting('vale_binary', $this->valeDirectory . '/.vale.ini');
    $this->assertStringContainsString('not executable', $this->runner()->lint('Very.')->reason);

    $this->setUpVale();
    $this->setSetting('vale_config', NULL);
    $this->assertStringContainsString("\$settings['vale_config']", $this->runner()->lint('Very.')->reason);
    $this->setSetting('vale_config', $this->valeDirectory . '/missing.ini');
    $this->assertStringContainsString('cannot be read', $this->runner()->lint('Very.')->reason);
    $this->assertSame([], $this->valeRuns());

    $requirement = $this->container->get('class_resolver')->getInstanceFromDefinition(ValeRequirements::class)->requirement();
    $this->assertFalse($requirement['severity']);
    $this->assertSame('Not available', $requirement['value']);
    $this->assertStringEndsWith('Content is saved without being checked.', $requirement['description']);

    // With fail_closed, the same text is refused instead.
    $this->config('vale.settings')->set('fail_closed', TRUE)->save();
    $requirement = $this->container->get('class_resolver')->getInstanceFromDefinition(ValeRequirements::class)->requirement();
    $this->assertStringEndsWith('Saves of text checked with Vale are refused until this is fixed.', $requirement['description']);
  }

  /**
   * Tests the rule catalogue and the status report.
   */
  public function testEnvironment(): void {
    $environment = $this->container->get('vale.environment');
    $this->assertSame('0.0.0-fake', $environment->version());
    $this->assertSame([$this->valeDirectory . '/styles'], $environment->stylesPaths());

    $rules = $environment->rules();
    $this->assertSame(['Demo.Delve', 'Demo.Really', 'Demo.Very'], array_keys($rules));
    $this->assertSame([
      'level' => Alert::ERROR,
      'message' => "Avoid '%s'.",
      'description' => 'Intensifiers weaken prose.',
      'link' => 'https://example.com/very',
    ], $rules['Demo.Very']);

    $requirement = $this->container->get('class_resolver')->getInstanceFromDefinition(ValeRequirements::class)->requirement();
    $this->assertTrue($requirement['severity']);
    $this->assertSame('0.0.0-fake', $requirement['value']);
    $this->assertStringContainsString('Its styles hold 3 rules.', $requirement['description']);

    // Both hooks give the enum where it exists, and the integer before it.
    // The legacy hook says nothing outside the runtime phase.
    $this->container->get('module_handler')->loadInclude('vale', 'install');
    $this->assertSame([], vale_requirements('install'));
    $this->assertSame(enum_exists(RequirementSeverity::class) ? RequirementSeverity::OK : 0, vale_requirements('runtime')['vale']['severity']);
    if (class_exists(RequirementSeverity::class)) {
      $hooks = $this->container->get('class_resolver')->getInstanceFromDefinition(ValeRequirements::class);
      $this->assertSame(RequirementSeverity::OK, $hooks->runtime()['vale']['severity']);
    }
    $this->setSetting('vale_binary', NULL);
    $this->assertSame(enum_exists(RequirementSeverity::class) ? RequirementSeverity::Warning : 1, vale_requirements('runtime')['vale']['severity']);
  }

  /**
   * Tests that a probe that failed is tried again, not cached.
   */
  public function testFailedProbesNotCached(): void {
    $environment = $this->container->get('vale.environment');
    // Setting up Vale has already probed it.
    $this->container->get('cache.vale')->deleteAll();
    // Symfony's Process passes $_ENV on to Vale.
    $_ENV['FAKE_PROBE_FAIL'] = '1';
    try {
      $this->assertNull($environment->version());
      $this->assertSame([], $environment->stylesPaths());
    }
    finally {
      unset($_ENV['FAKE_PROBE_FAIL']);
    }
    $this->assertSame('0.0.0-fake', $environment->version());
    $this->assertSame([$this->valeDirectory . '/styles'], $environment->stylesPaths());
  }

  /**
   * Tests probes that run out of time.
   */
  public function testSlowProbes(): void {
    $this->config('vale.settings')->set('timeout', 1)->save();
    $this->container->get('cache.vale')->deleteAll();
    $environment = $this->freshEnvironment();
    // Symfony's Process passes $_ENV on to Vale.
    $_ENV['FAKE_PROBE_SLOW'] = '1';
    try {
      $this->assertNull($environment->version());
      $this->assertSame([], $environment->stylesPaths());
      $status = $environment->status();
      $this->assertFalse($status['available']);
      $this->assertStringStartsWith('The binary set in settings.php did not report a Vale version.', $status['description']);
    }
    finally {
      unset($_ENV['FAKE_PROBE_SLOW']);
    }
    $this->assertSame('0.0.0-fake', $this->freshEnvironment()->version());
  }

  /**
   * Tests that style files that are not rules are skipped.
   */
  public function testRulesSkipOtherFiles(): void {
    $styles = $this->valeDirectory . '/styles';
    mkdir($styles . '/config');
    file_put_contents($styles . '/config/Vocab.yml', "level: error\n");
    file_put_contents($styles . '/Demo/Broken.yml', "level: [\n");
    file_put_contents($styles . '/Demo/Plain.yml', "Just text.\n");
    file_put_contents($styles . '/Demo/Odd.yml', "level: loud\nmessage: Odd.\n");
    $this->container->get('cache.vale')->deleteAll();

    $rules = $this->freshEnvironment()->rules();
    $this->assertSame(['Demo.Delve', 'Demo.Odd', 'Demo.Really', 'Demo.Very'], array_keys($rules));
    // An unknown level falls back to a warning.
    $this->assertSame(Alert::WARNING, $rules['Demo.Odd']['level']);
  }

  /**
   * Tests that Vale's built-in rules are listed when the site turns them on.
   */
  public function testBuiltInRules(): void {
    $ini = $this->valeDirectory . '/.vale.ini';
    // The Demo fixture is not based on the Vale style.
    $this->assertArrayNotHasKey('Vale.Spelling', $this->freshEnvironment()->rules());

    // Without a vocabulary, Vale.Terms and Vale.Avoid have nothing to check.
    file_put_contents($ini, "StylesPath = styles\n\n[*]\nBasedOnStyles = Vale, Demo\n");
    $rules = $this->freshEnvironment()->rules();
    $this->assertSame(['Demo.Delve', 'Demo.Really', 'Demo.Very', 'Vale.Repetition', 'Vale.Spelling'], array_keys($rules));
    $this->assertSame(Alert::ERROR, $rules['Vale.Spelling']['level']);
    $this->assertSame("Did you really mean '%s'?", $rules['Vale.Spelling']['message']);
    $this->assertNotSame('', $rules['Vale.Spelling']['description']);
    $this->assertStringStartsWith('https://', $rules['Vale.Spelling']['link']);

    // A section that is based on the style counts, and so does a vocabulary.
    file_put_contents($ini, "StylesPath = styles\nVocab = House\n\n[*]\nBasedOnStyles = Demo\n\n[*.md]\nBasedOnStyles = Vale\n");
    $this->assertSame(['Vale.Avoid', 'Vale.Repetition', 'Vale.Spelling', 'Vale.Terms'], array_values(preg_grep('/^Vale\\./', array_keys($this->freshEnvironment()->rules())) ?: []));

    // A rule turned on by name is listed without the style.
    file_put_contents($ini, "StylesPath = styles\n\n[*]\nBasedOnStyles = Demo\nVale.Repetition = YES\nVale.Spelling = NO\n");
    $this->assertSame(['Vale.Repetition'], array_values(preg_grep('/^Vale\\./', array_keys($this->freshEnvironment()->rules())) ?: []));

    // A rule set to NO is not listed, even where the style is used.
    file_put_contents($ini, "StylesPath = styles\n\n[*]\nBasedOnStyles = Vale, Demo\nVale.Spelling = NO\n");
    $this->assertSame(['Vale.Repetition'], array_values(preg_grep('/^Vale\\./', array_keys($this->freshEnvironment()->rules())) ?: []));

    // A rule set to NO in one section is listed when another runs it.
    file_put_contents($ini, "StylesPath = styles\n\n[*]\nBasedOnStyles = Demo\n\n[*.txt]\nBasedOnStyles = Vale\nVale.Spelling = NO\n\n[*.md]\nBasedOnStyles = Vale\n");
    $this->assertSame(['Vale.Repetition', 'Vale.Spelling'], array_values(preg_grep('/^Vale\\./', array_keys($this->freshEnvironment()->rules())) ?: []));

    // "Vale = NO" turns the style off, even in a section based on it.
    file_put_contents($ini, "StylesPath = styles\n\n[*]\nBasedOnStyles = Demo\nVale = NO\n\n[*.md]\nBasedOnStyles = Vale\n");
    $this->assertSame([], array_values(preg_grep('/^Vale\\./', array_keys($this->freshEnvironment()->rules())) ?: []));

    // A rule's own YES wins over "Vale = NO".
    file_put_contents($ini, "StylesPath = styles\n\n[*]\nBasedOnStyles = Vale, Demo\nVale = NO\nVale.Spelling = YES\n");
    $this->assertSame(['Vale.Spelling'], array_values(preg_grep('/^Vale\\./', array_keys($this->freshEnvironment()->rules())) ?: []));

    // A section's "Vale = YES" wins over a global NO for the rule.
    file_put_contents($ini, "StylesPath = styles\n\n[*]\nBasedOnStyles = Demo\nVale.Spelling = NO\n\n[*.md]\nVale = YES\n");
    $this->assertSame(['Vale.Repetition', 'Vale.Spelling'], array_values(preg_grep('/^Vale\\./', array_keys($this->freshEnvironment()->rules())) ?: []));

    // A global NO for the rule wins over a section's BasedOnStyles.
    file_put_contents($ini, "StylesPath = styles\n\n[*]\nBasedOnStyles = Demo\nVale.Spelling = NO\n\n[*.md]\nBasedOnStyles = Vale\n");
    $this->assertSame(['Vale.Repetition'], array_values(preg_grep('/^Vale\\./', array_keys($this->freshEnvironment()->rules())) ?: []));

    // "Vale = YES" turns the style on without BasedOnStyles.
    file_put_contents($ini, "StylesPath = styles\n\n[*]\nBasedOnStyles = Demo\nVale = YES\n");
    $this->assertSame(['Vale.Repetition', 'Vale.Spelling'], array_values(preg_grep('/^Vale\\./', array_keys($this->freshEnvironment()->rules())) ?: []));

    // A Vale rule this module does not know is listed when it is named.
    file_put_contents($ini, "StylesPath = styles\n\n[*]\nBasedOnStyles = Demo\nVale.Future = YES\nVale.Past = NO\n");
    $rules = $this->freshEnvironment()->rules();
    $this->assertSame(['Vale.Future'], array_values(preg_grep('/^Vale\\./', array_keys($rules)) ?: []));
    $this->assertSame(['level' => Alert::ERROR, 'message' => '', 'description' => '', 'link' => ''], $rules['Vale.Future']);
  }

  /**
   * Tests that rules built while Vale cannot list them are not cached.
   */
  public function testRulesNotCachedWithoutListing(): void {
    // Only built-in rules and no style files, so the fingerprint is the same
    // whether the listing fails or not.
    (new Filesystem())->remove($this->valeDirectory . '/styles');
    file_put_contents($this->valeDirectory . '/.vale.ini', "[*]\nBasedOnStyles = Vale\n");
    $this->container->get('cache.vale')->deleteAll();
    $environment = $this->freshEnvironment();
    // The version is cached before the listing fails.
    $environment->version();
    // Symfony's Process passes $_ENV on to Vale.
    $_ENV['FAKE_PROBE_FAIL'] = '1';
    try {
      $failed = $this->freshEnvironment()->rules();
    }
    finally {
      unset($_ENV['FAKE_PROBE_FAIL']);
    }
    $this->assertSame([], $failed);
    $recovered = $this->freshEnvironment()->rules();
    $this->assertSame(['Vale.Repetition', 'Vale.Spelling'], array_keys($recovered));
  }

  /**
   * Tests that Vale is not run while it is not set up.
   */
  public function testProcessUnavailable(): void {
    $this->setSetting('vale_binary', NULL);
    $this->expectException(\LogicException::class);
    $this->freshEnvironment()->process(['ls-config']);
  }

  /**
   * Gives a Vale environment with nothing remembered in memory.
   *
   * @return \Drupal\vale\ValeEnvironment
   *   The environment.
   */
  protected function freshEnvironment(): ValeEnvironment {
    return new ValeEnvironment(
      $this->container->get('cache.vale'),
      $this->container->get('config.factory'),
      $this->container->get('datetime.time'),
    );
  }

  /**
   * Tests a styles directory that is missing on this server.
   *
   * The styles paths are cached in a bin all servers share, so a server can
   * read a path it does not have. The missing path is skipped, and Vale still
   * runs, rather than the save failing with an error page.
   */
  public function testMissingStylesDirectory(): void {
    $environment = $this->container->get('vale.environment');
    $this->assertSame([$this->valeDirectory . '/styles'], $environment->stylesPaths());
    rename($this->valeDirectory . '/styles', $this->valeDirectory . '/moved');

    $result = $this->freshRunner()->lint('This is very good.');
    $this->assertTrue($result->isChecked());
    rename($this->valeDirectory . '/moved', $this->valeDirectory . '/styles');
  }

  /**
   * Builds a runner with its own environment, as a new request would.
   */
  protected function freshRunner(): ValeRunnerInterface {
    $environment = new ValeEnvironment(
      $this->container->get('cache.vale'),
      $this->container->get('config.factory'),
      $this->container->get('datetime.time'),
    );
    return new ValeRunner(
      $environment,
      $this->container->get('cache.vale'),
      $this->container->get('config.factory'),
      $this->container->get('datetime.time'),
      $this->container->get('logger.channel.vale'),
    );
  }

}
