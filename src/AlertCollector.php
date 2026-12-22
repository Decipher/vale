<?php

declare(strict_types=1);

namespace Drupal\vale;

use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\FieldableEntityInterface;

/**
 * Holds the findings of this request that did not stop a save.
 *
 * Warnings and suggestions never become violations, and in publish-only mode
 * neither do errors on a draft. The validators put them here, and a form
 * handler or the JSON:API response subscriber shows them.
 */
class AlertCollector {

  /**
   * How deep components are followed up to their host.
   */
  private const int MAX_DEPTH = 10;

  /**
   * The findings, keyed so a value validated twice is listed once.
   *
   * @var array<string, array{entity: \Drupal\Core\Entity\FieldableEntityInterface, field: string, delta: int, place: string, alert: \Drupal\vale\Alert, parents: list<array{entity: \Drupal\Core\Entity\FieldableEntityInterface, field: string}>|null}>
   */
  protected array $alerts = [];

  /**
   * Why values were not checked, keyed by reason.
   *
   * @var array<string, string>
   */
  protected array $unchecked = [];

  /**
   * Constructs an AlertCollector.
   *
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface $entityTypeBundleInfo
   *   The bundle info service, which names a component by its bundle.
   */
  public function __construct(
    protected EntityTypeBundleInfoInterface $entityTypeBundleInfo,
  ) {}

  /**
   * Whether any opted-in value was linted in this request.
   */
  protected bool $linted = FALSE;

  /**
   * Records that an opted-in value was linted, or was meant to be.
   */
  public function markLinted(): void {
    $this->linted = TRUE;
  }

  /**
   * Says whether any opted-in value was linted.
   *
   * @return bool
   *   TRUE when one was.
   */
  public function hasLinted(): bool {
    return $this->linted;
  }

  /**
   * Adds a finding that did not stop the save.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity that holds the value.
   * @param string $field
   *   The field name.
   * @param int $delta
   *   The value's delta.
   * @param \Drupal\vale\Alert $alert
   *   The finding.
   * @param string $place
   *   Where in the value the finding is, such as a component and prop in a
   *   Canvas component tree, or an empty string.
   * @param list<array{entity: \Drupal\Core\Entity\FieldableEntityInterface, field: string}> $parents
   *   The reference fields that hold a component, from the host down. Leave
   *   it out to find them from the component when the alerts are given.
   */
  public function add(FieldableEntityInterface $entity, string $field, int $delta, Alert $alert, string $place = '', ?array $parents = NULL): void {
    $this->linted = TRUE;
    $key = $this->key($entity, $field, $delta, $alert, $place);
    // Nothing is loaded here. This runs inside entity validation, and on a
    // site whose workspace manager is decorated, loading an entity at this
    // point made core's workspace conflict check refuse a paragraph that a
    // form validated by itself. Labels are worked out in alerts(), once
    // validation has finished.
    $this->alerts[$key] = [
      'entity' => $entity,
      'field' => $field,
      'delta' => $delta,
      'place' => $place,
      'alert' => $alert,
      'parents' => $parents,
    ];
  }

  /**
   * Removes an alert, once it has become an error that refuses the save.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity the alert is in.
   * @param string $field
   *   The field name.
   * @param int $delta
   *   The field delta.
   * @param \Drupal\vale\Alert $alert
   *   The alert.
   * @param string $place
   *   Where in the value the alert is, or an empty string.
   */
  public function remove(FieldableEntityInterface $entity, string $field, int $delta, Alert $alert, string $place = ''): void {
    unset($this->alerts[$this->key($entity, $field, $delta, $alert, $place)]);
  }

  /**
   * Gives the key an alert is collected under.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity the alert is in.
   * @param string $field
   *   The field name.
   * @param int $delta
   *   The field delta.
   * @param \Drupal\vale\Alert $alert
   *   The alert.
   * @param string $place
   *   Where in the value the alert is, or an empty string.
   *
   * @return string
   *   The key.
   */
  protected function key(FieldableEntityInterface $entity, string $field, int $delta, Alert $alert, string $place = ''): string {
    return implode("\0", [
      $entity->getEntityTypeId(),
      $entity->uuid(),
      $field,
      $delta,
      $place,
      $alert->rule,
      $alert->line,
      $alert->start,
    ]);
  }

  /**
   * Records that a value could not be checked.
   *
   * @param string $reason
   *   Why.
   */
  public function addUnchecked(string $reason): void {
    $this->linted = TRUE;
    $this->unchecked[$reason] = $reason;
  }

  /**
   * Names the entity that holds a finding, during validation.
   *
   * A component such as a paragraph takes its label from its host, which an
   * unsaved component does not have yet during validation. So a component is
   * named by its bundle. The validators use this too, so a finding is named
   * the same way wherever it is shown.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity.
   *
   * @return string
   *   The label.
   */
  public function label(FieldableEntityInterface $entity): string {
    if (PublishState::isComponentType($entity->getEntityType())) {
      return (string) ($this->entityTypeBundleInfo->getBundleInfo($entity->getEntityTypeId())[$entity->bundle()]['label'] ?? $entity->bundle());
    }
    return (string) $entity->label();
  }

  /**
   * Gives the findings.
   *
   * An alert has the text it matched. So a finding in a field the current
   * user may not view is left out, as JSON:API leaves out the field. So is a
   * finding in a component held by such a field.
   *
   * @return list<array{entity_type: string, bundle: string, uuid: string, label: string, field: string, field_label: string, delta: int, alert: \Drupal\vale\Alert}>
   *   The findings, in the order they were found. A finding in a component
   *   tree has its component and prop after the field label.
   */
  public function alerts(): array {
    $alerts = [];
    foreach ($this->alerts as $finding) {
      $entity = $finding['entity'];
      if (!$this->viewable($entity, $finding['field'], $finding['parents'])) {
        continue;
      }
      $field_label = (string) $entity->getFieldDefinition($finding['field'])?->getLabel();
      $alerts[] = [
        'entity_type' => $entity->getEntityTypeId(),
        'bundle' => $entity->bundle(),
        'uuid' => (string) $entity->uuid(),
        'label' => $this->label($entity),
        'field' => $finding['field'],
        'field_label' => $finding['place'] === '' ? $field_label : $field_label . ' > ' . $finding['place'],
        'delta' => $finding['delta'],
        'alert' => $finding['alert'],
      ];
    }
    return $alerts;
  }

  /**
   * Says whether the current user may view every field that holds a finding.
   *
   * For a component, this can load the entities above it.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity the finding is in.
   * @param string $field
   *   The field name.
   * @param list<array{entity: \Drupal\Core\Entity\FieldableEntityInterface, field: string}>|null $parents
   *   The reference fields that hold a component, as add() takes them.
   *
   * @return bool
   *   TRUE when the field and the reference fields above it may be viewed.
   */
  public function viewable(FieldableEntityInterface $entity, string $field, ?array $parents = NULL): bool {
    // The fields passed in start below the entity that was validated. That
    // entity can be a saved component, so the fields above it are found too.
    $chain = $parents ?? [];
    $above = $this->parents($chain ? $chain[0]['entity'] : $entity);
    if ($above === NULL) {
      return FALSE;
    }
    $holders = [...$above, ...$chain, ['entity' => $entity, 'field' => $field]];
    foreach ($holders as ['entity' => $holder, 'field' => $name]) {
      if ($holder->hasField($name) && !$holder->get($name)->access('view')) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Finds the reference fields that hold a component, from the host down.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity, which may be a component such as a paragraph.
   *
   * @return list<array{entity: \Drupal\Core\Entity\FieldableEntityInterface, field: string}>|null
   *   The fields. None when the entity is not a component, or has no parent
   *   yet. NULL when the parents go deeper than can be followed, so a hidden
   *   field above them cannot be ruled out.
   */
  protected function parents(FieldableEntityInterface $entity): ?array {
    $parents = [];
    for ($depth = 0; PublishState::isComponentType($entity->getEntityType()) && method_exists($entity, 'getParentEntity'); $depth++) {
      $parent = $entity->getParentEntity();
      $field = $entity->hasField('parent_field_name') ? (string) $entity->get('parent_field_name')->value : '';
      if (!$parent instanceof FieldableEntityInterface || $field === '') {
        break;
      }
      if ($depth === self::MAX_DEPTH) {
        return NULL;
      }
      array_unshift($parents, ['entity' => $parent, 'field' => $field]);
      $entity = $parent;
    }
    return $parents;
  }

  /**
   * Gives the reasons values were not checked.
   *
   * @return string[]
   *   The reasons.
   */
  public function unchecked(): array {
    return array_values($this->unchecked);
  }

  /**
   * Forgets everything collected, once it has been shown.
   */
  public function reset(): void {
    $this->alerts = [];
    $this->unchecked = [];
    $this->linted = FALSE;
  }

}
