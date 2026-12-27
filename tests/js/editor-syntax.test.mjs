import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import test from 'node:test';
import { Window } from 'happy-dom';

// Runs what the editors teach and insert through the bundled engine.
const read = (path) => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
const engineWindow = new Window();
runInNewContext(read('assets/js/vendor/carve.js'), { window: engineWindow, document: engineWindow.document, console, URL, TextEncoder, TextDecoder });
const html = (source) => engineWindow.wpCarveEngine.carveToHtml(source, { extensions: [] });

function nodes(tree, type) {
  if (Array.isArray(tree)) return tree.flatMap(node => nodes(node, type));
  if (!tree || typeof tree !== 'object') return [];
  return [...(tree.type === type ? [tree] : []), ...nodes(tree.children || [], type)];
}

const element = {
  createElement: (type, props, ...children) => ({ type, props: props || {}, children }),
  useState: initial => [initial, () => {}],
  useRef: initial => ({ current: initial }),
  useEffect() {},
};

function blockEditor() {
  let edit;
  const wp = {
    blocks: { registerBlockType: (name, config) => { if (name === 'carve/markup') edit = config.edit; } },
    element,
    blockEditor: { InspectorControls: 'InspectorControls', BlockControls: 'BlockControls', useBlockProps: props => props },
    components: Object.fromEntries([
      'TextareaControl', 'Notice', 'Button', 'ButtonGroup', 'PanelBody', 'SelectControl',
      'RangeControl', 'TextControl', 'Modal', 'ToolbarGroup', 'ToolbarButton', 'ToolbarDropdownMenu',
    ].map(name => [name, name])),
    i18n: { __: text => text },
    data: { select: () => null, useSelect: callback => callback(() => null) },
  };
  runInNewContext(read('assets/blocks/carve/index.js'), { window: { wp, wpCarve: {} }, document: {}, setTimeout, clearTimeout });

  return edit({ attributes: { carve: '' }, setAttributes() {}, clientId: 'block-1' });
}

const SHEET = {
  '*strong*': /<strong>strong<\/strong>/,
  '/emphasis/': /<em>emphasis<\/em>/,
  '{_underline_}': /<u>underline<\/u>/,
  '`code`': /<code>code<\/code>/,
  '{~strike~}': /<s>strike<\/s>/,
  '{^sup^}': /<sup>sup<\/sup>/,
  '{,sub,}': /<sub>sub<\/sub>/,
  '# Heading': /<h1[^>]*>Heading<\/h1>/,
  '> quote': /<blockquote>/,
  '***': /<hr>/,
  '- bullet': /<ul>/,
  '1. ordered': /<ol>/,
  '- [ ] task': /type="checkbox"/,
  '[text](url)': /<a href="url">text<\/a>/,
  '![alt](url)': /<img src="url" alt="alt">/,
  '::: note\ntext\n:::': /class="admonition note"[^]*<p>text<\/p>/,
  ':youtube[ID]': /class="ext-youtube">ID</,
  ':media[url]': /class="ext-media">url</,
  '^[footnote]': /role="doc-noteref"[^]*footnote/,
  '$`math`': /class="math inline"/,
  ':cite[key]': /class="ext-cite">key</,
  ':: term\n:  definition': /<dt>term<\/dt>\s*<dd>definition<\/dd>/,
};

test('every entry of the syntax sheet renders as the construct it names', () => {
  const panel = nodes(blockEditor(), 'PanelBody').find(node => node.props.title === 'Carve syntax');
  const snippets = nodes(panel, 'code').flatMap(node => {
    const text = node.children[0];

    return text.includes('\n') ? [text] : text.split(/ {2,}/);
  });
  assert.deepEqual(snippets.toSorted(), Object.keys(SHEET).toSorted());
  for (const snippet of snippets) {
    assert.match(html(snippet), SHEET[snippet], snippet);
  }
});

test('every comment toolbar mark renders', () => {
  const tags = { Strong: 'strong', Italic: 'em', Strike: 's', Code: 'code' };
  const window = new Window();
  const { document } = window;
  document.body.innerHTML = '<textarea id="comment"></textarea>';
  window.wpCarveComment = {};
  runInNewContext(read('assets/js/inline-toggle.js'), { window });
  runInNewContext(read('assets/js/comment-toolbar.js'), { window, document, Event: window.Event, fetch: () => {} });
  document.dispatchEvent(new window.Event('DOMContentLoaded'));
  const textarea = document.getElementById('comment');
  for (const [title, tag] of Object.entries(tags)) {
    textarea.value = 'text';
    textarea.setSelectionRange(0, 4);
    document.querySelector('.wpcarve-comment-toolbar [title="' + title + '"]').click();
    assert.equal(html(textarea.value).trim(), '<p><' + tag + '>text</' + tag + '></p>', title);
  }
});

const toggleWindow = { wpCarveEngine: engineWindow.wpCarveEngine };
runInNewContext(read('assets/js/inline-toggle.js'), { window: toggleWindow });
const { toggle, strip } = toggleWindow.wpCarveInlineToggle;
const plainWindow = {};
runInNewContext(read('assets/js/inline-toggle.js'), { window: plainWindow });
const MARKS = [['*', '*', 'strong'], ['/', '/', 'em'], ['{_', '_}', 'u'], ['{~', '~}', 's'], ['{=', '=}', 'mark']];

for (const [name, { toggle }] of [['engine', toggleWindow.wpCarveInlineToggle], ['no engine', plainWindow.wpCarveInlineToggle]]) for (const [open, close, tag] of MARKS) {
  test(`${name}: a selection marked with ${open} renders in any context and a second click restores it`, () => {
    for (const left of ['', ' ', 'a', 'ä', '1', '.', '(', ']', '{', '}', '"', '_', '*', '/', '𝐀']) {
      for (const right of ['', ' ', 'a', 'ä', '1', '.', ')', '[', '{', '}', '"', '_', '*', '/', '𝐀']) {
        for (const text of ['b', ...(name === 'engine' ? ['{_b_} and {_c_}'] : []), 'b c', ' b', 'b ', 'http://x', 'b `c`', 'b \\{_ c', 'b `{_` c']) {
          const source = 'x ' + left + text + right + ' y';
          const start = 2 + left.length;
          const marked = toggle(source, start, start + text.length, open, close, '');
          if (marked.value.length < source.length) continue; // The context already was the mark.
          assert.notEqual(marked.value, source);
          assert.match(html(marked.value), new RegExp('<' + tag + '>'), marked.value);
          const restored = toggle(marked.value, marked.start, marked.end, open, close, '');
          assert.deepEqual({ ...restored }, { value: source, start, end: start + text.length }, marked.value);
        }
      }
    }
  });
}

test('a media embed right after a word needs the space the editors insert', () => {
  assert.doesNotMatch(html('see:media[url]'), /ext-media/);
  assert.match(html('see :media[url]'), /class="ext-media">url</);
});

// `<` and `>` hold the selection.
const CLICKS = [
  ['two marks and the text between', '*', '<*one* and *two*>', '*one* and *two*'],
  ['a cut through a mark', '*', '*a<bc* def>', '*abc* def'],
  ['a cut through a link target', '*', 'a [b](/c<d) e>', 'a [b](/cd) e'],
  ['a cut through a link label', '*', 'a <b [c> d](x)', 'a b [c d](x)'],
  ['a caret in a media target only adds', '/', ':media[/a/b<>/]', ':media[/a/b{//}/]'],
  ['a cut into a media target', '/', ':me<dia[/a>/b]', ':media[/a/b]'],
  ['an image label without its target', '*', '<![a]>(x)', '![a](x)'],
  ['a word between slashes', '/', 'and/<or>/not', 'and/{/or/}/not'],
  ['a word marked by an older version', '*', 'a*<b>*c', 'abc'],
  ['paragraphs around a code block', '*', '*first\n```js\na\n\nb\n```\nla<>st*', '*first\n```js\na\n\nb\n```\nla{**}st*'],
  ['two paragraphs of code', '`', '<one\n\ntwo>', 'one\n\ntwo'],
  ['a caret in a path', '/', 'in /usr/lo<>cal/ here', 'in /usr/lo{//}cal/ here'],
  ['a dash that continues a paragraph', '*', '*one\n- tw<>o*', 'one\n- two'],
  ['two table cells', '*', '| *a | <>b* |', '| *a | {**}b* |'],
  ['brackets that are no link', '*', '<one [two>] three', '*one [two*] three'],
  ['text after a word and a colon', '*', 'see:media[<url>]', 'see:media[*url*]'],
  ['tildes, which are no fence', '*', '~~~\n*fo<>o*\n~~~', '~~~\nfoo\n~~~'],
  ['two paragraphs', '*', '<one\n\ntwo>', 'one\n\ntwo'],
  ['two list items', '*', '- <one\n- two>', '- one\n- two'],
  ['a mark around a link', '/', '</[link](/about)/>', '[link](/about)'],
  ['a caret in a link in a mark', '/', '/a [li<>nk](/about/us/)/ b', 'a [link](/about/us/) b'],
  ['a mark over a soft break', '*', '*one\ntw<>o* x', 'one\ntwo x'],
];

for (const [name, mark, marked, expected] of CLICKS) {
  test(`${name}: ${mark} gives what the engine reads`, () => {
    const start = marked.indexOf('<');
    const end = marked.indexOf('>') - 1;
    assert.equal(toggle(marked.replace(/[<>]/g, ''), start, end, mark, mark, '').value, expected);
  });
}

test('the inline code button leaves the fences of a code block alone', () => {
  const source = '```js\nlet a = 1;\n\nlet b;\n```';
  assert.equal(toggle(source, 12, 12, '`', '`', 'x').value.startsWith('```js\n'), true);
  assert.equal(strip(source, 0, source.length), source);
});

test('clearing marks keeps link targets, attributes and literal delimiters', () => {
  for (const [source, expected] of [
    ['/[link](/about/us/)/ and [a][/b/]\n\n[/b/]: x', '[link](/about/us/) and [a][/b/]\n\n[/b/]: x'],
    ['/usr/local/ and *2*3*', '/usr/local/ and *2*3*'],
    ['> *one\n> two*', '> one\n> two'],
    [':media[/a/b/] and [*c*](x)', ':media[/a/b/] and [c](x)'],
    ['First *foo\n\nSecond bar*', 'First *foo\n\nSecond bar*'],
    ['*b*{title="*x*"} \\*c\\*', 'b{title="*x*"} \\*c\\*'],
    ['- *a\n- b*', '- *a\n- b*'],
  ]) {
    assert.equal(strip(source, 0, source.length), expected);
  }
});

test('a click in a long document stays fast', () => {
  const source = 'Some *bold* text with a [link](/x).\n\n'.repeat(5000);
  const started = performance.now();
  assert.equal(toggle(source, 0, 4, '*', '*', '').value.startsWith('*Some* *bold*'), true);
  assert.equal(performance.now() - started < 10000, true);
});

test('marks in links, lists, quotes and references stay whole', () => {
  const click = (source, text) => {
    const start = source.indexOf(text);
    return toggle(source, start, start + text.length, '*', '*', '').value;
  };
  for (const [source, text] of [
    ['[id]: x\n\n[a][id]', 'id]\n\n[a'],
    ['one [id]\n\n[id]: x', 'one [id'],
    ['- foo\n\n  more\n- next', 'more\n- next'],
    ['one\n| abc | {#id}\ntwo', 'one\n| abc | {#id}\ntwo'],
    ['{.x}\n# one\ntwo', 'one\ntwo'],
    ['```\n> ```\n*bold* text\n```', 'text'],
  ]) {
    assert.equal(click(source, text), source);
  }
  assert.equal(toggle('[id]: x\n\n[a][id]', 13, 15, '*', '*', '').value, '[id]: x\n\n[a][id]');
  assert.equal(click('[note]: some normal text', 'normal'), '[note]: some *normal* text');
  assert.equal(toggle('/read [and/or](url) today/', 22, 22, '/', '/', '').value, 'read [and/or](url) today');
  assert.equal(toggle('Größe 👍 *fett* ä', 12, 12, '*', '*', '').value, 'Größe 👍 fett ä');
});

for (const [name, { toggle }] of [['engine', toggleWindow.wpCarveInlineToggle], ['no engine', plainWindow.wpCarveInlineToggle]]) {
  test(`${name}: a wrap covers soft breaks and leaves out the space around a paragraph`, () => {
    for (const [source, start, end, open, close, expected] of [
      ['one\ntwo', 0, 7, '*', '*', '*one\ntwo*'],
      ['one\ntwo', 0, 7, '{_', '_}', '{_one\ntwo_}'],
      ['hello\n', 0, 6, '{_', '_}', '{_hello_}\n'],
      [' leading', 0, 8, '{_', '_}', ' {_leading_}'],
      ['*one* and *two*', 5, 10, '*', '*', '*one*{* and *}*two*'],
      ['one\n\ntwo', 0, 8, '*', '*', 'one\n\ntwo'],
      ['# one\ntwo', 2, 9, '*', '*', '# one\ntwo'],
      ['- one\n- two', 2, 11, '*', '*', '- one\n- two'],
      ['one\n***\ntwo', 0, 11, '/', '/', 'one\n***\ntwo'],
    ]) {
      const once = toggle(source, start, end, open, close, '');
      assert.equal(once.value, expected);
      if (expected !== source) assert.equal(toggle(once.value, once.start, once.end, open, close, '').value, source);
    }
    for (const between of ['\r\n***\r\n', '\r\n\r\n']) {
      const source = `/first${between}last/`;
      assert.equal(toggle(source, 3, 3, '/', '/', 'x').value, `/fi{/x/}rst${between}last/`);
    }
    assert.equal(toggle('*foo*\n', 0, 6, '*', '*', '').value, 'foo\n');
    assert.equal(toggle('/rated\n*** stars/', 9, 9, '/', '/', '').value, 'rated\n*** stars');
    assert.equal(toggle('{_x\n_}', 2, 4, '{_', '_}', '').value, 'x\n');
    const spaces = `a${' '.repeat(50000)}b`;
    const started = performance.now();
    toggle(spaces, 0, spaces.length, '*', '*', '');
    assert.equal(performance.now() - started < 1500, true);
  });
}

test('without the engine only an equals line below a blank one counts as a heading', () => {
  const { isHeading } = plainWindow.wpCarveInlineToggle;
  assert.equal(isHeading('= A', 0), true);
  assert.equal(isHeading('x\n\n= A', 3), true);
  assert.equal(isHeading('x\n= 1\n= 2', 6), false);
});
