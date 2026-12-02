<?php

declare(strict_types=1);

namespace Drupal\vale;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Finds the field a check names, and says who may check text for it.
 *
 * The check endpoint and the vale_lint_field tool in vale_tools share this.
 * So both give a linter only for content the account may write.
 */
class FieldCheckAccess {

  /**
   * The reason given for every refusal.
   *
   * The same reason for an entity that does not exist, so a check does not
   * say which ids exist.
   */
  public const string DENIED = 'You may not check text for this bundle.';

  /**
   * Constructs a FieldCheckAccess.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface $entityTypeBundleInfo
   *   The bundle info service.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entityFieldManager
   *   The entity field manager.
   * @param \Drupal\vale\FieldLinter $fieldLinter
   *   The field linter.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityTypeBundleInfoInterface $entityTypeBundleInfo,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected FieldLinter $fieldLinter,
  ) {}

  /**
   * Says whether a fieldable entity type has a bundle.
   *
   * @param string $entity_type_id
   *   The entity type.
   * @param string $bundle
   *   The bundle.
   *
   * @return bool
   *   TRUE when the entity type is fieldable and has the bundle.
   */
  public function bundleExists(string $entity_type_id, string $bundle): bool {
    $entity_type = $this->entityTypeManager->getDefinition($entity_type_id, FALSE);
    return $entity_type !== NULL
      && $entity_type->entityClassImplements(FieldableEntityInterface::class)
      && isset($this->entityTypeBundleInfo->getBundleInfo($entity_type_id)[$bundle]);
  }

  /**
   * Checks whether an account may check text for a field.
   *
   * The account must be able to make this content, or edit the entity named
   * by the id, and edit the field.
   *
   * @param string $entity_type_id
   *   The entity type. bundleExists() must be TRUE for it and the bundle.
   * @param string $bundle
   *   The bundle.
   * @param string $field_name
   *   The field.
   * @param string|int|null $id
   *   The entity whose text it is, or NULL for new content.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result.
   */
  public function access(string $entity_type_id, string $bundle, string $field_name, string|int|null $id, AccountInterface $account): AccessResultInterface {
    $handler = $this->entityTypeManager->getAccessControlHandler($entity_type_id);
    $field = $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle)[$field_name] ?? NULL;
    // For an existing entity, field access sees its values, so access hooks
    // that depend on the entity can refuse.
    $items = NULL;
    if ($id !== NULL) {
      $entity = $this->entityTypeManager->getStorage($entity_type_id)->load($id);
      if (!$entity instanceof FieldableEntityInterface || $entity->bundle() !== $bundle) {
        return AccessResult::forbidden(self::DENIED)->setCacheMaxAge(0);
      }
      $access = $entity->access('update', $account, TRUE);
      $items = $field && $entity->hasField($field_name) ? $entity->get($field_name) : NULL;
    }
    else {
      $access = $handler->createAccess($bundle, $account, [], TRUE);
    }
    if ($field) {
      $access = $access->andIf($handler->fieldAccess('edit', $field, $account, $items, TRUE));
    }
    if (!$access->isAllowed()) {
      return AccessResult::forbidden(self::DENIED)->addCacheableDependency($access);
    }
    return $access;
  }

  /**
   * Gives the field a check names, when Vale checks it.
   *
   * @param string $entity_type_id
   *   The entity type.
   * @param string $bundle
   *   The bundle.
   * @param string $field_name
   *   The field.
   *
   * @return \Drupal\Core\Field\FieldDefinitionInterface|null
   *   The field, or NULL when it does not exist or has not opted in.
   */
  public function field(string $entity_type_id, string $bundle, string $field_name): ?FieldDefinitionInterface {
    $field = $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle)[$field_name] ?? NULL;
    return $field && $this->fieldLinter->isEnabled($field) ? $field : NULL;
  }

}
