<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\vale\ValeEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests reading .vale.ini section names as Vale reads them.
 *
 * Several values go to one Vale run only when every section matches each
 * file as it matches the value's bare name.
 *
 * @group vale
 * @coversDefaultClass \Drupal\vale\ValeEnvironment
 */
#[Group('vale')]
class SectionGlobTest extends UnitTestCase {

  /**
   * Gives each glob, a subject, and whether the glob matches it.
   *
   * @return array<string, array{string, string, bool|null}>
   *   The cases. NULL means the glob is not read at all.
   */
  public static function providerGlob(): array {
    return [
      'star matches slashes' => ['*', '/tmp/0/a.md', TRUE],
      'star with extension' => ['*.md', '/tmp/0/a.md', TRUE],
      'other extension' => ['*.md', 'a.txt', FALSE],
      'bare name' => ['node.page.*', 'node.page.body.html', TRUE],
      'bare name in a directory' => ['node.page.*', '/tmp/0/node.page.body.html', FALSE],
      'one character' => ['a?c', 'abc', TRUE],
      'no character' => ['a?c', 'ac', FALSE],
      'in a set' => ['[a-c]x', 'bx', TRUE],
      'out of a set' => ['[a-c]x', 'dx', FALSE],
      'in a negated set' => ['[!a-c]x', 'bx', FALSE],
      'out of a negated set' => ['[!a-c]x', 'dx', TRUE],
      'one of two' => ['*.{md,txt}', 'a.txt', TRUE],
      'neither of two' => ['*.{md,txt}', 'a.html', FALSE],
      'escaped star' => ['\*.md', '*.md', TRUE],
      'escaped star is not a wildcard' => ['\*.md', 'a.md', FALSE],
      'comma and brace outside braces' => ['a,b}', 'a,b}', TRUE],
      'dot is literal' => ['page.md', 'page-md', FALSE],
      'backslash at the end' => ['a\\', 'a', NULL],
      'unclosed set' => ['[a', 'a', NULL],
      'set with other characters' => ['[^a]', 'b', NULL],
      'unclosed braces' => ['{a,b', 'a', NULL],
    ];
  }

  /**
   * Tests that a glob matches as Vale's does.
   *
   * @covers ::globPattern
   * @dataProvider providerGlob
   */
  #[DataProvider('providerGlob')]
  public function testGlob(string $glob, string $subject, ?bool $expected): void {
    $pattern = ValeEnvironment::globPattern($glob);
    if ($expected === NULL) {
      $this->assertNull($pattern);
      return;
    }
    $this->assertIsString($pattern);
    $this->assertSame($expected, preg_match($pattern, $subject) === 1);
  }

  /**
   * Gives sections, and whether they read a file as its bare name.
   *
   * @return array<string, array{string[], bool}>
   *   The cases.
   */
  public static function providerSections(): array {
    return [
      'no sections' => [[], TRUE],
      'globs that start with a star' => [['*', '*.md', '*.field_text.*'], TRUE],
      'a bare name' => [['a.md'], FALSE],
      'a section that matches neither' => [['b.md'], TRUE],
      'a negated glob' => [['!*.md'], TRUE],
      'a negated bare name' => [['!a.md'], FALSE],
      'a glob this does not read' => [['*', '[^a].md'], FALSE],
    ];
  }

  /**
   * Tests whether sections match a file and its bare name alike.
   *
   * @param string[] $sections
   *   The section names.
   * @param bool $expected
   *   Whether they match alike.
   *
   * @covers ::sectionsMatchAlike
   * @dataProvider providerSections
   */
  #[DataProvider('providerSections')]
  public function testSections(array $sections, bool $expected): void {
    $this->assertSame($expected, ValeEnvironment::sectionsMatchAlike($sections, '/tmp/vale/0/a.md', 'a.md'));
  }

}
