<?php

declare(strict_types=1);

namespace Drupal\vale\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\vale\Alert;
use Drupal\vale\ContentWalker;
use Drupal\vale\Finding;
use Drupal\vale\FindingMessage;
use Drupal\vale\ValeEnvironment;
use Drupal\workspaces\Event\WorkspacePrePublishEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Checks a workspace's content before it is published.
 *
 * The mode is vale.settings:workspace_mode, which settings.php can override
 * per environment:
 * - block: refuse to publish while there are error-level findings, or while
 *   Vale cannot be run.
 * - advise: publish, and show and log the findings.
 * - off: do nothing.
 *
 * Under publish-only, the workspace's publish is the publishing save, so
 * advise stops on the same things that would stop that save live: error
 * findings, and text Vale could not check while fail-closed.
 *
 * Core's publish form shows only "Publication failed" and logs the reason,
 * so the findings also go to the messenger.
 */
class WorkspacePublishSubscriber implements EventSubscriberInterface {

  use StringTranslationTrait;

  /**
   * How many findings are listed as messages.
   */
  private const int MESSAGE_LIMIT = 20;

  /**
   * Constructs a WorkspacePublishSubscriber.
   *
   * @param \Drupal\vale\ContentWalker $contentWalker
   *   The content walker.
   * @param \Drupal\vale\ValeEnvironment $valeEnvironment
   *   The Vale environment.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger.
   * @param \Psr\Log\LoggerInterface $logger
   *   The vale logger channel.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entityFieldManager
   *   The entity field manager.
   * @param \Drupal\vale\FindingMessage $findingMessage
   *   The finding message builder.
   */
  public function __construct(
    protected ContentWalker $contentWalker,
    protected ValeEnvironment $valeEnvironment,
    protected ConfigFactoryInterface $configFactory,
    protected MessengerInterface $messenger,
    protected LoggerInterface $logger,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected FindingMessage $findingMessage,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [WorkspacePrePublishEvent::class => 'onPrePublish'];
  }

  /**
   * Checks the workspace's tracked content.
   *
   * @param \Drupal\workspaces\Event\WorkspacePrePublishEvent $event
   *   The event.
   */
  public function onPrePublish(WorkspacePrePublishEvent $event): void {
    $settings = $this->configFactory->get('vale.settings');
    $mode = $settings->get('workspace_mode');
    if (!in_array($mode, ['block', 'advise'], TRUE)) {
      return;
    }
    $block = $mode === 'block';
    // Under publish-only, this publish is the publishing save: the errors
    // that would stop that save live must stop it here too, whatever the
    // mode says about lesser findings. Text Vale could not check stops it
    // only while fail-closed, as it does live.
    $publish_only = (bool) $settings->get('publish_only');
    $fail_closed = (bool) $settings->get('fail_closed');
    $workspace = $event->getWorkspace();
    $context = ['@workspace' => $workspace->label()];

    $reason = $this->valeEnvironment->unavailableReason();
    if ($reason !== NULL) {
      $this->report($event, $block || ($publish_only && $fail_closed), $this->t('Prose in @workspace not checked: @reason', $context + ['@reason' => $reason]));
      return;
    }

    $findings = $this->contentWalker->workspace((string) $workspace->id());
    if ($findings === []) {
      return;
    }
    $errors = array_filter($findings, static fn (Finding $finding): bool => $finding->isError());
    $unchecked = array_filter($findings, static fn (Finding $finding): bool => !$finding->alert instanceof Alert);
    $block = $block || ($publish_only && ($errors !== [] || ($unchecked !== [] && $fail_closed)));

    $ordered = [...$unchecked, ...$errors, ...array_diff_key($findings, $errors, $unchecked)];
    foreach (array_slice($ordered, 0, self::MESSAGE_LIMIT) as $finding) {
      // Errors and unchecked text are errors only when they stop the publish.
      $message = $this->describe($finding);
      $block && ($finding->isError() || !$finding->alert instanceof Alert) ? $this->messenger->addError($message) : $this->messenger->addWarning($message);
    }

    $summary = $this->t('@workspace: @errors, @others, @unchecked.', $context + [
      '@errors' => $this->formatPlural(count($errors), '1 prose error', '@count prose errors'),
      '@others' => $this->formatPlural(count($findings) - count($errors) - count($unchecked), '1 warning or suggestion', '@count warnings or suggestions'),
      '@unchecked' => $this->formatPlural(count($unchecked), '1 value not checked', '@count values not checked'),
    ]);
    if (count($ordered) > self::MESSAGE_LIMIT) {
      $summary = $this->t('@summary @count are not listed. Run drush vale:lint --workspace=@id for all of them.', [
        '@summary' => $summary,
        '@count' => count($ordered) - self::MESSAGE_LIMIT,
        '@id' => $workspace->id(),
      ]);
    }
    if ($errors || $unchecked) {
      $this->report($event, $block, $summary);
    }
    else {
      $this->messenger->addWarning($summary);
      $this->logger->notice((string) $summary);
    }
  }

  /**
   * Stops publishing in block mode, or advises in advise mode.
   *
   * @param \Drupal\workspaces\Event\WorkspacePrePublishEvent $event
   *   The event.
   * @param bool $block
   *   Whether to stop publishing.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $message
   *   Why. It stays markup, so the messenger does not escape it twice.
   */
  protected function report(WorkspacePrePublishEvent $event, bool $block, TranslatableMarkup $message): void {
    if ($block) {
      $event->stopPublishing();
      $event->setPublishingStoppedReason($message);
      $this->messenger->addError($message);
      $this->logger->error((string) $message);
      return;
    }
    $this->messenger->addWarning($message);
    $this->logger->warning((string) $message);
  }

  /**
   * Describes a finding for a message.
   *
   * @param \Drupal\vale\Finding $finding
   *   The finding.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The description, with the content's text escaped.
   */
  protected function describe(Finding $finding): TranslatableMarkup {
    $where = $this->findingMessage->where($finding->entityType, $finding->bundle, $finding->label);
    if ($finding->component !== '') {
      // A value in a component tree is in the host itself. The field label
      // names its component and prop.
      $root = $finding->root();
      $where = $this->findingMessage->where($root['entity_type'], $root['bundle'], $root['label']);
    }
    elseif ($finding->host) {
      $host = $finding->host;
      $where = $this->t('@type "@label", @part', $this->findingMessage->entity($host['entity_type'], $host['bundle'], $host['label']) + [
        '@part' => $where,
      ]);
    }
    if (!$finding->named) {
      // The user may not view the title, so the id names the content.
      $root = $finding->root();
      $where = $this->t('@type @id', $this->findingMessage->entity($root['entity_type'], $root['bundle'], '') + ['@id' => $root['id']]);
    }
    if (!$finding->alert instanceof Alert) {
      return $this->t('@where, @field: Vale could not check this text. @reason', ['@where' => $where] + $this->findingMessage->unchecked($this->fieldLabel($finding), $finding->reason));
    }
    if (!$finding->viewable) {
      return $this->t('@where, @field: @rule (line @line). You do not have access to view this text.', ['@where' => $where] + $this->findingMessage->hidden($this->fieldLabel($finding), $finding->alert));
    }
    return $this->t('@where, @field: @rule: @message (line @line: "@match")', ['@where' => $where] + $this->findingMessage->alert($this->fieldLabel($finding), $finding->alert));
  }

  /**
   * Gives a finding's field by its label, as save errors name it.
   *
   * @param \Drupal\vale\Finding $finding
   *   The finding.
   *
   * @return string
   *   The field's label, or its machine name when the field is gone.
   */
  protected function fieldLabel(Finding $finding): string {
    $definition = $this->entityFieldManager->getFieldDefinitions($finding->entityType, $finding->bundle)[$finding->field] ?? NULL;
    $label = $definition ? (string) $definition->getLabel() : $finding->field;
    // An author can write a component instance's label, so it is hidden too.
    return $finding->viewable ? $finding->place($label) : $label;
  }

}
