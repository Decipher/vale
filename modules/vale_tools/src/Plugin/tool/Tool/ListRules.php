<?php

declare(strict_types=1);

namespace Drupal\vale_tools\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\FailureCategory;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\vale\ValeEnvironment;
use Drupal\vale_tools\LimitedCheckTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists the rules Vale loads, as drush vale:rules does.
 */
#[Tool(
  id: 'vale_list_rules',
  label: new TranslatableMarkup('List the Vale rules'),
  description: new TranslatableMarkup('Lists the style rules the site checks prose against, each with its name, level (error, warning or suggestion), message, description and link. Call it to learn the house style before you write.'),
  operation: ToolOperation::Read,
  input_definitions: [],
  output_definitions: [
    'rules' => new ListOutputDefinition(
      label: new TranslatableMarkup('Rules'),
      description: new TranslatableMarkup('The rules, sorted by name.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Rule'),
        description: new TranslatableMarkup('One rule Vale loads.'),
        property_definitions: [
          'rule' => new OutputDefinition('string', new TranslatableMarkup('Rule'), new TranslatableMarkup('The rule name, such as Demo.Very.')),
          'level' => new OutputDefinition('string', new TranslatableMarkup('Level'), new TranslatableMarkup('error, warning or suggestion, as the rule file sets it, or error for a built-in rule.')),
          'message' => new OutputDefinition('string', new TranslatableMarkup('Message'), new TranslatableMarkup('The message an alert from the rule gives.'), required: FALSE),
          'description' => new OutputDefinition('string', new TranslatableMarkup('Description'), new TranslatableMarkup('Why the rule exists.'), required: FALSE),
          'link' => new OutputDefinition('string', new TranslatableMarkup('Link'), new TranslatableMarkup('A page about the rule.'), required: FALSE),
        ],
      ),
    ),
  ],
  permission: 'use vale check',
)]
final class ListRules extends ToolBase {

  use LimitedCheckTrait;

  /**
   * The Vale environment.
   */
  protected ValeEnvironment $valeEnvironment;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->valeEnvironment = $container->get('vale.environment');
    $instance->checkLimiter = $container->get('vale.check_limiter');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    // Listing the styles runs Vale when the listing is not cached, so the
    // call is limited as a check is.
    return $this->withinLimits(function (): ExecutableResult {
      // The reason can name server paths, so it is not passed on.
      if ($this->valeEnvironment->unavailableReason() !== NULL) {
        return ExecutableResult::failure(new TranslatableMarkup('Vale is not available.'), category: FailureCategory::Runtime);
      }
      $rules = [];
      foreach ($this->valeEnvironment->rules() as $rule => $definition) {
        $rules[] = ['rule' => $rule] + $definition;
      }
      return ExecutableResult::success(
        new TranslatableMarkup('Vale loads @count rules.', ['@count' => count($rules)]),
        ['rules' => $rules],
      );
    });
  }

}
