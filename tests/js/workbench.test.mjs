import test from 'node:test'
import assert from 'node:assert/strict'
import { parse } from '@markup-carve/carve'
import { analyzeDocument, bibliographyEntries, semanticChanges } from '../../assets/js/src/workbench.js'

globalThis.window ??= {}
const { lintCarve, toAstJson } = await import('../../assets/js/src/engine.js')
const engine = { parse, lintCarve, toAstJson }

test('builds an outline with source locations', () => {
	const result = analyzeDocument('# One\n\n## Two', engine)
	assert.deepEqual(result.outline, [
		{ level: 1, text: 'One', line: 1 },
		{ level: 2, text: 'Two', line: 3 },
	])
})

test('reports citations missing from both document and CSL bibliography', () => {
	const result = analyzeDocument('See :cite[known; missing].', engine, '[{"id":"known","title":"A"}]')
	assert.deepEqual(result.diagnostics.filter((d) => d.rule === 'unresolved-citation').map((d) => d.message), [
		'Citation “missing” has no in-document or CSL-JSON entry.',
	])
})

test('resolves citations defined in the references block and ignores code samples', () => {
	const source = 'See :cite[paper; other].\n\n```\n:cite[x]\n```\n\nHello [@name].\n\n::: references\n:: paper\n:  Paper\n:: other\n:  Other\n:::\n'
	const result = analyzeDocument(source, engine)
	assert.deepEqual(result.citations, ['paper', 'other'])
	assert.deepEqual(result.diagnostics.filter((d) => d.rule === 'unresolved-citation'), [])
})

test('citation keys follow the renderer', () => {
	const unresolved = (source) => analyzeDocument(source, engine).diagnostics
		.filter((d) => d.rule === 'unresolved-citation').map((d) => d.message.match(/“(.*)”/)[1])
	assert.deepEqual(unresolved(':cite[a]\n\n::: bibliography\n:: a\n:  A\n:::\n'), [])
	assert.deepEqual(unresolved(':cite[a; b]\n\n::: references\n:: a\n:: b\n:  Both\n:::\n'), [])
	assert.deepEqual(unresolved(':cite[a]\n\n::: references\n:: a\n:::\n'), ['a'])
	for (const typed of ['„q“', '«\u00a0q\u00a0»', '「q」']) {
		assert.deepEqual(unresolved(`:cite[${typed}]\n\n::: references\n:: "q"\n:  Q\n:::\n`), [], typed)
	}
	assert.deepEqual(unresolved(':cite[Smith(2020)]\n'), ['Smith(2020)'])
	assert.deepEqual(unresolved(':cite[a--b]\n'), ['a–b'])
	assert.deepEqual(unresolved(':cite[a]\n\n::: references\n:: a #b @c\n:  A\n:::\n'), ['a'])
	for (const silent of ['^[#tag]', ':index[#tag]', '{% note %}', '%% note']) {
		assert.deepEqual(unresolved(`:cite[a]\n\n::: references\n:: a ${silent}\n:  A\n:::\n`), [], silent)
	}
	assert.deepEqual(unresolved(':cite[a]\n\n::: references\n:: ![a](i.png) <https://example.com>\n:  A\n:::\n'), ['a'])
	assert.deepEqual(unresolved('::: references\n:: a\n:  See :cite[z]\n:::\n'), [])
})

test('validates CSL entry ids and detects duplicates', () => {
	assert.throws(() => bibliographyEntries('[{"title":"No id"}]'), /needs a non-empty string id/)
	assert.throws(() => bibliographyEntries('[{"id":"a"},{"id":"a"}]'), /Duplicate/)
})

test('produces structural rather than line-oriented changes', () => {
	const changes = semanticChanges('# Old', '# New', engine)
	assert.ok(changes.some((change) => change.type === 'text' || change.type === 'heading'))
})

test('keeps the severity the engine linter assigns and defaults the rest to warning', () => {
	const stub = {
		...engine,
		lintCarve: () => [
			{ line: 1, column: 1, rule: 'thematic-break-spelling', message: 'hint', severity: 'Hint' },
			{ line: 2, column: 1, rule: 'plain', message: 'plain' },
		],
	}
	const severities = analyzeDocument('Text', stub).diagnostics.map((d) => [d.rule, d.severity])
	assert.deepEqual(severities, [['thematic-break-spelling', 'Hint'], ['plain', 'warning']])
})

test('maps 0.2 lint diagnostics to lines and columns', () => {
	const findings = lintCarve('Intro.\n\n{#a}\nx\n\n{#a}\ny\n')
	const duplicate = findings.find((d) => d.rule === 'duplicate-id')
	assert.ok(duplicate, JSON.stringify(findings))
	assert.equal(duplicate.line, 6)
	// The range covers the id itself, after `{`.
	assert.equal(duplicate.column, 2)
})

test('columns count characters after non-ASCII text on earlier lines', () => {
	const findings = lintCarve('🌳 Größe\n\n🌳 <b>x</b>\n').filter((d) => d.rule === 'bare-html-tag')
	assert.deepEqual(findings.map((d) => [d.line, d.column])[0], [3, 4])
})

test('the slash of a closing carve tag is no unclosed emphasis', () => {
	const findings = lintCarve('🌳 [carve]a[/carve]\n\nb [carve]c[/carve] and /d e\n')
	assert.deepEqual(findings.map((d) => [d.line, d.column, d.rule]), [[3, 24, 'unclosed-inline-emphasis']])
})

test('nextpage gets a hint outside a code fence', () => {
	const findings = lintCarve('First.\n\n<!--nextpage-->\n\n```carve\n<!--nextpage-->\n```\n')
	const hints = findings.filter((d) => d.rule === 'nextpage-portability')
	assert.deepEqual(hints.map((d) => [d.line, d.column, d.severity]), [[3, 1, 'hint']])
})

test('the host tree diff names added and changed blocks', () => {
	const changes = semanticChanges('Para.\n', 'Para two.\n\nMore.\n', engine)
	assert.deepEqual(changes.map((c) => [c.kind, c.type]), [['changed', 'paragraph'], ['added', 'paragraph']])
})

test('reports a 0.2 :cite[] key missing from the bibliography', () => {
	const result = analyzeDocument('Intro.\n\nSee :cite[known] and :cite[gone].', engine, '[{"id":"known","title":"A"}]')
	const missing = result.diagnostics.filter((d) => d.rule === 'unresolved-citation')
	assert.deepEqual(missing.map((d) => [d.line, d.message]), [[3, 'Citation “gone” has no in-document or CSL-JSON entry.']])
})

test('lint rules from the lint_rules setting turn a style check on and a default check off', () => {
	const source = '# One\n\n== Two\n'
	assert.ok(!lintCarve(source).some((d) => d.rule === 'heading-marker-mixed'))
	assert.ok(lintCarve(source, { 'heading-marker-mixed': 'on' }).some((d) => d.rule === 'heading-marker-mixed'))
	assert.deepEqual(lintCarve(source, {}), lintCarve(source))
	const html = 'Text <b>x</b> here.\n'
	assert.ok(lintCarve(html).some((d) => d.rule === 'bare-html-tag'))
	assert.ok(!lintCarve(html, { 'bare-html-tag': 'off' }).some((d) => d.rule === 'bare-html-tag'))
})
