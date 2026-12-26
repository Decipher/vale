<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\FunctionalJavascript;

use Composer\InstalledVersions;
use Drupal\editor\Entity\Editor;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the AI rewrite an author can get for a finding while editing.
 *
 * The rewrites come from the scripted provider in vale_ai_test, so no real
 * model is called. The test site has no browser build, so the browser checks
 * each value with POST /vale/check, which runs the fake Vale.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class RewriteSuggestionTest extends ValeFunctionalJavascriptTestBase {

  use ValeTestTrait;

  /**
   * The text the editor starts with.
   */
  private const string HTML = '<p>Fine. This is <strong>very</strong> good, <a href="https://example.com">here</a>. Next.</p>';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ckeditor5', 'editor', 'filter', 'node', 'text', 'vale'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // A build adds the AI module only where it installs.
    if (!InstalledVersions::isInstalled('drupal/ai')) {
      $this->markTestSkipped('The AI module is not installed.');
    }
    parent::setUp();
    // The AI module's test providers are not in every build.
    if (!$this->container->get('extension.list.module')->exists('ai_test')) {
      $this->markTestSkipped("The AI module's test provider is not in this build.");
    }
    $this->container->get('module_installer')->install(['vale_ai', 'ai_test', 'vale_ai_test']);
    $this->config('ai.settings')->set('default_providers.chat', ['provider_id' => 'vale_scripted', 'model_id' => 'rewriter'])->save();

    FilterFormat::create(['format' => 'rich', 'name' => 'Rich', 'filters' => []])->save();
    Editor::create([
      'editor' => 'ckeditor5',
      'format' => 'rich',
      'image_upload' => ['status' => FALSE],
      'settings' => ['toolbar' => ['items' => ['bold', 'link', 'valeFindings']], 'plugins' => []],
    ])->save();
    // A CKEditor 5 format without the Vale findings button.
    FilterFormat::create(['format' => 'basic', 'name' => 'Basic', 'filters' => []])->save();
    Editor::create([
      'editor' => 'ckeditor5',
      'format' => 'basic',
      'image_upload' => ['status' => FALSE],
      'settings' => ['toolbar' => ['items' => ['bold']], 'plugins' => []],
    ])->save();
    $this->drupalCreateContentType(['type' => 'page']);
    $fields = [
      'field_text' => ['plain_text'],
      'field_rich' => ['rich'],
      'field_basic' => ['basic'],
    ];
    $display = $this->container->get('entity_display.repository')->getFormDisplay('node', 'page');
    foreach ($fields as $name => $formats) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => 'text_long'])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'page', 'label' => $name])
        ->setSetting('allowed_formats', $formats)
        ->setThirdPartySetting('vale', 'enabled', TRUE)
        ->save();
      $display->setComponent($name, ['type' => 'text_textarea']);
    }
    $display->save();
  }

  /**
   * Logs in an author, and sets Vale up.
   *
   * @param bool $rewrites
   *   Whether the author may get AI rewrites.
   */
  private function logIn(bool $rewrites = TRUE): void {
    $this->drupalLogin($this->asAccount($this->drupalCreateUser([
      'create page content',
      'use text format rich',
      'use text format basic',
      'use vale check',
      ...($rewrites ? ['use vale ai rewrites'] : []),
    ])));
    // After the login, as ValeTestTrait says.
    $this->setUpVale();
    $this->setValeSetting('vale_wasm', 'public://missing');
  }

  /**
   * Sets what the model answers to each request, in turn.
   *
   * @param list<string> $answers
   *   The answers.
   */
  private function script(array $answers): void {
    $state = $this->container->get('state');
    $state->set('vale_ai_test.answers', $answers);
    $state->set('vale_ai_test.prompts', []);
  }

  /**
   * Gives the prompts the model was sent since the last script().
   *
   * @return list<string>
   *   The prompts.
   */
  private function prompts(): array {
    $state = $this->container->get('state');
    // The site changed the state, not this process.
    $state->resetCache();
    return array_values($state->get('vale_ai_test.prompts', []));
  }

  /**
   * Runs a script against a field's editor.
   *
   * @param string $script
   *   The script, with the editor in "editor".
   * @param string $field
   *   The field's name.
   *
   * @return mixed
   *   What the script returns.
   */
  private function editor(string $script, string $field = 'field_rich'): mixed {
    $find = "const editor = Drupal.CKEditor5Instances.get(document.querySelector('[name=\"{$field}[0][value]\"]').dataset.ckeditor5Id);";
    return $this->getSession()->evaluateScript("(() => { $find $script })()");
  }

  /**
   * Gives the text in the plain text area.
   */
  private function textValue(): string {
    return (string) $this->getSession()->evaluateScript("document.querySelector('[name=\"field_text[0][value]\"]').value");
  }

  /**
   * Gives what has the focus, as a CSS class or a tag name.
   */
  private function focused(): string {
    return (string) $this->getSession()->evaluateScript('document.activeElement.className || document.activeElement.tagName');
  }

  /**
   * Tests the card's action in CKEditor 5 with the mouse.
   */
  public function testCard(): void {
    $this->logIn();
    $this->drupalGet('node/add/page');
    $session = $this->assertSession();
    $this->assertNotNull($session->waitForElement('css', '.form-item-field-rich-0-value .ck-editor__editable'));
    $this->assertStringEndsWith('/vale/suggest', (string) $this->getDrupalSettings()['vale']['suggest']);
    $this->editor(sprintf('editor.setData(%s);', json_encode(self::HTML)));
    $mark = $session->waitForElementVisible('css', '.ck-editor__editable .vale-mark--error');
    $this->assertNotNull($mark);

    // The card has a button, so it is a dialog and not a tooltip.
    $this->script(['This is <strong>good</strong>, <a href="https://example.com">here</a>.']);
    $mark->mouseOver();
    $this->assertNotNull($session->waitForElementVisible('css', '.vale-card[role="dialog"][aria-label="Vale finding"]'));
    $ask = $session->elementExists('css', '.vale-card .vale-card__actions .vale-suggest__ask');
    $this->assertSame('Suggest a rewrite', $ask->getText());
    // Nothing is sent before the author selects it.
    $this->assertSame([], $this->prompts());

    // The model is sent the sentence the finding is in, with its markup,
    // and no other text of the field.
    // The page scrolls after the card is placed. The rewrite makes the card
    // taller, and it is placed again by its mark.
    $this->getSession()->executeScript("document.body.style.minHeight = '4000px'; window.valeTestScroll = window.scrollY; window.scrollBy(0, 30); document.querySelector('.vale-card .vale-suggest__ask').click();");
    $text = $session->waitForElementVisible('css', '.vale-card .vale-suggest__text');
    $this->assertNotNull($text, 'The rewrite shows in the card.');
    $this->assertTrue($this->getSession()->evaluateScript('window.scrollY !== window.valeTestScroll'), 'The page has scrolled.');
    $this->assertJsCondition("(() => { const card = document.querySelector('.vale-card').getBoundingClientRect(); const mark = document.querySelector('.ck-editor__editable .vale-mark--error').getBoundingClientRect(); return Math.abs(card.top - mark.bottom - 6) < 2 || Math.abs(mark.top - card.bottom - 6) < 2; })()", 5000);
    $this->assertSame('This is good, here.', $text->getText());
    $this->assertCount(1, $this->prompts());
    $this->assertStringEndsWith("The text:\nThis is <strong>very</strong> good, <a href=\"https://example.com\">here</a>.", $this->prompts()[0]);
    $this->assertStringContainsString('its HTML markup', $this->prompts()[0]);
    // The text is as it was until the author uses the rewrite.
    $this->assertSame(self::HTML, $this->editor('return editor.getData();'));
    // The card stays open when the pointer leaves it.
    $session->elementExists('css', '.form-item-field-text-0-value')->mouseOver();
    $this->assertFalse($session->waitForElementRemoved('css', '.vale-card:not([hidden])', 1000));

    // Using it puts the rewrite in place of the sentence, with its bold
    // text and its link.
    $session->elementExists('css', '.vale-card .vale-suggest__use')->click();
    $rewritten = '<p>Fine. This is <strong>good</strong>, <a href="https://example.com">here</a>. Next.</p>';
    $this->assertSame($rewritten, $this->editor('return editor.getData();'));
    // The finding is gone, and its mark and card with it.
    $this->assertTrue($session->waitForElementRemoved('css', '.ck-editor__editable .vale-mark'));
    $this->assertFalse($session->elementExists('css', '.vale-card')->isVisible());

    // One undo brings the sentence back.
    $this->editor("editor.execute('undo');");
    $this->assertSame(self::HTML, $this->editor('return editor.getData();'));
    $mark = $session->waitForElementVisible('css', '.ck-editor__editable .vale-mark--error');
    $this->assertNotNull($mark);

    // A rewrite that is dismissed changes nothing, and can be had again.
    $this->script(['This is good.']);
    $mark->mouseOver();
    $ask = $session->waitForElementVisible('css', '.vale-card .vale-suggest__ask');
    $this->assertNotNull($ask);
    $ask->click();
    $this->assertNotNull($session->waitForElementVisible('css', '.vale-card .vale-suggest__text'));
    $this->assertNotNull($ask->getAttribute('disabled'));
    $session->elementExists('css', '.vale-card .vale-suggest__dismiss')->click();
    $this->assertFalse($session->elementExists('css', '.vale-card .vale-suggest__result')->isVisible());
    $this->assertNull($ask->getAttribute('disabled'));
    $this->assertSame(self::HTML, $this->editor('return editor.getData();'));
    $session->elementTextContains('css', '.vale-card .vale-suggest__status', 'Rewrite dismissed.');

    // With no rewrite to give, the card says why.
    $this->script(['FAIL']);
    $ask->click();
    $this->assertTrue($session->waitForText('The AI model could not rewrite this sentence. Try again later.'));
    $session->elementNotExists('css', '.vale-card .vale-suggest__text');
    $this->assertNull($ask->getAttribute('disabled'));

    // An author who has had too many rewrites is told so.
    $this->config('vale_ai.settings')->set('suggest_limit', 1)->save();
    $ask->click();
    $this->assertTrue($session->waitForText('Too many rewrites. Try again shortly.'));
    $this->assertNull($ask->getAttribute('disabled'));
  }

  /**
   * Tests the keyboard's way to the card's action.
   */
  public function testCardKeyboard(): void {
    $this->logIn();
    $this->drupalGet('node/add/page');
    $session = $this->assertSession();
    $this->assertNotNull($session->waitForElement('css', '.form-item-field-rich-0-value .ck-editor__editable'));
    $this->editor(sprintf('editor.setData(%s);', json_encode(self::HTML)));
    $this->assertNotNull($session->waitForElementVisible('css', '.ck-editor__editable .vale-mark--error'));

    // Moving the caret into the finding opens its card.
    $this->editor("editor.editing.view.focus(); editor.model.change((writer) => writer.setSelection(writer.createPositionAt(editor.model.document.getRoot().getChild(0), 16)));");
    $this->assertNotNull($session->waitForElementVisible('css', '.vale-card .vale-suggest__ask'));
    $this->assertTrue($session->waitForText('Press Control or Command and full stop to move to the actions for this finding.'));

    // Ctrl+. moves the focus to the card's button, and Escape back to the
    // text.
    $key = "new KeyboardEvent('keydown', { key: %s, ctrlKey: %s, bubbles: true, cancelable: true })";
    $this->editor(sprintf("editor.editing.view.getDomRoot().dispatchEvent($key);", "'.'", 'true'));
    $this->assertStringContainsString('vale-suggest__ask', $this->focused());
    $this->getSession()->executeScript(sprintf("document.activeElement.dispatchEvent($key);", "'Escape'", 'false'));
    $this->assertStringContainsString('ck-editor__editable', $this->focused());
    $this->assertTrue($session->elementExists('css', '.vale-card')->isVisible());

    // The card is hidden when the Tab key takes the focus out of it to
    // another part of the page.
    $this->editor(sprintf("editor.editing.view.getDomRoot().dispatchEvent($key);", "'.'", 'true'));
    $this->assertStringContainsString('vale-suggest__ask', $this->focused());
    $this->getSession()->executeScript("document.querySelector('[name=\"title[0][value]\"]').focus();");
    $this->assertJsCondition("document.querySelector('.vale-card').hidden", 5000);
    // The caret is still in the finding, so the card opens again when the
    // focus comes back to the text.
    $this->editor('editor.editing.view.focus();');
    $this->assertNotNull($session->waitForElementVisible('css', '.vale-card .vale-suggest__ask'));

    // The focus stays in the card while the rewrite is fetched, and goes
    // to the button that uses it.
    $this->script(['This is good, <a href="https://example.com">here</a>.']);
    $this->editor(sprintf("editor.editing.view.getDomRoot().dispatchEvent($key);", "'.'", 'true'));
    $this->getSession()->executeScript('document.activeElement.click();');
    $this->assertNotNull($session->waitForElementVisible('css', '.vale-card .vale-suggest__text'));
    $this->assertStringContainsString('vale-suggest__use', $this->focused());
    $this->assertTrue($session->waitForText('Suggested rewrite: This is good, here.'));

    // Using it gives the focus back to the text.
    $this->getSession()->executeScript('document.activeElement.click();');
    $this->assertSame('<p>Fine. This is good, <a href="https://example.com">here</a>. Next.</p>', $this->editor('return editor.getData();'));
    $this->assertStringContainsString('ck-editor__editable', $this->focused());
    $this->assertTrue($session->waitForText('The rewrite is in the text.'));
  }

  /**
   * Tests the action in the list under a text area.
   */
  public function testList(): void {
    $this->logIn();
    $this->drupalGet('node/add/page');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $list = '.form-item-field-text-0-value + .vale-findings';

    $page->fillField('field_text[0][value]', "Fine. This is very good. Next.\nA last line.");
    $row = $session->waitForElementVisible('css', $list . ' tr.vale-findings__row--error');
    $this->assertNotNull($row);
    $ask = $session->elementExists('css', $list . ' .vale-findings__actions .vale-suggest__ask');

    $this->script(['This is good.']);
    $ask->click();
    $text = $session->waitForElementVisible('css', $list . ' .vale-suggest__text');
    $this->assertNotNull($text);
    $this->assertSame('This is good.', $text->getText());
    $this->assertStringEndsWith("The text:\nThis is very good.", $this->prompts()[0]);
    $this->assertSame("Fine. This is very good. Next.\nA last line.", $this->textValue());

    // Using it changes the sentence only, and the list checks the text
    // again.
    $session->elementExists('css', $list . ' .vale-suggest__use')->click();
    $this->assertSame("Fine. This is good. Next.\nA last line.", $this->textValue());
    $this->assertTrue($session->waitForText('Vale: no findings.'));
    $session->elementNotExists('css', $list . ' .vale-findings__row');

    // A rewrite of text the author has since changed is not used.
    $page->fillField('field_text[0][value]', 'This is very good.');
    $ask = $session->waitForElementVisible('css', $list . ' .vale-suggest__ask');
    $this->assertNotNull($ask);
    $this->script(['This is good.']);
    $this->getSession()->executeScript(<<<'JS'
      const field = document.querySelector('[name="field_text[0][value]"]');
      const ask = field.closest('.form-item').nextElementSibling.querySelector('.vale-suggest__ask');
      ask.click();
      // The row is made again when the text changes, so keep this one.
      window.valeTestBox = ask.closest('.vale-suggest');
      field.value = 'This is very fine.';
      JS);
    $this->assertTrue($this->getSession()->getPage()->waitFor(10, fn (): bool => (bool) $this->getSession()->evaluateScript('Boolean(window.valeTestBox.querySelector(".vale-suggest__use"))')));
    $this->getSession()->executeScript('window.valeTestBox.querySelector(".vale-suggest__use").click();');
    $this->assertSame('This is very fine.', $this->textValue());
    $this->assertSame('This text has changed, or cannot be edited. Try again.', $this->getSession()->evaluateScript('window.valeTestBox.querySelector(".vale-suggest__status").textContent'));

    // An editor that cannot be written to from the list gets no action.
    $this->assertNotNull($session->waitForElement('css', '.form-item-field-basic-0-value .ck-editor__editable'));
    $this->editor("editor.setData('<p>This is very good.</p>');", 'field_basic');
    $this->assertNotNull($session->waitForElementVisible('css', '.form-item-field-basic-0-value + .vale-findings tr.vale-findings__row--error'));
    $session->elementNotExists('css', '.form-item-field-basic-0-value + .vale-findings .vale-suggest');
  }

  /**
   * Tests that a rewrite adds no tags to the HTML source in a text area.
   */
  public function testListHtmlSource(): void {
    $this->logIn();
    $this->drupalGet('node/add/page');
    $session = $this->assertSession();
    $list = '.form-item-field-text-0-value + .vale-findings';
    $this->getSession()->getPage()->fillField('field_text[0][value]', "<div>\nThis is very good.\n</div>");
    $ask = $session->waitForElementVisible('css', $list . ' .vale-suggest__ask');
    $this->assertNotNull($ask);
    $this->script(['<p>This is good.</p></div>']);
    $ask->click();
    $text = $session->waitForElementVisible('css', $list . ' .vale-suggest__text');
    $this->assertNotNull($text);
    // The author sees what goes in the text.
    $this->assertSame('This is good.', $text->getText());
    $session->elementExists('css', $list . ' .vale-suggest__use')->click();
    $this->assertSame("<div>\nThis is good.\n</div>", $this->textValue());
  }

  /**
   * Tests that a rewrite survives a check that finds the same again.
   */
  public function testCardAcrossChecks(): void {
    $this->logIn();
    $this->drupalGet('node/add/page');
    $session = $this->assertSession();
    $this->assertNotNull($session->waitForElement('css', '.form-item-field-rich-0-value .ck-editor__editable'));
    $this->editor("editor.setData('<p>This is very good.</p><p>Last.</p>');");
    $mark = $session->waitForElementVisible('css', '.ck-editor__editable .vale-mark--error');
    $this->assertNotNull($mark);
    $this->script(['This is good.']);
    $mark->mouseOver();
    $ask = $session->waitForElementVisible('css', '.vale-card .vale-suggest__ask');
    $this->assertNotNull($ask);
    $ask->click();
    $this->assertNotNull($session->waitForElementVisible('css', '.vale-card .vale-suggest__text'));

    // The author adds another finding, which shows once the text is checked
    // again. The first one's card still shows its rewrite.
    $this->editor("editor.model.change((writer) => writer.insertText('Very. ', editor.model.document.getRoot().getChild(1), 0));");
    $this->assertJsCondition("document.querySelectorAll('.ck-editor__editable .vale-mark--error').length === 2");
    $use = $session->elementExists('css', '.vale-card .vale-suggest__use');
    $this->assertTrue($use->isVisible());

    // A read-only editor takes no rewrite, and its cards offer none.
    $this->editor("editor.enableReadOnlyMode('test');");
    $use->click();
    $this->assertSame('<p>This is very good.</p><p>Very. Last.</p>', $this->editor('return editor.getData();'));
    $session->elementTextContains('css', '.vale-card .vale-suggest__status', 'This text has changed, or cannot be edited. Try again.');
    $session->elementExists('css', '.form-item-field-text-0-value')->mouseOver();
    $this->assertTrue($session->waitForElementRemoved('css', '.vale-card:not([hidden])'));
    $session->elementExists('css', '.ck-editor__editable .vale-mark--error')->mouseOver();
    $this->assertNotNull($session->waitForElementVisible('css', '.vale-card[role="tooltip"]'));
    $session->elementNotExists('css', '.vale-card .vale-suggest');
  }

  /**
   * Tests that a card closes when its sentence changes outside its mark.
   */
  public function testCardClosesWithSentence(): void {
    $this->logIn();
    $this->drupalGet('node/add/page');
    $session = $this->assertSession();
    $this->assertNotNull($session->waitForElement('css', '.form-item-field-rich-0-value .ck-editor__editable'));
    $this->editor("editor.setData('<p>This is very good.</p>');");
    $mark = $session->waitForElementVisible('css', '.ck-editor__editable .vale-mark--error');
    $this->assertNotNull($mark);
    $this->script(['This is good.', 'This is good now.']);
    $mark->mouseOver();
    $ask = $session->waitForElementVisible('css', '.vale-card .vale-suggest__ask');
    $this->assertNotNull($ask);
    $ask->click();
    $this->assertNotNull($session->waitForElementVisible('css', '.vale-card .vale-suggest__text'));

    // The new word is not in the mark, so the mark stays.
    $this->editor("editor.model.change((writer) => writer.insertText(' now', editor.model.document.getRoot().getChild(0), 17));");
    $this->assertSame('<p>This is very good now.</p>', $this->editor('return editor.getData();'));
    $session->elementExists('css', '.ck-editor__editable .vale-mark--error');
    $this->assertTrue($session->waitForElementRemoved('css', '.vale-card:not([hidden])'));

    // The card opens again for the sentence as it is now.
    $session->elementExists('css', '.form-item-field-text-0-value')->mouseOver();
    $session->elementExists('css', '.ck-editor__editable .vale-mark--error')->mouseOver();
    $ask = $session->waitForElementVisible('css', '.vale-card .vale-suggest__ask');
    $this->assertNotNull($ask);
    $ask->click();
    $this->assertNotNull($session->waitForElementVisible('css', '.vale-card .vale-suggest__text'));
    $this->assertStringEndsWith("The text:\nThis is very good now.", $this->prompts()[1]);
    $session->elementExists('css', '.vale-card .vale-suggest__use')->click();
    $this->assertSame('<p>This is good now.</p>', $this->editor('return editor.getData();'));
  }

  /**
   * Tests that an answer for a closed card leaves the next card alone.
   */
  public function testCardLateAnswer(): void {
    $this->logIn();
    $this->drupalGet('node/add/page');
    $session = $this->assertSession();
    $this->assertNotNull($session->waitForElement('css', '.form-item-field-rich-0-value .ck-editor__editable'));
    // Each request for a rewrite waits until the test answers it.
    $this->getSession()->executeScript(<<<'JS_WRAP'
    window.valeHeld = [];
    const real = window.fetch;
    window.fetch = (url, options) => url === drupalSettings.vale.suggest
      ? new Promise((resolve) => { window.valeHeld.push((body) => resolve(new Response(JSON.stringify(body)))); })
      : real(url, options);
    JS_WRAP);
    $this->editor("editor.setData('<p>This is very good.</p>');");
    $mark = $session->waitForElementVisible('css', '.ck-editor__editable .vale-mark--error');
    $this->assertNotNull($mark);
    $mark->mouseOver();
    $ask = $session->waitForElementVisible('css', '.vale-card .vale-suggest__ask');
    $this->assertNotNull($ask);
    $ask->click();
    $this->assertJsCondition('window.valeHeld.length === 1');

    // The sentence changes, and the author asks again in the new card.
    $this->editor("editor.model.change((writer) => writer.insertText(' now', editor.model.document.getRoot().getChild(0), 17));");
    $this->assertTrue($session->waitForElementRemoved('css', '.vale-card:not([hidden])'));
    $away = $session->elementExists('css', '.form-item-field-text-0-value');
    $away->mouseOver();
    $session->elementExists('css', '.ck-editor__editable .vale-mark--error')->mouseOver();
    $ask = $session->waitForElementVisible('css', '.vale-card .vale-suggest__ask');
    $this->assertNotNull($ask);
    $ask->click();
    $this->assertJsCondition('window.valeHeld.length === 2');

    // The first answer comes. The card still waits for its own, so it stays
    // open when the pointer leaves it.
    $this->getSession()->executeScript("window.valeHeld[0]({ suggestion: null, message: 'Late.' });");
    $away->mouseOver();
    $this->getSession()->wait(600);
    $this->assertTrue($session->elementExists('css', '.vale-card')->isVisible());
    $this->getSession()->executeScript("window.valeHeld[1]({ suggestion: 'This is good now.', message: '' });");
    $use = $session->waitForElementVisible('css', '.vale-card .vale-suggest__use');
    $this->assertNotNull($use);
    $use->click();
    $this->assertSame('<p>This is good now.</p>', $this->editor('return editor.getData();'));
  }

  /**
   * Tests that each of two identical sentences keeps its own rewrite.
   */
  public function testListIdenticalSentences(): void {
    $this->logIn();
    $this->drupalGet('node/add/page');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $list = '.form-item-field-text-0-value + .vale-findings';
    $page->fillField('field_text[0][value]', "This is very good.\nThis is very good.");
    $this->assertNotNull($session->waitForElementVisible('css', $list . ' tr.vale-findings__row--error:nth-of-type(2) .vale-suggest__ask'));

    $this->script(['This is good.']);
    $page->findAll('css', $list . ' .vale-suggest__ask')[1]->click();
    $this->assertNotNull($session->waitForElementVisible('css', $list . ' tr:nth-of-type(2) .vale-suggest__text'));
    // Text before both sentences moves them, and the list is made again.
    $field = "document.querySelector('[name=\"field_text[0][value]\"]')";
    $this->getSession()->executeScript("$field.value = 'Really.\\n' + $field.value; $field.dispatchEvent(new Event('input', { bubbles: true }));");
    $this->assertJsCondition("document.querySelectorAll('$list tr.vale-findings__row').length === 3");
    $session->elementExists('css', $list . ' .vale-suggest__use:not([hidden])')->click();
    $this->assertSame("Really.\nThis is very good.\nThis is good.", $this->textValue());
  }

  /**
   * Tests that a rewrite stays when an identical sentence before it changes.
   */
  public function testListIdenticalSentenceGone(): void {
    $this->logIn();
    $this->drupalGet('node/add/page');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $list = '.form-item-field-text-0-value + .vale-findings';
    $page->fillField('field_text[0][value]', "This is very good.\nThis is very good.");
    $this->assertNotNull($session->waitForElementVisible('css', $list . ' tr.vale-findings__row--error:nth-of-type(2) .vale-suggest__ask'));

    $this->script(['This is good.']);
    $page->findAll('css', $list . ' .vale-suggest__ask')[1]->click();
    $this->assertNotNull($session->waitForElementVisible('css', $list . ' tr:nth-of-type(2) .vale-suggest__text'));
    $field = "document.querySelector('[name=\"field_text[0][value]\"]')";
    $this->getSession()->executeScript("$field.value = 'This is good.\\nThis is very good.'; $field.dispatchEvent(new Event('input', { bubbles: true }));");
    $this->assertJsCondition("document.querySelectorAll('$list tr.vale-findings__row').length === 1");
    $use = $session->elementExists('css', $list . ' .vale-suggest__use');
    $this->assertTrue($use->isVisible());
    $use->click();
    $this->assertSame("This is good.\nThis is good.", $this->textValue());
  }

  /**
   * Tests that a field that cannot be changed gets findings and no action.
   */
  public function testListReadOnly(): void {
    $this->logIn();
    $this->drupalGet('node/add/page');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $list = '.form-item-field-text-0-value + .vale-findings';
    $page->fillField('field_text[0][value]', 'This is very good.');
    $ask = $session->waitForElementVisible('css', $list . ' .vale-suggest__ask');
    $this->assertNotNull($ask);
    $this->script(['This is good.']);
    $ask->click();
    $use = $session->waitForElementVisible('css', $list . ' .vale-suggest__use');
    $this->assertNotNull($use);

    // The field can become read-only after the rewrite was asked for.
    $field = "document.querySelector('[name=\"field_text[0][value]\"]')";
    $this->getSession()->executeScript("$field.readOnly = true;");
    $use->click();
    $this->assertSame('This is very good.', $this->textValue());

    foreach (['readOnly', 'disabled'] as $state) {
      $this->getSession()->executeScript("$field.readOnly = false; $field.disabled = false; $field.value = 'This is very good. $state'; $field.dispatchEvent(new Event('input', { bubbles: true }));");
      $this->assertNotNull($session->waitForElementVisible('css', $list . ' .vale-suggest__ask'));
      $this->getSession()->executeScript("$field.$state = true; $field.value = 'It is very $state.'; $field.dispatchEvent(new Event('input', { bubbles: true }));");
      $this->assertTrue($session->waitForElementRemoved('css', $list . ' .vale-suggest'), $state);
      $this->assertNotNull($session->waitForElementVisible('css', $list . ' tr.vale-findings__row--error'), $state);
      $session->elementNotExists('css', $list . ' .vale-suggest');
    }
  }

  /**
   * Tests that an author without the permission sees no action.
   */
  public function testWithoutPermission(): void {
    $this->logIn(FALSE);
    $this->drupalGet('node/add/page');
    $session = $this->assertSession();
    $this->assertArrayNotHasKey('suggest', $this->getDrupalSettings()['vale']);

    // The list is as it is without the submodule.
    $this->getSession()->getPage()->fillField('field_text[0][value]', 'This is very good.');
    $this->assertNotNull($session->waitForElementVisible('css', '.form-item-field-text-0-value + .vale-findings tr.vale-findings__row--error'));
    $session->elementNotExists('css', '.vale-findings__actions');

    // So is the card, which stays a tooltip.
    $this->assertNotNull($session->waitForElement('css', '.form-item-field-rich-0-value .ck-editor__editable'));
    $this->editor(sprintf('editor.setData(%s);', json_encode(self::HTML)));
    $mark = $session->waitForElementVisible('css', '.ck-editor__editable .vale-mark--error');
    $this->assertNotNull($mark);
    $mark->mouseOver();
    $this->assertNotNull($session->waitForElementVisible('css', '.vale-card[role="tooltip"]'));
    $session->elementNotExists('css', '.vale-card__actions');
    $session->elementNotExists('css', '.vale-card[aria-label]');
    $session->elementNotExists('css', '.vale-suggest');
  }

}
