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

test('no panel is hidden that no radio can show', () => {
	assert.deepEqual(displays(tabs.replace(' checked', '')).panels, ['block', 'block']);

	const many = Array.from({ length: 21 }, (_, i) => i);
	const large = '<div class="tabs">'
		+ many.map((i) => `<input type="radio" name="t" id="t-${i}"${i ? '' : ' checked'}><label for="t-${i}">${i}</label>`).join('')
		+ many.map((i) => `<div class="tab-panel"><p>${i}</p></div>`).join('') + '</div>';
	assert.ok(displays(large).panels.every((display) => display === 'block'));
});
