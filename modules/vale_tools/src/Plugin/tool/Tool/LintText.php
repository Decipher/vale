<?php

declare(strict_types=1);

namespace Drupal\vale_tools\Plugin\tool\Tool;

use Drupal\Core\Language\LanguageManagerInterface;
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
use Drupal\vale\FieldLinter;
use Drupal\vale_tools\LimitedCheckTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Checks a piece of prose with Vale and gives back the alerts.
 *
 * Nothing is stored. An agent calls this before it saves the text. The text
 * is checked with the site's .vale.ini as it is, with no field's settings.
 */
#[Tool(
  id: 'vale_lint_text',
  label: new TranslatableMarkup('Check prose with Vale'),
  description: new TranslatableMarkup('Checks text against the site style rules with the Vale linter. Call it on prose you wrote before you save it, then fix each alert. Each alert has the rule, level (error, warning or suggestion), message, line, start and end columns, and the matched words.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'text' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Text'),
      description: new TranslatableMarkup('The prose to check.'),
      constraints: ['Length' => ['max' => CheckLimiter::MAX_LENGTH]],
    ),
    'markup' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Markup'),
      description: new TranslatableMarkup('How the text is written: html, md or txt. Defaults to html.'),
      required: FALSE,
      default_value: 'html',
      constraints: ['Choice' => ['choices' => ['html', 'md', 'txt'], 'message' => 'Markup must be html, md or txt.']],
    ),
    'langcode' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language code of the text, such as en. Leave it out for English.'),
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
final class LintText extends ToolBase {

  use LimitedCheckTrait;

  /**
   * The field linter, which also lints text with no field.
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
    $instance->fieldLinter = $container->get('vale.field_linter');
    $instance->checkLimiter = $container->get('vale.check_limiter');
    $instance->languageManager = $container->get('language_manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $langcode = $values['langcode'] ?? NULL;
    if ($langcode !== NULL && $this->languageManager->getLanguage($langcode) === NULL) {
      throw new InputException('The language is not a language of the site.', inputNames: ['langcode']);
    }
    // An agent draft is not content yet, so it is not stored.
    return $this->withinLimits(fn (): ExecutableResult => $this->alertsResult(
      $this->fieldLinter->lintWithoutField($values['text'], $values['markup'] ?? 'html', $langcode),
    ));
  }

}
