<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\Tests\vale\Traits\ValeContentTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\vale\Finding;
use Drupal\vale\ValueResult;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the summary of a text field with a summary is checked.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class SummaryTest extends KernelTestBase {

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
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Drupal 11.5 moves the text with summary field type to its own module,
    // and Drupal 12 has none.
    if ($this->container->get('extension.list.module')->exists('text_with_summary')) {
      $this->enableModules(['text_with_summary']);
    }
    if (!$this->container->get('plugin.manager.field.field_type')->hasDefinition('text_with_summary')) {
      $this->markTestSkipped('This version of Drupal has no text with summary field type.');
    }
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('user');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'node', 'vale']);
    $this->setUpVale();
    $this->createValeContentModel();
    foreach (['node' => 'page', 'paragraph' => 'docs_text'] as $entity_type => $bundle) {
      // The node module of an older core installs this storage itself.
      if (!FieldStorageConfig::loadByName($entity_type, 'body')) {
        FieldStorageConfig::create(['field_name' => 'body', 'entity_type' => $entity_type, 'type' => 'text_with_summary'])->save();
      }
      FieldConfig::create(['field_name' => 'body', 'entity_type' => $entity_type, 'bundle' => $bundle, 'label' => 'Body'])
        ->setThirdPartySetting('vale', 'enabled', TRUE)
        ->save();
    }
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
   * Gives the findings that did not stop the save.
   *
   * @return string[]
   *   The findings, as "<entity type>.<field> (<field label>):<rule>".
   */
  protected function collected(): array {
    return array_map(
      static fn (array $finding): string => sprintf('%s.%s (%s):%s', $finding['entity_type'], $finding['field'], $finding['field_label'], $finding['alert']->rule),
      $this->container->get('vale.alert_collector')->alerts(),
    );
  }

  /**
   * Tests that a summary is checked as a value of its own.
   */
  public function testValidation(): void {
    $page = $this->page(['body' => ['value' => 'Fine.', 'summary' => 'This is very good.', 'format' => 'plain_text']]);
    // The violation is on the summary, so the form shows it there.
    $this->assertSame(
      ['body.0.summary' => ['Body &gt; Summary: Demo.Very: Avoid &#039;very&#039;. (line 1: "very")']],
      $this->violations($page),
    );

    // The value and the summary each have their own violation.
    $page = $this->page(['body' => ['value' => 'Very.', 'summary' => 'Very short.', 'format' => 'plain_text']]);
    $this->assertSame(['body.0.value', 'body.0.summary'], array_keys($this->violations($page)));

    // A warning in a summary is named as being in it.
    $page = $this->page(['body' => ['value' => 'We delve.', 'summary' => 'We delve.', 'format' => 'plain_text']]);
    $this->assertSame([], $this->violations($page));
    $this->assertSame([
      'node.body (Body):Demo.Delve',
      'node.body (Body > Summary):Demo.Delve',
    ], $this->collected());

    // A blank summary is not checked.
    $linter = $this->container->get('vale.field_linter');
    $page = $this->page(['body' => ['value' => 'Fine.', 'summary' => ' ', 'format' => 'plain_text']]);
    $this->assertCount(1, $linter->lintValues($page->get('body')));

    // lint() gives the values alone, keyed by delta, as it always has.
    $page = $this->page(['body' => ['value' => 'Fine.', 'summary' => 'Very.', 'format' => 'plain_text']]);
    $results = $linter->lint($page->get('body'));
    $this->assertSame([0], array_keys($results));
    $this->assertSame([], $results[0]->alerts);
  }

  /**
   * Tests where a summary's result says it is.
   */
  public function testValueResult(): void {
    $page = $this->page(['body' => ['value' => 'Fine.', 'summary' => 'Fine.', 'format' => 'plain_text']]);
    $values = $this->container->get('vale.field_linter')->lintValues($page->get('body'));
    $this->assertSame(['0.value', '0.summary'], array_map(static fn (ValueResult $value): string => $value->path(), $values));
    $this->assertSame(['', 'Summary'], array_map(static fn (ValueResult $value): string => $value->place(), $values));
    $this->assertFalse($values[0]->isSummary());
    $this->assertTrue($values[1]->isSummary());
  }

  /**
   * Tests a summary in publish-only mode, in the page and in a paragraph.
   */
  public function testPublishOnly(): void {
    $this->config('vale.settings')->set('publish_only', TRUE)->save();

    // A paragraph validated by itself, as its widget does, lists the error
    // in its summary as a finding that did not stop the save.
    $paragraph = Paragraph::create(['type' => 'docs_text', 'body' => ['value' => 'Fine.', 'summary' => 'We delve into very deep water.', 'format' => 'plain_text']]);
    $this->assertSame([], $this->violations($paragraph));
    $this->assertSame([
      'paragraph.body (Body > Summary):Demo.Delve',
      'paragraph.body (Body > Summary):Demo.Very',
    ], $this->collected());

    // Publishing the host refuses the error, which is then no longer listed
    // as a finding that did not stop the save.
    $published = $this->page([
      'status' => TRUE,
      'body' => ['value' => 'Fine.', 'summary' => 'Very fine.', 'format' => 'plain_text'],
      'field_content' => [$paragraph],
    ]);
    $page_error = 'Body &gt; Summary: Demo.Very: Avoid &#039;Very&#039;. (line 1: "Very")';
    $paragraph_error = 'Paragraph "Docs text", Body &gt; Summary: Demo.Very: Avoid &#039;very&#039;. (line 1: "very")';
    $this->assertSame(['' => [$page_error . "<br>\n" . $paragraph_error]], $this->violations($published));
    $this->assertSame(['paragraph.body (Body > Summary):Demo.Delve'], $this->collected());
  }

  /**
   * Tests that the report says a finding is in the summary.
   */
  public function testReport(): void {
    $page = $this->page([
      'title' => 'Guide',
      'body' => ['value' => 'We delve.', 'summary' => 'This is very good.', 'format' => 'plain_text'],
      'field_content' => [
        Paragraph::create(['type' => 'docs_text', 'body' => ['value' => 'Fine.', 'summary' => 'Really.', 'format' => 'plain_text']]),
      ],
    ]);
    $page->save();
    $findings = $this->container->get('vale.content_walker')->entity($page);
    $this->assertCount(3, $findings);
    // The order of the fields differs between cores, so match by rule.
    $by_rule = [];
    foreach ($findings as $finding) {
      $by_rule[(string) $finding->alert?->rule] = $finding;
    }
    ksort($by_rule);
    $this->assertSame(['Demo.Delve', 'Demo.Really', 'Demo.Very'], array_keys($by_rule));
    ['Demo.Delve' => $value, 'Demo.Very' => $summary, 'Demo.Really' => $paragraph] = $by_rule;

    // The value is reported as before.
    $this->assertSame('Demo.Delve', $value->alert?->rule);
    $this->assertSame('Guide', $value->label);
    $this->assertNull($value->host);
    $this->assertSame('', $value->prop);
    $this->assertFalse($value->isSummary());
    $this->assertSame('Body', $value->place('Body'));

    // The summary names its part in the label and the prop, and belongs to
    // the page, as a value in a component tree does.
    $this->assertSame('Demo.Very', $summary->alert?->rule);
    $this->assertSame('Guide > Body > Summary', $summary->label);
    $this->assertSame(Finding::describe($page), $summary->host);
    $this->assertSame('', $summary->component);
    $this->assertSame(ValueResult::SUMMARY, $summary->prop);
    $this->assertSame(0, $summary->delta);
    $this->assertTrue($summary->isSummary());
    $this->assertSame('Body > Summary', $summary->place('Body'));

    // A paragraph's summary belongs to the paragraph's host.
    $this->assertSame('Demo.Really', $paragraph->alert?->rule);
    $this->assertSame('paragraph', $paragraph->entityType);
    $this->assertSame('Guide > Content > Body > Summary', $paragraph->label);
    $this->assertSame(Finding::describe($page), $paragraph->host);

    // The stored rows keep the part in the prop column, so no column is
    // added, and the page is the root of every row.
    $storage = $this->container->get('vale.finding_storage');
    $storage->replace('node', [$page->id()], $findings);
    $rows = iterator_to_array($storage->rows(), FALSE);
    $props = array_column($rows, 'prop', 'rule');
    ksort($props);
    $this->assertSame(['Demo.Delve' => '', 'Demo.Really' => 'summary', 'Demo.Very' => 'summary'], $props);
    $this->assertSame(['Guide', 'Guide', 'Guide'], array_column($rows, 'root_label'));
    $this->assertSame(['node', 'node', 'node'], array_column($rows, 'root_type'));
  }

}
