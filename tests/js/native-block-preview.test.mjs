import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import test from 'node:test';

const blockSource = readFileSync(new URL('../../assets/blocks/carve/index.js', import.meta.url), 'utf8');

// Renders one block's edit component and returns what its preview asked for.
function preview(name, clientId, { engine, props = {}, created = [] } = {}) {
  let edit;
  const requests = [];
  const effects = [];
  const wp = {
    blocks: { registerBlockType: (block, config) => { if (block === name) edit = config.edit; } },
    element: {
      createElement: (type) => { created.push(type); return null; },
      useState: (initial) => [initial, () => {}],
      useRef: (initial) => ({ current: initial }),
      useEffect: (effect) => effects.push(effect),
    },
    blockEditor: { useBlockProps: (block) => block },
    components: {},
    i18n: { __: (text) => text },
    data: { select: () => null, useSelect: (callback) => callback(() => null) },
    serverSideRender: 'server-side-render',
    apiFetch: (request) => { requests.push(request.data); return new Promise(() => {}); },
  };
  const window = { wp, wpCarve: { livePreview: true, startMode: 'write', preview: { softBreak: 'br' } } };
  if (engine) window.wpCarveEngine = { carveToHtml: (source, settings) => { requests.push(settings); return ''; } };
  runInNewContext(blockSource, { window, document: {}, setTimeout: (run) => run(), clearTimeout() {} });
  edit({ attributes: { carve: 'x' }, setAttributes() {}, name, clientId, ...props });
  effects.forEach((effect) => effect());
  return requests;
}

test('the browser preview of a native block renders with the ids of that block', () => {
  assert.deepEqual({ ...preview('carve/code-group', 'abc-1', { engine: true })[0] }, { softBreak: 'br', idPrefix: 'block-abc-1-' });
});

test('the server preview of a native block sends the block id', () => {
  assert.equal(preview('carve/code-group', 'abc-1')[0].block_id, 'abc-1');
});

test('the slides block shows its server preview', () => {
  const created = [];
  preview('carve/slides', 'abc-1', { created });
  assert.ok(created.includes('server-side-render'));
});
