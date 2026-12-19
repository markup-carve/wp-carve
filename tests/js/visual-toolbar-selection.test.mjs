import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext, constants as vmConstants } from 'node:vm';
import test from 'node:test';
import { Window } from 'happy-dom';

const win = new Window({ url: 'http://localhost/' });
globalThis.window = win;
globalThis.document = win.document;
for (const name of ['DOMParser', 'Node', 'Element', 'HTMLElement', 'getComputedStyle', 'MutationObserver', 'requestAnimationFrame', 'cancelAnimationFrame']) {
  globalThis[name] ??= win[name];
}

const { initVisualEditor } = await import('../../assets/js/tiptap/visual-editor.js');

const blockSource = readFileSync(new URL('../../assets/blocks/carve/index.js', import.meta.url), 'utf8');

function find(tree, predicate) {
  if (Array.isArray(tree)) return tree.map(node => find(node, predicate)).find(Boolean);
  if (!tree || typeof tree !== 'object') return undefined;
  return predicate(tree) ? tree : find(tree.children || [], predicate);
}

// The block toolbar drives a real visual editor the test built beforehand.
const editorModule = 'data:text/javascript,' + encodeURIComponent(`
  export function initVisualEditor() { return globalThis.toolbarVisual; }`);

async function mountToolbar(source) {
  const slots = [];
  let slot = 0;
  let effects = [];
  let edit;
  const element = {
    createElement: (type, props, ...children) => ({ type, props: props || {}, children }),
    useState(initial) {
      const i = slot++;
      if (!(i in slots)) slots[i] = initial;
      return [slots[i], value => { slots[i] = typeof value === 'function' ? value(slots[i]) : value; }];
    },
    useRef(initial) {
      const i = slot++;
      if (!(i in slots)) slots[i] = { current: initial };
      return slots[i];
    },
    useEffect(fn) { effects.push(fn); },
  };
  const wp = {
    blocks: { registerBlockType: (name, config) => { if (name === 'carve/markup') edit = config.edit; } },
    element,
    blockEditor: { InspectorControls: 'InspectorControls', BlockControls: 'BlockControls', useBlockProps: props => props },
    components: new Proxy({}, { get: (_, name) => String(name) }),
    i18n: { __: text => text },
    data: { select: () => null, useSelect: callback => callback(() => null) },
  };
  const cfg = { visualEditor: editorModule, startMode: 'visual' };
  const window = { wp, wpCarve: cfg, requestAnimationFrame: callback => callback(), sessionStorage: { getItem: () => null } };
  runInNewContext(blockSource, { window, document: {}, setTimeout, clearTimeout }, {
    importModuleDynamically: vmConstants.USE_MAIN_CONTEXT_DEFAULT_LOADER,
  });
  const attributes = { carve: source };
  const tree = edit({ attributes, setAttributes: next => Object.assign(attributes, next), clientId: 'block-1' });
  const visual = find(tree, node => typeof node.type === 'function' && node.type.name === 'VisualMode');
  slots.length = 0;
  const render = () => { slot = 0; effects = []; return visual.type(visual.props); };

  const first = render();
  find(first, node => node.props?.className === 'wpcarve-ve').props.ref.current = new Window().document.createElement('div');
  effects.forEach(fn => fn());
  await new Promise(resolve => setTimeout(resolve, 50));
  return render();
}

function mathControl(tree, title) {
  const menu = find(tree, node => node.type === 'ToolbarDropdownMenu' && node.props.label === 'Math');
  return menu.props.controls.find(control => control.title === title);
}

function mathValues(doc) {
  const values = [];
  doc.descendants(node => { if (node.type.name === 'carveMath') values.push(node.attrs.value); });
  return values;
}

async function withToolbar(source, select, run) {
  const el = document.body.appendChild(document.createElement('div'));
  const visual = await initVisualEditor(el, source, () => {});
  globalThis.toolbarVisual = visual;
  try {
    select(visual.editor);
    run(await mountToolbar(source), visual.editor);
  } finally {
    visual.destroy();
    el.remove();
  }
}

function positionOf(doc, typeName) {
  let found = -1;
  doc.descendants((node, pos) => { if (found < 0 && node.type.name === typeName) found = pos; });
  return found;
}

for (const [kind, source] of [
  ['comment', 'Before\n\n%% secret\n\nAfter'],
  ['raw block', 'Before\n\n```=html\n<b>secret</b>\n```\n\nAfter'],
  ['frontmatter', '---\ntitle: secret\n---\n\nAfter'],
]) {
  test(`a selection across a hidden ${kind} never turns its source into visible math`, async () => {
    await withToolbar(source, editor => {
      editor.commands.selectAll();
    }, (tree, editor) => {
      mathControl(tree, 'Inline math').onClick();
      const values = mathValues(editor.state.doc);
      assert.equal(values.length, 1);
      assert.ok(!values[0].includes('secret'), values[0]);
    });
  });
}

test('a focused comment field selects the whole node and still inserts the default math', async () => {
  await withToolbar('Before\n\n%% secret', editor => {
    const pos = positionOf(editor.state.doc, editor.state.doc.lastChild.type.name);
    editor.commands.setNodeSelection(pos);
  }, (tree, editor) => {
    assert.equal(editor.state.selection.node.attrs.value.trim(), 'secret');
    mathControl(tree, 'Inline math').onClick();
    assert.deepEqual(mathValues(editor.state.doc), ['x']);
  });
});

test('a paragraph selected as a whole node still becomes math', async () => {
  await withToolbar('a+b', editor => {
    editor.commands.setNodeSelection(0);
  }, (tree, editor) => {
    mathControl(tree, 'Inline math').onClick();
    assert.deepEqual(mathValues(editor.state.doc), ['a+b']);
  });
});
