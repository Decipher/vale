<?php

declare(strict_types=1);

namespace Drupal\vale;

/**
 * Lints text with Vale.
 */
interface ValeRunnerInterface {

  /**
   * Lints one piece of text.
   *
   * @param string $text
   *   The text.
   * @param string $extension
   *   The file extension that tells Vale how to read the text, such as "md"
   *   or "html".
   * @param string $name
   *   The name the text is linted under, without the extension. Sections in
   *   .vale.ini match on "<name>.<extension>", so fields are linted as
   *   "<entity_type>.<bundle>.<field>".
   * @param bool $store
   *   Whether to cache the result. Text that is still being written, such as
   *   a check from the editor, is not worth keeping.
   * @param string|null $langcode
   *   The langcode of the text, or NULL for English. With Vale 3.27.0 or
   *   later, text in a language other than English is read in that language.
   *
   * @return \Drupal\vale\LintResult
   *   Every alert Vale reported, at every level.
   */
  public function lint(string $text, string $extension = 'html', string $name = 'text', bool $store = TRUE, ?string $langcode = NULL): LintResult;

  /**
   * Lints several pieces of text, in as few Vale runs as it can.
   *
   * Each text gets the result that lint() would give it, and is cached the
   * same way. A run that fails is tried again one text at a time, so a text
   * fails just as it would by itself.
   *
   * @param array<array-key, array{text: string, extension?: string, name?: string, langcode?: string|null}> $values
   *   The texts, each with the arguments lint() takes for it.
   * @param bool $store
   *   Whether to cache the results.
   *
   * @return array<array-key, \Drupal\vale\LintResult>
   *   The results, keyed and ordered as the texts are.
   */
  public function lintMany(array $values, bool $store = TRUE): array;

  /**
   * Gives the file extension for a text format.
   *
   * @param string|null $format
   *   A text format id, or NULL for a field with no format.
   *
   * @return string
   *   The extension the site maps the format to, or the default extension.
   */
  public function extensionForFormat(?string $format): string;

}
