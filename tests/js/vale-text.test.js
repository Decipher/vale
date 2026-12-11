/**
 * @file
 * Tests how the findings under a field are counted, sorted and opened.
 */

/* eslint-env node */
/* global globalThis */

const assert = require('node:assert/strict');
const { test } = require('node:test');

require('../../js/vale-text');

const { ValeText } = globalThis;

/**
 * Gives findings of the levels given, each named by its place.
 *
 * @param {Array<string>} levels
 *   The levels.
 *
 * @return {Array<object>}
 *   The findings.
 */
function findings(levels) {
  return levels.map((level, index) => ({
    alert: { level, rule: `R${index}` },
  }));
}

test('levelCounts() counts each level', () => {
  assert.deepEqual(ValeText.levelCounts([]), {
    error: 0,
    warning: 0,
    suggestion: 0,
  });
  assert.deepEqual(
    ValeText.levelCounts(
      findings(['warning', 'error', 'suggestion', 'warning', 'error']),
    ),
    { error: 2, warning: 2, suggestion: 1 },
  );
  // A level Vale does not have counts as a suggestion.
  assert.deepEqual(ValeText.levelCounts(findings(['note'])), {
    error: 0,
    warning: 0,
    suggestion: 1,
  });
});

test('byLevel() puts errors first and keeps the order in a level', () => {
  const list = findings([
    'suggestion',
    'warning',
    'error',
    'note',
    'warning',
    'error',
  ]);
  assert.deepEqual(
    ValeText.byLevel(list).map((finding) => finding.alert.rule),
    ['R2', 'R5', 'R1', 'R4', 'R0', 'R3'],
  );
  // The list given is left as it was.
  assert.equal(list[0].alert.rule, 'R0');
});

test('opens() opens for an error, until the author chooses', () => {
  const clean = ValeText.levelCounts(findings(['warning', 'suggestion']));
  const broken = ValeText.levelCounts(findings(['warning', 'error']));
  // By itself, the list is open only for an error.
  assert.equal(ValeText.opens(clean, false, false), false);
  assert.equal(ValeText.opens(broken, false, false), true);
  assert.equal(ValeText.opens(clean, false, true), false);
  // The author's choice stays, whatever a later check finds.
  assert.equal(ValeText.opens(broken, true, false), false);
  assert.equal(ValeText.opens(clean, true, true), true);
});

test('isWebLink() takes only an http or https address', () => {
  assert.equal(ValeText.isWebLink('https://example.com/rule'), true);
  assert.equal(ValeText.isWebLink('HTTP://example.com/rule'), true);
  // eslint-disable-next-line no-script-url
  assert.equal(ValeText.isWebLink('javascript:alert(1)'), false);
  assert.equal(ValeText.isWebLink('data:text/html,x'), false);
  assert.equal(ValeText.isWebLink('/relative'), false);
  assert.equal(ValeText.isWebLink(undefined), false);
});

test('formatOf() finds the format by the name of the value', () => {
  const format = { tagName: 'SELECT', value: 'basic_html' };
  const wrapped = { tagName: 'INPUT', value: 'plain_text' };
  const element = (name, elements, wrapper) => ({
    name,
    form: elements ? { elements } : null,
    closest: () => wrapper || null,
  });
  // Core names the format as the value, with "format" for "value". A theme
  // may leave out the wrapper around the two.
  assert.equal(
    ValeText.formatOf(element('body[0][value]', { 'body[0][format]': format })),
    'basic_html',
  );
  // A summary is saved in the format of its value.
  assert.equal(
    ValeText.formatOf(
      element('body[0][summary]', { 'body[0][format]': format }),
    ),
    'basic_html',
  );
  // With no such name, the wrapper is searched.
  assert.equal(
    ValeText.formatOf(element('other', {}, { querySelector: () => wrapped })),
    'plain_text',
  );
  assert.equal(
    ValeText.formatElement(
      element('body[0][value]', {}, { querySelector: () => wrapped }),
    ),
    wrapped,
  );
  // A plain field has no format.
  assert.equal(ValeText.formatOf(element('title[0][value]', {})), null);
  assert.equal(ValeText.formatOf(element('title[0][value]', null)), null);

  // With one format to choose from there is no selector, and the form says
  // which format the value is saved in. A selector still wins.
  const stored = (name, elements, data) => ({
    ...element(name, elements),
    dataset: { valeFindings: data },
  });
  assert.equal(
    ValeText.formatOf(stored('body[0][value]', {}, '{"format":"markdown"}')),
    'markdown',
  );
  assert.equal(
    ValeText.formatOf(
      stored(
        'body[0][value]',
        { 'body[0][format]': format },
        '{"format":"markdown"}',
      ),
    ),
    'basic_html',
  );
  assert.equal(ValeText.formatOf(stored('body[0][value]', {}, '{}')), null);
  assert.equal(ValeText.formatOf(stored('body[0][value]', {}, 'no')), null);
});

test('htmlText() drops the tags in a match', () => {
  // A match can start in the text and end inside an element.
  assert.equal(ValeText.htmlText('very <strong>good').text, 'very good');
  assert.equal(
    ValeText.htmlText('<p>it is <em>very</em></p>').text,
    'it is very',
  );
  // Markdown text with no tags is left as it is.
  assert.equal(ValeText.htmlText('very good').text, 'very good');
});

test('htmlText() keeps the offset in the HTML of each character', () => {
  const { text, at } = ValeText.htmlText('a <b>b</b>');
  assert.equal(text, 'a b');
  assert.deepEqual(at, [0, 1, 5]);
});
