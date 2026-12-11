<?php

declare(strict_types=1);

namespace Drupal\vale\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Gives the module's help page.
 */
class ValeHelpHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): string {
    if ($route_name !== 'help.page.vale') {
      return '';
    }
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('The Vale module checks the prose in text fields against your style guide, with the <a href=":vale">Vale</a> style linter. An error-level alert stops the save, or in publish-only mode, only the save that publishes. Warnings and suggestions are shown to the author. For more information, see the <a href=":documentation">online documentation for the Vale module</a>.', [
      ':vale' => 'https://vale.sh',
      ':documentation' => 'https://www.drupal.org/project/vale',
    ]) . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Turning on checks for a field') . '</dt>';
    $output .= '<dd>' . $this->t('Edit a text field and open <em>Prose checks</em>. You can turn rules off or change their level for that field.') . '</dd>';
    $output .= '<dt>' . $this->t('Checking Canvas pages') . '</dt>';
    $output .= '<dd>' . $this->t('With the Canvas module, turn the check on for the text in components on the <em>Canvas</em> tab of <em>Configuration &gt; Content authoring &gt; Vale</em>. An error stops the page being published.') . '</dd>';
    $output .= '<dt>' . $this->t('Showing findings while editing') . '</dt>';
    $output .= '<dd>' . $this->t('Authors with the <em>Use the Vale check endpoint</em> permission see findings while they type. In CKEditor 5, add the <em>Vale findings</em> button to the toolbar of the text format.') . '</dd>';
    $output .= '<dt>' . $this->t('Finding problems in existing content') . '</dt>';
    $output .= '<dd>' . $this->t('Check content from the prose linting report, with the <em>Check prose with Vale</em> action, or with the <code>vale:lint</code> command.') . '</dd>';
    $output .= '<dt>' . $this->t('Changing the site settings') . '</dt>';
    $output .= '<dd>' . $this->t('Choose when a save is refused, and set the limits, at <em>Configuration &gt; Content authoring &gt; Vale</em>.') . '</dd>';
    $output .= '<dt>' . $this->t('Setting up Vale') . '</dt>';
    $output .= '<dd>' . $this->t('Put the Vale binary at <code>bin/vale</code> and its configuration at <code>.vale.ini</code> beside the web root, or name them in <code>settings.php</code>. The status report says whether Vale can run.') . '</dd>';
    return $output . '</dl>';
  }

}
