/**
 * Visual-editor round-trip smoke test.
 *
 * Exercises the exact path the Carve block uses: Carve -> 0.2 tree (carve-js) ->
 * Tiptap (carve-grammars CarveKit) -> tree -> Carve (the carve-js writer). A
 * construct "round-trips" when the rendered output is unchanged, which is what
 * the block's lossy guard checks. The deep coverage lives in carve-grammars; this guards the
 * wired-up stack (carve-js + carve-grammars + the shipped extension set).
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { Window } from 'happy-dom';

const win = new Window({ url: 'http://localhost/' });
globalThis.window = win;
globalThis.document = win.document;
for (const k of ['DOMParser', 'Node', 'Element', 'HTMLElement', 'navigator', 'getComputedStyle', 'MutationObserver']) {
	if (globalThis[k] === undefined && win[k] !== undefined) {
		try {
			globalThis[k] = win[k];
		} catch {
			/* read-only global (navigator) - ignore */
		}
	}
}

const { Editor } = await import('@tiptap/core');
const carve = await import('@markup-carve/carve');
const carveToHtml = (source) => carve.render(source);
const { CarveKit, carveToProseMirror, serializeToCarve } = await import('@markup-carve/carve-grammars/tiptap');

// Same equivalence used by the block's lossy guard: sort tag attributes and
// collapse whitespace so visually-identical HTML compares equal.
function normHtml(html) {
	return (html || '')
		.replace(/<([a-z0-9]+)((?:\s[^<>]*?)?)\s*(\/?)>/gi, (m, tag, attrs, sl) => {
			const parts = (attrs.match(/[\w-]+(?:="[^"]*")?/g) || []).sort();
			return '<' + tag.toLowerCase() + (parts.length ? ' ' + parts.join(' ') : '') + sl + '>';
		})
		.replace(/\s+/g, ' ')
		.trim();
}

/** Load into the editor and write the tree back with the writer, as an edit would. */
function roundTrip(source) {
	const el = document.createElement('div');
	document.body.appendChild(el);
	const editor = new Editor({
		element: el,
		extensions: [CarveKit],
		content: carveToProseMirror(source, { engine: carve }),
	});
	const out = serializeToCarve(editor.getJSON(), { engine: carve });
	editor.destroy();
	el.remove();
	return out;
}

const CASES = {
	heading: '# Title\n\nA paragraph.',
	marks: 'Text with *strong*, /emphasis/, {_underline_}, `code`, {~strike~}, {^sup^}, {,sub,}.',
	links: 'A [link](https://example.com) and ![alt](https://example.com/i.png) inline.',
	bulletList: '- one\n- two\n  - nested',
	orderedList: '1. one\n2. two',
	taskList: '- [ ] todo\n- [x] done',
	blockquote: '> quoted line',
	codeBlock: '```php\n$x = 1;\n```',
	// The editor seed keeps diagram fences raw (the diagram renderer is skipped
	// for the editor context), so the fence language must survive the round trip.
	mermaidFence: '```mermaid\ngraph TD; A-->B;\n```',
	admonition: '::: note\nBody.\n:::',
	// Quoted container titles must survive (carve-grammars carveDiv title attr).
	admonitionTitled: '::: note "Custom"\nBody.\n:::',
	detailsTitled: '::: details "More"\nBody text.\n:::',
	math: 'Inline $`E=mc^2` here.',
	footnote: 'See it.[^1]\n\n[^1]: The note.',
	definitionList: ':: Term\n:  Definition.',
	table: '|= A |= B |\n| 1 | 2 |',
	tableContinuation: '|= A |= B |\n| x | first |\n+ y | second |',
	mentionCitation: 'A citation [@smith2020] and a #tag.',
	span: 'A [styled span]{.mark #s1}.',
	// Nested containers: the serializer must widen the outer fence past the
	// inner one (:::: outside, ::: inside) or the outer closes early. Covers the
	// carve-grammars fence-widening fix for tabs, code groups and nested divs.
	tabs: ':::: tabs\n::: tab\nFirst.\n:::\n\n::: tab\nSecond.\n:::\n::::',
	// A code group holds fenced blocks directly (not ::: tab children); it is a
	// single-level div, so its fence stays ::: .
	codeGroup: '::: code-group\n```js\na = 1;\n```\n\n```ts\nb = 2;\n```\n:::',
	nestedAdmonition: ':::: note\nOuter.\n\n::: tip\nInner.\n:::\n::::',
	// A quoted title in a leading attribute block over a container. Serialized
	// losslessly since carve-grammars 7ef51b6; it was the envelope test's drift
	// case before that, so it is kept covered here rather than dropped.
	quotedTitleAttrBlock: '{title="Say \\"hi\\""}\n::: details\nBody text.\n:::',
};

test('the wp-carve shell keeps an untouched source envelope exact', async () => {
	// The input has to be a construct the serializer NORMALIZES, or the second
	// assertion is vacuous and the first proves nothing: if editing produced the
	// source back anyway, an envelope that returned it would be indistinguishable
	// from having no envelope at all.
	//
	// The writer normalizes the extra heading space. An untouched visual editor
	// still returns the author's exact source through its envelope.
	const source = '#  Heading\n';
	const el = document.createElement('div');
	document.body.appendChild(el);
	const { initVisualEditor } = await import('../../assets/js/tiptap/visual-editor.js');
	const editor = await initVisualEditor(el, source);
	assert.equal(editor.getCarve(), source);
	assert.notEqual(editor.getEditableCarve(), source, 'the approval gate must see rich-mapping drift');
	editor.destroy();
	el.remove();
});

test('GFM table separator spelling survives an unedited document', () => {
	const source = '| A | B |\n|---|---|\n| 1 | 2 |';
	assert.equal(serializeToCarve(carveToProseMirror(source, { engine: carve }), { engine: carve, source }), source);
});

for (const [name, source] of Object.entries(CASES)) {
	test(`round-trips: ${name}`, () => {
		const before = normHtml(carveToHtml(source));
		const after = normHtml(carveToHtml(roundTrip(source)));
		assert.equal(after, before, `render changed on round-trip\n  carve: ${JSON.stringify(source)}\n  serialized: ${JSON.stringify(roundTrip(source))}`);
	});
}

test('a rule inserted in the visual editor is written as a thematic break', () => {
	const doc = { type: 'doc', content: [
		{ type: 'paragraph', content: [ { type: 'text', text: 'Above.' } ] },
		{ type: 'horizontalRule' },
		{ type: 'paragraph', content: [ { type: 'text', text: 'Below.' } ] },
	] };
	const written = serializeToCarve(doc, { engine: carve });
	assert.deepEqual(carve.parse(written).children.map((node) => node.type), ['paragraph', 'thematic_break', 'paragraph']);
	assert.match(written, /^Above\.\n\n(\*\*\*|---)\n\nBelow\.\n$/);
});

test('braced cell alignment keeps its braced spelling through the visual editor', () => {
	const source = '|={<} Item |={>} Price |\n| Tea | 3.50 |\n| Cake |{~} n/a |';
	const out = roundTrip(source);
	assert.equal(normHtml(carveToHtml(out)), normHtml(carveToHtml(source)));
	assert.doesNotMatch(out, /\|=?[<>~]/, `deprecated alignment prefix written: ${JSON.stringify(out)}`);
});
