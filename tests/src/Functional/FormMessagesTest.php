<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Functional;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\vale\Traits\ValeContentTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what an author sees on the entity form.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class FormMessagesTest extends BrowserTestBase {

  use ValeContentTrait;
  use ValeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['entity_reference_revisions', 'node', 'paragraphs', 'text', 'vale', 'vale_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createValeContentModel();
    $this->showValeFieldsOnForm();
    $this->drupalLogin($this->asAccount($this->drupalCreateUser(['create page content', 'edit own page content', 'access content'])));
    $this->setUpVale();
  }

  /**
   * Tests that an error is shown on its field and stops the save.
   */
  public function testError(): void {
    $this->drupalGet('node/add/page');
    $this->submitForm([
      'title[0][value]' => 'A page',
      'field_text[0][value]' => "This is very good.\nVery much so.",
      'field_code[0][value]' => 'Very, very code.',
    ], 'Save');
    $this->assertSession()->pageTextContains('Text: Demo.Very: Avoid \'very\'. (line 1: "very")');
    // Both findings show, not only the first.
    $this->assertSession()->pageTextContains('Text: Demo.Very: Avoid \'Very\'. (line 2: "Very")');
    $this->assertSession()->elementExists('css', 'textarea[name="field_text[0][value]"].error');
    $this->assertSession()->elementNotExists('css', 'textarea[name="field_code[0][value]"].error');
    $this->assertSession()->pageTextNotContains('A page has been created.');
  }

  /**
   * Tests that the same error in two fields shows once for each field.
   */
  public function testSameErrorInTwoFields(): void {
    $this->createValeTextField('node', 'page', 'field_note', TRUE);
    EntityFormDisplay::load('node.page.default')->setComponent('field_note', ['type' => 'text_textarea'])->save();
    $this->drupalGet('node/add/page');
    $this->submitForm([
      'title[0][value]' => 'A page',
      'field_text[0][value]' => 'This is very good.',
      'field_note[0][value]' => 'This is very good.',
    ], 'Save');
    // Drupal drops a message that repeats another, so each names its field.
    $this->assertSession()->pageTextContains('Text: Demo.Very: Avoid \'very\'. (line 1: "very")');
    $this->assertSession()->pageTextContains('Note: Demo.Very: Avoid \'very\'. (line 1: "very")');
  }

  /**
   * Tests that warnings are shown and the content saves.
   */
  public function testWarnings(): void {
    $this->drupalGet('node/add/page');
    $this->submitForm([
      'title[0][value]' => 'A page',
      'field_text[0][value]' => 'We delve.',
    ], 'Save');
    $this->assertSession()->pageTextContains('Page A page has been created.');
    $this->assertSession()->pageTextContains('Content "A page", Text: Demo.Delve: \'delve\' is an AI tell. (line 1: "delve")');
  }

  /**
   * Tests that the messages leave out a field the user may not view.
   */
  public function testHiddenField(): void {
    \Drupal::state()->set('vale_test_hidden_field', 'node.field_text');
    $this->drupalGet('node/add/page');
    $this->submitForm([
      'title[0][value]' => 'A page',
      'field_text[0][value]' => 'We delve.',
    ], 'Save');
    $this->assertSession()->pageTextContains('Page A page has been created.');
    $this->assertSession()->pageTextNotContains('Demo.Delve');
  }

  /**
   * Tests that an author is told when the content was not checked.
   */
  public function testUnavailable(): void {
    $this->setValeSetting('vale_binary', FALSE);
    $this->drupalGet('node/add/page');
    $this->submitForm([
      'title[0][value]' => 'A page',
      'field_text[0][value]' => 'This is very good.',
    ], 'Save');
    $this->assertSession()->pageTextContains('Page A page has been created.');
    $this->assertSession()->pageTextContains('Prose not checked:');
  }

  /**
   * Tests adding a paragraph, which rebuilds the form from the form cache.
   *
   * The form cache serializes the form, so every callback the module adds
   * must be serializable.
   */
  public function testAddParagraph(): void {
    $this->drupalGet('node/add/page');
    $this->submitForm([], 'field_content_docs_text_add_more');
    $this->assertSession()->statusCodeEquals(200);
    $this->submitForm([
      'title[0][value]' => 'A page',
      'field_content[0][subform][field_text][0][value]' => 'This is very good.',
    ], 'Save');
    $this->assertSession()->pageTextContains('Demo.Very');
    $this->assertSession()->pageTextNotContains('Page A page has been created.');

    $this->submitForm(['field_content[0][subform][field_text][0][value]' => 'We delve.'], 'Save');
    $this->assertSession()->pageTextContains('Page A page has been created.');
    $this->assertSession()->pageTextContains('Demo.Delve');
  }

}
