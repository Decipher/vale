<?php

declare(strict_types=1);

namespace Drupal\vale;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Exception\InvalidDataTypeException;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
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
   * The first Vale version with a browser build.
   */
  public const string WASM_MINIMUM = '3.26.0';

  /**
   * Where the browser build is, from the web root, unless a setting says.
   */
  public const string WASM_DIRECTORY = 'libraries/vale';

  /**
   * The files of the browser build: the module and the script that loads it.
   */
  public const array WASM_FILES = ['vale.wasm', 'wasm_exec.js'];

  /**
   * The first Vale version that reads a language other than English.
   */
  public const string LANG_MINIMUM = '3.27.0';

  /**
   * The StylesPath of the configuration served to browsers.
   *
   * The browser build reads its styles from an in-memory filesystem, and
   * each zip the module serves is loaded into it at this path.
   */
  public const string BROWSER_STYLES_PATH = '/styles';

  /**
   * The rules that are part of Vale itself, which all report as errors.
   *
   * Vale has no command that lists these, so they are listed here. A rule
   * Vale adds later is still listed when the configuration names it, but
   * without a description.
   *
   * @var array<string, array{level: string, message: string, description: string, link: string}>
   */
  protected const array BUILT_IN = [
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
   * The sections Vale matches against a path, keyed by the files read.
   *
   * NULL when Vale may skip a file it is given.
   *
   * @var array<string, string[]|null>
   */
  protected array $sections = [];

  /**
   * Constructs a ValeEnvironment.
   *
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The vale cache bin.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\File\FileUrlGeneratorInterface $fileUrlGenerator
   *   The file URL generator.
   * @param string $appRoot
   *   The web root.
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   */
  public function __construct(
    protected CacheBackendInterface $cache,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected string $appRoot,
    protected FileSystemInterface $fileSystem,
    protected LanguageManagerInterface $languageManager,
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
   * @param string|null $config
   *   A configuration to use in place of the site's, such as one from
   *   languageConfigPath(), or NULL. Vale still runs in the site
   *   configuration's directory.
   *
   * @return \Symfony\Component\Process\Process
   *   The process, not yet started.
   *
   * @throws \LogicException
   *   When Vale is unavailable.
   */
  public function process(array $arguments, ?string $input = NULL, ?string $config = NULL): Process {
    $binary = $this->binary();
    $site = $this->configPath();
    if ($binary === NULL || $site === NULL) {
      throw new \LogicException((string) $this->unavailableReason());
    }
    return new Process(
      [$binary, '--no-global', '--config=' . ($config ?? $site), ...$arguments],
      dirname($site),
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
   * Says whether the Vale binary reads languages other than English.
   *
   * @return bool
   *   TRUE from Vale 3.27.0, which has the Lang key.
   */
  public function supportsLanguages(): bool {
    $version = $this->version();
    return $version !== NULL && version_compare($version, static::LANG_MINIMUM, '>=');
  }

  /**
   * Gives the Lang tag for a Drupal language, whatever the Vale version.
   *
   * @param string $langcode
   *   The langcode, such as "fr" or "pt-br".
   *
   * @return string|null
   *   The langcode, or NULL for English, "Not specified" and "Not
   *   applicable", and for a langcode that is not a language tag.
   */
  protected function languageTag(string $langcode): ?string {
    if (!preg_match('/^([a-z]{2,3})(?:[-_][a-z0-9]{1,8})*\z/i', $langcode, $matches)) {
      return NULL;
    }
    $base = strtolower($matches[1]);
    $english = ['en', LanguageInterface::LANGCODE_NOT_SPECIFIED, LanguageInterface::LANGCODE_NOT_APPLICABLE];
    return in_array($base, $english, TRUE) ? NULL : $langcode;
  }

  /**
   * Gives the language Vale reads a value in.
   *
   * @param string $langcode
   *   The langcode of the value's translation.
   *
   * @return string|null
   *   The Lang tag, or NULL when the value is read as English with the site's
   *   own configuration. That is so for English, "Not specified", "Not
   *   applicable", and for any language with Vale older than 3.27.0.
   */
  public function valeLanguage(string $langcode): ?string {
    $tag = $this->languageTag($langcode);
    return $tag !== NULL && $this->supportsLanguages() ? $tag : NULL;
  }

  /**
   * Splits the site's configuration into its styles directories and the rest.
   *
   * The rest is written to another directory, so each path that Vale reads
   * from the configuration's own directory is made absolute: every
   * StylesPath, and the Transform of a section.
   *
   * @param bool $absolute
   *   FALSE to leave each Transform as it is written. The browser build gets
   *   the configuration that way, as a path on the server is not its to know.
   *
   * @return array{0: string[], 1: string, 2: string|null}|null
   *   Every StylesPath, made absolute, as Vale reads all of them. Then the
   *   configuration without its top-level StylesPath and Lang, and that Lang,
   *   or NULL. NULL when the configuration cannot be read.
   */
  protected function splitConfig(bool $absolute = TRUE): ?array {
    $config = $this->configPath();
    if ($config === NULL) {
      return NULL;
    }
    $styles = [];
    $lang = NULL;
    $kept = [];
    $top = TRUE;
    // Vale skips a byte order mark at the start of the file. The lines this
    // puts first would move it off the start, so it is left out.
    $ini = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($config));
    foreach (preg_split('/(?<=\n)/', $ini) ?: [] as $line) {
      // Vale reads a [DEFAULT] section as the top of the file.
      if (preg_match('/^\s*\[([^\]]*)\]/', $line, $section)) {
        $top = $section[1] === 'DEFAULT';
      }
      // Vale takes a colon for the equals sign.
      if ($top && preg_match('/^\s*(StylesPath|Lang)\s*[=:](.*)$/is', $line, $matches)) {
        $value = $this->iniValue($matches[2]);
        if (strcasecmp($matches[1], 'StylesPath') === 0 && $value !== '') {
          $styles[] = $this->fromConfig($config, $value);
        }
        elseif (strcasecmp($matches[1], 'Lang') === 0 && $lang === NULL && $value !== '') {
          $lang = $value;
        }
        continue;
      }
      if ($absolute && !$top && preg_match('/^(\s*Transform\s*[=:])(.*)$/is', $line, $matches)) {
        $line = $matches[1] . ' ' . $this->iniQuote($this->fromConfig($config, $this->iniValue($matches[2]))) . "\n";
      }
      $kept[] = $line;
    }
    return [$styles, implode('', $kept), $lang];
  }

  /**
   * Reads a value as Vale reads it from a line of its configuration.
   *
   * @param string $raw
   *   What follows the equals sign.
   *
   * @return string
   *   The value, without its quotes or a comment after it.
   */
  protected function iniValue(string $raw): string {
    $raw = trim($raw);
    // A value in backticks ends at the closing one, whatever it holds.
    if (preg_match('/^`(.*?)`/s', $raw, $matches)) {
      return $matches[1];
    }
    // A comment starts at a ";" with a space before it, or with none of
    // those, at such a "#".
    $comment = strpos($raw, ' ;');
    $comment = $comment === FALSE ? strpos($raw, ' #') : $comment;
    $raw = trim($comment === FALSE ? $raw : substr($raw, 0, $comment));
    // Quotes around what is left are not part of the value.
    return preg_match('/^(["\'])(.*)\1$/s', $raw, $matches) ? $matches[2] : $raw;
  }

  /**
   * Writes a value so that Vale reads it back whole.
   *
   * @param string $value
   *   The value.
   *
   * @return string
   *   The value, in backticks when it holds what would start a comment. Vale
   *   looks for a comment inside other quotes, and not inside those.
   */
  protected function iniQuote(string $value): string {
    return preg_match('/ [#;]/', $value) ? '`' . $value . '`' : $value;
  }

  /**
   * Makes a path absolute the way Vale does for its configuration.
   *
   * @param string $config
   *   The path to the configuration.
   * @param string $path
   *   A path the configuration names.
   *
   * @return string
   *   The path from the configuration's directory. An absolute path and a
   *   path from the home directory are left as they are.
   */
  protected function fromConfig(string $config, string $path): string {
    return $path === '' || str_starts_with($path, '/') || str_starts_with($path, '~') ? $path : dirname($config) . '/' . $path;
  }

  /**
   * Gives the configuration Vale reads a language with.
   *
   * It is the site's configuration with Lang set at the top, so a section
   * that sets its own Lang still wins. The site's top-level Lang is left
   * out, as Vale would keep the first of the two.
   *
   * @param string $langcode
   *   The langcode of the text.
   * @param string|null $stylesPath
   *   The StylesPath to set, or NULL for the site's, made absolute.
   *
   * @return string|null
   *   The configuration, or NULL when the text is read as English with the
   *   site's own configuration.
   */
  public function languageConfig(string $langcode, ?string $stylesPath = NULL): ?string {
    $language = $this->valeLanguage($langcode);
    $split = $this->splitConfig();
    if ($language === NULL || $split === NULL) {
      return NULL;
    }
    [$styles, $rest] = $split;
    return $this->stylesPathLines($stylesPath === NULL ? $styles : [$stylesPath]) . 'Lang = ' . $language . "\n" . $rest;
  }

  /**
   * Gives the StylesPath lines of a configuration.
   *
   * @param string[] $paths
   *   The styles directories.
   *
   * @return string
   *   One line for each, which Vale reads in order.
   */
  protected function stylesPathLines(array $paths): string {
    return implode('', array_map(fn (string $path): string => 'StylesPath = ' . $this->iniQuote($path) . "\n", $paths));
  }

  /**
   * Gives the configuration the browser build reads a language with.
   *
   * It is what the CLI reads the language with, with StylesPath set to where
   * the browser build's styles are. An English value gets the site's
   * configuration with only StylesPath changed.
   *
   * @param string $langcode
   *   The langcode of the text.
   *
   * @return string|null
   *   The configuration, or NULL when it cannot be read.
   */
  public function browserConfig(string $langcode): ?string {
    $split = $this->splitConfig(FALSE);
    if ($split === NULL) {
      return NULL;
    }
    [$styles, $rest, $lang] = $split;
    // With no StylesPath, Vale uses only its built-in style.
    $head = $styles === [] ? '' : 'StylesPath = ' . static::BROWSER_STYLES_PATH . "\n";
    $lang = $this->valeLanguage($langcode) ?? $lang;
    if ($lang !== NULL) {
      $head .= 'Lang = ' . $lang . "\n";
    }
    return $head . $rest;
  }

  /**
   * Writes the configuration Vale reads a language with.
   *
   * The file goes in the temporary directory, as the code may be read-only.
   * It is a new file each time, for one run of Vale. The caller removes it
   * with removeConfig().
   *
   * @param string $langcode
   *   The langcode of the text.
   *
   * @return string|null
   *   The path to the file, or NULL when the text is read as English with the
   *   site's own configuration.
   *
   * @throws \RuntimeException
   *   When the file cannot be written.
   */
  public function languageConfigPath(string $langcode): ?string {
    $ini = $this->languageConfig($langcode);
    if ($ini === NULL) {
      return NULL;
    }
    return $this->writeConfig($ini);
  }

  /**
   * Gives the language codes of the site's languages that are not English.
   *
   * @return string[]
   *   The codes, in the site's order.
   */
  public function siteLanguages(): array {
    return array_values(array_filter(
      array_keys($this->languageManager->getLanguages()),
      fn (string $langcode): bool => $this->languageTag($langcode) !== NULL,
    ));
  }

  /**
   * Writes a configuration that names each of the site's languages.
   *
   * Vale's sync downloads the model for each language a configuration names,
   * so .vale.ini need not name them. It has no Packages, so only the models
   * are downloaded.
   *
   * @return string|null
   *   The path to a new file, or NULL when every language is read as English.
   *   The caller removes it with removeConfig().
   *
   * @throws \RuntimeException
   *   When the file cannot be written.
   */
  public function modelsConfigPath(): ?string {
    $languages = $this->supportsLanguages() ? $this->siteLanguages() : [];
    $split = $this->splitConfig();
    if ($languages === [] || $split === NULL) {
      return NULL;
    }
    $ini = $this->stylesPathLines($split[0]);
    foreach ($languages as $langcode) {
      // The sections match no file. They only name the languages.
      $ini .= "\n[*.vale-language-" . $langcode . "]\nLang = " . $langcode . "\n";
    }
    return $this->writeConfig($ini);
  }

  /**
   * Writes a configuration to a new temporary file.
   *
   * Vale runs the script rules of whatever styles a configuration names, and
   * the temporary directory may be shared with other sites on the server. So
   * each run gets a file of its own: it is made new, under a name that cannot
   * be guessed, and only this user may read or change it. Nothing is kept
   * between runs, so nothing can be put in its place. The caller removes it
   * with removeConfig().
   *
   * @param string $ini
   *   The configuration.
   *
   * @return string
   *   The path to the file.
   *
   * @throws \RuntimeException
   *   When the file cannot be written.
   */
  protected function writeConfig(string $ini): string {
    $directory = $this->fileSystem->getTempDirectory();
    // Without this, PHP would fall back to another directory with a notice.
    $file = is_dir($directory) && is_writable($directory) ? $this->fileSystem->tempnam($directory, 'vale') : FALSE;
    if (!is_string($file) || file_put_contents($file, $ini) === FALSE) {
      $this->removeConfig(is_string($file) ? $file : NULL);
      throw new \RuntimeException(sprintf('The Vale configuration for a language could not be written to %s.', $directory));
    }
    return $file;
  }

  /**
   * Makes a private temporary directory for texts linted together.
   *
   * Like a configuration from writeConfig(), it gets a name that cannot be
   * guessed, and only this user may read it. mkdir() fails when the name is
   * taken, so nothing can be put in its place. The caller removes it with
   * removeBatchDirectory().
   *
   * @return string
   *   The path to the directory.
   *
   * @throws \RuntimeException
   *   When the directory cannot be made.
   */
  public function batchDirectory(): string {
    $directory = $this->fileSystem->getTempDirectory();
    $file = is_dir($directory) && is_writable($directory) ? $this->fileSystem->tempnam($directory, 'vale') : FALSE;
    // The file only reserved the name. The directory takes its place.
    if (!is_string($file) || !$this->fileSystem->unlink($file) || !mkdir($file, 0700)) {
      throw new \RuntimeException(sprintf('A directory for Vale could not be made in %s.', $directory));
    }
    return $file;
  }

  /**
   * Removes a directory that batchDirectory() made, with all it holds.
   *
   * @param string $directory
   *   The path that batchDirectory() gave.
   */
  public function removeBatchDirectory(string $directory): void {
    $this->fileSystem->deleteRecursive($directory);
  }

  /**
   * Says whether Vale reads a file the way it reads text under a name.
   *
   * Vale matches each section of its configuration against the path it is
   * given. Text on standard input is matched by its name, such as
   * "node.page.body.html", and a file by its whole path. A section such as
   * [*.md] matches both, but [node.page.body.html] matches only the name.
   * The sections of the site's configuration, and those that packages
   * installed, must all match the file and the name alike. Vale also skips a
   * file that IgnoredPaths matches, but never standard input, so with that
   * set no file is read as its name.
   *
   * @param string $path
   *   The path of the file.
   * @param string $name
   *   The name the text would have on standard input.
   *
   * @return bool
   *   TRUE when every section matches both or neither. FALSE when one
   *   matches only one of them, or uses a pattern this cannot read.
   */
  public function readsPathAsName(string $path, string $name): bool {
    $sections = $this->sections();
    return $sections !== NULL && static::sectionsMatchAlike($sections, $path, $name);
  }

  /**
   * Says whether sections match a path and a name alike.
   *
   * @param string[] $sections
   *   The names of the sections, which are globs.
   * @param string $path
   *   The path of a file.
   * @param string $name
   *   The name the text would have on standard input.
   *
   * @return bool
   *   TRUE when every section matches both or neither. FALSE when one
   *   matches only one of them, or uses a pattern this cannot read.
   */
  public static function sectionsMatchAlike(array $sections, string $path, string $name): bool {
    foreach ($sections as $section) {
      // A section that starts with "!" may be read as the opposite of the
      // rest. Both readings must agree.
      foreach (array_unique([$section, ltrim($section, '!')]) as $glob) {
        $pattern = static::globPattern($glob);
        if ($pattern === NULL || preg_match($pattern, $path) !== preg_match($pattern, $name)) {
          return FALSE;
        }
      }
    }
    return TRUE;
  }

  /**
   * Lists the sections Vale matches against a path.
   *
   * @return string[]|null
   *   The names of the sections in the site's configuration and in the
   *   configurations that packages installed. NULL when the site's
   *   configuration cannot be read, or when one of them sets IgnoredPaths or
   *   has a section with a condition.
   */
  protected function sections(): ?array {
    $config = $this->configPath();
    if ($config === NULL) {
      return NULL;
    }
    $files = [$config];
    foreach ($this->stylesPaths() as $styles) {
      array_push($files, ...(glob($styles . '/.vale-config/*.ini') ?: []));
    }
    $key = hash('sha256', implode("\0", array_map(static fn (string $file): string => $file . "\0" . file_get_contents($file), $files)));
    if (!array_key_exists($key, $this->sections)) {
      $sections = [];
      $alone = FALSE;
      foreach ($files as $file) {
        // A byte order mark would hide a section on the first line.
        $ini = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($file));
        // Like Vale, take the name up to the last bracket on the line, as a
        // name can have a set such as [ab] in it.
        preg_match_all('/^\s*\[(.*)\]/m', $ini, $matches);
        $sections = array_merge($sections, $matches[1]);
        // A name such as [*.md if 1 < 2] has a condition after the glob.
        $alone = $alone
          || preg_match('/^\h*IgnoredPaths\h*[=:]\h*\S/m', $ini) === 1
          || preg_grep('/\sif\s/', $matches[1]) !== [];
      }
      // These sections are not matched against a path.
      $sections = array_values(array_diff(array_unique($sections), ['DEFAULT', 'formats', 'asciidoctor']));
      $this->sections = [$key => $alone ? NULL : $sections];
    }
    return $this->sections[$key];
  }

  /**
   * Turns a section's glob into a regular expression.
   *
   * Vale reads a section's name as a glob in which "*" matches any text,
   * "/" too. "?" matches one character, [a-z] and [!a-z] a character in or
   * out of a set, and {a,b} either pattern.
   *
   * @param string $glob
   *   The glob.
   *
   * @return string|null
   *   The regular expression, or NULL for a glob this does not read.
   */
  public static function globPattern(string $glob): ?string {
    $pattern = '';
    $depth = 0;
    $length = strlen($glob);
    for ($i = 0; $i < $length; $i++) {
      $character = $glob[$i];
      if ($character === '\\') {
        if (++$i === $length) {
          return NULL;
        }
        $pattern .= preg_quote($glob[$i], '/');
      }
      elseif ($character === '*') {
        $pattern .= '.*';
      }
      elseif ($character === '?') {
        $pattern .= '.';
      }
      elseif ($character === '[') {
        $end = strpos($glob, ']', $i + 1);
        $set = $end === FALSE ? '' : substr($glob, $i + 1, $end - $i - 1);
        $negated = str_starts_with($set, '!');
        $set = $negated ? substr($set, 1) : $set;
        // Only plain characters and ranges are read.
        if ($end === FALSE || !preg_match('/^[A-Za-z0-9_.-]+$/', $set)) {
          return NULL;
        }
        $pattern .= '[' . ($negated ? '^' : '') . $set . ']';
        $i = $end;
      }
      elseif ($character === '{') {
        $depth++;
        $pattern .= '(?:';
      }
      elseif ($character === '}' && $depth > 0) {
        $depth--;
        $pattern .= ')';
      }
      elseif ($character === ',' && $depth > 0) {
        $pattern .= '|';
      }
      else {
        $pattern .= preg_quote($character, '/');
      }
    }
    return $depth === 0 ? '/^' . $pattern . '$/s' : NULL;
  }

  /**
   * Removes a configuration that writeConfig() made.
   *
   * @param string|null $file
   *   The path that languageConfigPath() or modelsConfigPath() gave, or NULL.
   */
  public function removeConfig(?string $file): void {
    if ($file !== NULL && is_file($file)) {
      $this->fileSystem->unlink($file);
    }
  }

  /**
   * Describes the site's languages for the site status report.
   *
   * @return array{severity: int, value: string, description: string}
   *   The severity, a short value and a longer description. The severity is
   *   0 for OK and 1 for a warning, as in RequirementSeverity.
   */
  public function languageStatus(): array {
    $names = [];
    foreach ($this->languageManager->getLanguages() as $langcode => $language) {
      $names[$langcode] = $language->getName();
    }
    $value = implode(', ', $names);
    $others = $this->siteLanguages();
    if ($others === []) {
      return [
        'severity' => 0,
        'value' => $value,
        'description' => (string) $this->t('Every value is checked in English.'),
      ];
    }
    $list = static fn (array $codes): string => implode(', ', array_map(static fn (string $langcode): string => $names[$langcode], $codes));
    if (!$this->supportsLanguages()) {
      $version = $this->version();
      $arguments = [
        '@version' => (string) $version,
        '@languages' => $list($others),
        '@minimum' => static::LANG_MINIMUM,
      ];
      return [
        'severity' => 1,
        'value' => $value,
        'description' => (string) ($version === NULL
          ? $this->t('Vale did not report its version, so every value is checked in English. Checking @languages in their own language needs Vale @minimum or later.', $arguments)
          : $this->t('Vale @version checks every value in English. Checking @languages in their own language needs Vale @minimum or later.', $arguments)),
      ];
    }
    $models = [];
    $dictionaries = [];
    // One probe serves every language, as a probe that fails is not kept.
    $paths = $this->stylesPaths();
    foreach ($others as $langcode) {
      // Vale looks for a dictionary under these names and no others: the
      // language tag, then for a tag with a region the Hunspell name and
      // the language, then the language doubled, such as fr_FR.
      $tag = strtolower(str_replace('_', '-', $langcode));
      [$base, $region] = explode('-', $tag, 2) + [1 => ''];
      $names = array_merge([$tag], $region === '' ? [] : [$base . '_' . strtoupper($region), $base], [$base . '_' . strtoupper($base)]);
      $model = FALSE;
      $dictionary = FALSE;
      foreach ($paths as $path) {
        $model = $model || is_file($path . '/config/models/' . $base . '/model.json');
        foreach ($names as $name) {
          // Vale needs the affix file beside the word list.
          $dictionary = $dictionary || (is_file($path . '/config/dictionaries/' . $name . '.dic') && is_file($path . '/config/dictionaries/' . $name . '.aff'));
        }
      }
      if (!$model) {
        $models[] = $langcode;
      }
      if (!$dictionary) {
        $dictionaries[] = $langcode;
      }
    }
    $parts = [$this->t('Each value is checked in the language of its translation.')];
    if ($models !== []) {
      $parts[] = $this->t('Vale has no model for @languages, so it splits their sentences by punctuation. Run vale:sync to download the models Vale publishes.', ['@languages' => $list($models)]);
    }
    if ($dictionaries !== []) {
      $parts[] = $this->t('There is no spelling dictionary for @languages in config/dictionaries, so Vale skips its spelling check in them.', ['@languages' => $list($dictionaries)]);
    }
    return [
      'severity' => $models === [] ? 0 : 1,
      'value' => $value,
      'description' => implode(' ', array_map(strval(...), $parts)),
    ];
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
    $cid = $this->stylesPathsCid($config);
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
   * Forgets the styles directories, so they are asked of Vale again.
   *
   * Call it after the styles change on disk, such as after "vale sync". The
   * directories that exist are cached for an hour, so one that a sync creates
   * would otherwise be missed. The fingerprint and the rules are keyed by the
   * files they cover, so they follow once the directories are known.
   */
  public function resetStylesPaths(): void {
    $config = $this->configPath();
    if ($config !== NULL) {
      $this->cache->delete($this->stylesPathsCid($config));
    }
    $this->fingerprint = NULL;
  }

  /**
   * Gives the cache ID for the "vale ls-config" listing.
   *
   * @param string $config
   *   The path to the .vale.ini file.
   *
   * @return string
   *   The cache ID.
   */
  protected function stylesPathsCid(string $config): string {
    return 'listing:' . hash('sha256', $config . ':' . file_get_contents($config) . ':' . $this->version());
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
   *
   * @phpstan-impure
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

  /**
   * Gives the directory that holds Vale's browser build.
   *
   * @return string
   *   The directory $settings['vale_wasm'] names, or libraries/vale. It is a
   *   path from the web root, an absolute path or a stream URI, such as
   *   public://vale.
   */
  public function wasmDirectory(): string {
    $directory = Settings::get('vale_wasm');
    return is_string($directory) && $directory !== '' ? rtrim($directory, '/') : static::WASM_DIRECTORY;
  }

  /**
   * Gives where one file of the browser build is on disk.
   *
   * @param string $file
   *   The file, such as vale.wasm.
   *
   * @return string
   *   The path or stream URI.
   */
  protected function wasmPath(string $file): string {
    $directory = $this->wasmDirectory();
    if (StreamWrapperManager::getScheme($directory) !== FALSE || str_starts_with($directory, '/')) {
      return $directory . '/' . $file;
    }
    return $this->appRoot . '/' . $directory . '/' . $file;
  }

  /**
   * Says whether both files of the browser build are there.
   *
   * @return bool
   *   TRUE when both can be read.
   */
  protected function wasmInstalled(): bool {
    foreach (static::WASM_FILES as $file) {
      if (!is_file($this->wasmPath($file)) || !is_readable($this->wasmPath($file))) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Gives the Vale version the browser build was built from.
   *
   * Go writes the build's module versions into the module, as lines such as
   * "mod github.com/vale-cli/vale/v3 v3.26.0". The module is read in parts,
   * and the result is cached until the file changes.
   *
   * @return string|null
   *   The version, such as "3.26.0", or NULL when the build is missing or
   *   does not say.
   */
  public function wasmVersion(): ?string {
    if (!$this->wasmInstalled()) {
      return NULL;
    }
    $module = $this->wasmPath('vale.wasm');
    $cid = 'wasm:' . hash('sha256', $module . ':' . filemtime($module) . ':' . filesize($module));
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }
    $version = NULL;
    $handle = fopen($module, 'rb');
    if ($handle !== FALSE) {
      $tail = '';
      while ($version === NULL && !feof($handle)) {
        $chunk = $tail . fread($handle, 1048576);
        if (preg_match('#\nmod\tgithub\.com/vale-cli/vale(?:/v\d+)?\tv(\d+\.\d+\.\d+)\s#', $chunk, $match)) {
          $version = $match[1];
        }
        // Keep the end, so a line split across two parts is still found.
        $tail = substr($chunk, -256);
      }
      fclose($handle);
    }
    $this->cache->set($cid, $version, $this->time->getRequestTime() + static::ENTRY_LIFETIME);
    return $version;
  }

  /**
   * Says whether PHP can pack a zip.
   *
   * The browser build gets the styles as a zip, which needs PHP's zip
   * extension. Drupal does not require it.
   *
   * @return bool
   *   TRUE when the extension is loaded.
   */
  public function zipAvailable(): bool {
    return class_exists(\ZipArchive::class);
  }

  /**
   * Gives the URLs browsers load the browser build from.
   *
   * Each URL ends in ?v= and the version, so a browser can cache it for as
   * long as the web server allows, and a new version gets new URLs.
   *
   * @return array{module: string, loader: string}|null
   *   The URL of vale.wasm and of wasm_exec.js, or NULL when the build is
   *   missing or is not under the web root, or PHP has no zip extension.
   */
  public function wasmUrls(): ?array {
    if (!$this->wasmInstalled() || !$this->zipAvailable()) {
      return NULL;
    }
    $directory = $this->wasmDirectory();
    if (str_starts_with($directory, '/')) {
      if (!str_starts_with($directory, $this->appRoot . '/')) {
        return NULL;
      }
      $directory = substr($directory, strlen($this->appRoot) + 1);
    }
    $version = $this->wasmVersion();
    $query = $version === NULL ? '' : '?' . UrlHelper::buildQuery(['v' => $version]);
    return [
      'module' => $this->fileUrlGenerator->generateString($directory . '/vale.wasm') . $query,
      'loader' => $this->fileUrlGenerator->generateString($directory . '/wasm_exec.js') . $query,
    ];
  }

  /**
   * Describes the browser build for the site status report.
   *
   * @return array{severity: int, value: string, description: string}
   *   The severity, a short value and a longer description. The severity is
   *   -1 for information, 0 for OK and 1 for a warning, as in
   *   RequirementSeverity.
   */
  public function wasmStatus(): array {
    $directory = $this->wasmDirectory();
    if (!$this->wasmInstalled()) {
      $set = is_string(Settings::get('vale_wasm'));
      return [
        'severity' => $set ? 1 : -1,
        'value' => (string) $this->t('Not installed'),
        'description' => $set
          ? (string) $this->t('The browser build set in settings.php is not in @directory. It needs vale.wasm and wasm_exec.js.', ['@directory' => $directory])
          : (string) $this->t("Run vale:install to put it in @directory, or set \$settings['vale_wasm'] in settings.php.", ['@directory' => $directory]),
      ];
    }
    $version = $this->wasmVersion();
    $binary = $this->version();
    $problems = [];
    if ($version === NULL) {
      $problems[] = $this->t('Its vale.wasm does not say which Vale version built it.');
    }
    elseif (version_compare($version, static::WASM_MINIMUM, '<')) {
      $problems[] = $this->t('It needs Vale @minimum or later.', ['@minimum' => static::WASM_MINIMUM]);
    }
    if ($version !== NULL && $binary !== NULL && $version !== $binary) {
      $problems[] = $this->t('The binary is Vale @binary. Install both at the same version, so they give the same results.', ['@binary' => $binary]);
    }
    if (!$this->zipAvailable()) {
      $problems[] = $this->t('PHP has no zip extension, so text is not checked in the browser.');
    }
    elseif ($this->wasmUrls() === NULL) {
      $problems[] = $this->t('It is not under the web root, so browsers cannot load it.');
    }
    $using = $this->t('Using the browser build in @directory.', ['@directory' => $directory]);
    return [
      'severity' => $problems === [] ? 0 : 1,
      'value' => $version ?? (string) $this->t('Unknown'),
      'description' => implode(' ', array_map(strval(...), [$using, ...$problems])),
    ];
  }

}
