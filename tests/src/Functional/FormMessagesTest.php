<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\vale\Traits\ValeContentTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what an author sees on the entity form, over HTTP.
 *
 * FieldValidationTest and AlertDisplayTest cover the messages themselves.
 * This covers what needs a real form submission.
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
