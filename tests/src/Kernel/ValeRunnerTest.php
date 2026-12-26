<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\File\Exception\FileException;
use Drupal\Core\File\FileSystem as DrupalFileSystem;
use Drupal\Core\File\FileSystemInterface;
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
    // The reason an author sees names no path. The log has the detail.
    $this->assertSame("Vale could not be run. The site's log has the detail.", $result->reason);
  }

  /**
   * Tests that a failed run and unreadable output are failures.
   */
  public function testFailures(): void {
    $crash = $this->runner()->lint('FAKE_CRASH');
    $this->assertSame(LintResult::FAILED, $crash->status);
    // Vale's own words can name paths on the server, so they are logged and
    // not given as the reason.
    $this->assertSame("Vale failed with exit code 2. The site's log has the detail.", $crash->reason);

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
   * Tests that several values go to one Vale run, each with its own result.
   */
  public function testLintMany(): void {
    $values = [
      'text' => ['text' => "This is very good.\nWe delve, really.", 'extension' => 'md', 'name' => 'node.page.field_text'],
      // A value under the same name is a file of its own.
      'again' => ['text' => 'Really fine.', 'extension' => 'md', 'name' => 'node.page.field_text'],
      'html' => ['text' => "<p>Fine.</p>\nThis is <em>very</em> good.", 'extension' => 'html', 'name' => 'node.page.body'],
      'plain' => ['text' => 'Fine.', 'extension' => 'txt', 'name' => 'node.page.title'],
      // The same text under the same name is linted once.
      'same' => ['text' => 'Really fine.', 'extension' => 'md', 'name' => 'node.page.field_text'],
      'empty' => ['text' => "  \n"],
    ];
    $results = $this->runner()->lintMany($values);

    $this->assertSame(array_keys($values), array_keys($results));
    $this->assertSame(['node.page.field_text.md node.page.field_text.md node.page.body.html node.page.title.txt'], $this->valeRuns());
    $this->assertSame(['Demo.Very', 'Demo.Delve', 'Demo.Really'], array_map(static fn (Alert $alert): string => $alert->rule, $results['text']->alerts));
    $this->assertSame([[2, 13, 16]], array_map(static fn (Alert $alert): array => [$alert->line, $alert->start, $alert->end], $results['html']->alerts));
    $this->assertEquals($results['again'], $results['same']);
    $this->assertTrue($results['empty']->isChecked());

    // The results are cached under the keys lint() uses.
    $this->runner()->lintMany($values);
    $this->runner()->lint('Really fine.', 'md', 'node.page.field_text');
    $this->assertCount(1, $this->valeRuns());

    // Each value gets what a run of its own gives.
    $this->container->get('cache.vale')->deleteAll();
    foreach ($values as $key => $value) {
      $this->assertEquals($this->runner()->lint($value['text'], $value['extension'] ?? 'html', $value['name'] ?? 'text'), $results[$key], $key);
    }

    // A run holds at most 50 values. One left over runs by itself.
    $many = [];
    for ($i = 0; $i < 51; $i++) {
      $many[] = ['text' => "Value $i is very good.", 'extension' => 'txt', 'name' => 'node.page.field_text'];
    }
    $before = count($this->valeRuns());
    $results = $this->runner()->lintMany($many);
    $this->assertCount(51, array_filter($results, static fn (LintResult $result): bool => count($result->alerts) === 1));
    $runs = array_slice($this->valeRuns(), $before);
    $this->assertCount(2, $runs);
    $this->assertCount(50, explode(' ', $runs[0]));
    $this->assertSame('node.page.field_text.txt', $runs[1]);

    // Without Vale, no value is checked.
    $this->setSetting('vale_binary', NULL);
    $results = $this->runner()->lintMany($values);
    $this->assertSame([LintResult::UNAVAILABLE], array_values(array_unique(array_map(static fn (LintResult $result): string => $result->status, $results))));
  }

  /**
   * Tests that a run of several values that fails runs each by itself.
   */
  public function testLintManyFailures(): void {
    $this->config('vale.settings')->set('timeout', 1)->save();
    foreach (['FAKE_CRASH', 'FAKE_TIMEOUT', 'FAKE_GARBAGE', 'FAKE_KILLED', 'FAKE_STRAY'] as $marker) {
      $this->setUpVale();
      $this->container->get('cache.vale')->deleteAll();
      $results = $this->runner()->lintMany([
        'good' => ['text' => 'Very good.', 'extension' => 'txt', 'name' => 'node.page.field_text'],
        'bad' => ['text' => "$marker here.", 'extension' => 'txt', 'name' => 'node.page.field_text'],
        'other' => ['text' => 'Really.', 'extension' => 'txt', 'name' => 'node.page.field_callout'],
      ]);
      $this->assertSame(['Demo.Very'], array_map(static fn (Alert $alert): string => $alert->rule, $results['good']->alerts), $marker);
      $this->assertSame(['Demo.Really'], array_map(static fn (Alert $alert): string => $alert->rule, $results['other']->alerts), $marker);
      // The bad value fails as it does in a run of its own.
      $this->assertEquals($this->runner()->lint("$marker here.", 'txt', 'node.page.field_text'), $results['bad'], $marker);
      $this->assertSame([
        'node.page.field_text.txt node.page.field_text.txt node.page.field_callout.txt',
        'node.page.field_text.txt',
        'node.page.field_text.txt',
        'node.page.field_callout.txt',
        // A failure is not cached, so the comparison above runs again.
        ...($results['bad']->isChecked() ? [] : ['node.page.field_text.txt']),
      ], $this->valeRuns(), $marker);
    }

    // A name too long for a file name cannot be written, so each text runs
    // by itself.
    $this->setUpVale();
    $this->container->get('cache.vale')->deleteAll();
    $long = str_repeat('a', 300);
    $results = $this->runner()->lintMany([
      'good' => ['text' => 'Very good.', 'extension' => 'txt', 'name' => 'node.page.field_text'],
      'long' => ['text' => 'Really.', 'extension' => 'txt', 'name' => $long],
    ]);
    $this->assertSame(['Demo.Very'], array_map(static fn (Alert $alert): string => $alert->rule, $results['good']->alerts));
    $this->assertSame(['Demo.Really'], array_map(static fn (Alert $alert): string => $alert->rule, $results['long']->alerts));
    $this->assertSame(['node.page.field_text.txt', $long . '.txt'], $this->valeRuns());

    // When no directory can be made for the files, each value runs by
    // itself.
    $this->setUpVale();
    $this->container->get('cache.vale')->deleteAll();
    $this->setSetting('file_temp_path', $this->valeDirectory . '/missing');
    // The file system reads the setting when it is made.
    $this->container->set('file_system', NULL);
    $results = $this->freshRunner()->lintMany([
      'good' => ['text' => 'Very good.', 'extension' => 'txt', 'name' => 'node.page.field_text'],
      'other' => ['text' => 'Really.', 'extension' => 'txt', 'name' => 'node.page.field_callout'],
    ]);
    $this->assertSame($this->valeDirectory . '/missing', $this->container->get('file_system')->getTempDirectory());
    $this->assertSame(['Demo.Very'], array_map(static fn (Alert $alert): string => $alert->rule, $results['good']->alerts));
    $this->assertSame(['Demo.Really'], array_map(static fn (Alert $alert): string => $alert->rule, $results['other']->alerts));
    $this->assertSame(['node.page.field_text.txt', 'node.page.field_callout.txt'], $this->valeRuns());
  }

  /**
   * Tests that the results survive files that cannot be removed.
   */
  public function testLintManyCleanupFailure(): void {
    // This file system cannot remove anything until the test is done.
    $file_system = new class($this->container->get('stream_wrapper_manager'), $this->container->get('settings')) extends DrupalFileSystem {

      /**
       * The paths it was asked to remove.
       *
       * @var string[]
       */
      public array $kept = [];

      /**
       * Whether it removes paths again.
       */
      public bool $removes = FALSE;

      /**
       * {@inheritdoc}
       */
      public function deleteRecursive($path, ?callable $callback = NULL) {
        if ($this->removes) {
          return parent::deleteRecursive($path, $callback);
        }
        $this->kept[] = $path;
        throw new FileException("Failed to unlink file '$path'.");
      }

      /**
       * Removes the paths it kept.
       */
      public function clean(): void {
        $this->removes = TRUE;
        foreach ($this->kept as $path) {
          $this->deleteRecursive($path);
        }
      }

    };
    $this->container->set('file_system', $file_system);
    $results = $this->freshRunner()->lintMany([
      'good' => ['text' => 'Very good.', 'extension' => 'txt', 'name' => 'node.page.field_text'],
      'other' => ['text' => 'Really.', 'extension' => 'txt', 'name' => 'node.page.field_callout'],
    ]);
    $this->assertSame(['Demo.Very'], array_map(static fn (Alert $alert): string => $alert->rule, $results['good']->alerts));
    $this->assertSame(['Demo.Really'], array_map(static fn (Alert $alert): string => $alert->rule, $results['other']->alerts));
    $this->assertSame(['node.page.field_text.txt node.page.field_callout.txt'], $this->valeRuns());

    // A run that fails is still tried again one value at a time.
    $this->setUpVale();
    $this->container->get('cache.vale')->deleteAll();
    $results = $this->freshRunner()->lintMany([
      'good' => ['text' => 'Very good.', 'extension' => 'txt', 'name' => 'node.page.field_text'],
      'bad' => ['text' => 'FAKE_CRASH here.', 'extension' => 'txt', 'name' => 'node.page.field_callout'],
    ]);
    $this->assertSame(['Demo.Very'], array_map(static fn (Alert $alert): string => $alert->rule, $results['good']->alerts));
    $this->assertFalse($results['bad']->isChecked());
    $this->assertSame([
      'node.page.field_text.txt node.page.field_callout.txt',
      'node.page.field_text.txt',
      'node.page.field_callout.txt',
    ], $this->valeRuns());
    $this->assertCount(2, $file_system->kept);
    $file_system->clean();
  }

  /**
   * Tests that a value a section names exactly runs by itself.
   *
   * Vale matches a section against the path it is given. A file in a
   * directory would not match a section that names the bare file, so such a
   * value goes to Vale on standard input, as lint() sends it.
   */
  public function testLintManyExactSection(): void {
    file_put_contents($this->valeDirectory . '/.vale.ini', "\n[node.page.field_exact.txt]\nLang = fr\n", FILE_APPEND);
    // A package's settings are matched the same way, even when the file
    // starts with a byte order mark.
    mkdir($this->valeDirectory . '/styles/.vale-config');
    file_put_contents($this->valeDirectory . '/styles/.vale-config/0-Package.ini', "\xEF\xBB\xBF[node.page.field_package.txt]\nDemo.Very = NO\n");
    $results = $this->runner()->lintMany([
      'exact' => ['text' => 'Très beau.', 'extension' => 'txt', 'name' => 'node.page.field_exact'],
      'text' => ['text' => 'Très very.', 'extension' => 'txt', 'name' => 'node.page.field_text'],
      'callout' => ['text' => 'Really.', 'extension' => 'md', 'name' => 'node.page.field_callout'],
      'package' => ['text' => 'Really.', 'extension' => 'txt', 'name' => 'node.page.field_package'],
    ]);
    $this->assertSame(['Demo.Tres'], array_map(static fn (Alert $alert): string => $alert->rule, $results['exact']->alerts));
    $this->assertSame(['Demo.Very'], array_map(static fn (Alert $alert): string => $alert->rule, $results['text']->alerts));
    $this->assertSame(['node.page.field_text.txt node.page.field_callout.md', 'node.page.field_exact.txt', 'node.page.field_package.txt'], $this->valeRuns());

    // With no configuration to read, no file is read as its name.
    $this->setSetting('vale_config', NULL);
    $this->assertFalse($this->container->get('vale.environment')->readsPathAsName('/tmp/0/text.txt', 'text.txt'));
  }

  /**
   * Tests that a section with a set in its name does not stop batches.
   */
  public function testLintManySectionWithSet(): void {
    file_put_contents($this->valeDirectory . '/.vale.ini', "\n[*.field_[ab].txt]\nDemo.Very = NO\n", FILE_APPEND);
    $this->runner()->lintMany([
      'text' => ['text' => 'Very.', 'extension' => 'txt', 'name' => 'node.page.field_text'],
      'callout' => ['text' => 'Really.', 'extension' => 'md', 'name' => 'node.page.field_callout'],
    ]);
    $this->assertSame(['node.page.field_text.txt node.page.field_callout.md'], $this->valeRuns());
  }

  /**
   * Tests that nothing is linted as a file when Vale may skip files.
   *
   * Vale leaves a file it skips out of its output, as it does a file without
   * alerts, but it never skips standard input.
   */
  public function testLintManyIgnoredPaths(): void {
    $ini = (string) file_get_contents($this->valeDirectory . '/.vale.ini');
    file_put_contents($this->valeDirectory . '/.vale.ini', "IgnoredPaths = **\n" . $ini);
    $this->runner()->lintMany([
      'text' => ['text' => 'Very.', 'extension' => 'txt', 'name' => 'node.page.field_text'],
      'callout' => ['text' => 'Really.', 'extension' => 'md', 'name' => 'node.page.field_callout'],
    ]);
    $this->assertSame(['node.page.field_text.txt', 'node.page.field_callout.md'], $this->valeRuns());

    // An empty list skips nothing.
    file_put_contents($this->valeDirectory . '/.vale.ini', "IgnoredPaths =\n" . $ini);
    $this->assertTrue($this->container->get('vale.environment')->readsPathAsName('/tmp/0/text.txt', 'text.txt'));
  }

  /**
   * Tests that nothing is linted as a file when a section has a condition.
   */
  public function testLintManyConditionalSection(): void {
    file_put_contents($this->valeDirectory . '/.vale.ini', "\n[node.page.field_text.txt if 1 < 2]\nDemo.Very = NO\n", FILE_APPEND);
    $this->runner()->lintMany([
      'text' => ['text' => 'Very.', 'extension' => 'txt', 'name' => 'node.page.field_text'],
      'callout' => ['text' => 'Really.', 'extension' => 'md', 'name' => 'node.page.field_callout'],
    ]);
    $this->assertSame(['node.page.field_text.txt', 'node.page.field_callout.md'], $this->valeRuns());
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
    $this->assertIsString($requirement['description']);
    $this->assertStringEndsWith('Content is saved without being checked.', $requirement['description']);

    // With fail_closed, the same text is refused instead.
    $this->config('vale.settings')->set('fail_closed', TRUE)->save();
    $requirement = $this->container->get('class_resolver')->getInstanceFromDefinition(ValeRequirements::class)->requirement();
    $this->assertIsString($requirement['description']);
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
    // The description varies by permission, so it is a render array.
    $this->assertIsArray($requirement['description']);
    $this->assertStringContainsString('Its styles hold 3 rules.', (string) $this->container->get('renderer')->renderInIsolation($requirement['description']));

    // The hook gives the severity as an enum.
    $hooks = $this->container->get('class_resolver')->getInstanceFromDefinition(ValeRequirements::class);
    $this->assertSame(RequirementSeverity::OK, $hooks->runtime()['vale']['severity']);
    $this->setSetting('vale_binary', NULL);
    $this->assertSame(RequirementSeverity::Warning, $hooks->runtime()['vale']['severity']);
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

    // A rule's own YES overrides "Vale = NO".
    file_put_contents($ini, "StylesPath = styles\n\n[*]\nBasedOnStyles = Vale, Demo\nVale = NO\nVale.Spelling = YES\n");
    $this->assertSame(['Vale.Spelling'], array_values(preg_grep('/^Vale\\./', array_keys($this->freshEnvironment()->rules())) ?: []));

    // A section's "Vale = YES" overrides a global NO for the rule.
    file_put_contents($ini, "StylesPath = styles\n\n[*]\nBasedOnStyles = Demo\nVale.Spelling = NO\n\n[*.md]\nVale = YES\n");
    $this->assertSame(['Vale.Repetition', 'Vale.Spelling'], array_values(preg_grep('/^Vale\\./', array_keys($this->freshEnvironment()->rules())) ?: []));

    // A global NO for the rule overrides a section's BasedOnStyles.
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
   * @param string|null $root
   *   The web root, or NULL for the test site's.
   *
   * @return \Drupal\vale\ValeEnvironment
   *   The environment.
   */
  protected function freshEnvironment(?string $root = NULL): ValeEnvironment {
    return new ValeEnvironment(
      $this->container->get('cache.vale'),
      $this->container->get('config.factory'),
      $this->container->get('datetime.time'),
      $this->container->get('file_url_generator'),
      $root ?? $this->root,
      $this->container->get('file_system'),
      $this->container->get('language_manager'),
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
      $this->container->get('file_url_generator'),
      $this->root,
      $this->container->get('file_system'),
      $this->container->get('language_manager'),
    );
    return new ValeRunner(
      $environment,
      $this->container->get('cache.vale'),
      $this->container->get('config.factory'),
      $this->container->get('datetime.time'),
      $this->container->get('logger.channel.vale'),
    );
  }

  /**
   * Writes a stand-in for Vale's browser build.
   *
   * @param string $directory
   *   The directory to write it to.
   * @param string|null $version
   *   The version its module names, or NULL for none.
   * @param int $padding
   *   How many bytes come before the version.
   */
  protected function writeWasm(string $directory, ?string $version, int $padding = 0): void {
    if (!is_dir($directory)) {
      mkdir($directory, 0777, TRUE);
    }
    // Go writes the build's details into the module as lines like these.
    $details = $version === NULL ? '' : "path\tgithub.com/vale-cli/vale/v3/cmd/vale\nmod\tgithub.com/vale-cli/vale/v3\tv$version\t\nbuild\tGOOS=js\n";
    file_put_contents($directory . '/vale.wasm', "\0asm" . str_repeat("\0", $padding) . $details . "\0");
    file_put_contents($directory . '/wasm_exec.js', '// Go.');
  }

  /**
   * Points the site at a binary that reports a version.
   *
   * @param string $version
   *   The version.
   */
  protected function setBinaryVersion(string $version): void {
    $binary = $this->valeDirectory . '/vale-' . $version;
    file_put_contents($binary, "#!/bin/sh\necho 'vale version $version'\n");
    chmod($binary, 0755);
    $this->setSetting('vale_binary', $binary);
  }

  /**
   * Tests finding the browser build and its version.
   */
  public function testWasm(): void {
    $root = $this->valeDirectory . '/web';
    $this->setBinaryVersion('3.26.0');

    // Nothing is installed, and no setting asks for it.
    $environment = $this->freshEnvironment($root);
    $this->assertSame('libraries/vale', $environment->wasmDirectory());
    $this->assertNull($environment->wasmVersion());
    $this->assertNull($environment->wasmUrls());
    $status = $environment->wasmStatus();
    $this->assertSame(-1, $status['severity']);
    $this->assertSame('Not installed', $status['value']);
    $this->assertStringContainsString('Run vale:install', $status['description']);

    // A setting that names a directory without the files is a warning.
    $this->setSetting('vale_wasm', $this->valeDirectory . '/missing/');
    $status = $this->freshEnvironment($root)->wasmStatus();
    $this->assertSame(1, $status['severity']);
    $this->assertStringContainsString('is not in ' . $this->valeDirectory . '/missing.', $status['description']);
    $this->setSetting('vale_wasm', NULL);

    // The default directory, from the web root. The version is far enough
    // in that it is split across two reads.
    $this->writeWasm($root . '/libraries/vale', '3.26.0', 1048576 - 55);
    $environment = $this->freshEnvironment($root);
    $this->assertSame('3.26.0', $environment->wasmVersion());
    $this->assertSame([
      'module' => base_path() . 'libraries/vale/vale.wasm?v=3.26.0',
      'loader' => base_path() . 'libraries/vale/wasm_exec.js?v=3.26.0',
    ], $environment->wasmUrls());
    $this->assertSame([
      'severity' => 0,
      'value' => '3.26.0',
      'description' => 'Using the browser build in libraries/vale.',
    ], $environment->wasmStatus());

    // Without PHP's zip extension, browsers get no styles, so no build.
    $no_zip = new class(
      $this->container->get('cache.vale'),
      $this->container->get('config.factory'),
      $this->container->get('datetime.time'),
      $this->container->get('file_url_generator'),
      $root,
      $this->container->get('file_system'),
      $this->container->get('language_manager'),
    ) extends ValeEnvironment {

      /**
       * {@inheritdoc}
       */
      public function zipAvailable(): bool {
        return FALSE;
      }

    };
    $this->assertTrue($environment->zipAvailable());
    $this->assertNull($no_zip->wasmUrls());
    $this->assertSame([
      'severity' => 1,
      'value' => '3.26.0',
      'description' => 'Using the browser build in libraries/vale. PHP has no zip extension, so text is not checked in the browser.',
    ], $no_zip->wasmStatus());

    // The version is cached until the module changes.
    $this->writeWasm($root . '/libraries/vale', '3.27.0');
    $this->assertSame('3.27.0', $this->freshEnvironment($root)->wasmVersion());

    // An absolute path under the web root is served from it.
    $this->setSetting('vale_wasm', $root . '/libraries/vale');
    $this->assertSame(base_path() . 'libraries/vale/vale.wasm?v=3.27.0', $this->freshEnvironment($root)->wasmUrls()['module'] ?? NULL);

    // A build at another version than the binary is a warning.
    $status = $this->freshEnvironment($root)->wasmStatus();
    $this->assertSame(1, $status['severity']);
    $this->assertSame('3.27.0', $status['value']);
    $this->assertStringContainsString('The binary is Vale 3.26.0.', $status['description']);

    // So is one outside the web root, which browsers cannot load.
    $this->writeWasm($this->valeDirectory . '/outside', '3.26.0');
    $this->setSetting('vale_wasm', $this->valeDirectory . '/outside');
    $environment = $this->freshEnvironment($root);
    $this->assertNull($environment->wasmUrls());
    $this->assertStringContainsString('not under the web root', $environment->wasmStatus()['description']);

    // A build older than the first one Vale published.
    $this->writeWasm($root . '/old', '3.25.0');
    $this->setSetting('vale_wasm', 'old');
    $this->setBinaryVersion('3.25.0');
    $status = $this->freshEnvironment($root)->wasmStatus();
    $this->assertSame(1, $status['severity']);
    $this->assertStringContainsString('It needs Vale 3.26.0 or later.', $status['description']);
    $this->assertStringNotContainsString('The binary is', $status['description']);

    // A module that does not name its version.
    $this->writeWasm($root . '/unknown', NULL);
    $this->setSetting('vale_wasm', 'unknown');
    $environment = $this->freshEnvironment($root);
    $this->assertSame(base_path() . 'unknown/vale.wasm', $environment->wasmUrls()['module'] ?? NULL);
    $status = $environment->wasmStatus();
    $this->assertSame(1, $status['severity']);
    $this->assertSame('Unknown', $status['value']);
    $this->assertStringContainsString('does not say which Vale version built it', $status['description']);

    // A stream URI, such as public files.
    $this->writeWasm('public://vale', '3.25.0');
    $this->setSetting('vale_wasm', 'public://vale');
    $urls = $this->freshEnvironment($root)->wasmUrls();
    $this->assertSame($this->container->get('file_url_generator')->generateString('public://vale/vale.wasm') . '?v=3.25.0', $urls['module'] ?? NULL);
  }

  /**
   * Tests the browser build on the status report.
   */
  public function testWasmRequirement(): void {
    $this->setBinaryVersion('3.26.0');
    $this->writeWasm('public://vale', '3.26.0');
    $this->setSetting('vale_wasm', 'public://vale');
    // A built site may have a real browser build in libraries/vale, so the
    // default directory is under an empty web root here.
    $root = $this->valeDirectory . '/web';
    $this->container->get('file_system')->prepareDirectory($root, FileSystemInterface::CREATE_DIRECTORY);
    $this->container->set('vale.environment', $this->freshEnvironment($root));
    $hooks = $this->container->get('class_resolver')->getInstanceFromDefinition(ValeRequirements::class);
    $requirement = $hooks->wasmRequirement();
    $this->assertSame('Vale browser build', (string) $requirement['title']);
    $this->assertSame('3.26.0', $requirement['value']);
    $this->assertSame(0, $requirement['severity']);

    $this->assertSame(RequirementSeverity::OK, $hooks->runtime()['vale_wasm']['severity']);
    $this->setSetting('vale_wasm', NULL);
    $this->assertSame(RequirementSeverity::Info, $hooks->runtime()['vale_wasm']['severity']);
  }

}
