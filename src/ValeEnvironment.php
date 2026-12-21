<?php

declare(strict_types=1);

namespace Drupal\vale;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Exception\InvalidDataTypeException;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * Describes the Vale installation the site points at.
 *
 * The binary and the configuration come only from settings.php, as
 * $settings['vale_binary'] and $settings['vale_config']. Vale rules can run
 * code, so they are never taken from the user interface or from stored
 * configuration.
 */
class ValeEnvironment {

  use StringTranslationTrait;

  /**
   * How long the version and the style paths are cached, in seconds.
   */
  protected const PROBE_LIFETIME = 3600;

  /**
   * How long a fingerprint or rule catalogue is kept, in seconds.
   */
  protected const ENTRY_LIFETIME = 604800;

  /**
   * The rules that are part of Vale itself, which all report as errors.
   *
   * Vale has no command that lists these, so they are listed here. A rule
   * Vale adds later is still listed when the configuration names it, but
   * without a description.
   *
   * @var array<string, array{level: string, message: string, description: string, link: string}>
   */
  protected const BUILT_IN = [
    'Vale.Avoid' => [
      'level' => Alert::ERROR,
      'message' => "Avoid using '%s'.",
      'description' => "Reports the terms the site's vocabulary rejects.",
      'link' => 'https://docs.vale.sh/keys/vocabularies',
    ],
    'Vale.Repetition' => [
      'level' => Alert::ERROR,
      'message' => "'%s' is repeated!",
      'description' => 'Reports a word that is repeated, such as "the the".',
      'link' => 'https://docs.vale.sh/topics/styles#the-built-in-style',
    ],
    'Vale.Spelling' => [
      'level' => Alert::ERROR,
      'message' => "Did you really mean '%s'?",
      'description' => 'Checks spelling, with any dictionaries the styles directory holds.',
      'link' => 'https://docs.vale.sh/checks/spelling',
    ],
    'Vale.Terms' => [
      'level' => Alert::ERROR,
      'message' => "Use '%s' instead of '%s'.",
      'description' => "Reports a term the site's vocabulary accepts that is written in another case.",
      'link' => 'https://docs.vale.sh/keys/vocabularies',
    ],
  ];

  /**
   * The fingerprint for this request, once it has been worked out.
   */
  protected ?string $fingerprint = NULL;

  /**
   * Constructs a ValeEnvironment.
   *
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The vale cache bin.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    protected CacheBackendInterface $cache,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * Gives the path to the Vale binary.
   *
   * @return string|null
   *   The path, or NULL when it is not set or not executable.
   */
  public function binary(): ?string {
    $binary = Settings::get('vale_binary');
    return is_string($binary) && is_file($binary) && is_executable($binary) ? $binary : NULL;
  }

  /**
   * Gives the path to the .vale.ini file.
   *
   * @return string|null
   *   The path, or NULL when it is not set or cannot be read.
   */
  public function configPath(): ?string {
    $config = Settings::get('vale_config');
    return is_string($config) && is_file($config) && is_readable($config) ? $config : NULL;
  }

  /**
   * Says why Vale cannot be run.
   *
   * @return string|null
   *   The reason, or NULL when Vale can be run.
   */
  public function unavailableReason(): ?string {
    if (!is_string(Settings::get('vale_binary'))) {
      return (string) $this->t("The Vale binary is not set. Set \$settings['vale_binary'] in settings.php.");
    }
    if ($this->binary() === NULL) {
      return (string) $this->t('The Vale binary set in settings.php does not exist or is not executable.');
    }
    if (!is_string(Settings::get('vale_config'))) {
      return (string) $this->t("The Vale configuration is not set. Set \$settings['vale_config'] in settings.php.");
    }
    if ($this->configPath() === NULL) {
      return (string) $this->t('The Vale configuration set in settings.php does not exist or cannot be read.');
    }
    return NULL;
  }

  /**
   * Gives the time limit for one Vale run.
   *
   * @return int
   *   The limit, in seconds.
   */
  public function timeout(): int {
    $timeout = $this->configFactory->get('vale.settings')->get('timeout');
    return is_int($timeout) && $timeout > 0 ? $timeout : 10;
  }

  /**
   * Makes a process that runs Vale with the site's configuration.
   *
   * The arguments are passed as an array, so no shell reads them.
   *
   * @param string[] $arguments
   *   The arguments after the binary.
   * @param string|null $input
   *   Text for Vale's standard input, or NULL.
   *
   * @return \Symfony\Component\Process\Process
   *   The process, not yet started.
   *
   * @throws \LogicException
   *   When Vale is unavailable.
   */
  public function process(array $arguments, ?string $input = NULL): Process {
    $binary = $this->binary();
    $config = $this->configPath();
    if ($binary === NULL || $config === NULL) {
      throw new \LogicException((string) $this->unavailableReason());
    }
    return new Process(
      [$binary, '--no-global', '--config=' . $config, ...$arguments],
      dirname($config),
      NULL,
      $input,
      $this->timeout(),
    );
  }

  /**
   * Gives the version of the Vale binary.
   *
   * @return string|null
   *   The version, such as "3.18.0", or NULL when it cannot be read.
   */
  public function version(): ?string {
    $binary = $this->binary();
    if ($binary === NULL) {
      return NULL;
    }
    $cid = 'version:' . hash('sha256', $binary . ':' . filemtime($binary) . ':' . filesize($binary));
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }
    $version = NULL;
    try {
      $process = new Process([$binary, '--version'], NULL, NULL, NULL, $this->timeout());
      $process->run();
      if ($process->isSuccessful() && preg_match('/^vale version (\S+)/m', $process->getOutput(), $matches)) {
        $version = $matches[1];
      }
    }
    catch (ProcessException) {
      // A binary that cannot report its version is not Vale.
    }
    // Only a reported version is cached. A run that failed, timed out or
    // could not start may succeed on the next request.
    if ($version !== NULL) {
      $this->cache->set($cid, $version, $this->time->getRequestTime() + static::PROBE_LIFETIME);
    }
    return $version;
  }

  /**
   * Gives the styles directories and built-in rules "vale ls-config" reports.
   *
   * @return array{paths: string[], builtin: string[]}|null
   *   The styles directories that exist and the built-in rules the
   *   configuration can run, or NULL when the listing fails.
   */
  protected function listing(): ?array {
    $config = $this->configPath();
    if ($this->binary() === NULL || $config === NULL) {
      return NULL;
    }
    $cid = 'listing:' . hash('sha256', $config . ':' . file_get_contents($config) . ':' . $this->version());
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }
    try {
      $process = $this->process(['ls-config']);
      $process->run();
    }
    catch (ProcessException) {
      // A run that timed out or could not start is not cached.
      return NULL;
    }
    $listing = $process->isSuccessful() ? json_decode($process->getOutput(), TRUE) : NULL;
    if (!is_array($listing) || !is_array($listing['Paths'] ?? NULL)) {
      // No paths are known, so no rules are known. A failed listing is not
      // cached, so a style change is not missed for an hour.
      return NULL;
    }
    $data = [
      'paths' => array_values(array_filter($listing['Paths'], static fn (mixed $path): bool => is_string($path) && is_dir($path))),
      'builtin' => static::builtInRules($listing),
    ];
    $this->cache->set($cid, $data, $this->time->getRequestTime() + static::PROBE_LIFETIME);
    return $data;
  }

  /**
   * Finds the built-in rules a configuration can run.
   *
   * Vale's own style, "Vale", has no rule files. Each section is checked on
   * its own, as are files that match no section. For each rule, this method
   * uses the first setting it finds, in this order:
   * - The section's YES or NO for the rule.
   * - The section's "Vale = YES" or "Vale = NO".
   * - The same two in the global settings.
   * - BasedOnStyles, where a section's list replaces the global one.
   *
   * Vale.Terms and Vale.Avoid need a vocabulary to check anything. A Vale
   * rule missing from BUILT_IN is listed only when the configuration names
   * it.
   *
   * A file that matches two sections takes the settings of both. This method
   * does not combine them, so a rule that one section runs is listed even
   * when another section turns it off for the same files. Listing a rule that
   * never runs is the lesser error: leaving out a rule that runs would hide
   * it from the field form.
   *
   * @param array<mixed> $listing
   *   The decoded output of "vale ls-config".
   *
   * @return string[]
   *   The rule names.
   */
  protected static function builtInRules(array $listing): array {
    $global_styles = is_array($listing['GBaseStyles'] ?? NULL) ? $listing['GBaseStyles'] : [];
    $global_checks = is_array($listing['GChecks'] ?? NULL) ? $listing['GChecks'] : [];
    $section_styles = is_array($listing['SBaseStyles'] ?? NULL) ? $listing['SBaseStyles'] : [];
    $section_checks = is_array($listing['SChecks'] ?? NULL) ? $listing['SChecks'] : [];
    // Files no section matches use the global settings alone.
    $scopes = [[$global_styles, []]];
    foreach (array_unique(array_merge(array_keys($section_styles), array_keys($section_checks))) as $section) {
      $scopes[] = [
        is_array($section_styles[$section] ?? NULL) ? $section_styles[$section] : $global_styles,
        is_array($section_checks[$section] ?? NULL) ? $section_checks[$section] : [],
      ];
    }
    // The known rules, and any other Vale rule the configuration names.
    $names = array_merge(array_keys(static::BUILT_IN), preg_grep('/^Vale\.\w+$/', array_keys($global_checks)) ?: []);
    foreach ($scopes as [, $checks]) {
      $names = array_merge($names, preg_grep('/^Vale\.\w+$/', array_keys($checks)) ?: []);
    }
    $vocabulary = !empty($listing['Vocab']);
    $rules = [];
    foreach (array_unique($names) as $rule) {
      if (!$vocabulary && in_array($rule, ['Vale.Terms', 'Vale.Avoid'], TRUE)) {
        continue;
      }
      foreach ($scopes as [$styles, $checks]) {
        if (($checks[$rule] ?? $checks['Vale'] ?? $global_checks[$rule] ?? $global_checks['Vale'] ?? in_array('Vale', $styles, TRUE)) === TRUE) {
          $rules[] = $rule;
          break;
        }
      }
    }
    return $rules;
  }

  /**
   * Gives the directories Vale loads styles from.
   *
   * These come from Vale itself, through "vale ls-config", so they match what
   * Vale resolves from the configuration's StylesPath.
   *
   * @return string[]
   *   The directories that exist.
   */
  public function stylesPaths(): array {
    return $this->listing()['paths'] ?? [];
  }

  /**
   * Gives a fingerprint of everything that decides Vale's results.
   *
   * It covers the configuration file, every file under the styles
   * directories and the Vale version. A changed fingerprint means a cached
   * result that depends on the old one is never used again. File contents
   * are hashed only when a style file's size or modification time changes,
   * or a file is added or removed. An edit that keeps a file's size within
   * the same second is missed until the fingerprint expires.
   *
   * @return string
   *   The fingerprint.
   */
  public function fingerprint(): string {
    if ($this->fingerprint !== NULL) {
      return $this->fingerprint;
    }
    $config = $this->configPath();
    $prefix = $this->version() . "\0" . ($config === NULL ? '' : (string) file_get_contents($config));

    // List every style file with its size and modification time. That costs
    // a stat per file. The contents are hashed only when this list changes,
    // and the result is cached under it, so most requests hash nothing.
    $files = [];
    foreach ($this->stylesPaths() as $path) {
      // The paths are cached across servers, so one may be missing here.
      if (!is_dir($path)) {
        continue;
      }
      $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
      foreach ($iterator as $file) {
        if ($file instanceof \SplFileInfo && $file->isFile()) {
          $files[$file->getPathname()] = substr($file->getPathname(), strlen($path)) . "\0" . $file->getSize() . "\0" . $file->getMTime();
        }
      }
    }
    ksort($files);
    $cid = 'fingerprint:' . hash('sha256', $prefix . "\0" . implode("\0", $files));
    if ($cached = $this->cache->get($cid)) {
      return $this->fingerprint = $cached->data;
    }

    $context = hash_init('sha256');
    hash_update($context, $prefix);
    foreach ($files as $file => $stat) {
      // A file removed since it was listed changes the fingerprint anyway.
      $hash = hash_file('sha256', $file);
      if (is_string($hash)) {
        hash_update($context, "\0" . explode("\0", $stat)[0] . "\0" . $hash);
      }
    }
    $this->fingerprint = hash_final($context);
    // A changed file gives a new key, so the old entry is only left to
    // expire.
    $this->cache->set($cid, $this->fingerprint, $this->time->getRequestTime() + static::ENTRY_LIFETIME);
    return $this->fingerprint;
  }

  /**
   * Gives the rules in the styles directories, and the built-in rules.
   *
   * A rule is a YAML file at <styles>/<Style>/<Rule>.yml, named
   * "<Style>.<Rule>". The "config" directory holds vocabularies and
   * templates, not rules, so it is skipped. Vale's built-in rules have no
   * file. They are added when the configuration can run them.
   *
   * @return array<string, array{level: string, message: string, description: string, link: string}>
   *   The rules, keyed by name and sorted by name.
   */
  public function rules(): array {
    $cid = 'rules:' . $this->fingerprint();
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }
    $listing = $this->listing();
    $rules = [];
    foreach ($listing['paths'] ?? [] as $path) {
      foreach (glob($path . '/*/*.yml') ?: [] as $file) {
        $style = basename(dirname($file));
        if ($style === 'config') {
          continue;
        }
        try {
          $definition = Yaml::decode((string) file_get_contents($file));
        }
        catch (InvalidDataTypeException) {
          continue;
        }
        if (!is_array($definition)) {
          continue;
        }
        $name = $style . '.' . basename($file, '.yml');
        $rules[$name] ??= [
          'level' => is_string($definition['level'] ?? NULL) && Alert::weight($definition['level']) >= 0 ? $definition['level'] : Alert::WARNING,
          'message' => is_string($definition['message'] ?? NULL) ? $definition['message'] : '',
          'description' => is_string($definition['description'] ?? NULL) ? $definition['description'] : '',
          'link' => is_string($definition['link'] ?? NULL) ? $definition['link'] : '',
        ];
      }
    }
    foreach ($listing['builtin'] ?? [] as $rule) {
      $rules[$rule] ??= static::BUILT_IN[$rule] ?? [
        'level' => Alert::ERROR,
        'message' => '',
        'description' => '',
        'link' => '',
      ];
    }
    ksort($rules);
    // Without a listing, the built-in rules are unknown. The result is not
    // cached, and the next request runs the listing again.
    if ($listing === NULL) {
      return $rules;
    }
    $this->cache->set($cid, $rules, $this->time->getRequestTime() + static::ENTRY_LIFETIME);
    return $rules;
  }

  /**
   * Describes the installation for the site status report.
   *
   * @return array{available: bool, value: string, description: string}
   *   Whether Vale can be run, a short value and a longer description.
   */
  public function status(): array {
    // With fail_closed, text Vale cannot check is refused, not saved.
    $effect = $this->configFactory->get('vale.settings')->get('fail_closed')
      ? $this->t('Saves of text checked with Vale are refused until this is fixed.')
      : $this->t('Content is saved without being checked.');
    $reason = $this->unavailableReason();
    if ($reason === NULL && $this->version() === NULL) {
      $reason = (string) $this->t('The binary set in settings.php did not report a Vale version.');
    }
    if ($reason !== NULL) {
      return [
        'available' => FALSE,
        'value' => (string) $this->t('Not available'),
        'description' => $reason . ' ' . $effect,
      ];
    }
    return [
      'available' => TRUE,
      'value' => (string) $this->version(),
      'description' => (string) $this->formatPlural(
        count($this->rules()),
        'Using @binary with @config. Its styles hold 1 rule.',
        'Using @binary with @config. Its styles hold @count rules.',
        ['@binary' => $this->binary(), '@config' => $this->configPath()],
      ),
    ];
  }

}
