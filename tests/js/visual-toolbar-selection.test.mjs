import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext, constants as vmConstants } from 'node:vm';
import test from 'node:test';
import { Window } from 'happy-dom';

const blockSource = readFileSync(new URL('../../assets/blocks/carve/index.js', import.meta.url), 'utf8');

function find(tree, predicate) {
  if (Array.isArray(tree)) return tree.map(node => find(node, predicate)).find(Boolean);
  if (!tree || typeof tree !== 'object') return undefined;
  return predicate(tree) ? tree : find(tree.children || [], predicate);
}

// A visual editor whose selection and inserts the test controls and records.
const editorModule = 'data:text/javascript,' + encodeURIComponent(`
  export function initVisualEditor(container) {
    const editor = globalThis.toolbarEditor;
    return { surface: container, editor, getEditableCarve: () => 'Hello', destroy() {} };
  }`);

function fakeEditor(selection, text) {
  const inserted = [];
  const chain = {
    focus: () => chain,
    setTextSelection: () => chain,
    insertContent: content => { inserted.push(content); return chain; },
    run: () => true,
  };
  return {
    inserted,
    on() {},
    isActive: () => false,
    getAttributes: () => ({}),
    can: () => new Proxy({}, { get: () => () => true }),
    state: { selection, doc: { textBetween: () => text } },
    chain: () => chain,
  };
}

async function mountToolbar() {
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
  const attributes = { carve: 'Hello' };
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

test('inline math takes the selected prose as its value', async () => {
  globalThis.toolbarEditor = fakeEditor({ from: 1, to: 4 }, 'a+b');
  mathControl(await mountToolbar(), 'Inline math').onClick();
  assert.equal(globalThis.toolbarEditor.inserted[0].attrs.value, 'a+b');
});

test('a whole-node selection on a hidden comment never becomes visible math', async () => {
  // Focusing a comment, raw block or frontmatter field selects the whole node.
  globalThis.toolbarEditor = fakeEditor({ from: 0, to: 10, node: { type: { name: 'carveComment' } } }, 'secret');
  const tree = await mountToolbar();
  mathControl(tree, 'Inline math').onClick();
  mathControl(tree, 'Display math').onClick();
  assert.deepEqual(globalThis.toolbarEditor.inserted.map(content => content.attrs.value), ['x', 'x']);
});
