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
