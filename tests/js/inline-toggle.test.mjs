import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import test from 'node:test';
import { Window } from 'happy-dom';

const blockSource = readFileSync(new URL('../../assets/blocks/carve/index.js', import.meta.url), 'utf8');
const documentSource = readFileSync(new URL('../../assets/js/code-editor.js', import.meta.url), 'utf8');
const commentSource = readFileSync(new URL('../../assets/js/comment-toolbar.js', import.meta.url), 'utf8');
const toggleSource = readFileSync(new URL('../../assets/js/inline-toggle.js', import.meta.url), 'utf8');

function nodes(tree, type) {
  if (Array.isArray(tree)) return tree.flatMap(node => nodes(node, type));
  if (!tree || typeof tree !== 'object') return [];
  return [...(tree.type === type ? [tree] : []), ...nodes(tree.children || [], type)];
}

// The block's source textarea, driven through the real toolbar and keymap so
// the assertions cover the plumbing as well as the arithmetic.
function blockEditor(source, start, end, notices = []) {
  let edit;
  const hooks = [];
  let hookIndex = 0;
  const attributes = { carve: source };
  const element = {
    createElement: (type, props, ...children) => ({ type, props: props || {}, children }),
    useState(initial) {
      const slot = hookIndex++;
      if (!(slot in hooks)) hooks[slot] = initial;
      return [hooks[slot], value => { hooks[slot] = value; }];
    },
    useRef(initial) {
      const slot = hookIndex++;
      if (!(slot in hooks)) hooks[slot] = { current: initial };
      return hooks[slot];
    },
    useEffect() {},
  };
  const wp = {
    blocks: { registerBlockType: (name, config) => { if (name === 'carve/markup') edit = config.edit; } },
    element,
    blockEditor: { InspectorControls: 'InspectorControls', BlockControls: 'BlockControls', useBlockProps: props => props },
    components: Object.fromEntries([
      'TextareaControl', 'Notice', 'Button', 'ButtonGroup', 'PanelBody', 'SelectControl',
      'RangeControl', 'TextControl', 'Modal', 'ToolbarGroup', 'ToolbarButton', 'ToolbarDropdownMenu',
    ].map(name => [name, name])),
    i18n: { __: text => text },
    data: {
      select: () => null,
      useSelect: callback => callback(() => null),
      dispatch: () => ({ createNotice: (status, text, options) => notices.push({ status, text, ...options }) }),
    },
  };
  const window = { wp, wpCarve: {}, requestAnimationFrame: callback => callback() };
  runInNewContext(toggleSource, { window });
  runInNewContext(blockSource, { window, document: {}, setTimeout, clearTimeout });
  const textarea = { selectionStart: start, selectionEnd: end, focus() {}, style: {} };

  function render() {
    hookIndex = 0;
    const tree = edit({ attributes, setAttributes: next => Object.assign(attributes, next), clientId: 'block-1' });
    nodes(tree, 'textarea')[0].props.ref.current = textarea;
    return tree;
  }

  return {
    attributes,
    textarea,
    render,
    click(title) {
      nodes(render(), 'ToolbarButton').find(node => node.props.title === title).props.onClick();
      return this;
    },
    press(key, modifiers = {}) {
      const field = nodes(render(), 'textarea')[0];
      field.props.onKeyDown({
        key,
        code: 'Key' + key.toUpperCase(),
        ctrlKey: true,
        metaKey: false,
        shiftKey: !!modifiers.shift,
        preventDefault() {},
        stopPropagation() {},
      });
      return this;
    },
    // The source string and the selection the user is left with, which is half
    // of what the toggle has to get right.
    state() {
      return {
        source: this.attributes.carve,
        start: this.textarea.selectionStart,
        end: this.textarea.selectionEnd,
      };
    },
  };
}

// Each construct, both directions. One assertion per property so a regression
// names which direction broke rather than failing a bundle of them.
const CONSTRUCTS = [
  { name: 'strong', marked: '*text*', click: 'Strong (bold)', doubles: true },
  { name: 'emphasis', marked: '/text/', click: 'Emphasis (italic)', doubles: true },
  { name: 'underline', marked: '{_text_}', click: 'Underline' },
  { name: 'code', marked: '`text`', click: 'Inline code' },
  { name: 'strike', marked: '{~text~}', press: ['x', { shift: true }] },
  { name: 'highlight', marked: '{=text=}', press: ['h', { shift: true }] },
  { name: 'superscript', marked: '{^text^}', press: ['.', {}] },
  { name: 'subscript', marked: '{,text,}', press: [',', {}] },
];

function act(editor, construct) {
  return construct.click ? editor.click(construct.click) : editor.press(...construct.press);
}

for (const construct of CONSTRUCTS) {
  const open = construct.marked.indexOf('text');
  const close = construct.marked.length - open - 4;

  test(`a first click marks a selection as ${construct.name}`, () => {
    const editor = blockEditor('text', 0, 4);
    assert.equal(act(editor, construct).state().source, construct.marked);
  });

  test(`a first click on ${construct.name} keeps the selection on the text`, () => {
    const editor = blockEditor('a text b', 2, 6);
    const { start, end } = act(editor, construct).state();
    assert.deepEqual({ start, end }, { start: 2 + open, end: 6 + open });
  });

  test(`a second click removes ${construct.name} from around the selection`, () => {
    const editor = blockEditor('a ' + construct.marked + ' b', 2 + open, 6 + open);
    assert.equal(act(editor, construct).state().source, 'a text b');
  });

  test(`removing ${construct.name} from outside the selection keeps the selection`, () => {
    const editor = blockEditor('a ' + construct.marked + ' b', 2 + open, 6 + open);
    const { start, end } = act(editor, construct).state();
    assert.deepEqual({ start, end }, { start: 2, end: 6 });
  });

  test(`removing ${construct.name} works when the markers are inside the selection`, () => {
    const editor = blockEditor('a ' + construct.marked + ' b', 2, 2 + construct.marked.length);
    assert.equal(act(editor, construct).state().source, 'a text b');
  });

  test(`removing ${construct.name} from inside the selection leaves the text selected`, () => {
    const editor = blockEditor('a ' + construct.marked + ' b', 2, 2 + construct.marked.length);
    const { start, end } = act(editor, construct).state();
    assert.deepEqual({ start, end }, { start: 2, end: 6 });
  });

  test(`the caret alone inserts a wrapped ${construct.name} placeholder`, () => {
    const editor = blockEditor('a  b', 2, 2);
    const { source, start, end } = act(editor, construct).state();
    assert.equal(source.slice(0, 1) + source.slice(source.length - 1), 'ab');
    assert.equal(source.slice(start, end).length > 0, true);
    assert.equal(source.slice(2, start), construct.marked.slice(0, open));
  });

  test(`the caret inside ${construct.name} removes the mark`, () => {
    const caret = 2 + open + 2;
    const editor = blockEditor('a ' + construct.marked + ' b', caret, caret);
    const { source, start, end } = act(editor, construct).state();
    assert.equal(source, 'a text b');
    assert.deepEqual({ start, end }, { start: 4, end: 4 });
  });

  test(`a caret between two ${construct.name} spans leaves both alone`, () => {
    const source = construct.marked + ' plain ' + construct.marked;
    const caret = construct.marked.length + 3;
    const result = act(blockEditor(source, caret, caret), construct).state().source;
    assert.equal(result.startsWith(construct.marked) && result.endsWith(construct.marked), true);
  });

  test(`a selection over two ${construct.name} spans keeps their delimiters paired`, () => {
    const source = construct.marked + ' and ' + construct.marked;
    const editor = blockEditor(source, 0, source.length);
    assert.equal(act(editor, construct).state().source.includes(source), true);
    assert.equal(act(editor, construct).state().source, source);
  });

  test(`a selection that ends inside an outer ${construct.name} span does not move that span`, { skip: close < 2 }, () => {
    const open = construct.marked.slice(0, 2);
    const inner = open + 'outer ' + construct.marked + ' and ' + construct.marked;
    const source = inner + ' end' + construct.marked.slice(-2);
    const editor = blockEditor(source, 0, inner.length);
    act(editor, construct);
    assert.equal(act(editor, construct).state().source, source);
  });

  // Only the single-character delimiters double into literal text. A doubled
  // backtick is a wider code fence, and a braced pair has no run to double.
  test(`a doubled ${construct.name} delimiter is literal text and is not unwrapped`, { skip: !construct.doubles }, () => {
    const doubled = construct.marked.slice(0, open) + construct.marked + construct.marked.slice(construct.marked.length - close);
    const editor = blockEditor(doubled, open * 2, open * 2 + 4);
    const { source } = act(editor, construct).state();
    assert.notEqual(source, construct.marked, 'stripping one pair would invent a mark');
    assert.equal(source.includes(construct.marked), true, 'the literal run is still there');
  });
}

test('marking code that holds a backtick widens the fence', () => {
  const editor = blockEditor('a`b', 0, 3);
  assert.equal(editor.click('Inline code').state().source, '``a`b``');
});

test('a second click removes a widened code fence', () => {
  const editor = blockEditor('``a`b``', 2, 5);
  assert.equal(editor.click('Inline code').state().source, 'a`b');
});

test('a second click on a widened code fence restores the selection', () => {
  const editor = blockEditor('``a`b``', 2, 5);
  const { start, end } = editor.click('Inline code').state();
  assert.deepEqual({ start, end }, { start: 0, end: 3 });
});

test('a code fence padded around its content drops the padding too', () => {
  const editor = blockEditor('`` `b ``', 0, 8);
  assert.equal(editor.click('Inline code').state().source, '`b');
});

test('the classic Strong button removes the mark on a second click', () => {
  const window = new Window();
  const { document } = window;
  document.body.innerHTML = '<div class="wpcarve-document-toolbar">'
    + '<button data-wpcarve-action="wrap" data-wpcarve-open="*" data-wpcarve-close="*" data-wpcarve-insert="">B</button></div>'
    + '<textarea id="content"></textarea>';
  const textarea = document.getElementById('content');
  textarea.value = 'a *text* b';
  textarea.setSelectionRange(3, 7);
  window.wp = {};
  window.wpCarve = { codeEditor: null };
  runInNewContext(toggleSource, { window });
  runInNewContext(documentSource, { window, document, Event: window.Event, setTimeout, clearTimeout });
  document.dispatchEvent(new window.Event('DOMContentLoaded'));
  document.querySelector('[data-wpcarve-action="wrap"]').click();
  assert.equal(textarea.value, 'a text b');
  assert.deepEqual({ start: textarea.selectionStart, end: textarea.selectionEnd }, { start: 2, end: 6 });
});

test('the comment Strong button removes the mark on a second click', () => {
  const window = new Window();
  const { document } = window;
  document.body.innerHTML = '<textarea id="comment">a *text* b</textarea>';
  window.wpCarveComment = {};
  runInNewContext(toggleSource, { window });
  runInNewContext(commentSource, { window, document, Event: window.Event, fetch: () => {} });
  document.dispatchEvent(new window.Event('DOMContentLoaded'));
  const textarea = document.getElementById('comment');
  textarea.setSelectionRange(3, 7);
  [...document.querySelectorAll('.wpcarve-comment-toolbar button')].find(button => button.textContent === 'B').click();
  assert.equal(textarea.value, 'a text b');
  assert.deepEqual({ start: textarea.selectionStart, end: textarea.selectionEnd }, { start: 2, end: 6 });
});

// `*a` up to the middle of the mark, so no wrap can read back.
const CUT = { source: 'a {_b c_} d', start: 0, end: 5 };

test('the block editor says why a selection that cuts a mark gets no format', () => {
  const notices = [];
  const editor = blockEditor(CUT.source, CUT.start, CUT.end, notices).click('Strong (bold)');
  assert.deepEqual(editor.state(), CUT);
  assert.equal(notices.length, 1);
  assert.match(notices[0].text, /cannot start or end here/);
  assert.equal(notices[0].type, 'snackbar');
  blockEditor('a b', 0, 1, notices).click('Strong (bold)');
  assert.equal(notices.length, 1, 'a click that works says nothing');
});

test('the block editor says why a selection over two paragraphs gets no format', () => {
  const notices = [];
  assert.equal(blockEditor('a b\n\nc d', 0, 8, notices).click('Strong (bold)').state().source, 'a b\n\nc d');
  assert.equal(notices.length, 1);
});

function page(html, script) {
  const window = new Window();
  const { document } = window;
  document.body.innerHTML = html;
  window.wp = {};
  window.wpCarve = { codeEditor: null };
  window.wpCarveComment = { previewUrl: '/preview' };
  window.wpCarveInlineToggleL10n = { refused: 'Geht hier nicht.' };
  runInNewContext(toggleSource, { window });
  runInNewContext(script, { window, document, Event: window.Event, setTimeout, clearTimeout, fetch: () => new Promise(() => {}) });
  document.dispatchEvent(new window.Event('DOMContentLoaded'));
  return document;
}

for (const [name, html, script, id, button] of [
  ['classic', '<div class="wpcarve-document-toolbar"><button data-wpcarve-action="wrap" data-wpcarve-open="*" data-wpcarve-close="*" data-wpcarve-insert="">B</button></div><textarea id="content"></textarea>', documentSource, 'content', '[data-wpcarve-action="wrap"]'],
  ['comment', '<textarea id="comment"></textarea>', commentSource, 'comment', '.wpcarve-comment-toolbar button'],
]) {
  test(`the ${name} editor says below its toolbar why nothing changed, until a click works`, () => {
    const document = page(html, script);
    const textarea = document.getElementById(id);
    const click = (value, start, end) => {
      textarea.value = value;
      textarea.setSelectionRange(start, end);
      document.querySelector(button).click();
    };
    click('a b', 0, 1);
    assert.equal(document.querySelector('[role="status"]'), null);
    click(CUT.source, CUT.start, CUT.end);
    assert.equal(textarea.value, CUT.source);
    assert.equal(document.querySelector('[role="status"]').textContent, 'Geht hier nicht.');
    click('a b', 0, 1);
    assert.equal(textarea.value, '*a* b');
    assert.equal(document.querySelectorAll('[role="status"]').length, 1);
    assert.equal(document.querySelector('[role="status"]').textContent, '');
    click(CUT.source, CUT.start, CUT.end);
    document.body.click();
    assert.equal(document.querySelector('[role="status"]').textContent, '', 'any other action clears it');
  });
}
