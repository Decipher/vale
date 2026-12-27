<?php

declare(strict_types=1);

namespace Drupal\vale\Form;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\field\FieldConfigInterface;
use Drupal\vale\FieldSettings;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Turns the Vale check on or off for many fields at once.
 *
 * It sets the same "Check with Vale" setting as the field edit form, so
 * nothing new is stored. A field's other Vale settings are kept, and stay on
 * the field edit form. A field the user may not edit is listed, but cannot be
 * changed.
 */
final class FieldsForm extends FormBase {

  /**
   * Constructs a FieldsForm.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface $entityTypeBundleInfo
   *   The bundle info.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityTypeBundleInfoInterface $entityTypeBundleInfo,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get('entity_type.manager'),
      $container->get('entity_type.bundle.info'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'vale_fields';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#tree'] = TRUE;
    // The list changes when a field is added, changed or deleted.
    (new CacheableMetadata())
      ->addCacheTags($this->entityTypeManager->getDefinition('field_config')->getListCacheTags())
      ->applyTo($form);

    $groups = $this->fields();
    if ($groups === []) {
      $form['none'] = [
        '#markup' => $this->t('No field can be checked yet. Add a text field or a plain text field first.'),
      ];
      return $form;
    }

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Check a field to check its text with Vale whenever content is saved. A field keeps its other settings, such as its minimum level and rules. Edit the field to change them.') . '</p>',
    ];
    $all_shown = [];
    $all_checked = [];
    foreach ($groups as $entity_type_id => $fields) {
      $bundles = $this->entityTypeBundleInfo->getBundleInfo($entity_type_id);
      $options = [];
      $checked = [];
      foreach ($fields as $id => $field) {
        $editable = $field->access('update');
        $edit = "$entity_type_id-field-edit-form";
        $options[$id] = [
          'bundle' => (string) ($bundles[$field->getTargetBundle()]['label'] ?? $field->getTargetBundle()),
          // Each checkbox is named after the #title of this cell.
          'title' => ['data' => ['#plain_text' => $field->getLabel(), '#title' => $field->getLabel()]],
          'name' => $field->getName(),
          'operations' => $editable && $field->hasLinkTemplate($edit) ? [
            'data' => ['#type' => 'link', '#title' => $this->t('Edit'), '#url' => $field->toUrl($edit)],
          ] : '',
        ];
        if ($editable) {
          $all_shown[] = $id;
        }
        else {
          $options[$id]['#disabled'] = TRUE;
        }
        if (FieldSettings::forField($field)->enabled) {
          $checked[$id] = $id;
        }
      }
      $all_checked = [...$all_checked, ...array_keys($checked)];
      $form['fields'][$entity_type_id] = [
        '#type' => 'details',
        '#title' => $this->t('@type: @fields, @checked checked', [
          '@type' => $this->entityTypeManager->getDefinition($entity_type_id)->getLabel(),
          '@fields' => $this->formatPlural(count($fields), '1 field', '@count fields'),
          '@checked' => count($checked),
        ]),
        // A site with many fields starts with each group closed.
        '#open' => count($groups) === 1,
        'table' => [
          '#type' => 'tableselect',
          '#header' => [
            'bundle' => $this->t('Bundle'),
            'title' => $this->t('Field'),
            'name' => $this->t('Machine name'),
            'operations' => $this->t('Operations'),
          ],
          '#options' => $options,
          '#default_value' => $checked,
          '#js_select' => TRUE,
        ],
      ];
    }
    // The form is built again on submit, so a field added since the page
    // opened would be in the list. The page sends the fields it lets the
    // user change, and only those are saved. It also sends which ones it
    // showed as checked, to tell a box the user changed from a field changed
    // elsewhere since.
    $form['shown'] = [
      '#type' => 'hidden',
      '#default_value' => implode(' ', $all_shown),
    ];
    $form['checked'] = [
      '#type' => 'hidden',
      '#default_value' => implode(' ', $all_checked),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save configuration'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $shown = explode(' ', (string) $form_state->getValue('shown'));
    $checked = explode(' ', (string) $form_state->getValue('checked'));
    foreach ($this->fields() as $entity_type_id => $fields) {
      $values = $form_state->getValue(['fields', $entity_type_id, 'table']);
      foreach (array_intersect_key($fields, array_flip($shown)) as $id => $field) {
        // A disabled checkbox ignores what is sent, but check access again.
        if (!$field->access('update')) {
          continue;
        }
        $enabled = is_array($values) && !empty($values[$id]);
        // Only the fields the user changed are saved, and only their switch is
        // set.
        if ($enabled !== in_array($id, $checked, TRUE) && $enabled !== FieldSettings::forField($field)->enabled) {
          $field->setThirdPartySetting('vale', 'enabled', $enabled)->save();
        }
      }
    }
    $this->messenger()->addStatus($this->t('The configuration options have been saved.'));
  }

  /**
   * Lists the fields that the field edit form offers the check on.
   *
   * @return array<string, array<string, \Drupal\field\FieldConfigInterface>>
   *   The fields, keyed by ID, grouped by entity type. Groups are sorted by
   *   entity type, and fields by bundle and label.
   */
  private function fields(): array {
    // The field config storage matches each property to one value only, so
    // the types are matched here.
    $groups = [];
    foreach ($this->entityTypeManager->getStorage('field_config')->loadMultiple() as $id => $field) {
      if (in_array($field->getType(), FieldSettings::FIELD_TYPES, TRUE)) {
        $groups[$field->getTargetEntityTypeId()][(string) $id] = $field;
      }
    }
    ksort($groups);
    $order = static fn (FieldConfigInterface $field): array => [$field->getTargetBundle(), (string) $field->getLabel()];
    foreach ($groups as &$group) {
      uasort($group, static fn (FieldConfigInterface $a, FieldConfigInterface $b): int => $order($a) <=> $order($b));
    }
    unset($group);
    return $groups;
  }

}
