<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Field\WidgetInterface;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vale\Traits\ValeContentTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\vale\FieldSettings;
use Drupal\vale\Finding;
use Drupal\vale\Hook\ValeFieldUiHooks;
use Drupal\vale\Hook\ValeWidgetHooks;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that other modules can add field types for Vale to check.
 *
 * The vale_extend_test module tells Vale that its note field type holds
 * plain text in the "note" property.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class FieldTypeExtensionTest extends KernelTestBase {

  use UserCreationTrait;
  use ValeContentTrait;
  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_reference_revisions',
    'field',
    'field_ui',
    'file',
    'filter',
    'node',
    'paragraphs',
    'system',
    'text',
    'user',
    'vale',
    'vale_extend_test',
  ];

  /**
   * The note field on pages.
   */
  protected FieldConfig $field;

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
    FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'type' => 'vale_extend_test_note'])->save();
    $this->field = FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Note']);
    $this->field->setThirdPartySetting('vale', 'enabled', TRUE)->save();
  }

  /**
   * Tests the list of field types Vale checks.
   */
  public function testSupportedFieldTypes(): void {
    $types = FieldSettings::supportedFieldTypes();
    $this->assertSame(['properties' => ['value'], 'format' => 'format'], $types['text_long']);
    $this->assertSame(['properties' => ['value'], 'format' => NULL], $types['string']);
    $this->assertSame(['properties' => ['note'], 'format' => NULL], $types['vale_extend_test_note']);
    $this->assertSame([...FieldSettings::FIELD_TYPES, 'vale_extend_test_note'], array_keys($types));
    $this->assertNull(FieldSettings::fieldType('integer'));
    $this->assertTrue(FieldSettings::forField($this->field)->enabled);
  }

  /**
   * Tests that a save checks the added field type, at its property.
   */
  public function testValidation(): void {
    $page = Node::create(['type' => 'page', 'title' => 'A page', 'field_note' => ['note' => 'This is very good.']]);
    $messages = [];
    foreach ($page->validate() as $violation) {
      $messages[$violation->getPropertyPath()][] = (string) $violation->getMessage();
    }
    $this->assertSame(['field_note.0.note' => ['Note: Demo.Very: Avoid &#039;very&#039;. (line 1: "very")']], $messages);
    // The text has no format, so it is linted as plain text.
    $this->assertSame(['node.page.field_note.txt'], $this->valeRuns());
  }

  /**
   * Tests that the content report covers the added field type.
   */
  public function testReport(): void {
    Node::create(['type' => 'page', 'title' => 'First', 'field_note' => ['note' => 'We delve.']])->save();
    $findings = $this->container->get('vale.content_walker')->bundle('node', 'page');
    $this->assertSame(
      ['field_note:note:Demo.Delve'],
      array_map(static fn (Finding $finding): string => $finding->field . ':' . $finding->prop . ':' . $finding->alert?->rule, $findings),
    );
  }

  /**
   * Tests the field settings form, the widget setting and the browser.
   */
  public function testForms(): void {
    $form = ['third_party_settings' => []];
    $form_state = new FormState();
    $form_state->setFormObject($this->container->get('entity_type.manager')->getFormObject('field_config', 'edit')->setEntity($this->field));
    $this->container->get('class_resolver')->getInstanceFromDefinition(ValeFieldUiHooks::class)->fieldConfigEditFormAlter($form, $form_state);
    $this->assertSame('details', $form['third_party_settings']['vale']['#type'] ?? NULL);

    $display = EntityFormDisplay::create(['targetEntityType' => 'node', 'bundle' => 'page', 'mode' => 'default', 'status' => TRUE]);
    $widget = $display->setComponent('field_note', ['type' => 'vale_extend_test_note'])->getRenderer('field_note');
    $this->assertInstanceOf(WidgetInterface::class, $widget);
    $element = $this->container->get('class_resolver')->getInstanceFromDefinition(ValeWidgetHooks::class)
      ->settingsForm($widget, $this->field, 'default', [], new FormState());
    $this->assertArrayHasKey(ValeWidgetHooks::SETTING, $element);

    // The widget's element for the "note" property gets the findings.
    // User 1 has every permission, so the test uses another user.
    $this->createUser();
    $this->setCurrentUser($this->asAccount($this->createUser(['use vale check'])));
    $form = ['#parents' => []];
    $built = $widget->form(Node::create(['type' => 'page', 'title' => 'A page'])->get('field_note'), $form, new FormState());
    $item = $built['widget'][0];
    $this->assertIsString($item['note']['#attributes']['data-vale-findings'] ?? NULL);
    $this->assertContains('vale/findings', $item['#attached']['library'] ?? []);

    $settings = $this->container->get('vale.browser')->attachments($this->field)['drupalSettings']['vale'];
    $this->assertTrue($settings['fields']['node.page.field_note']['plain']);
  }

}
