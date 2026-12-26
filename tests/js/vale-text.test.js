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

test('sentenceOf() gives the sentence around a span', () => {
  const sentence = (text, start, end) => {
    const [from, to] = ValeText.sentenceOf(text, start, end);
    return text.slice(from, to);
  };
  const text = 'It is fine. It is very good! Is it? Yes.';
  const at = text.indexOf('very');
  assert.equal(sentence(text, at, at + 4), 'It is very good!');
  assert.deepEqual(ValeText.sentenceOf(text, at, at + 4), [12, 28]);
  // The first and the last sentence end at the ends of the text.
  assert.equal(sentence(text, 0, 2), 'It is fine.');
  assert.equal(sentence(text, text.length - 4, text.length), 'Yes.');
  // A full stop with no white space after it ends no sentence.
  assert.equal(
    sentence('See example.com now. Go.', 4, 11),
    'See example.com now.',
  );
  assert.equal(
    sentence('Version 1.2 is very good', 15, 19),
    'Version 1.2 is very good',
  );
});

test('sentenceOf() never leaves the line of the span', () => {
  const text = 'One line\nIt is very good\nLast line. More.';
  const at = text.indexOf('very');
  assert.deepEqual(ValeText.sentenceOf(text, at, at + 4), [9, 24]);
  // The white space around a sentence is left out.
  const padded = 'Fine.   It is very good.  \nNext.';
  const [from, to] = ValeText.sentenceOf(padded, 14, 18);
  assert.equal(padded.slice(from, to), 'It is very good.');
  // A span past the end of the text is read as the end of the text.
  assert.deepEqual(ValeText.sentenceOf('Short.', 20, 30), [0, 6]);
  assert.deepEqual(ValeText.sentenceOf('', 0, 0), [0, 0]);
});

test('rewritableSentenceOf() gives no sentence with a tag in HTML', () => {
  const at = (text) => [text.indexOf('very'), text.indexOf('very') + 4];
  // The sentence would start in an attribute, or end after a closing tag.
  [
    '<p title="Info. More">This is very good.</p>',
    '<p>Fine. This is very good.</p>',
  ].forEach((text) => {
    assert.equal(ValeText.rewritableSentenceOf(text, ...at(text), true), null);
    // Plain text is never markup.
    assert.deepEqual(
      ValeText.rewritableSentenceOf(text, ...at(text), false),
      ValeText.sentenceOf(text, ...at(text)),
    );
  });
  // A sentence in the middle of an attribute has no "<" or ">" of its own.
  const inside = '<p title="Info. A very good one. More.">Text.</p>';
  assert.equal(
    ValeText.rewritableSentenceOf(inside, ...at(inside), true),
    null,
  );
  // Nor does a ">" in a quoted attribute end the tag.
  ['"', "'"].forEach((quote) => {
    const quoted = `<p title=${quote}Info > 0. A very good one. More.${quote}>Text.</p>`;
    assert.equal(
      ValeText.rewritableSentenceOf(quoted, ...at(quoted), true),
      null,
    );
  });
  // A "<" in a quoted attribute, or before a space, opens no tag.
  [
    '<p title="0 < 1">\nThis is very good.</p>',
    '0 < 1.\nThis is very good.\n',
  ].forEach((open) => {
    const text = open.replace('.</p>', '.\n</p>');
    const [from, to] = ValeText.rewritableSentenceOf(text, ...at(text), true);
    assert.equal(text.slice(from, to), 'This is very good.');
  });
  // A sentence with no tag in HTML is given.
  const text = '<p>Fine.\nThis is very good. Next.</p>';
  const [from, to] = ValeText.rewritableSentenceOf(text, ...at(text), true);
  assert.equal(text.slice(from, to), 'This is very good.');
});

test('withoutTags() takes the tags and comments out of HTML source', () => {
  [
    ['This is good.', 'This is good.'],
    ['<p>This is <em>good</em>.</p>', 'This is good.'],
    ['This is good.</div><!-- a > b -->', 'This is good.'],
    ['This <a title="0 > 1">is</a> good.', 'This is good.'],
    // What is left when a tag is taken out can be a tag.
    ['This is <<b>p>good.', 'This is good.'],
    // A tag that is not closed would take in the text after it.
    ['This is good.<p title="', 'This is good.'],
    // The rest stays as it is written.
    ['Is 0 < 1 &amp; 2 > 1?', 'Is 0 < 1 &amp; 2 > 1?'],
  ].forEach(([html, expected]) => {
    assert.equal(ValeText.withoutTags(html), expected);
  });
});

test('sentenceOf() follows the rule of SentenceContext on the server', () => {
  // The cases of tests/src/Unit/SentenceContextTest.php that are one line
  // with no markup, each with the word that is marked.
  [
    ['One. Two very good. Three.', 'very', 'Two very good.'],
    ['Very good. Next.', 'Very', 'Very good.'],
    ['Fine. It is very good', 'very', 'It is very good'],
    ['Caf\u00e9. Na\u00efve and very.', 'very', 'Na\u00efve and very.'],
    [
      'See vale.sh for very good docs.',
      'very',
      'See vale.sh for very good docs.',
    ],
  ].forEach(([text, word, expected]) => {
    const at = text.indexOf(word);
    const [from, to] = ValeText.sentenceOf(text, at, at + word.length);
    assert.equal(text.slice(from, to), expected);
  });
});
