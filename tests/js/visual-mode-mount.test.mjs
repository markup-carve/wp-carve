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

function fakeEditorModule(gate) {
  const body = `
    ${gate ? `await globalThis.${gate};` : ''}
    export function initVisualEditor(container) {
      container.innerHTML = '';
      const surface = container.ownerDocument.createElement('div');
      surface.className = 'wpcarve-ve-surface';
      container.appendChild(surface);
      const instance = {
        surface,
        editor: { on() {} },
        getEditableCarve: () => 'Hello',
        destroy() { surface.innerHTML = ''; instance.destroyed = true; },
      };
      globalThis.visualInits.push(instance);
      return instance;
    }`;
  return 'data:text/javascript,' + encodeURIComponent(body);
}

// Load the block with stub wp packages, then render VisualMode with a tiny hook runner.
function loadVisualMode(cfg) {
  let edit;
  const slots = [];
  let slot = 0;
  let effects = [];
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
  const window = { wp, wpCarve: cfg, requestAnimationFrame: callback => callback(), sessionStorage: { getItem: () => null } };
  runInNewContext(blockSource, { window, document: {}, setTimeout, clearTimeout }, {
    importModuleDynamically: vmConstants.USE_MAIN_CONTEXT_DEFAULT_LOADER,
  });
  const attributes = { carve: 'Hello' };
  const tree = edit({ attributes, setAttributes: next => Object.assign(attributes, next), clientId: 'block-1' });
  const visual = find(tree, node => typeof node.type === 'function' && node.type.name === 'VisualMode');
  assert.ok(visual, 'the block renders VisualMode when Visual is the start mode');
  slots.length = 0;

  return {
    render() {
      slot = 0;
      effects = [];
      return { tree: visual.type(visual.props), effects };
    },
  };
}

test('a StrictMode remount keeps the live visual editor when the stale load finishes last', async () => {
  const doc = new Window().document;
  const host = doc.createElement('div');
  globalThis.visualInits = [];
  let releaseStale;
  globalThis.staleGate = new Promise(resolve => { releaseStale = resolve; });
  const cfg = { visualEditor: fakeEditorModule('staleGate'), startMode: 'visual' };
  const visual = loadVisualMode(cfg);

  const { tree, effects } = visual.render();
  find(tree, node => node.props?.className === 'wpcarve-ve').props.ref.current = host;

  // StrictMode in development: mount, clean up, mount again on the same host.
  const firstCleanup = effects.map(fn => fn());
  firstCleanup.forEach(cleanup => cleanup?.());
  cfg.visualEditor = fakeEditorModule(null);
  effects.forEach(fn => fn());

  await new Promise(resolve => setTimeout(resolve, 50));
  assert.equal(globalThis.visualInits.length, 1, 'the live mount created its editor');
  releaseStale();
  await new Promise(resolve => setTimeout(resolve, 50));

  const live = globalThis.visualInits.filter(instance => !instance.destroyed);
  assert.equal(live.length, 1, 'exactly one visual editor stays alive');
  assert.ok(host.contains(live[0].surface), 'the live editor is still mounted in the host');
  assert.equal(host.querySelectorAll('.wpcarve-ve-surface').length, 1);
  assert.equal(globalThis.visualInits.length, 1, 'a cleaned-up mount never initializes into the shared host');
});
