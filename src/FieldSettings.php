<?php

declare(strict_types=1);

namespace Drupal\vale;

use Drupal\Core\Field\FieldConfigInterface as CoreFieldConfigInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\field\FieldConfigInterface;

/**
 * The Vale settings of one field.
 *
 * They are kept as third-party settings on the field's FieldConfig. A Canvas
 * component tree is a base field, so its settings are kept on a base field
 * override instead. They can only narrow what Vale reports: drop rules,
 * change a rule's level, or raise the minimum level. A rule the codebase's
 * configuration does not load can never be added, so the settings are safe
 * for anyone who can edit fields.
 */
final readonly class FieldSettings {

  /**
   * The field types that hold prose, which Vale checks by itself.
   *
   * Other modules add more. supportedFieldTypes() lists them all.
   */
  public const array FIELD_TYPES = ['text', 'text_long', 'text_with_summary', 'string', 'string_long'];

  /**
   * The field type of a Canvas component tree.
   */
  public const string COMPONENT_TREE = 'component_tree';

  /**
   * The form value for a rule that is turned off.
   */
  public const string OFF = 'off';

  /**
   * Constructs a FieldSettings.
   *
   * @param bool $enabled
   *   Whether the field is linted.
   * @param string $minLevel
   *   The lowest level that is reported.
   * @param string[] $disabledRules
   *   The rules that are not reported.
   * @param array<string, string> $levelOverrides
   *   New levels, keyed by rule.
   * @param string $profile
   *   The name the field's values are linted under, or an empty string for
   *   "<entity_type>.<bundle>.<field>".
   * @param string[] $skippedProps
   *   For a component tree, the component props that are not linted.
   */
  public function __construct(
    public bool $enabled = FALSE,
    public string $minLevel = Alert::SUGGESTION,
    public array $disabledRules = [],
    public array $levelOverrides = [],
    public string $profile = '',
    public array $skippedProps = [],
  ) {}

  /**
   * Gives the settings of a field.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field
   *   The field.
   *
   * @return self
   *   Its settings. A field that cannot hold prose, or is not a configurable
   *   field, is not enabled. A component tree is enabled by a base field
   *   override.
   */
  public static function forField(FieldDefinitionInterface $field): self {
    if (!$field instanceof CoreFieldConfigInterface) {
      return new self();
    }
    $configurable = self::fieldType($field->getType()) !== NULL && $field instanceof FieldConfigInterface;
    if (!$configurable && $field->getType() !== self::COMPONENT_TREE) {
      return new self();
    }
    return self::fromArray($field->getThirdPartySettings('vale'));
  }

  /**
   * Gives every field type Vale can check, with where its text is.
   *
   * The types in FIELD_TYPES come first. A module adds a type by giving its
   * field type definition a "vale" key in hook_field_info_alter(), with:
   * - properties: the item properties that hold text. The first is the main
   *   one.
   * - format: the item property that holds the text format, or NULL for
   *   plain text.
   * A "vale" key on a type in FIELD_TYPES replaces what Vale gives it.
   *
   * @return array<string, array{properties: non-empty-list<string>, format: string|null}>
   *   Where the text is, keyed by field type.
   */
  public static function supportedFieldTypes(): array {
    $types = [];
    foreach (self::FIELD_TYPES as $type) {
      $types[$type] = [
        'properties' => ['value'],
        'format' => in_array($type, FieldLinter::PLAIN_TYPES, TRUE) ? NULL : 'format',
      ];
    }
    // This is a static method, so it cannot be given the plugin manager. The
    // manager caches the definitions, with any "vale" keys in them.
    $definitions = \Drupal::hasService('plugin.manager.field.field_type')
      ? \Drupal::service('plugin.manager.field.field_type')->getDefinitions()
      : [];
    foreach ($definitions as $type => $definition) {
      $vale = is_array($definition) ? ($definition['vale'] ?? NULL) : NULL;
      if (!is_array($vale)) {
        continue;
      }
      $properties = array_values(array_filter(is_array($vale['properties'] ?? NULL) ? $vale['properties'] : [], static fn (mixed $property): bool => is_string($property) && $property !== ''));
      $format = $vale['format'] ?? NULL;
      if ($properties !== [] && (is_string($format) || $format === NULL)) {
        $types[$type] = ['properties' => $properties, 'format' => $format];
      }
    }
    return $types;
  }

  /**
   * Gives where the text is in a field type Vale can check.
   *
   * @param string $type
   *   The field type.
   *
   * @return array{properties: non-empty-list<string>, format: string|null}|null
   *   What supportedFieldTypes() gives for it, or NULL when Vale does not
   *   check it.
   */
  public static function fieldType(string $type): ?array {
    return self::supportedFieldTypes()[$type] ?? NULL;
  }

  /**
   * Makes settings from stored or submitted values.
   *
   * @param array<mixed> $values
   *   The values.
   *
   * @return self
   *   The settings. Values of the wrong type are left at their defaults.
   */
  public static function fromArray(array $values): self {
    $overrides = [];
    // Rule names hold dots, which configuration keys cannot, so the changes
    // are stored as a list of rule and level pairs.
    foreach (is_array($values['level_overrides'] ?? NULL) ? $values['level_overrides'] : [] as $override) {
      $rule = is_array($override) ? ($override['rule'] ?? NULL) : NULL;
      $level = is_array($override) ? ($override['level'] ?? NULL) : NULL;
      if (is_string($rule) && is_string($level) && Alert::weight($level) >= 0) {
        $overrides[$rule] = $level;
      }
    }
    return new self(
      !empty($values['enabled']),
      self::normalizeLevel($values['min_level'] ?? NULL),
      array_values(array_filter(is_array($values['disabled_rules'] ?? NULL) ? $values['disabled_rules'] : [], is_string(...))),
      $overrides,
      is_string($values['profile'] ?? NULL) ? $values['profile'] : '',
      array_values(array_filter(is_array($values['skipped_props'] ?? NULL) ? $values['skipped_props'] : [], is_string(...))),
    );
  }

  /**
   * Gives a valid minimum level.
   *
   * @param mixed $level
   *   A stored or submitted level.
   *
   * @return string
   *   The level, or "suggestion" when it is not a level.
   */
  public static function normalizeLevel(mixed $level): string {
    return is_string($level) && Alert::weight($level) >= 0 ? $level : Alert::SUGGESTION;
  }

  /**
   * Gives the settings as stored values.
   *
   * @return array{enabled: bool, min_level: string, disabled_rules: string[], level_overrides: list<array{rule: string, level: string}>, profile: string, skipped_props?: string[]}
   *   The values. Skipped props are left out when there are none, so other
   *   fields do not store them.
   */
  public function toArray(): array {
    $overrides = [];
    foreach ($this->levelOverrides as $rule => $level) {
      $overrides[] = ['rule' => $rule, 'level' => $level];
    }
    $values = [
      'enabled' => $this->enabled,
      'min_level' => $this->minLevel,
      'disabled_rules' => $this->disabledRules,
      'level_overrides' => $overrides,
      'profile' => $this->profile,
    ];
    if ($this->skippedProps !== []) {
      $values['skipped_props'] = $this->skippedProps;
    }
    return $values;
  }

  /**
   * Gives the name a field's values are linted under.
   *
   * Vale matches .vale.ini sections against "<name>.<extension>", so a
   * section such as [*.field_callout.md] or [docs_callout.md] applies to one
   * field only.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field
   *   The field.
   *
   * @return string
   *   The profile, or "<entity_type>.<bundle>.<field>".
   */
  public function name(FieldDefinitionInterface $field): string {
    if ($this->profile !== '') {
      return $this->profile;
    }
    $entity_type = $field->getTargetEntityTypeId();
    return implode('.', [$entity_type, $field->getTargetBundle() ?? $entity_type, $field->getName()]);
  }

  /**
   * Applies the settings to the alerts Vale reported.
   *
   * Disabled rules are dropped first, then levels are changed, then alerts
   * below the minimum level are dropped.
   *
   * ValeCommon.alerts() in js/vale-common.js applies the settings in the same
   * order to what the browser build reports. Change both, and
   * BrowserParityTest checks that they agree.
   *
   * @param \Drupal\vale\Alert[] $alerts
   *   The alerts.
   *
   * @return \Drupal\vale\Alert[]
   *   The alerts that are reported.
   */
  public function filter(array $alerts): array {
    $minimum = Alert::weight($this->minLevel);
    $kept = [];
    foreach ($alerts as $alert) {
      if (in_array($alert->rule, $this->disabledRules, TRUE)) {
        continue;
      }
      if (isset($this->levelOverrides[$alert->rule])) {
        $alert = $alert->withLevel($this->levelOverrides[$alert->rule]);
      }
      if (Alert::weight($alert->level) >= $minimum) {
        $kept[] = $alert;
      }
    }
    return $kept;
  }

  /**
   * Lists the rules the settings name that Vale does not load.
   *
   * @param array<string, mixed> $catalogue
   *   The rules Vale loads, keyed by name.
   *
   * @return string[]
   *   The unknown rule names.
   */
  public function unknownRules(array $catalogue): array {
    $named = array_unique([...$this->disabledRules, ...array_keys($this->levelOverrides)]);
    return array_values(array_filter($named, static fn (string $rule): bool => !isset($catalogue[$rule])));
  }

}
