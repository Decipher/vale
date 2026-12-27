/**
 * @file
 * Tests the browser build's shared steps in plain Node.
 */

/* eslint-env node */
/* global globalThis */
// cspell:ignore minalertlevel

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

require('../../js/vale-common');

const { ValeCommon } = globalThis;

test('config() sets the lowest level at the top', () => {
  assert.equal(
    ValeCommon.config('MinAlertLevel = error\nStylesPath = styles\n'),
    'MinAlertLevel = suggestion\nStylesPath = styles\n',
  );
});

test('config() keeps a MinAlertLevel inside a section', () => {
  assert.equal(
    ValeCommon.config('StylesPath = styles\n[*.md]\nMinAlertLevel = error\n'),
    [
      'MinAlertLevel = suggestion',
      'StylesPath = styles',
      '[input./*.md]',
      'MinAlertLevel = error',
      '',
    ].join('\n'),
  );
});

test('config() keeps Windows line breaks', () => {
  assert.equal(
    ValeCommon.config('minalertlevel = warning\r\nStylesPath = styles\r\n'),
    'MinAlertLevel = suggestion\nStylesPath = styles\r\n',
  );
});

test('config() keeps a last line with no line break', () => {
  assert.equal(
    ValeCommon.config('StylesPath = styles'),
    'MinAlertLevel = suggestion\nStylesPath = styles',
  );
});

test('config() makes a section match the name the browser build uses', () => {
  assert.equal(
    ValeCommon.config(
      [
        'StylesPath = styles',
        '[*]',
        'BasedOnStyles = Demo',
        '[node.page.*]',
        'Demo.Very = NO',
        '  [*.{md,txt}]  ',
        '[docs_callout.md]\r',
        '[!*.txt]',
        '[!*]',
        '[formats]',
        'mdx = md',
        'Demo.Key = [node.page.*]',
        '',
      ].join('\n'),
    ),
    [
      'MinAlertLevel = suggestion',
      'StylesPath = styles',
      '[*]',
      'BasedOnStyles = Demo',
      '[input./node.page.*]',
      'Demo.Very = NO',
      '  [input./*.{md,txt}]  ',
      '[input./docs_callout.md]\r',
      '[!input./*.txt]',
      '[!*]',
      '[formats]',
      'mdx = md',
      'Demo.Key = [node.page.*]',
      '',
    ].join('\n'),
  );
});

test('config() reads an empty configuration', () => {
  assert.equal(ValeCommon.config(''), 'MinAlertLevel = suggestion\n');
});

// Safari before 16.4 cannot parse a regular expression with a lookbehind,
// and one in any of these files stops the whole file loading there.
test('the browser files use no lookbehind', () => {
  const directory = path.join(__dirname, '../../js');
  fs.readdirSync(directory)
    .filter((file) => file.endsWith('.js'))
    .forEach((file) => {
      const source = fs.readFileSync(path.join(directory, file), 'utf8');
      assert.doesNotMatch(source, /\(\?<[=!]/, file);
    });
});

test('isHtml() tells the extensions Vale reads as HTML', () => {
  assert.equal(ValeCommon.isHtml('html'), true);
  assert.equal(ValeCommon.isHtml('htm'), true);
  assert.equal(ValeCommon.isHtml('md'), false);
  assert.equal(ValeCommon.isHtml('txt'), false);
});
