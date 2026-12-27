<?php

declare(strict_types=1);

namespace Drupal\vale_ai\Hook;

use Drupal\Core\Asset\AttachedAssetsInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\vale_ai\Controller\SuggestController;
use Drupal\vale_ai\Rewriter;

/**
 * Offers AI rewrites where an author sees Vale's findings.
 */
class ValeAiHooks {

  /**
   * The base module's libraries that show findings while editing.
   */
  protected const array LIBRARIES = ['findings', 'ckeditor5.findings'];

  /**
   * Constructs a ValeAiHooks.
   *
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\vale_ai\Rewriter $rewriter
   *   The rewriter.
   */
  public function __construct(
    protected AccountInterface $currentUser,
    protected Rewriter $rewriter,
  ) {}

  /**
   * Implements hook_js_settings_alter().
   *
   * A page that shows findings gets the address of the rewrite endpoint,
   * when the user may use it and the site has a chat model, and the longest
   * sentence it takes. The browser offers rewrites only when it has the
   * address.
   *
   * @param array<string, mixed> $settings
   *   The page's settings.
   * @param \Drupal\Core\Asset\AttachedAssetsInterface $assets
   *   The page's assets.
   */
  #[Hook('js_settings_alter')]
  public function jsSettingsAlter(array &$settings, AttachedAssetsInterface $assets): void {
    if (
      !is_array($settings['vale'] ?? NULL)
      || !$this->currentUser->hasPermission('use vale check')
      || !$this->currentUser->hasPermission('use vale ai rewrites')
      || !$this->rewriter->hasModel()
    ) {
      return;
    }
    $settings['vale']['suggest'] = Url::fromRoute('vale_ai.suggest')->toString();
    // A longer sentence is refused, so the browser does not send one.
    $settings['vale']['suggestMaxLength'] = SuggestController::MAX_LENGTH;
  }

  /**
   * Implements hook_library_info_alter().
   *
   * @param array<string, array<string, mixed>> $libraries
   *   The libraries of one extension.
   * @param string $extension
   *   The extension.
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, string $extension): void {
    if ($extension !== 'vale') {
      return;
    }
    foreach (self::LIBRARIES as $name) {
      if (isset($libraries[$name])) {
        $libraries[$name]['dependencies'][] = 'vale_ai/suggest';
      }
    }
  }

}
