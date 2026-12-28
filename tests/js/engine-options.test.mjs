import { test } from 'node:test'
import assert from 'node:assert/strict'
globalThis.window ??= {}
const { renderOptions, carveToHtml } = await import('../../assets/js/src/engine.js')

test('smart typography is on when the settings do not say otherwise', () => {
  assert.equal(renderOptions({}).options.smartTypography, true)
})

test('smart typography follows the smartTypography setting', () => {
  assert.equal(renderOptions({ smartTypography: false, smartQuotes: true, quoteLocale: 'de' }).options.smartTypography, false)
})

test('two previews of one page have their own radio names, and links in each still resolve', () => {
  const source = '= Some title\n\n[up](#Some-title) and </#Some title>.^[note]\n\n::: code-group\n``` js [A]\none\n```\n``` php [B]\ntwo\n```\n:::\n'
  const names = ['block-1-', 'block-2-'].map((idPrefix) => {
    const html = carveToHtml(source, { idPrefix })
    const ids = new Set([...html.matchAll(/ id="([^"]*)"/g)].map((m) => m[1]))
    const targets = [...html.matchAll(/ (?:for|href)="#?([^"]*)"/g)].map((m) => m[1])
    assert.ok(targets.length >= 4, html)
    for (const target of targets) assert.ok(ids.has(target), `${target} in ${html}`)
    return html.match(/ name="([^"]*)"/)[1]
  })
  assert.deepEqual(names, ['block-1-codegroup-1', 'block-2-codegroup-1'])
})
