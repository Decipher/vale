<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\TypedData\DataDefinition;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vale\Traits\ValeContentTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\user\Entity\User;
use Drupal\vale\Alert;
use Drupal\vale\Finding;
use Drupal\vale\Hook\ValeFormHooks;
use Drupal\vale\Plugin\Validation\Constraint\ValeTextConstraint;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Vale constraints during entity validation.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class FieldValidationTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;
  use ValeContentTrait;
  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_reference_revisions',
    'field',
    'file',
    'filter',
    'node',
    'paragraphs',
    'system',
    'text',
    'user',
    'vale',
    'vale_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('user');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'node', 'vale']);
    $this->setUpVale();
    $this->createValeContentModel();
  }

  /**
   * Gives the validation messages of an entity, keyed by property path.
   *
   * @return array<string, string[]>
   *   The messages.
   */
  protected function violations(ContentEntityInterface $entity): array {
    $messages = [];
    foreach ($entity->validate() as $violation) {
      $messages[$violation->getPropertyPath()][] = (string) $violation->getMessage();
    }
    return $messages;
  }

  /**
   * Gives the findings that did not stop the save, as "<field>:<rule>".
   *
   * @return string[]
   *   The findings.
   */
  protected function collected(): array {
    return array_map(
      static fn (array $finding): string => $finding['entity_type'] . '.' . $finding['field'] . ':' . $finding['alert']->rule,
      $this->container->get('vale.alert_collector')->alerts(),
    );
  }

  /**
   * Makes a page.
   *
   * @param array<string, mixed> $values
   *   Values for the page.
   */
  protected function page(array $values = []): NodeInterface {
    return Node::create($values + ['type' => 'page', 'title' => 'A page']);
  }

  /**
   * Tests that an error-level finding is a violation on its value.
   */
  public function testErrorBlocks(): void {
    $page = $this->page(['field_text' => ['value' => 'This is very good.', 'format' => 'plain_text']]);
    $this->assertSame(
      ['field_text.0.value' => ['Text: Demo.Very: Avoid &#039;very&#039;. (line 1: "very")']],
      $this->violations($page),
    );
  }

  /**
   * Tests that the same error in two fields gives two different messages.
   */
  public function testErrorNamesField(): void {
    FieldConfig::loadByName('node', 'page', 'field_code')->setThirdPartySetting('vale', 'enabled', TRUE)->save();
    $page = $this->page([
      'field_text' => 'This is very good.',
      'field_code' => 'This is very good.',
    ]);
    $this->assertSame([
      'field_code.0.value' => ['Code: Demo.Very: Avoid &#039;very&#039;. (line 1: "very")'],
      'field_text.0.value' => ['Text: Demo.Very: Avoid &#039;very&#039;. (line 1: "very")'],
    ], $this->violations($page));
  }

  /**
   * Tests that every error in a value is in its one violation.
   *
   * Form API shows one error per element, so the findings share a message.
   */
  public function testSeveralErrors(): void {
    $page = $this->page(['field_text' => "This is very good.\nVery much so."]);
    $this->assertSame(
      ['field_text.0.value' => ["Text: Demo.Very: Avoid &#039;very&#039;. (line 1: \"very\")<br>\nText: Demo.Very: Avoid &#039;Very&#039;. (line 2: \"Very\")"]],
      $this->violations($page),
    );
  }

  /**
   * Tests that warnings and suggestions never stop a save.
   */
  public function testWarningsPass(): void {
    $page = $this->page(['field_text' => 'We delve, really.']);
    $this->assertSame([], $this->violations($page));
    $this->assertSame(['node.field_text:Demo.Delve', 'node.field_text:Demo.Really'], $this->collected());

    $alerts = $this->container->get('vale.alert_collector')->alerts();
    $this->assertSame('Text', $alerts[0]['field_label']);
    $this->assertSame(Alert::WARNING, $alerts[0]['alert']->level);
  }

  /**
   * Tests that a field that has not opted in is never linted.
   */
  public function testFieldNotOptedIn(): void {
    $page = $this->page(['field_code' => 'This is very good.']);
    $this->assertSame([], $this->violations($page));
    $this->assertSame([], $this->valeRuns());
  }

  /**
   * Tests that every value of a field is linted under the field's name.
   */
  public function testEveryValue(): void {
    $this->container->get('config.factory')->getEditable('vale.settings')->set('formats', ['plain_text' => 'md'])->save();
    $page = $this->page(['field_text' => ['value' => 'Fine.', 'format' => 'plain_text']]);
    $this->violations($page);
    $this->assertSame(['node.page.field_text.md'], $this->valeRuns());
  }

  /**
   * Tests that Vale being unavailable never stops a save.
   */
  public function testUnavailable(): void {
    $this->setSetting('vale_binary', NULL);
    $page = $this->page(['field_text' => 'This is very good.']);
    $this->assertSame([], $this->violations($page));
    $unchecked = $this->container->get('vale.alert_collector')->unchecked();
    $this->assertCount(1, $unchecked);
    $this->assertStringContainsString('vale_binary', $unchecked[0]);
  }

  /**
   * Tests that fail_closed refuses a save Vale could not check.
   */
  public function testFailClosed(): void {
    $this->config('vale.settings')->set('fail_closed', TRUE)->save();
    $this->setSetting('vale_binary', NULL);
    $violations = $this->violations($this->page(['field_text' => 'Fine.']));
    $this->assertSame(['field_text.0.value'], array_keys($violations));
    $this->assertStringStartsWith('Text: Vale could not check this text.', $violations['field_text.0.value'][0]);
    // A paragraph saved by itself is named in the message.
    $violations = $this->violations(Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.']));
    $this->assertSame(['field_text.0.value'], array_keys($violations));
    $this->assertStringStartsWith('Paragraph "Docs text", Text: Vale could not check this text.', $violations['field_text.0.value'][0]);

    // In publish-only mode, a draft saves and publishing is refused.
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    $this->assertSame([], $this->violations($this->page(['field_text' => 'Fine.', 'status' => FALSE])));
    $paragraph = Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.']);
    $violations = $this->violations($this->page(['field_text' => 'Fine.', 'status' => TRUE, 'field_content' => [$paragraph]]));
    $this->assertSame([''], array_keys($violations));
    $this->assertStringContainsString('Text: Vale could not check this text.', $violations[''][0]);
    $this->assertStringContainsString('Paragraph "Docs text", Text: Vale could not check this text.', $violations[''][0]);
  }

  /**
   * Tests that a failing Vale runs once for a value in a publishing save.
   */
  public function testFailedRunOnce(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    $this->config('vale.settings')->set('fail_closed', TRUE)->save();
    $violations = $this->violations($this->page(['field_text' => 'FAKE_CRASH here.', 'status' => TRUE]));
    $this->assertStringContainsString('Text: Vale could not check this text.', $violations[''][0]);
    // Both constraints check the page's own text. Vale ran for it once.
    $this->assertCount(1, $this->valeRuns());
  }

  /**
   * Tests that a paragraph's error on publishing is not also a warning.
   *
   * The Paragraphs widget validates each paragraph by itself, which lists its
   * error as a warning that blocks publishing. Publishing the host makes it
   * the error that refuses the save, so the warning goes.
   */
  public function testPublishedParagraphErrorOnce(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    $collector = $this->container->get('vale.alert_collector');
    $paragraph = Paragraph::create(['type' => 'docs_text', 'field_text' => 'This is very good.']);
    $this->assertSame([], $this->violations($paragraph));
    $this->assertCount(1, $collector->alerts());

    $violations = $this->violations($this->page(['field_text' => 'Fine.', 'status' => TRUE, 'field_content' => [$paragraph]]));
    $this->assertStringContainsString('Paragraph "Docs text", Text: Demo.Very', $violations[''][0]);
    $this->assertSame([], $collector->alerts());
  }

  /**
   * Tests that only recent failed runs are remembered.
   */
  public function testFailedRunsForgotten(): void {
    $field = FieldConfig::loadByName('node', 'page', 'field_text');
    $this->assertInstanceOf(FieldConfig::class, $field);
    $linter = $this->container->get('vale.field_linter');
    for ($i = 0; $i <= 50; $i++) {
      $this->assertFalse($linter->lintText($field, "FAKE_CRASH $i", 'plain_text')->isChecked());
    }
    $this->assertCount(51, $this->valeRuns());
    // Fifty are remembered, so the newest does not run again, and the oldest
    // does.
    $linter->lintText($field, 'FAKE_CRASH 50', 'plain_text');
    $this->assertCount(51, $this->valeRuns());
    $linter->lintText($field, 'FAKE_CRASH 0', 'plain_text');
    $this->assertCount(52, $this->valeRuns());
  }

  /**
   * Tests a paragraph validated by itself, without its host.
   */
  public function testParagraph(): void {
    $paragraph = Paragraph::create(['type' => 'docs_text', 'field_text' => 'This is very good.']);
    $this->assertSame(['field_text.0.value'], array_keys($this->violations($paragraph)));
  }

  /**
   * Tests publish-only mode on an entity without moderation.
   */
  public function testPublishOnly(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();

    $draft = $this->page(['field_text' => 'This is very good.', 'status' => FALSE]);
    $this->assertSame([], $this->violations($draft));
    $this->assertSame(['node.field_text:Demo.Very'], $this->collected());

    // Publishing is refused on the entity, not the field. See
    // ValeTreeConstraintValidator.
    $this->container->get('vale.alert_collector')->reset();
    $published = $this->page(['field_text' => 'This is very good.', 'status' => TRUE]);
    $this->assertSame(
      ['' => ['Text: Demo.Very: Avoid &#039;very&#039;. (line 1: "very")']],
      $this->violations($published),
    );
    $this->assertSame([], $this->collected());
  }

  /**
   * Tests publish-only mode with the editorial workflow.
   */
  public function testPublishOnlyModeration(): void {
    $this->enableModules(['content_moderation', 'workflows']);
    $this->installEntitySchema('content_moderation_state');
    $this->installConfig(['content_moderation']);
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'page');
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    $this->setUpCurrentUser([], [], TRUE);

    $page = $this->page(['field_text' => 'Fine.', 'moderation_state' => 'draft']);
    $page->save();

    // Draft to published: refused.
    $page->set('field_text', 'This is very good.');
    $page->set('moderation_state', 'published');
    $this->assertSame([''], array_keys($this->violations($page)));

    // A draft, including a new draft of published content: saved.
    $page->set('moderation_state', 'draft');
    $this->assertSame([], $this->violations($page));
    $page->set('field_text', 'Fine.');
    $page->set('moderation_state', 'published');
    $page->save();
    $page->set('field_text', 'This is very good.');
    $page->set('moderation_state', 'draft');
    $this->assertSame([], $this->violations($page));

    // Archived is not a published state.
    $page->set('moderation_state', 'archived');
    $this->assertSame([], $this->violations($page));

    // A new entity with no state takes the workflow's initial state, draft.
    $this->assertSame([], $this->violations($this->page(['field_text' => 'This is very good.'])));

    // A new entity given a published state is being published.
    $publish_state = $this->container->get('vale.publish_state');
    $this->assertTrue($publish_state->isBeingPublished($this->page(['moderation_state' => 'published'])));
    // An entity with no published state is always being published.
    $this->assertTrue($publish_state->isBeingPublished(User::create(['name' => 'someone'])));
  }

  /**
   * Tests that publishing a host checks its paragraphs in publish-only mode.
   */
  public function testParagraphTree(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    $paragraph = Paragraph::create(['type' => 'docs_text', 'field_text' => "Fine.\nWe delve into very deep water."]);

    // A paragraph saved by itself is a draft-time save, so it saves.
    $this->assertSame([], $this->violations($paragraph));
    $this->assertSame(['paragraph.field_text:Demo.Delve', 'paragraph.field_text:Demo.Very'], $this->collected());
    $this->container->get('vale.alert_collector')->reset();

    // A draft host saves too, and collects its paragraph's findings, so
    // its own save lists what publishing would refuse.
    $draft = $this->page(['status' => FALSE, 'field_content' => [$paragraph]]);
    $this->assertSame([], $this->violations($draft));
    $this->assertSame(['paragraph.field_text:Demo.Delve', 'paragraph.field_text:Demo.Very'], $this->collected());
    $this->container->get('vale.alert_collector')->reset();

    // Publishing the host is refused, naming the paragraph.
    $published = $this->page(['status' => TRUE, 'field_content' => [Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.']), $paragraph]]);
    $this->assertSame(
      ['' => ['Paragraph "Docs text", Text: Demo.Very: Avoid &#039;very&#039;. (line 2: "very")']],
      $this->violations($published),
    );
    $this->assertContains('paragraph.field_text:Demo.Delve', $this->collected());
  }

  /**
   * Tests that a hidden host field hides the findings of its paragraphs.
   *
   * The paragraph's own field can be viewed, but the page's field that holds
   * the paragraph cannot. The paragraph is new, so it has no parent yet.
   */
  public function testHiddenHostField(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    $values = fn (): array => ['status' => TRUE, 'field_content' => [Paragraph::create(['type' => 'docs_text', 'field_text' => 'We delve.'])]];
    $this->assertSame([], $this->violations($this->page($values())));
    $this->assertSame(['paragraph.field_text:Demo.Delve'], $this->collected());
    $this->container->get('vale.alert_collector')->reset();

    $this->container->get('state')->set('vale_test_hidden_field', 'node.field_content');
    $this->assertSame([], $this->violations($this->page($values())));
    $this->assertSame([], $this->collected());
  }

  /**
   * Tests that a draft collects no findings from a field the user cannot view.
   *
   * A draft collects its paragraphs' errors as well as their warnings. Both
   * are left out when the page's field that holds the paragraph is hidden,
   * or the paragraph's own field is.
   */
  public function testHiddenFieldDraft(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    $values = fn (): array => ['status' => FALSE, 'field_content' => [Paragraph::create(['type' => 'docs_text', 'field_text' => 'This is very good. We delve.'])]];
    $collector = $this->container->get('vale.alert_collector');
    $this->assertSame([], $this->violations($this->page($values())));
    $this->assertSame(['paragraph.field_text:Demo.Very', 'paragraph.field_text:Demo.Delve'], $this->collected());

    foreach (['node.field_content', 'paragraph.field_text'] as $hidden) {
      $collector->reset();
      $this->container->get('state')->set('vale_test_hidden_field', $hidden);
      $this->assertSame([], $this->violations($this->page($values())));
      $this->assertSame([], $this->collected(), $hidden);
    }
  }

  /**
   * Tests a hidden host field above a nested paragraph saved by itself.
   *
   * Saving the section checks its child from the section down. The page's
   * field above the section is hidden, so the child's findings are too.
   */
  public function testHiddenHostFieldNestedSave(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    ParagraphsType::create(['id' => 'docs_section', 'label' => 'Docs section'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_children',
      'entity_type' => 'paragraph',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_children', 'entity_type' => 'paragraph', 'bundle' => 'docs_section'])->save();
    $section = Paragraph::create(['type' => 'docs_section', 'field_children' => [Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.'])]]);
    $this->page(['status' => TRUE, 'field_content' => [$section]])->save();
    $id = $section->id();
    // The section as it is loaded to be saved by itself, with a finding in
    // its child.
    $edit = function () use ($id): Paragraph {
      $section = Paragraph::load($id);
      $this->assertInstanceOf(Paragraph::class, $section);
      $child = $section->get('field_children')->entity;
      $this->assertInstanceOf(Paragraph::class, $child);
      $child->set('field_text', 'We delve.');
      return $section;
    };

    $this->assertSame([], $this->violations($edit()));
    $this->assertSame(['paragraph.field_text:Demo.Delve'], $this->collected());
    $this->container->get('vale.alert_collector')->reset();

    $this->container->get('state')->set('vale_test_hidden_field', 'node.field_content');
    $this->assertSame([], $this->violations($edit()));
    $this->assertSame([], $this->collected());
  }

  /**
   * Tests a paragraph saved by itself under a published host.
   *
   * Paragraphs makes no new revision for such a save, so the save changes
   * the revision the live host shows. In publish-only mode that is a
   * publishing save.
   */
  public function testPublishOnlyComponentSave(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    $page = $this->page(['status' => TRUE, 'field_content' => [Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.'])]]);
    $page->save();
    $paragraph = Paragraph::load($page->get('field_content')->target_id);
    $this->assertInstanceOf(Paragraph::class, $paragraph);

    // The live text would change, so the save is refused.
    $paragraph->set('field_text', 'This is very good.');
    $this->assertSame(
      ['' => ['Paragraph "Docs text", Text: Demo.Very: Avoid &#039;very&#039;. (line 1: "very")']],
      $this->violations($paragraph),
    );
    $this->assertSame([], $this->collected());

    // A new revision of the paragraph is not shown until the host holds it.
    $paragraph->setNewRevision();
    $this->assertSame([], $this->violations($paragraph));
    $this->assertSame(['paragraph.field_text:Demo.Very'], $this->collected());
    $paragraph->setNewRevision(FALSE);

    // The paragraph's own entity form saves it directly, so it is refused.
    $hooks = $this->container->get(ValeFormHooks::class);
    $own_form = $this->container->get('entity_type.manager')->getFormObject('paragraph', 'default')->setEntity($paragraph);
    $hooks->markForm([], (new FormState())->setFormObject($own_form));
    $this->assertSame([''], array_keys($this->violations($paragraph)));

    // Another form validates the paragraph for its host. The host's save
    // decides.
    $host_form = $this->container->get('entity_type.manager')->getFormObject('node', 'default')->setEntity($page);
    $hooks->markForm([], (new FormState())->setFormObject($host_form));
    $this->container->get('vale.alert_collector')->reset();
    $this->assertSame([], $this->violations($paragraph));
    $this->assertSame(['paragraph.field_text:Demo.Very'], $this->collected());
  }

  /**
   * Tests a paragraph saved by itself under an unpublished host.
   */
  public function testPublishOnlyComponentSaveDraftHost(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    $page = $this->page(['status' => FALSE, 'field_content' => [Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.'])]]);
    $page->save();
    $paragraph = Paragraph::load($page->get('field_content')->target_id);
    $this->assertInstanceOf(Paragraph::class, $paragraph);
    $paragraph->set('field_text', 'This is very good.');
    $this->assertSame([], $this->violations($paragraph));
    $this->assertSame(['paragraph.field_text:Demo.Very'], $this->collected());

    // A paragraph saved with no host is not live.
    $orphan = Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.']);
    $orphan->save();
    $orphan->set('field_text', 'This is very good.');
    $this->assertSame([], $this->violations($orphan));

    // A paragraph the published host no longer shows is not live either.
    $this->container->get('vale.alert_collector')->reset();
    $page->set('field_content', [Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.'])]);
    $page->setPublished()->save();
    $this->assertSame([], $this->violations($paragraph));
  }

  /**
   * Tests a nested paragraph saved by itself under a published host.
   */
  public function testPublishOnlyNestedComponentSave(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    ParagraphsType::create(['id' => 'docs_section', 'label' => 'Docs section'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_children',
      'entity_type' => 'paragraph',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_children', 'entity_type' => 'paragraph', 'bundle' => 'docs_section'])->save();

    $section = Paragraph::create(['type' => 'docs_section', 'field_children' => [Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.'])]]);
    // An empty section first: the search passes over it.
    $page = $this->page(['status' => TRUE, 'field_content' => [Paragraph::create(['type' => 'docs_section']), $section]]);
    $page->save();
    $child = Paragraph::load($section->get('field_children')->target_id);
    $this->assertInstanceOf(Paragraph::class, $child);
    $child->set('field_text', 'This is very good.');
    $this->assertSame([''], array_keys($this->violations($child)));

    // A new revision of the section, saved by itself, is not what the page
    // shows. Stable Entity Reference Revisions keeps the child's revision, so
    // the page still shows it and the save is refused. Its development branch
    // gives the child a new revision too, which the page does not show.
    $shown = $child->getRevisionId();
    $section = Paragraph::load($section->id());
    $this->assertInstanceOf(Paragraph::class, $section);
    $section->setNewRevision();
    $section->save();
    $child = Paragraph::load($child->id());
    $this->assertInstanceOf(Paragraph::class, $child);
    $child->set('field_text', 'This is very good.');
    $this->assertSame($child->getRevisionId() === $shown ? [''] : [], array_keys($this->violations($child)));

    // A paragraph at level 10 is the deepest that is followed to its host.
    $deepest = Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.']);
    $top = $deepest;
    for ($i = 0; $i < 9; $i++) {
      $top = Paragraph::create(['type' => 'docs_section', 'field_children' => [$top]]);
    }
    $this->page(['status' => TRUE, 'field_content' => [$top]])->save();
    $deepest = Paragraph::load($deepest->id());
    $this->assertInstanceOf(Paragraph::class, $deepest);
    $deepest->set('field_text', 'This is very good.');
    $this->assertSame([''], array_keys($this->violations($deepest)));

    // A paragraph nested more than 10 levels deep is not followed to its
    // host. The publishing save of the host reports it as unchecked.
    $deep = Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.']);
    $top = $deep;
    for ($i = 0; $i < 11; $i++) {
      $top = Paragraph::create(['type' => 'docs_section', 'field_children' => [$top]]);
    }
    $this->page(['status' => TRUE, 'field_content' => [$top]])->save();
    $deep = Paragraph::load($deep->id());
    $this->assertInstanceOf(Paragraph::class, $deep);
    $deep->set('field_text', 'This is very good.');
    $this->assertSame([], $this->violations($deep));

    // Once the host is not published, the nested text is not live.
    $page->setUnpublished()->save();
    $child = Paragraph::load($child->id());
    $this->assertInstanceOf(Paragraph::class, $child);
    $child->set('field_text', 'This is very good.');
    $this->assertSame([], $this->violations($child));
  }

  /**
   * Tests that the paragraph tree is not checked outside publish-only mode.
   */
  public function testNoTreeWithoutPublishOnly(): void {
    $paragraph = Paragraph::create(['type' => 'docs_text', 'field_text' => 'This is very good.']);
    $published = $this->page(['status' => TRUE, 'field_content' => [$paragraph]]);
    $this->assertSame([], $this->violations($published));
    $this->assertSame([], $this->valeRuns());
  }

  /**
   * Tests that blank values are not linted.
   */
  public function testBlank(): void {
    $this->assertSame([], $this->violations($this->page(['field_text' => " \n "])));
    $this->assertSame([], $this->valeRuns());
  }

  /**
   * Tests that the text validator ignores what it cannot check.
   */
  public function testTextValidatorIgnoresOtherValues(): void {
    // Validate through core's validator, which gives the constraint validator
    // its context on every Symfony version.
    $typed_data_manager = $this->container->get('typed_data_manager');
    $value = $typed_data_manager->create(DataDefinition::create('string'), 'Not a field.');
    $violations = $typed_data_manager->getValidator()->validate($value, new ValeTextConstraint());
    $this->assertCount(0, $violations);
    $this->assertSame([], $this->valeRuns());
  }

  /**
   * Tests that any form that validates an entity shows its findings.
   */
  public function testFormMessages(): void {
    $hooks = $this->container->get('class_resolver')->getInstanceFromDefinition(ValeFormHooks::class);
    $messenger = $this->container->get('messenger');

    // Every form gets the handler, whatever it is.
    $form = [];
    $hooks->formAlter($form, new FormState(), 'any_form');
    $this->assertSame($hooks, $form['#validate'][0][0]);
    $this->assertSame('showAlerts', $form['#validate'][0][1]);

    // A form that checked no prose shows nothing.
    $form_state = new FormState();
    $hooks->showAlerts($form, $form_state);
    $this->assertSame([], $messenger->all());

    // A form that validated a paragraph by itself shows that paragraph's
    // findings.
    $paragraph = Paragraph::create(['type' => 'docs_text', 'field_text' => 'We delve.']);
    $this->assertSame([], $this->violations($paragraph));
    $hooks->showAlerts($form, $form_state);
    $warnings = array_map(strval(...), $messenger->messagesByType('warning'));
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString('Demo.Delve', $warnings[0]);
    $this->assertSame([], $this->container->get('vale.alert_collector')->alerts());
  }

  /**
   * Tests publishing a host whose paragraph Vale could not check.
   */
  public function testParagraphTreeUnchecked(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    $paragraph = Paragraph::create(['type' => 'docs_text', 'field_text' => 'FAKE_CRASH']);
    $this->assertSame([], $this->violations($this->page(['status' => TRUE, 'field_content' => [$paragraph]])));
    $this->assertSame(["Vale failed with exit code 2. The site's log has the detail."], $this->container->get('vale.alert_collector')->unchecked());
  }

  /**
   * Tests a draft host whose paragraphs Vale could not check.
   *
   * Even with fail_closed, a draft saves. The text is noted as not checked.
   */
  public function testDraftParagraphTreeUnchecked(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->set('fail_closed', TRUE)->save();
    ParagraphsType::create(['id' => 'docs_section', 'label' => 'Docs section'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_children',
      'entity_type' => 'paragraph',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_children', 'entity_type' => 'paragraph', 'bundle' => 'docs_section'])->save();
    $collector = $this->container->get('vale.alert_collector');

    $paragraph = Paragraph::create(['type' => 'docs_text', 'field_text' => 'FAKE_CRASH']);
    $this->assertSame([], $this->violations($this->page(['status' => FALSE, 'field_content' => [$paragraph]])));
    $this->assertSame(["Vale failed with exit code 2. The site's log has the detail."], $collector->unchecked());

    $collector->reset();
    $paragraph = Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.']);
    for ($i = 0; $i < 11; $i++) {
      $paragraph = Paragraph::create(['type' => 'docs_section', 'field_children' => [$paragraph]]);
    }
    $this->assertSame([], $this->violations($this->page(['status' => FALSE, 'field_content' => [$paragraph]])));
    $this->assertSame(['Components nested more than 10 levels deep were not checked.'], $collector->unchecked());
  }

  /**
   * Tests that paragraphs nested too deep are reported as not checked.
   */
  public function testParagraphTreeDepth(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    ParagraphsType::create(['id' => 'docs_section', 'label' => 'Docs section'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_children',
      'entity_type' => 'paragraph',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_children', 'entity_type' => 'paragraph', 'bundle' => 'docs_section'])->save();

    $paragraph = Paragraph::create(['type' => 'docs_text', 'field_text' => 'Fine.']);
    for ($i = 0; $i < 11; $i++) {
      $paragraph = Paragraph::create(['type' => 'docs_section', 'field_children' => [$paragraph]]);
    }
    $this->assertSame([], $this->violations($this->page(['status' => TRUE, 'field_content' => [$paragraph]])));
    $this->assertSame(
      ['Components nested more than 10 levels deep were not checked.'],
      $this->container->get('vale.alert_collector')->unchecked(),
    );

    // With fail_closed, the deep text refuses the publishing save.
    $this->config('vale.settings')->set('fail_closed', TRUE)->save();
    $this->container->get('vale.alert_collector')->reset();
    $violations = $this->violations($this->page(['status' => TRUE, 'field_content' => [$paragraph]]));
    $this->assertStringContainsString('Components nested more than 10 levels deep were not checked.', $violations[''][0]);
    $this->config('vale.settings')->set('fail_closed', FALSE)->save();

    // An empty section at the limit leaves nothing unchecked.
    $this->container->get('vale.alert_collector')->reset();
    $paragraph = Paragraph::create(['type' => 'docs_section']);
    for ($i = 0; $i < 9; $i++) {
      $paragraph = Paragraph::create(['type' => 'docs_section', 'field_children' => [$paragraph]]);
    }
    $this->assertSame([], $this->violations($this->page(['status' => TRUE, 'field_content' => [$paragraph]])));
    $this->assertSame([], $this->container->get('vale.alert_collector')->unchecked());

    // A section at the limit that references other content, not a
    // component, leaves nothing unchecked. Linting never follows such a
    // reference, however deep.
    FieldStorageConfig::create([
      'field_name' => 'field_related',
      'entity_type' => 'paragraph',
      'type' => 'entity_reference_revisions',
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_related', 'entity_type' => 'paragraph', 'bundle' => 'docs_section'])->save();
    $related = $this->page(['title' => 'Related']);
    $related->save();
    $paragraph = Paragraph::create(['type' => 'docs_section', 'field_related' => [$related]]);
    for ($i = 0; $i < 9; $i++) {
      $paragraph = Paragraph::create(['type' => 'docs_section', 'field_children' => [$paragraph]]);
    }
    $this->config('vale.settings')->set('fail_closed', TRUE)->save();
    $this->assertSame([], $this->violations($this->page(['status' => TRUE, 'field_content' => [$paragraph]])));
    $this->config('vale.settings')->set('fail_closed', FALSE)->save();
    $this->assertSame([], $this->violations($this->page(['status' => TRUE, 'field_content' => [$paragraph]])));
    $this->assertSame([], $this->container->get('vale.alert_collector')->unchecked());
  }

  /**
   * Tests that a publishing save and a scan check components as deep.
   */
  public function testParagraphTreeDepthMatchesScan(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();
    ParagraphsType::create(['id' => 'docs_section', 'label' => 'Docs section'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_children',
      'entity_type' => 'paragraph',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_children', 'entity_type' => 'paragraph', 'bundle' => 'docs_section'])->save();
    $walker = $this->container->get('vale.content_walker');

    // Text at level 10 is checked by both.
    $paragraph = Paragraph::create(['type' => 'docs_text', 'field_text' => 'This is very good.']);
    for ($i = 0; $i < 9; $i++) {
      $paragraph = Paragraph::create(['type' => 'docs_section', 'field_children' => [$paragraph]]);
    }
    $page = $this->page(['status' => TRUE, 'field_content' => [$paragraph]]);
    $this->assertSame([''], array_keys($this->violations($page)));
    $this->assertSame(['Demo.Very'], array_map(static fn (Finding $finding): string => $finding->alert->rule ?? '', $walker->entity($page)));

    // Text at level 11 is checked by neither.
    $paragraph = Paragraph::create(['type' => 'docs_section', 'field_children' => [$paragraph]]);
    $page = $this->page(['status' => TRUE, 'field_content' => [$paragraph]]);
    $this->container->get('vale.alert_collector')->reset();
    $this->assertSame([], $this->violations($page));
    $this->assertSame(
      ['Components nested more than 10 levels deep were not checked.'],
      $this->container->get('vale.alert_collector')->unchecked(),
    );
    $this->assertSame([], $walker->entity($page));
  }

  /**
   * Tests a form that validates an entity in its own way, end to end.
   *
   * The form is no entity form. Any module's form that validates an entity
   * shows the findings the same way.
   */
  public function testCustomForm(): void {
    $form = new class() extends FormBase {

      /**
       * {@inheritdoc}
       */
      public function getFormId(): string {
        return 'vale_test_custom_form';
      }

      /**
       * {@inheritdoc}
       *
       * @param array<string, mixed> $form
       *   The form.
       * @param \Drupal\Core\Form\FormStateInterface $form_state
       *   The form state.
       *
       * @return array<string, mixed>
       *   The form.
       */
      public function buildForm(array $form, FormStateInterface $form_state): array {
        $form['submit'] = ['#type' => 'submit', '#value' => 'Save'];
        return $form;
      }

      /**
       * {@inheritdoc}
       *
       * @param array<string, mixed> $form
       *   The form.
       * @param \Drupal\Core\Form\FormStateInterface $form_state
       *   The form state.
       */
      public function validateForm(array &$form, FormStateInterface $form_state): void {
        Paragraph::create(['type' => 'docs_text', 'field_text' => 'We delve.'])->validate();
      }

      /**
       * {@inheritdoc}
       *
       * @param array<string, mixed> $form
       *   The form.
       * @param \Drupal\Core\Form\FormStateInterface $form_state
       *   The form state.
       */
      public function submitForm(array &$form, FormStateInterface $form_state): void {}

    };
    $form_state = new FormState();
    $this->container->get('form_builder')->submitForm($form, $form_state);
    $warnings = array_map(strval(...), $this->container->get('messenger')->messagesByType('warning'));
    $this->assertCount(1, $warnings);
    $this->assertStringStartsWith('Paragraph "Docs text", Text: Demo.Delve:', $warnings[0]);
  }

}
