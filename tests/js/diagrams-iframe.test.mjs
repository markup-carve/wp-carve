/**
 * The block editor preview sits in the editor-canvas iframe while the diagram
 * libraries run in the page around it. Libraries that look their own nodes up
 * in the global document draw nothing there, so this needs a real browser.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const asset = (path) => fileURLToPath(new URL(`../../assets/js/${path}`, import.meta.url));

async function renderInIframe(libs, html, times = 1) {
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage();
		const errors = [];
		page.on('pageerror', (error) => errors.push(String(error?.message || error)));
		await page.setContent('<iframe style="width:900px;height:500px"></iframe>');
		for (const lib of [...libs.map((name) => `vendor/${name}`), 'diagrams.js']) {
			await page.addScriptTag({ path: asset(lib) });
		}
		const result = await page.evaluate(async ([markup, runs]) => {
			const doc = document.querySelector('iframe').contentDocument;
			doc.body.innerHTML = `<div class="wpcarve">${markup}</div>`;
			const bodyNodes = document.body.children.length;
			for (let i = 0; i < runs; i++) {
				window.wpCarveDiagrams.run(doc);
			}
			await new Promise((resolve) => setTimeout(resolve, 2000));
			const block = doc.querySelector('.wpcarve').firstElementChild;
			return {
				svgs: block.querySelectorAll(':scope svg[id]').length,
				shapes: block.querySelectorAll('svg path, svg rect, svg use').length,
				text: [...block.querySelectorAll('svg text, svg foreignObject')].map((node) => node.textContent).join(' '),
				source: block.textContent,
				leftovers: document.body.children.length - bodyNodes,
			};
		}, [html, times]);
		return { ...result, errors };
	} finally {
		await browser.close();
	}
}

const flow = '<pre class="mermaid">flowchart LR\n  A[First] --&gt; B[Second]</pre>';

test('mermaid draws into the editor iframe', async () => {
	const result = await renderInIframe(['mermaid.min.js'], flow);
	assert.deepEqual(result.errors, []);
	assert.ok(result.shapes > 0, 'the diagram has shapes');
	assert.match(result.text, /First[\s\S]*Second/);
	assert.equal(result.leftovers, 0);
});

test('repeated runs draw a mermaid diagram once', async () => {
	const result = await renderInIframe(['mermaid.min.js'], flow, 3);
	assert.deepEqual(result.errors, []);
	assert.equal(result.svgs, 1);
});

test('an unfinished mermaid diagram keeps its source visible', async () => {
	const result = await renderInIframe(['mermaid.min.js'], '<pre class="mermaid">flowchart LR\n  A[First --&gt;</pre>');
	assert.deepEqual(result.errors, []);
	assert.match(result.source, /A\[First -->/);
	assert.equal(result.leftovers, 0);
});

test('wavedrom draws into the editor iframe', async () => {
	const result = await renderInIframe(
		['wavedrom.min.js', 'wavedrom-skin-default.js'],
		'<pre class="wavedrom">{"signal":[{"name":"clk","wave":"p..."}]}</pre>',
	);
	assert.deepEqual(result.errors, []);
	assert.ok(result.shapes > 0, 'the diagram has shapes');
	assert.match(result.text, /clk/);
	assert.equal(result.leftovers, 0);
});
