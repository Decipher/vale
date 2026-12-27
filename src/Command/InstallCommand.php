<?php

declare(strict_types=1);

namespace Drupal\vale\Command;

use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\vale\ValeEnvironment;
use Drupal\vale\ValeInstaller;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Path;

/**
 * Downloads Vale, checks its checksum and installs it.
 *
 * From Vale 3.26.0 it also installs Vale's browser build, at the same
 * version.
 */
#[AsCommand(name: 'vale:install', description: 'Downloads Vale, checks its checksum and installs it.')]
final class InstallCommand extends Command {

  use OutputTrait;

  /**
   * Constructs an InstallCommand.
   *
   * @param \Drupal\vale\ValeInstaller $valeInstaller
   *   The Vale installer.
   * @param \Drupal\vale\ValeEnvironment $valeEnvironment
   *   The Vale environment.
   */
  public function __construct(
    private readonly ValeInstaller $valeInstaller,
    private readonly ValeEnvironment $valeEnvironment,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this
      ->setHelp("Checks the download against the SHA-256 the release publishes, or against --sha256. Without --vale-version it installs the latest release, so give --vale-version and --sha256 for the same binary on every build. From Vale 3.26.0 it also installs Vale's browser build, vale.wasm and wasm_exec.js, at the same version, into libraries/vale under the web root. Run it where the site is built, such as a container build step.")
      ->addOption('dir', NULL, InputOption::VALUE_REQUIRED, 'The directory to install into. Defaults to bin/ beside the web root.')
      ->addOption('vale-version', NULL, InputOption::VALUE_REQUIRED, 'The Vale version, such as 3.24.0. Defaults to the latest release.')
      ->addOption('sha256', NULL, InputOption::VALUE_REQUIRED, "The archive's SHA-256, to check against instead of the release's checksums file.")
      ->addOption('wasm-dir', NULL, InputOption::VALUE_REQUIRED, "The directory to install the browser build into. Defaults to libraries/vale under the web root. A relative path is taken from the web root.")
      ->addOption('wasm-sha256', NULL, InputOption::VALUE_REQUIRED, "The browser build archive's SHA-256, to check against instead of the release's checksums file.")
      ->addOption('no-wasm', NULL, InputOption::VALUE_NONE, 'Install the binary only, without the browser build.')
      ->addUsage('--vale-version=3.24.0')
      ->addUsage('--dir=/usr/local/bin');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $directory = $input->getOption('dir');
    $version = $input->getOption('vale-version');
    $sha256 = $input->getOption('sha256');
    // The site looks for the binary there when no setting names it.
    $default = $this->valeEnvironment->besideWebRoot(ValeEnvironment::BINARY_PATH);
    try {
      // The browser build is installed at the binary's version, so the
      // latest release is found once, for both.
      $version = is_string($version) ? $version : $this->valeInstaller->latestVersion();
      $binary = $this->valeInstaller->install(
        is_string($directory) ? $directory : dirname($default),
        $version,
        is_string($sha256) ? $sha256 : NULL,
      );
    }
    catch (\RuntimeException | \InvalidArgumentException $e) {
      $this->writeError($input, $output, $e->getMessage());
      return self::FAILURE;
    }
    // The site is not run from this directory, so a setting needs the whole
    // path. Links in it are kept, as each release can move them.
    $working = getcwd();
    if ($working !== FALSE && !str_starts_with($binary, '/') && StreamWrapperManager::getScheme($binary) === FALSE) {
      // Going up from a named directory is kept as it is, since that can be a
      // link. Going up from the working directory is not.
      $binary = preg_match('#^(?:\.\.?/+)*+.+/\.\./#', $binary) ? $working . '/' . $binary : Path::makeAbsolute($binary, $working);
    }
    $io = new SymfonyStyle($input, $output);
    $io->success(sprintf('Installed Vale at %s.', $binary));
    $used = $this->valeEnvironment->binary();
    if ($used === NULL || !$this->samePath($used, $binary)) {
      // A setting that is set stops the search beside the web root.
      $io->writeln(match (TRUE) {
        Settings::get('vale_binary') === NULL => 'Add this to settings.php:',
        $binary === $default => "\$settings['vale_binary'] in settings.php does not name this binary. Remove it, or change it to:",
        default => "\$settings['vale_binary'] in settings.php does not name this binary. Change it to:",
      });
      $io->writeln(OutputFormatter::escape(sprintf("  \$settings['vale_binary'] = %s;", $this->setting($binary, dirname(DRUPAL_ROOT)))));
    }
    if ($this->valeEnvironment->configPath() === NULL) {
      // A setting that is set stops the search beside the web root.
      $hint = Settings::get('vale_config') === NULL
        ? "Add a .vale.ini at %s, or set \$settings['vale_config'] in settings.php."
        : "\$settings['vale_config'] in settings.php does not name a file Vale can read. Correct it, or remove it and add a .vale.ini at %s.";
      $io->writeln(OutputFormatter::escape(sprintf($hint, $this->valeEnvironment->besideWebRoot(ValeEnvironment::CONFIG_PATH))));
    }
    if ($input->getOption('no-wasm')) {
      return self::SUCCESS;
    }

    // The site looks for the browser build there when no setting names it.
    $wasmDefault = $this->valeEnvironment->inWebRoot(ValeEnvironment::WASM_DIRECTORY);
    $wasm = $input->getOption('wasm-dir');
    // The site reads a relative vale_wasm from the web root, so a relative
    // directory is taken from there too, wherever the command is run.
    $wasm = is_string($wasm) ? $this->valeEnvironment->inWebRoot(rtrim($wasm, '/')) : $wasmDefault;
    $wasmSha256 = $input->getOption('wasm-sha256');
    try {
      $installed = $this->valeInstaller->installWasm($wasm, $version, is_string($wasmSha256) ? $wasmSha256 : NULL);
    }
    catch (\RuntimeException | \InvalidArgumentException $e) {
      $this->writeError($input, $output, $e->getMessage());
      return self::FAILURE;
    }
    if (!$installed) {
      $io->note(sprintf('Vale %s has no browser build, so it was not installed. It needs Vale %s or later.', $version, ValeEnvironment::WASM_MINIMUM));
      return self::SUCCESS;
    }
    $io->success(sprintf("Installed Vale's browser build in %s.", $wasm));
    if (!$this->isServed($wasm)) {
      $io->warning('Browsers cannot load it from there. Give --wasm-dir a path from the web root, such as libraries/vale.');
      return self::SUCCESS;
    }
    $used = $this->valeEnvironment->inWebRoot($this->valeEnvironment->wasmDirectory());
    $same = $this->samePath($used, $wasm);
    if (!$same || !$this->isServed($used)) {
      $io->writeln(match (TRUE) {
        Settings::get('vale_wasm') === NULL => 'Add this to settings.php:',
        $same => "\$settings['vale_wasm'] in settings.php names this directory by a path browsers cannot load it from. Change it to:",
        $wasm === $wasmDefault => "\$settings['vale_wasm'] in settings.php does not name this directory. Remove it, or change it to:",
        default => "\$settings['vale_wasm'] in settings.php does not name this directory. Change it to:",
      });
      $io->writeln(OutputFormatter::escape(sprintf("  \$settings['vale_wasm'] = %s;", $this->setting($wasm, rtrim($this->valeEnvironment->inWebRoot(''), '/'), ''))));
    }
    return self::SUCCESS;
  }

  /**
   * Says whether browsers can load a file by its path.
   *
   * The site makes a URL only from a path that starts with the web root as
   * Drupal gives it, so another path to the same directory does not count.
   *
   * @param string $directory
   *   The whole path or stream URI of the directory that holds the file.
   *
   * @return bool
   *   TRUE when the path is under the web root, or is a stream URI.
   */
  private function isServed(string $directory): bool {
    $root = $this->valeEnvironment->inWebRoot('');
    return StreamWrapperManager::getScheme($directory) !== FALSE
      || (str_starts_with($directory, $root) && str_starts_with(Path::canonicalize($directory) . '/', Path::canonicalize($root) . '/'));
  }

  /**
   * Says whether two paths lead to the same place.
   *
   * @param string $first
   *   A path or stream URI.
   * @param string $second
   *   Another.
   *
   * @return bool
   *   TRUE when they do. A stream URI is only the same as itself.
   */
  private function samePath(string $first, string $second): bool {
    return $first === $second || (realpath($first) !== FALSE && realpath($first) === realpath($second));
  }

  /**
   * Gives a path as PHP for settings.php.
   *
   * Under the given root, the path is given from $app_root, so it holds
   * wherever the site is deployed.
   *
   * @param string $path
   *   The path.
   * @param string $root
   *   The directory $app_root is given from.
   * @param string $prefix
   *   What leads from $app_root to the root.
   *
   * @return string
   *   The PHP.
   */
  private function setting(string $path, string $root, string $prefix = '/..'): string {
    return str_starts_with($path, $root . '/')
      ? '$app_root . ' . var_export($prefix . '/' . substr($path, strlen($root) + 1), TRUE)
      : var_export($path, TRUE);
  }

}
