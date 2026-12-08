<?php

declare(strict_types=1);

namespace Drupal\vale_tools\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Exception\InputException;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\vale\CheckLimiter;
use Drupal\vale\FieldCheckAccess;
use Drupal\vale\FieldLinter;
use Drupal\vale_tools\LimitedCheckTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Checks text as a value of a field, as a save would check it.
 *
 * The field's minimum level, disabled rules and level overrides apply, and
 * its .vale.ini section. The account must be able to make content of the
 * bundle, or edit the entity named by the id, and edit the field. That is
 * the access the check endpoint asks for. Nothing is stored.
 */
#[Tool(
  id: 'vale_lint_field',
  label: new TranslatableMarkup('Check a field value with Vale'),
  description: new TranslatableMarkup("Checks text as a value of one field, with that field's own Vale settings, the way saving the content would. Call it on text you are about to save into the field, then fix each alert. Depending on the site's settings, an error-level alert stops every save or only a save that publishes. Each alert has the rule, level (error, warning or suggestion), message, line, start and end columns, and the matched words."),
  operation: ToolOperation::Read,
  input_definitions: [
    'entity_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity type'),
      description: new TranslatableMarkup('The entity type, such as node.'),
    ),
    'bundle' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Bundle'),
      description: new TranslatableMarkup('The bundle, such as article.'),
    ),
    'field_name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Field'),
      description: new TranslatableMarkup('The machine name of the field, such as body.'),
    ),
    'text' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Text'),
      description: new TranslatableMarkup('The text to check, as it would be saved in the field.'),
      constraints: ['Length' => ['max' => CheckLimiter::MAX_LENGTH]],
    ),
    'format' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Text format'),
      description: new TranslatableMarkup('The text format of the value, such as basic_html. Leave it out for a field with no format.'),
      required: FALSE,
    ),
    'langcode' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language code of the translation, such as en. Leave it out for English.'),
      required: FALSE,
    ),
    'id' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity ID'),
      description: new TranslatableMarkup('The ID of the entity the text is for, when it exists. Leave it out for new content.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'status' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Status'),
      description: new TranslatableMarkup('checked, when Vale ran.'),
    ),
    'alerts' => new ListOutputDefinition(
      label: new TranslatableMarkup('Alerts'),
      description: new TranslatableMarkup('The problems Vale found. Empty when the text is clean.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Alert'),
        description: new TranslatableMarkup('One problem Vale found.'),
        property_definitions: [
          'rule' => new OutputDefinition('string', new TranslatableMarkup('Rule'), new TranslatableMarkup('The Vale rule, such as Demo.Very.')),
          'level' => new OutputDefinition('string', new TranslatableMarkup('Level'), new TranslatableMarkup('error, warning or suggestion.')),
          'message' => new OutputDefinition('string', new TranslatableMarkup('Message'), new TranslatableMarkup('What is wrong.')),
          'line' => new OutputDefinition('integer', new TranslatableMarkup('Line'), new TranslatableMarkup('The line, counted from 1.')),
          'start' => new OutputDefinition('integer', new TranslatableMarkup('Start'), new TranslatableMarkup('The first column, counted from 1.')),
          'end' => new OutputDefinition('integer', new TranslatableMarkup('End'), new TranslatableMarkup('The last column.')),
          'match' => new OutputDefinition('string', new TranslatableMarkup('Match'), new TranslatableMarkup('The words the rule matched.'), required: FALSE),
          'description' => new OutputDefinition('string', new TranslatableMarkup('Description'), new TranslatableMarkup('Why the rule exists.'), required: FALSE),
          'link' => new OutputDefinition('string', new TranslatableMarkup('Link'), new TranslatableMarkup('A page about the rule.'), required: FALSE),
        ],
      ),
    ),
  ],
  permission: 'use vale check',
)]
final class LintField extends ToolBase {

  use LimitedCheckTrait;

  /**
   * The field lookup and its access check.
   */
  protected FieldCheckAccess $fieldCheckAccess;

  /**
   * The field linter.
   */
  protected FieldLinter $fieldLinter;

  /**
   * The language manager.
   */
  protected LanguageManagerInterface $languageManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->fieldCheckAccess = $container->get('vale.field_check_access');
    $instance->fieldLinter = $container->get('vale.field_linter');
    $instance->checkLimiter = $container->get('vale.check_limiter');
    $instance->languageManager = $container->get('language_manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // An unknown bundle has no access handler to ask.
    $access = $this->fieldCheckAccess->bundleExists($values['entity_type'], $values['bundle'])
      ? $this->fieldCheckAccess->access($values['entity_type'], $values['bundle'], $values['field_name'], $values['id'] ?? NULL, $account)
      : AccessResult::forbidden('Unknown entity type or bundle.');
    return $return_as_object ? $access : $access->isAllowed();
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $field = $this->fieldCheckAccess->field($values['entity_type'], $values['bundle'], $values['field_name']);
    if (!$field instanceof FieldDefinitionInterface) {
      throw new InputException('This field is not checked by Vale.', inputNames: ['field_name']);
    }
    $langcode = $values['langcode'] ?? NULL;
    if ($langcode !== NULL && $this->languageManager->getLanguage($langcode) === NULL) {
      throw new InputException('The language is not a language of the site.', inputNames: ['langcode']);
    }
    // Text that is still being written is not stored.
    return $this->withinLimits(fn (): ExecutableResult => $this->alertsResult(
      $this->fieldLinter->lintText($field, $values['text'], $values['format'] ?? NULL, FALSE, $langcode),
    ));
  }

}
