<?php

declare(strict_types=1);

namespace Drupal\vale\Plugin\Derivative;

use Drupal\Component\Plugin\Derivative\DeriverBase;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\Discovery\ContainerDeriverInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Adds a link to the Canvas settings page when Canvas is installed.
 *
 * The tab and the menu link both use it. The page's route needs Canvas too.
 */
final class CanvasSettingsLink extends DeriverBase implements ContainerDeriverInterface {

  public function __construct(
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, $base_plugin_id): self {
    return new self($container->get('module_handler'));
  }

  /**
   * {@inheritdoc}
   */
  public function getDerivativeDefinitions($base_plugin_definition): array {
    // The empty key keeps the ID the link has in the YAML file.
    return $this->moduleHandler->moduleExists('canvas') ? ['' => $base_plugin_definition] : [];
  }

}
