<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormState;
use Drupal\Core\Url;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\vale\Form\FieldsForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the form that opts fields in to Vale checks.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class FieldsFormTest extends KernelTestBase {

  use UserCreationTrait;
  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['field', 'field_ui', 'filter', 'node', 'system', 'taxonomy', 'text', 'user', 'vale'];

  /**
   * The settings of the checked article field.
   *
   * @var array<string, mixed>
   */
  protected const array ARTICLE = [
    'enabled' => TRUE,
    'min_level' => 'error',
    'disabled_rules' => ['Demo.Very'],
    'level_overrides' => [['rule' => 'Demo.Delve', 'level' => 'warning']],
    'profile' => 'docs',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['filter', 'node', 'vale']);
    // Deleting a field clears its findings from the content report.
    $this->installSchema('vale', ['vale_finding']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Basic page'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();

    FieldStorageConfig::create(['field_name' => 'field_text', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    $article = FieldConfig::create(['field_name' => 'field_text', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Text']);
    foreach (self::ARTICLE as $key => $value) {
      $article->setThirdPartySetting('vale', $key, $value);
    }
    $article->save();
    FieldConfig::create(['field_name' => 'field_text', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Text'])->save();
    // A field that holds no prose is not listed.
    FieldStorageConfig::create(['field_name' => 'field_count', 'entity_type' => 'node', 'type' => 'integer'])->save();
    FieldConfig::create(['field_name' => 'field_count', 'entity_type' => 'node', 'bundle' => 'page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'taxonomy_term', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'taxonomy_term', 'bundle' => 'tags', 'label' => 'Note'])->save();

    // User 1 skips permission checks, so it is not used for a test account.
    $this->createUser();
    // The user may edit content fields, but not taxonomy term fields.
    $this->setUpCurrentUser([], ['administer vale', 'administer node fields']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Builds the form.
   *
   * @return array<string, mixed>
   *   The form.
   */
  protected function form(): array {
    return $this->container->get('form_builder')->getForm(FieldsForm::class);
  }

  /**
   * Submits the form as a browser does.
   *
   * A browser sends only the checked boxes. A programmed submission cannot
   * do that, as a box it leaves out keeps its default value.
   *
   * @param array<string, string[]> $checked
   *   The checked field IDs, keyed by entity type.
   * @param array<string, mixed>|null $page
   *   The form the page showed. Leave out for a page opened now.
   */
  protected function submit(array $checked, ?array $page = NULL): void {
    $page ??= $this->form();
    $tables = [];
    foreach ($checked as $entity_type => $ids) {
      $tables[$entity_type] = ['table' => array_combine($ids, $ids)];
    }
    $form_state = (new FormState())->setUserInput([
      'form_id' => 'vale_fields',
      // The form token is made for a placeholder named after the form ID.
      'form_token' => $this->container->get('csrf_token')->get('form_token_placeholder_' . Crypt::hashBase64('vale_fields')),
      'op' => 'Save configuration',
      'fields' => $tables,
      'shown' => $page['shown']['#default_value'],
      'checked' => $page['checked']['#default_value'],
    ])->disableRedirect();
    $this->container->get('form_builder')->buildForm(FieldsForm::class, $form_state);
    $this->assertTrue($form_state->isExecuted());
    $this->assertSame([], $form_state->getErrors());
  }

  /**
   * Gives the stored Vale settings of a field.
   *
   * @param string $id
   *   The field ID.
   *
   * @return array<string, mixed>
   *   The settings.
   */
  protected function settings(string $id): array {
    $field = FieldConfig::load($id);
    $this->assertNotNull($field);
    return $field->getThirdPartySettings('vale');
  }

  /**
   * Tests the list of fields, grouped by entity type and bundle.
   */
  public function testBuild(): void {
    $form = $this->form();
    $this->assertSame(['node', 'taxonomy_term'], array_values(array_intersect(array_keys($form['fields']), ['node', 'taxonomy_term'])));

    $node = $form['fields']['node'];
    $this->assertSame('Content: 2 fields, 1 checked', (string) $node['#title']);
    // With more than one entity type, each group starts closed.
    $this->assertFalse($node['#open']);
    // The prose fields only, by bundle label. Base fields and the integer
    // field are left out.
    $this->assertSame(['node.article.field_text', 'node.page.field_text'], array_keys($node['table']['#options']));
    $this->assertSame(['node.article.field_text' => 'node.article.field_text'], $node['table']['#default_value']);
    $row = $node['table']['#options']['node.page.field_text'];
    $this->assertSame('Basic page', $row['bundle']);
    $this->assertSame('Text', $row['title']['data']['#plain_text']);
    $this->assertSame('field_text', $row['name']);
    $this->assertArrayNotHasKey('#disabled', $row);
    $this->assertSame(Url::fromRoute('entity.field_config.node_field_edit_form', ['node_type' => 'page', 'field_config' => 'node.page.field_text'])->toString(), $row['operations']['data']['#url']->toString());
    $this->assertFalse($node['table']['node.page.field_text']['#disabled']);

    // A field the user may not edit is shown, but cannot be changed.
    $terms = $form['fields']['taxonomy_term'];
    $this->assertSame('Taxonomy term: 1 field, 0 checked', (string) $terms['#title']);
    $row = $terms['table']['#options']['taxonomy_term.tags.field_note'];
    $this->assertTrue($row['#disabled']);
    $this->assertSame('', $row['operations']);
    $this->assertTrue($terms['table']['taxonomy_term.tags.field_note']['#disabled']);

    // The form changes with the fields.
    $this->assertContains('config:field_config_list', $form['#cache']['tags']);
  }

  /**
   * Tests a site with one entity type, then with no prose fields.
   */
  public function testFewFields(): void {
    FieldConfig::load('taxonomy_term.tags.field_note')?->delete();
    $form = $this->form();
    $this->assertTrue($form['fields']['node']['#open']);
    $this->assertArrayNotHasKey('none', $form);

    FieldConfig::load('node.article.field_text')?->delete();
    FieldConfig::load('node.page.field_text')?->delete();
    $form = $this->form();
    $this->assertArrayNotHasKey('fields', $form);
    $this->assertSame('No field can be checked yet. Add a text field or a plain text field first.', (string) $form['none']['#markup']);
    $this->assertArrayNotHasKey('actions', $form);
  }

  /**
   * Tests turning fields on and off.
   */
  public function testSubmit(): void {
    // The article field off, the page field on. The term field is sent as
    // checked, but the user may not edit it.
    $this->submit([
      'node' => ['node.page.field_text'],
      'taxonomy_term' => ['taxonomy_term.tags.field_note'],
    ]);

    // The other settings are kept.
    $this->assertSame(['enabled' => FALSE] + self::ARTICLE, $this->settings('node.article.field_text'));
    $this->assertSame(['enabled' => TRUE], $this->settings('node.page.field_text'));
    $this->assertSame([], $this->settings('taxonomy_term.tags.field_note'));

    // And back on again, with the same settings.
    $this->submit(['node' => ['node.article.field_text', 'node.page.field_text']]);
    $this->assertSame(self::ARTICLE, $this->settings('node.article.field_text'));
  }

  /**
   * Tests that a field added after the page opened is left alone.
   */
  public function testFieldAddedSincePageOpened(): void {
    $page = $this->form();
    $this->assertSame('node.article.field_text node.page.field_text', $page['shown']['#default_value']);

    // Another user adds a checked field while the page is open.
    FieldStorageConfig::create(['field_name' => 'field_summary', 'entity_type' => 'node', 'type' => 'string_long'])->save();
    FieldConfig::create(['field_name' => 'field_summary', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Summary'])
      ->setThirdPartySetting('vale', 'enabled', TRUE)
      ->save();

    // The page sends no box for it, but it stays checked. A shown field the
    // page sends no box for is still turned off.
    $this->submit(['node' => ['node.page.field_text']], $page);
    $this->assertSame(['enabled' => TRUE], $this->settings('node.page.field_summary'));
    $this->assertSame(['enabled' => TRUE], $this->settings('node.page.field_text'));
    $this->assertFalse($this->settings('node.article.field_text')['enabled']);
  }

  /**
   * Tests that a field changed after the page opened is left alone.
   */
  public function testFieldChangedSincePageOpened(): void {
    $page = $this->form();
    // Another user turns one field on and the other off while it is open.
    $this->submit(['node' => ['node.page.field_text']]);

    // The page is saved with its boxes as they were.
    $this->submit(['node' => ['node.article.field_text']], $page);
    $this->assertTrue($this->settings('node.page.field_text')['enabled']);
    $this->assertFalse($this->settings('node.article.field_text')['enabled']);

    // A box the user did change is saved.
    $this->submit(['node' => []], $this->form());
    $this->assertFalse($this->settings('node.page.field_text')['enabled']);
  }

  /**
   * Tests a field the user could not edit when the page opened.
   */
  public function testAccessGainedSincePageOpened(): void {
    $this->setUpCurrentUser([], ['administer vale']);
    $page = $this->form();
    $this->assertTrue($page['fields']['node']['table']['#options']['node.article.field_text']['#disabled']);

    // The page sends no box for a disabled row, so the field is left alone.
    $this->setUpCurrentUser([], ['administer vale', 'administer node fields']);
    $this->submit([], $page);
    $this->assertTrue($this->settings('node.article.field_text')['enabled']);
  }

  /**
   * Tests a field the user can no longer edit when the page is saved.
   */
  public function testAccessLostSincePageOpened(): void {
    $page = $this->form();
    $this->setUpCurrentUser([], ['administer vale']);
    // The page turns one field off and the other on.
    $this->submit(['node' => ['node.page.field_text']], $page);
    $this->assertSame(self::ARTICLE, $this->settings('node.article.field_text'));
    $this->assertSame([], $this->settings('node.page.field_text'));
  }

  /**
   * Tests that the page needs the Administer Vale permission.
   */
  public function testAccess(): void {
    $url = Url::fromRoute('vale.fields');
    $this->assertSame('/admin/config/content/vale/fields', $url->toString());
    $this->assertTrue($url->access());
    $this->assertFalse($url->access($this->asAccount($this->createUser(['administer node fields']))));
  }

  /**
   * Tests that the tabs are built without Canvas.
   */
  public function testTabs(): void {
    $cacheability = new CacheableMetadata();
    $tabs = $this->container->get('plugin.manager.menu.local_task')->getTasksBuild('vale.settings', $cacheability);
    $this->assertSame(['vale.settings', 'vale.fields'], array_keys($tabs[0]));
  }

}
