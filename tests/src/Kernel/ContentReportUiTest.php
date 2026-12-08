<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Drupal\Core\Database\Database;
use Drupal\Core\Form\FormState;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vale\Traits\ValeContentTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\vale\Alert;
use Drupal\vale\Controller\ReportExportController;
use Drupal\vale\Finding;
use Drupal\vale\FindingStorage;
use Drupal\vale\Form\ScanForm;
use Drupal\vale\ScanBatch;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the content report's view, export and scan form.
 *
 * The functional ContentReportTest drives these over HTTP. This test runs
 * them in process.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class ContentReportUiTest extends KernelTestBase {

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
    'views',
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
    $this->installConfig(['filter', 'node', 'system', 'views', 'vale']);
    $this->container->get('config.installer')->installOptionalConfig();
    $this->setUpVale();
    $this->createValeContentModel();
    $this->container->get('router.builder')->rebuild();
    $this->setUpCurrentUser([], ['access content', 'view vale report', 'scan content with vale', 'bypass node access']);

    $page = Node::create([
      'type' => 'page',
      'title' => 'Guide',
      'field_text' => 'We delve.',
      'field_content' => [Paragraph::create(['type' => 'docs_text', 'field_text' => 'This is very good.'])],
    ]);
    $page->save();
    // Fill the report directly, so the test does not depend on when saves
    // refresh it.
    $this->container->get('vale.finding_storage')->replace('node', [$page->id()], $this->container->get('vale.content_walker')->entity($page));
  }

  /**
   * Tests the default view, with its link to each page and to the export.
   */
  public function testView(): void {
    // A root whose entity type has no edit form is shown as plain text.
    $this->container->get('vale.finding_storage')->add([
      new Finding('gone', '5', 'Orphan', 'page', 'field_text', 0, new Alert('Demo.Very', Alert::ERROR, 'Avoid it.', 1, 1, 4, 'very')),
    ]);
    $view = Views::getView('vale_findings');
    $this->assertNotNull($view);
    $view->setExposedInput(['level' => 'error']);
    $build = $view->preview('page_1');
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);

    $this->assertStringContainsString('Demo.Very', $html);
    $this->assertStringNotContainsString('Demo.Delve', $html);
    $this->assertStringContainsString('/node/1/edit', $html);
    $this->assertStringContainsString('/admin/reports/vale/export?level=error', str_replace('&amp;', '&', $html));
    $this->assertStringContainsString('Orphan', $html);
    $this->assertStringNotContainsString('/gone/', $html);

    // An empty report has nothing to export.
    $view = Views::getView('vale_findings');
    $this->assertNotNull($view);
    $view->setExposedInput(['rule' => 'Demo.Missing']);
    $build = $view->preview('page_1');
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringNotContainsString('/admin/reports/vale/export', $html);

    // With no rows, the export link is not shown.
    $view = Views::getView('vale_findings');
    $view->setExposedInput(['level' => 'suggestion']);
    $build = $view->preview('page_1');
    $this->assertStringNotContainsString('/admin/reports/vale/export', (string) $this->container->get('renderer')->renderInIsolation($build));

    $this->assertSame(['page' => 'page'], FindingStorage::bundleOptions());
    $this->assertSame(['error', 'warning', 'suggestion', 'unchecked'], array_keys(FindingStorage::levelOptions()));
  }

  /**
   * Tests the report for one top-level entity, at its own path.
   *
   * The path adds the root type and ID, such as
   * /admin/reports/vale/node/1. The export link keeps them.
   */
  public function testOneRoot(): void {
    $this->container->get('vale.finding_storage')->add([
      new Finding('node', '2', 'Other', 'page', 'field_text', 0, new Alert('Demo.Very', Alert::ERROR, 'Avoid it.', 1, 1, 4, 'very')),
      new Finding('taxonomy_term', '1', 'Term', 'tags', 'field_text', 0, new Alert('Demo.Very', Alert::ERROR, 'Avoid it.', 1, 1, 4, 'very')),
    ]);
    $url = Url::fromRoute('view.vale_findings.page_1', ['arg_0' => 'node', 'arg_1' => '1']);
    $this->assertSame('/admin/reports/vale/node/1', $url->toString());

    // The path reaches the view, and the report's other paths still reach
    // their own routes.
    $router = $this->container->get('router.no_access_checks');
    $this->assertSame('view.vale_findings.page_1', $router->match('/admin/reports/vale/node/1')['_route']);
    $this->assertSame('view.vale_findings.page_1', $router->match('/admin/reports/vale')['_route']);
    $this->assertSame('vale.report_export', $router->match('/admin/reports/vale/export')['_route']);
    $this->assertSame('vale.report_scan', $router->match('/admin/reports/vale/scan')['_route']);

    $view = Views::getView('vale_findings');
    $this->assertNotNull($view);
    $build = $view->preview('page_1', ['node', '1']);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('Guide', $html);
    $this->assertStringNotContainsString('Other', $html);
    $this->assertStringNotContainsString('Term', $html);
    $this->assertStringContainsString('/admin/reports/vale/export?root_type=node&root_id=1', str_replace('&amp;', '&', $html));

    // Without them, the report holds every root.
    $view = Views::getView('vale_findings');
    $this->assertNotNull($view);
    $build = $view->preview('page_1');
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('Other', $html);
    $this->assertStringContainsString('Term', $html);
    $this->assertStringContainsString('/admin/reports/vale/export"', $html);

    // The export takes the same filters.
    $response = ReportExportController::create($this->container)->export(Request::create('/admin/reports/vale/export', 'GET', ['root_type' => 'node', 'root_id' => '2']));
    ob_start();
    $response->sendContent();
    $lines = array_values(array_filter(explode("\n", (string) ob_get_clean())));
    $this->assertCount(2, $lines);
    $this->assertStringStartsWith('node,2,', $lines[1]);
  }

  /**
   * Tests that the table fits an admin theme.
   *
   * Where an alert was found is shown only for a component. The table has
   * no caption, which Gin's sticky header does not allow for.
   */
  public function testTableFits(): void {
    $view = Views::getView('vale_findings');
    $this->assertNotNull($view);
    $build = $view->preview('page_1');
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $table = (new Crawler($html))->filter('table');

    $rows = $table->filter('tbody tr')->each(static fn (Crawler $row): string => (string) preg_replace('/\s+/', ' ', trim($row->text())));
    $this->assertCount(2, $rows);
    // The page's own field names the page once.
    $top = array_values(array_filter($rows, static fn (string $row): bool => str_contains($row, 'Demo.Delve')));
    $this->assertCount(1, $top);
    $this->assertSame(1, substr_count($top[0], 'Guide'));
    // The page's own row has no second line, so no line break either.
    $cells = $table->filter('tbody tr')->each(static fn (Crawler $row): string => $row->html());
    $top_cell = array_values(array_filter($cells, static fn (string $row): bool => str_contains($row, 'Demo.Delve')));
    $this->assertStringNotContainsString('<br', $top_cell[0]);
    // A paragraph's alert also says where in the page it was found, without
    // naming the page again.
    $component = array_values(array_filter($rows, static fn (string $row): bool => str_contains($row, 'Demo.Very')));
    $this->assertCount(1, $component);
    $this->assertSame(1, substr_count($component[0], 'Guide'));
    $this->assertStringContainsString('> Content', $component[0]);
    // Its second line is on a line of its own.
    $component_cell = array_values(array_filter($cells, static fn (string $row): bool => str_contains($row, 'Demo.Very')));
    $this->assertStringContainsString('<br', $component_cell[0]);

    $this->assertCount(0, $table->filter('caption'));
    $headers = $table->filter('thead th')->each(static fn (Crawler $th): string => trim($th->text()));
    $this->assertNotContains('Bundle', $headers);
    $this->assertNotContains('Found in', $headers);
  }

  /**
   * Tests the CSV export, with its filters and its formula guard.
   */
  public function testExport(): void {
    $this->container->get('vale.finding_storage')->add([
      new Finding('node', '2', 'Sums', 'page', 'field_text', 0, new Alert('Demo.Very', Alert::ERROR, 'Avoid it.', 1, 1, 8, '=SUM(A1)')),
      // A Canvas page's finding names its component and prop.
      new Finding('canvas_page', '3', 'Opening hours', 'canvas_page', 'components', 0, new Alert('Demo.Very', Alert::ERROR, 'Avoid it.', 1, 3, 6, 'very'), component: 'a6b5c8f0-4a3e-4c2b-9d4e-1f2a3b4c5d6e', prop: 'heading', componentLabel: 'Notice'),
    ]);
    $controller = ReportExportController::create($this->container);
    $response = $controller->export(Request::create('/admin/reports/vale/export', 'GET', ['level' => 'error', 'rule' => 'Demo.Very']));
    ob_start();
    $response->sendContent();
    $lines = array_filter(explode("\n", (string) ob_get_clean()));

    $this->assertSame('text/csv; charset=utf-8', $response->headers->get('Content-Type'));
    $this->assertStringStartsWith('"Root type","Root ID"', $lines[0]);
    $this->assertCount(4, $lines);
    $this->assertStringContainsString("'=SUM(A1)", implode("\n", $lines));

    // The component and prop have columns of their own, after the delta.
    $header = str_getcsv($lines[0], escape: '');
    $this->assertSame(['Delta', 'Component UUID', 'Prop', 'Line'], array_slice($header, (int) array_search('Delta', $header, TRUE), 4));
    $rows = [];
    foreach (array_slice($lines, 1) as $line) {
      $row = array_combine($header, str_getcsv($line, escape: ''));
      $rows[$row['Entity type']] = $row;
    }
    $this->assertSame('a6b5c8f0-4a3e-4c2b-9d4e-1f2a3b4c5d6e', $rows['canvas_page']['Component UUID']);
    $this->assertSame('heading', $rows['canvas_page']['Prop']);
    $this->assertSame('', $rows['node']['Component UUID']);
    $this->assertSame('', $rows['node']['Prop']);
  }

  /**
   * Tests that the export lifts PHP's time limit while it streams.
   *
   * The status and headers go out before the first row. If the time limit
   * ends the request partway, the browser gets a short file and no error.
   */
  public function testExportTimeLimit(): void {
    $this->container->get('vale.finding_storage')->add([
      new Finding('node', '2', 'Sums', 'page', 'field_text', 0, new Alert('Demo.Very', Alert::ERROR, 'Avoid it.', 1, 1, 8, 'very')),
    ]);
    $limit = ini_get('max_execution_time');
    $csv = '';
    $seen = [];
    try {
      // A limit the test cannot hit, so it fails on the assertion, not on
      // the timer.
      ini_set('max_execution_time', '600');
      $response = ReportExportController::create($this->container)->export(Request::create('/admin/reports/vale/export'));
      ob_start(static function (string $buffer) use (&$csv, &$seen): string {
        // Note the limit each time a row is written.
        $csv .= $buffer;
        $seen[] = ini_get('max_execution_time');
        return '';
      }, 1);
      $response->sendContent();
      ob_end_clean();
    }
    finally {
      ini_set('max_execution_time', (string) $limit);
    }

    // The header, the two rows from setUp() and the one above.
    $this->assertCount(4, array_filter(explode("\n", $csv)));
    $this->assertSame(['0'], array_values(array_unique($seen)), 'No time limit applies while the rows are written.');
  }

  /**
   * Tests that a large export is read a page at a time.
   *
   * MySQL buffers a whole result set, so one query for every row can run a
   * large site out of memory.
   */
  public function testExportPages(): void {
    $database = $this->container->get('database');
    $database->truncate(FindingStorage::TABLE)->execute();

    // Many rows share a root, so a page can end inside one. Ids are strings,
    // so "10" sorts before "9".
    $findings = [];
    for ($i = 0; $i < 2500; $i++) {
      $type = $i % 2 ? 'node' : 'taxonomy_term';
      $findings[] = new Finding(
        $type,
        (string) ($i % 37),
        'Item ' . $i,
        $type === 'node' ? 'page' : 'tags',
        'field_text',
        $i % 3,
        new Alert($i % 5 ? 'Demo.Very' : 'Demo.Delve', $i % 3 ? Alert::ERROR : Alert::WARNING, 'Avoid "it", ' . $i . '.', 1, $i, $i + 4, '=' . $i),
      );
    }
    $this->container->get('vale.finding_storage')->add($findings);

    $filter_sets = [
      [],
      ['level' => 'error'],
      // Exactly one full page, then an empty one.
      ['root_bundle' => 'page', 'rule' => 'Very'],
    ];
    foreach ($filter_sets as $filters) {
      // The rows the export should hold, in the order it should hold them.
      $query = $database->select(FindingStorage::TABLE, 'f')->fields('f', ['fid']);
      if (isset($filters['level'])) {
        $query->condition('f.level', $filters['level']);
      }
      if (isset($filters['root_bundle'])) {
        $query->condition('f.root_bundle', $filters['root_bundle']);
      }
      if (isset($filters['rule'])) {
        $query->condition('f.rule', '%' . $filters['rule'] . '%', 'LIKE');
      }
      $expected = $query->orderBy('f.root_type')->orderBy('f.root_id')->orderBy('f.fid')->execute()->fetchCol();

      Database::startLog('vale_export');
      $response = ReportExportController::create($this->container)->export(Request::create('/admin/reports/vale/export', 'GET', $filters));
      ob_start();
      $response->sendContent();
      $csv = (string) ob_get_clean();
      $log = Database::getLog('vale_export');
      $reads = array_values(array_filter(
        array_column($log, 'query'),
        static fn (string $sql): bool => str_starts_with(ltrim($sql), 'SELECT') && str_contains($sql, FindingStorage::TABLE),
      ));

      // Each row is the stored row, once and in order. The fid is not
      // exported, so the row is matched on its start, which is unique.
      $lines = array_map(static fn (string $line): array => str_getcsv($line, escape: ''), array_filter(explode("\n", $csv)));
      $this->assertSame('Root type', array_shift($lines)[0]);
      $starts = $database->select(FindingStorage::TABLE, 'f')->fields('f', ['fid', 'span_start'])->execute()->fetchAllKeyed();
      $this->assertSame(
        array_map(static fn ($fid): string => (string) $starts[$fid], $expected),
        array_column($lines, 13),
        'The export holds every row for ' . json_encode($filters) . ', in order.',
      );
      $this->assertGreaterThanOrEqual(1000, count($expected));

      // It reads in pages, and only the columns it exports.
      $this->assertGreaterThan(1, count($reads), 'The export reads more than one page.');
      foreach ($reads as $sql) {
        $this->assertStringNotContainsString('f.*', $sql);
        $this->assertStringNotContainsString('f.label', $sql);
        $this->assertMatchesRegularExpression('/LIMIT /i', $sql);
      }
    }
  }

  /**
   * Tests the scan form, which starts a batch.
   */
  public function testScanForm(): void {
    $form_builder = $this->container->get('form_builder');
    $form = $form_builder->getForm(ScanForm::class);
    $this->assertSame(['node:page' => 'Content: Page'], array_map(strval(...), $form['bundles']['#options']));
    $this->assertFalse($form['actions']['submit']['#disabled']);

    // A form submitted in code runs its batch at once.
    $this->container->get('database')->truncate(FindingStorage::TABLE)->execute();
    $form_state = (new FormState())->setValues(['bundles' => ['node:page' => 'node:page']]);
    $form_builder->submitForm(ScanForm::class, $form_state);
    $this->assertCount(2, iterator_to_array($this->container->get('vale.finding_storage')->rows(), FALSE));
    $status = array_map(strval(...), $this->container->get('messenger')->deleteByType('status'));
    $this->assertStringStartsWith('Checked 1 item', $status[0]);

    // Nothing chosen starts nothing.
    $form_state = (new FormState())->setValues(['bundles' => []]);
    $form_builder->submitForm(ScanForm::class, $form_state);
    $this->assertSame([], $this->container->get('messenger')->messagesByType('status'));

    // Without Vale, the form says why and cannot be submitted.
    $this->setValeSetting('vale_binary', NULL);
    $this->container->get('cache.vale')->deleteAll();
    $form = $form_builder->getForm(ScanForm::class);
    $this->assertTrue($form['actions']['submit']['#disabled']);
  }

  /**
   * Tests the messages that end a scan.
   */
  public function testFinished(): void {
    ScanBatch::finished(TRUE, ['entities' => 2, 'findings' => 2]);
    ScanBatch::finished(FALSE, []);
    $messenger = $this->container->get('messenger');
    $this->assertSame(['Checked 2 items and found 2 alerts.'], array_map(strval(...), $messenger->messagesByType('status')));
    $this->assertSame(['The scan did not finish. The report holds what it checked.'], array_map(strval(...), $messenger->messagesByType('error')));
    $this->assertSame('/admin/reports/vale', ScanBatch::reportUrl()->toString());
  }

}
