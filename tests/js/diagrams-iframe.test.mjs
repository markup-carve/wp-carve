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

test('mermaid labels fit when the page and the iframe style text differently', async () => {
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage();
		// wp-admin sizes every p at 13px; the theme styles the canvas.
		await page.setContent('<style>p{font-size:13px}</style><iframe style="width:900px;height:500px"></iframe>');
		await page.addScriptTag({ path: asset('vendor/mermaid.min.js') });
		await page.addScriptTag({ path: asset('diagrams.js') });
		const nodes = await page.evaluate(async () => {
			const doc = document.querySelector('iframe').contentDocument;
			doc.head.innerHTML = '<style>p{font-size:20px;line-height:2}</style>';
			doc.body.innerHTML = '<div class="wpcarve"><pre class="mermaid">flowchart LR\n  A[Carve source] --&gt; B[Resolve]</pre></div>';
			window.wpCarveDiagrams.run(doc);
			await new Promise((resolve) => setTimeout(resolve, 2000));
			return [...doc.querySelectorAll('.node')].map((node) => {
				const box = node.querySelector('rect.label-container, rect.basic').getBoundingClientRect();
				const label = node.querySelector('foreignObject p, text').getBoundingClientRect();
				const clip = node.querySelector('foreignObject')?.getBoundingClientRect() ?? box;
				return { label: label.width, height: label.height, clipWidth: clip.width, clipHeight: clip.height, text: node.textContent.trim() };
			});
		});
		assert.deepEqual(nodes.map((node) => node.text), ['Carve source', 'Resolve']);
		for (const node of nodes) {
			assert.ok(node.label > 0 && node.label <= node.clipWidth + 1 && node.height <= node.clipHeight + 1, JSON.stringify(node));
		}
	} finally {
		await browser.close();
	}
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

test('mermaid in the editor iframe follows a color scheme change', async () => {
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage();
		await page.setContent('<iframe style="width:900px;height:500px"></iframe>');
		await page.addScriptTag({ path: asset('vendor/mermaid.min.js') });
		await page.addScriptTag({ path: asset('diagrams.js') });
		const result = await page.evaluate(async (markup) => {
			const doc = document.querySelector('iframe').contentDocument;
			doc.body.innerHTML = `<div class="wpcarve">${markup}</div>`;
			const diagram = doc.querySelector('.mermaid');
			window.wpCarveDiagrams.run(doc);
			await new Promise((resolve) => setTimeout(resolve, 1000));
			const light = diagram.querySelector('svg style')?.textContent;
			document.documentElement.dataset.theme = 'dark';
			document.dispatchEvent(new Event('wpcarve:scheme-change'));
			await new Promise((resolve) => setTimeout(resolve, 1500));
			return {
				light,
				dark: diagram.querySelector('svg style')?.textContent,
				text: diagram.textContent,
				svgs: diagram.querySelectorAll('svg').length,
			};
		}, flow);
		assert.ok(result.light, 'light SVG has theme styles');
		assert.ok(result.dark, 'dark SVG has theme styles');
		assert.notEqual(result.dark, result.light);
		assert.equal(result.svgs, 1);
		assert.match(result.text, /First[\s\S]*Second/);
	} finally {
		await browser.close();
	}
});

for (const [name, type, options] of [
	['a pie chart', 'pie', { data: [1, 2, 3] }],
	['a polar area chart with keyed data', 'polarArea', { data: { A: 1, B: 2, C: 3 }, parsing: { key: 'y' } }],
]) test(`${name} gives each slice its own color`, async () => {
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage();
		await page.setContent('<div class="wpcarve"><div class="chart" style="width:400px;height:300px"></div></div>');
		await page.evaluate(([kind, set]) => {
			const data = { labels: ['A', 'B', 'C'], datasets: [{ label: 'S', ...set }] };
			document.querySelector('.chart').dataset.carveJson = JSON.stringify({ type: kind, data });
		}, [type, options]);
		await page.addScriptTag({ path: asset('vendor/chart.umd.min.js') });
		await page.addScriptTag({ path: asset('diagrams.js') });
		const colors = await page.evaluate(() => {
			window.wpCarveDiagrams.run(document);
			return window.Chart.getChart(document.querySelector('canvas')).data.datasets[0].backgroundColor;
		});
		assert.equal(new Set(colors).size, 3);
	} finally {
		await browser.close();
	}
});
