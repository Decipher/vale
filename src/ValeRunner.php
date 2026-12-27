<?php

declare(strict_types=1);

namespace Drupal\vale;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\Exception\FileException;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * Lints text by piping it to the Vale binary.
 *
 * One text goes to Vale on standard input, with --path naming it. The name
 * decides both how Vale reads the text and which .vale.ini sections apply.
 * Several texts go to one run as files in a private temporary directory,
 * one directory for each, so two texts can share a name. A text whose
 * sections would read the file differently from the bare name still goes
 * on standard input, by itself.
 */
class ValeRunner implements ValeRunnerInterface {

  use StringTranslationTrait;

  /**
   * How long a cached result is kept, in seconds.
   *
   * A changed configuration already misses the cache, so this only stops
   * results for text that no longer exists from staying for ever.
   */
  protected const RESULT_LIFETIME = 604800;

  /**
   * The most texts that go to one run of Vale.
   */
  protected const int BATCH_SIZE = 50;

  /**
   * The most bytes of text that go to one run of Vale.
   *
   * A run has the same time limit however many texts it holds. So a run
   * that holds a lot of text is split before it gets near that limit.
   */
  protected const int BATCH_BYTES = 1000000;

  /**
   * Constructs a ValeRunner.
   *
   * @param \Drupal\vale\ValeEnvironment $environment
   *   The Vale environment.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The vale cache bin.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The vale logger channel.
   */
  public function __construct(
    protected ValeEnvironment $environment,
    protected CacheBackendInterface $cache,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function lint(string $text, string $extension = 'html', string $name = 'text', bool $store = TRUE, ?string $langcode = NULL): LintResult {
    $reason = $this->environment->unavailableReason();
    if ($reason !== NULL) {
      return LintResult::unavailable($reason);
    }
    if (trim($text) === '') {
      return LintResult::checked([]);
    }
    $request = $this->request($text, $extension, $name, $langcode);
    if ($cached = $this->cache->get($request['cid'])) {
      return LintResult::checked(array_map(Alert::fromArray(...), $cached->data));
    }
    return $this->runOne($request, $store);
  }

  /**
   * {@inheritdoc}
   */
  public function lintMany(array $values, bool $store = TRUE): array {
    $reason = $this->environment->unavailableReason();
    if ($reason !== NULL) {
      return array_map(static fn (): LintResult => LintResult::unavailable($reason), $values);
    }
    $results = [];
    $requests = [];
    foreach ($values as $key => $value) {
      if (trim($value['text']) === '') {
        $results[$key] = LintResult::checked([]);
        continue;
      }
      $requests[$key] = $this->request($value['text'], $value['extension'] ?? 'html', $value['name'] ?? 'text', $value['langcode'] ?? NULL);
    }
    $ids = array_values(array_unique(array_column($requests, 'cid')));
    $cached = $ids ? $this->cache->getMultiple($ids) : [];
    // The same text under the same name is linted once.
    $pending = [];
    foreach ($requests as $key => $request) {
      if (isset($cached[$request['cid']])) {
        $results[$key] = LintResult::checked(array_map(Alert::fromArray(...), $cached[$request['cid']]->data));
        continue;
      }
      $pending[$request['cid']] ??= $request;
    }
    $linted = $this->runMany($pending, $store);
    $ordered = [];
    foreach (array_keys($values) as $key) {
      $ordered[$key] = $results[$key] ?? $linted[$requests[$key]['cid']];
    }
    return $ordered;
  }

  /**
   * Works out how a text is sent to Vale and cached.
   *
   * @param string $text
   *   The text.
   * @param string $extension
   *   The file extension.
   * @param string $name
   *   The name, without the extension.
   * @param string|null $langcode
   *   The langcode of the text, or NULL for English.
   *
   * @return array{text: string, path: string, html: bool, language: string|null, cid: string}
   *   The text, the name Vale reads it under, whether it is HTML, the
   *   language Vale reads it in, and its cache ID.
   */
  protected function request(string $text, string $extension, string $name, ?string $langcode): array {
    $extension = $this->cleanExtension($extension);
    // ValeCommon.format() in js/vale-common.js makes the same name for the
    // browser build. BrowserParityTest fails when the two differ.
    $name = preg_replace('/[^A-Za-z0-9_.-]/', '_', $name) ?: 'text';
    $path = $name . '.' . $extension;

    // Text read as English keeps the key it had before languages were read,
    // so existing results are still used.
    $language = $langcode === NULL ? NULL : $this->environment->valeLanguage($langcode);
    $key = $this->environment->fingerprint() . "\0" . $path . "\0" . $text;
    return [
      'text' => $text,
      'path' => $path,
      'html' => in_array($extension, ['html', 'htm'], TRUE),
      'language' => $language,
      'cid' => 'lint:' . hash('sha256', $language === NULL ? $key : $language . "\0" . $key),
    ];
  }

  /**
   * Gives what Vale reads for a text.
   *
   * Vale lints only the block content of an HTML document, so a fragment
   * such as "Some <em>text</em>" or untagged text would pass unread. The
   * wrapper starts on a line of its own, so columns are unchanged and every
   * line moves down by one. ValeCommon.input() in js/vale-common.js wraps
   * the text the same way, and ValeCommon.alerts() unwraps it.
   *
   * @param array{text: string, path: string, html: bool, language: string|null, cid: string} $request
   *   The text, as request() gives it.
   *
   * @return string
   *   The input.
   */
  protected function input(array $request): string {
    return $request['html'] ? "<html><body>\n" . $request['text'] . "\n</body></html>\n" : $request['text'];
  }

  /**
   * Lints one text on standard input.
   *
   * @param array{text: string, path: string, html: bool, language: string|null, cid: string} $request
   *   The text, as request() gives it.
   * @param bool $store
   *   Whether to cache the result.
   *
   * @return \Drupal\vale\LintResult
   *   The result.
   */
  protected function runOne(array $request, bool $store): LintResult {
    $language = $request['language'];
    $config = NULL;
    try {
      $config = $language === NULL ? NULL : $this->environment->languageConfigPath($language);
      $process = $this->environment->process([
        '--output=JSON',
        '--minAlertLevel=suggestion',
        '--path=' . $request['path'],
      ], $this->input($request), $config);
      $process->run();
    }
    catch (ProcessTimedOutException) {
      $seconds = $this->environment->timeout();
      return $this->failed(
        'Vale ran out of time after @seconds seconds.',
        ['@seconds' => $seconds],
        (string) $this->formatPlural($seconds, 'Vale ran out of time after 1 second.', 'Vale ran out of time after @count seconds.'),
      );
    }
    catch (ProcessException | \RuntimeException $e) {
      // The message can name paths on the server, so only the log gets it.
      return $this->failed('Vale could not be run: @message', ['@message' => $e->getMessage()], (string) $this->t("Vale could not be run. The site's log has the detail."));
    }
    finally {
      // The language's configuration was written for this run alone.
      $this->environment->removeConfig($config);
    }

    $output = json_decode($process->getOutput(), TRUE);

    // Vale exits with 0 when there are no errors and 1 when there are. Any
    // other code is a failure, which Vale describes in a JSON object of its
    // own.
    if (!in_array($process->getExitCode(), [0, 1], TRUE)) {
      $detail = is_array($output) && is_string($output['Text'] ?? NULL) ? $output['Text'] : trim($process->getErrorOutput());
      $code = (string) $process->getExitCode();
      return $this->failed(
        'Vale failed with exit code @code: @detail',
        ['@code' => $code, '@detail' => $detail],
        // Vale's own words can name paths on the server too.
        (string) $this->t("Vale failed with exit code @code. The site's log has the detail.", ['@code' => $code]),
      );
    }

    $alerts = $this->readAlerts($output);
    if ($alerts === NULL) {
      return $this->failed('Vale gave output that could not be read.', [], (string) $this->t('Vale gave output that could not be read.'));
    }
    return $this->checked($request, $alerts, $store);
  }

  /**
   * Lints texts in as few runs as it can.
   *
   * @param array<string, array{text: string, path: string, html: bool, language: string|null, cid: string}> $pending
   *   The texts, keyed by cache ID.
   * @param bool $store
   *   Whether to cache the results.
   *
   * @return array<string, \Drupal\vale\LintResult>
   *   The results, keyed by cache ID.
   */
  protected function runMany(array $pending, bool $store): array {
    // Each language is read with a configuration of its own.
    $groups = [];
    foreach ($pending as $cid => $request) {
      $groups[$request['language'] ?? ''][$cid] = $request;
    }
    $results = [];
    foreach ($groups as $group) {
      $batched = count($group) > 1 ? $this->runBatches($group, $store) : [];
      // A text that was not in a run that worked runs by itself, so it fails
      // just as it would have alone.
      foreach ($group as $cid => $request) {
        $results[$cid] = $batched[$cid] ?? $this->runOne($request, $store);
      }
    }
    return $results;
  }

  /**
   * Lints texts in the same language as files, several to a run.
   *
   * @param array<string, array{text: string, path: string, html: bool, language: string|null, cid: string}> $group
   *   The texts, keyed by cache ID.
   * @param bool $store
   *   Whether to cache the results.
   *
   * @return array<string, \Drupal\vale\LintResult>
   *   The results of the runs that worked, keyed by cache ID.
   */
  protected function runBatches(array $group, bool $store): array {
    try {
      $directory = $this->environment->batchDirectory();
    }
    catch (\RuntimeException $e) {
      $this->logger->notice('Vale could not lint several values at once, so each runs by itself: @message', ['@message' => $e->getMessage()]);
      return [];
    }
    try {
      // Each text gets a directory of its own, so two can share a name.
      $files = [];
      foreach (array_keys($group) as $index => $cid) {
        $file = $directory . '/' . $index . '/' . $group[$cid]['path'];
        if ($this->environment->readsPathAsName($file, $group[$cid]['path'])) {
          $files[$cid] = $file;
        }
      }
      $results = [];
      $batch = [];
      $bytes = 0;
      foreach ($files as $cid => $file) {
        $size = strlen($group[$cid]['text']);
        if ($batch && (count($batch) >= static::BATCH_SIZE || $bytes + $size > static::BATCH_BYTES)) {
          $results += $this->runFiles($batch, $group, $store);
          $batch = [];
          $bytes = 0;
        }
        $batch[$cid] = $file;
        $bytes += $size;
      }
      return $results + $this->runFiles($batch, $group, $store);
    }
    finally {
      // Files left behind must not cost the results, or stop a failed run
      // from being tried again one value at a time.
      try {
        $this->environment->removeBatchDirectory($directory);
      }
      catch (FileException $e) {
        $this->logger->warning('Vale could not remove its temporary files: @message', ['@message' => $e->getMessage()]);
      }
    }
  }

  /**
   * Lints several texts in one run, as files.
   *
   * @param array<string, string> $files
   *   The path to write each text to, keyed by cache ID.
   * @param array<string, array{text: string, path: string, html: bool, language: string|null, cid: string}> $group
   *   The texts, keyed by cache ID.
   * @param bool $store
   *   Whether to cache the results.
   *
   * @return array<string, \Drupal\vale\LintResult>
   *   The results, keyed by cache ID. Empty when the run failed, or when
   *   there is only one text, which runs better by itself.
   */
  protected function runFiles(array $files, array $group, bool $store): array {
    if (count($files) < 2) {
      return [];
    }
    $context = ['@count' => count($files)];
    $language = $group[array_key_first($files)]['language'];
    $config = NULL;
    try {
      foreach ($files as $cid => $file) {
        // A failure is handled here, so PHP's own warning is not wanted.
        if (!@mkdir(dirname($file), 0700) || @file_put_contents($file, $this->input($group[$cid])) === FALSE) {
          throw new \RuntimeException(sprintf('The text could not be written to %s.', $file));
        }
      }
      $config = $language === NULL ? NULL : $this->environment->languageConfigPath($language);
      $process = $this->environment->process([
        '--output=JSON',
        '--minAlertLevel=suggestion',
        ...array_values($files),
      ], NULL, $config);
      $process->run();
    }
    catch (ProcessTimedOutException) {
      $this->logger->notice('Vale ran out of time on @count values at once, so each runs by itself.', $context);
      return [];
    }
    catch (ProcessException | \RuntimeException $e) {
      $this->logger->notice('Vale could not be run on @count values at once, so each runs by itself: @message', $context + ['@message' => $e->getMessage()]);
      return [];
    }
    finally {
      $this->environment->removeConfig($config);
    }

    // Vale keys its output by the path it was given.
    $output = json_decode($process->getOutput(), TRUE);
    $by_path = array_flip($files);
    $alerts = [];
    $readable = in_array($process->getExitCode(), [0, 1], TRUE) && is_array($output);
    foreach ($readable ? $output : [] as $path => $items) {
      $found = isset($by_path[$path]) ? $this->readAlerts([$items]) : NULL;
      if ($found === NULL) {
        $readable = FALSE;
        break;
      }
      $alerts[$by_path[$path]] = $found;
    }
    if (!$readable) {
      $this->logger->notice('Vale failed on @count values at once, with exit code @code, so each runs by itself.', $context + ['@code' => (string) $process->getExitCode()]);
      return [];
    }
    $results = [];
    foreach (array_keys($files) as $cid) {
      $results[$cid] = $this->checked($group[$cid], $alerts[$cid] ?? [], $store);
    }
    return $results;
  }

  /**
   * Gives the result of a text Vale read, and caches it.
   *
   * @param array{text: string, path: string, html: bool, language: string|null, cid: string} $request
   *   The text, as request() gives it.
   * @param \Drupal\vale\Alert[] $alerts
   *   The alerts Vale reported for it.
   * @param bool $store
   *   Whether to cache the result.
   *
   * @return \Drupal\vale\LintResult
   *   The result.
   */
  protected function checked(array $request, array $alerts, bool $store): LintResult {
    if ($request['html']) {
      $alerts = $this->unwrap($alerts, count(preg_split('/\R/', $request['text']) ?: []));
    }
    if ($store) {
      $this->cache->set($request['cid'], array_map(static fn (Alert $alert) => $alert->toArray(), $alerts), $this->time->getRequestTime() + static::RESULT_LIFETIME);
    }
    return LintResult::checked($alerts);
  }

  /**
   * {@inheritdoc}
   *
   * ValeCommon.extension() in js/vale-common.js picks the extension the same
   * way for the browser build. Change both, and BrowserParityTest checks
   * that they agree.
   */
  public function extensionForFormat(?string $format): string {
    $settings = $this->configFactory->get('vale.settings');
    $formats = $settings->get('formats');
    if ($format !== NULL && is_array($formats) && is_string($formats[$format] ?? NULL)) {
      return $this->cleanExtension($formats[$format]);
    }
    return $this->cleanExtension((string) $settings->get('default_extension'));
  }

  /**
   * Reads the alerts from Vale's decoded JSON output.
   *
   * @param mixed $output
   *   The decoded output: an object keyed by path, each holding a list.
   *
   * @return \Drupal\vale\Alert[]|null
   *   The alerts, or NULL when the output does not have Vale's shape.
   */
  protected function readAlerts(mixed $output): ?array {
    if (!is_array($output)) {
      return NULL;
    }
    $alerts = [];
    foreach ($output as $items) {
      if (!is_array($items)) {
        return NULL;
      }
      foreach ($items as $item) {
        $alert = is_array($item) ? Alert::fromVale($item) : NULL;
        if (!$alert instanceof Alert) {
          return NULL;
        }
        $alerts[] = $alert;
      }
    }
    return $alerts;
  }

  /**
   * Moves alerts from the wrapped HTML back onto the text's own lines.
   *
   * @param \Drupal\vale\Alert[] $alerts
   *   The alerts, with lines counted in the wrapped document.
   * @param int $lines
   *   How many lines the text has.
   *
   * @return \Drupal\vale\Alert[]
   *   The alerts, with lines counted in the text. An alert on the wrapper's
   *   opening or closing line is dropped.
   */
  protected function unwrap(array $alerts, int $lines): array {
    $unwrapped = [];
    foreach ($alerts as $alert) {
      if ($alert->line > 1 && $alert->line <= $lines + 1) {
        $unwrapped[] = new Alert($alert->rule, $alert->level, $alert->message, $alert->line - 1, $alert->start, $alert->end, $alert->match, $alert->description, $alert->link);
      }
    }
    return $unwrapped;
  }

  /**
   * Gives a safe file extension.
   *
   * The clean() function in js/vale-common.js does the same for the browser
   * build. Change both, and BrowserParityTest checks that they agree.
   *
   * @param string $extension
   *   An extension, with or without its dot.
   *
   * @return string
   *   The extension in lower case, or "html" when it is not plain letters
   *   and digits.
   */
  protected function cleanExtension(string $extension): string {
    $extension = strtolower(ltrim($extension, '.'));
    return preg_match('/^[a-z0-9]{1,10}\z/', $extension) ? $extension : 'html';
  }

  /**
   * Logs a failed run and gives its result.
   *
   * @param string $message
   *   The message, with placeholders.
   * @param array<string, string|int> $context
   *   The placeholder values.
   * @param string $reason
   *   The reason to show, translated, with Vale's own output as plain text.
   *
   * @return \Drupal\vale\LintResult
   *   The failed result.
   */
  protected function failed(string $message, array $context, string $reason): LintResult {
    $this->logger->warning($message, $context);
    return LintResult::failed($reason);
  }

}
