import test from 'node:test';
import assert from 'node:assert/strict';
import { Window } from 'happy-dom';

const win = new Window({ url: 'http://localhost/' });
globalThis.window = win;
globalThis.document = win.document;
for (const name of ['DOMParser', 'Node', 'Element', 'HTMLElement', 'getComputedStyle', 'MutationObserver', 'requestAnimationFrame', 'cancelAnimationFrame']) {
	globalThis[name] ??= win[name];
}

const { initVisualEditor } = await import('../../assets/js/tiptap/visual-editor.js');

test('selecting a final quote leaves it untouched until the toolbar unwraps it', async () => {
	const el = document.body.appendChild(document.createElement('div'));
	const changes = [];
	const visual = await initVisualEditor(el, '> Hello', source => changes.push(source));
	try {
		visual.editor.commands.selectAll();
		assert.deepEqual(changes, []);
		assert.equal(visual.editor.state.doc.childCount, 1);
		visual.editor.commands.setTextSelection({ from: 2, to: 7 });
		visual.editor.commands.toggleBlockquote();
		assert.equal(visual.getCarve().trim(), 'Hello');
		assert.equal(changes.length, 1);
	} finally {
		visual.destroy();
		el.remove();
	}
});
