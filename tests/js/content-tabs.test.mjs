/**
 * The stylesheet switches content tabs by the markup the engine writes, so
 * this reads computed styles over a real front-end render, not rule text.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { Window } from 'happy-dom';

const styles = await readFile(new URL('../../assets/css/carve.css', import.meta.url), 'utf8');
const { tabs } = JSON.parse(
	await readFile(new URL('./fixtures/front-end-renders.json', import.meta.url), 'utf8'),
);

function displays(html) {
	const win = new Window({ url: 'http://localhost/' });
	win.document.body.innerHTML = `<style>${styles}</style><div class="wpcarve">${html}</div>`;
	const of = (selector) => [...win.document.querySelectorAll(selector)]
		.map((el) => win.getComputedStyle(el).display);
	const found = { panels: of('.tab-panel'), radios: of('.tabs > input').length };
	win.close?.();
	return found;
}

test('content tabs show the panel of the checked radio only', () => {
	const second = tabs.replace(' checked', '').replace('id="tabs-1-1"', 'id="tabs-1-1" checked');

	assert.deepEqual(displays(tabs), { panels: ['block', 'none'], radios: 2 });
	assert.deepEqual(displays(second).panels, ['none', 'block']);
});
