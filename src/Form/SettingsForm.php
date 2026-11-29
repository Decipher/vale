<?php

declare(strict_types=1);

namespace Drupal\vale\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\ToConfig;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sets how Vale checks text across the site.
 *
 * The paths to the binary and the styles are not here. They stay in
 * settings.php, as they differ from server to server.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The module handler.
   */
  protected ModuleHandlerInterface $moduleHandler;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->entityTypeManager = $container->get('entity_type.manager');
    $form->moduleHandler = $container->get('module_handler');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['vale.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'vale_settings';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    // A value set in settings.php wins over the one saved here.
    $settings = $this->configFactory->get('vale.settings');
    $overridden = array_filter(array_keys($settings->getRawData()), $settings->hasOverrides(...));
    if ($overridden !== []) {
      $form['overridden'] = [
        '#theme' => 'status_messages',
        '#message_list' => [
          'warning' => [
            $this->t('These settings are set in settings.php, which wins over this form: %keys.', ['%keys' => implode(', ', $overridden)]),
          ],
        ],
        '#status_headings' => ['warning' => $this->t('Warning message')],
      ];
    }

    $form['saving'] = [
      '#type' => 'details',
      '#title' => $this->t('Saving content'),
      '#open' => TRUE,
    ];
    $form['saving']['publish_only'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Refuse errors only when content is published'),
      '#description' => $this->t('Drafts save with their errors, and only the save that publishes is refused. Without this, any save with an error is refused.'),
      '#config_target' => 'vale.settings:publish_only',
    ];
    $form['saving']['fail_closed'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Refuse a save when Vale cannot check its text'),
      '#description' => $this->t('Without this, the save goes through with a notice.'),
      '#config_target' => 'vale.settings:fail_closed',
    ];
    // Only the Workspaces module publishes a workspace.
    if ($this->moduleHandler->moduleExists('workspaces')) {
      $form['saving']['workspace_mode'] = [
        '#type' => 'select',
        '#title' => $this->t('Before a workspace is published'),
        '#options' => [
          'block' => $this->t('Stop it on errors'),
          'advise' => $this->t('List the alerts'),
          'off' => $this->t('Do not check'),
        ],
        '#config_target' => 'vale.settings:workspace_mode',
      ];
    }

    $form['extensions'] = [
      '#type' => 'details',
      '#title' => $this->t('File extensions'),
      '#description' => $this->t('Vale reads text by its file extension, such as <code>html</code> or <code>md</code>. Give a text format its own extension when its text is not HTML.'),
      '#open' => TRUE,
    ];
    $form['extensions']['default_extension'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Default extension'),
      '#size' => 10,
      '#maxlength' => 16,
      '#required' => TRUE,
      '#config_target' => 'vale.settings:default_extension',
    ];
    if ($this->entityTypeManager->hasDefinition('filter_format')) {
      foreach ($this->entityTypeManager->getStorage('filter_format')->loadMultiple() as $id => $format) {
        $form['extensions']['format_' . $id] = [
          '#type' => 'textfield',
          '#title' => $this->t('Extension for %format', ['%format' => $format->label()]),
          '#size' => 10,
          '#maxlength' => 16,
          '#placeholder' => $this->t('Default'),
          // An empty box takes the format off the list.
          '#config_target' => new ConfigTarget(
            'vale.settings',
            'formats.' . $id,
            toConfig: static fn (string $value): string|ToConfig => $value === '' ? ToConfig::DeleteKey : $value,
          ),
        ];
      }
    }

    $form['limits'] = [
      '#type' => 'details',
      '#title' => $this->t('Limits'),
      '#open' => TRUE,
    ];
    $form['limits']['timeout'] = [
      '#type' => 'number',
      '#title' => $this->t('Time limit for one Vale run'),
      '#field_suffix' => $this->t('seconds'),
      '#min' => 1,
      '#max' => 300,
      '#required' => TRUE,
      '#config_target' => 'vale.settings:timeout',
    ];
    $form['limits']['check_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Checks each user may ask for in one window'),
      '#description' => $this->t('The check endpoint refuses a user who asks for more. Editing forms and the CKEditor 5 button use it.'),
      '#min' => 1,
      '#required' => TRUE,
      '#config_target' => 'vale.settings:check_limit',
    ];
    $form['limits']['check_window'] = [
      '#type' => 'number',
      '#title' => $this->t('Length of the window'),
      '#field_suffix' => $this->t('seconds'),
      '#min' => 1,
      '#required' => TRUE,
      '#config_target' => 'vale.settings:check_window',
    ];

    return parent::buildForm($form, $form_state);
  }

}
