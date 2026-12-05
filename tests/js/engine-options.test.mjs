import { test } from 'node:test'
import assert from 'node:assert/strict'
globalThis.window ??= {}
const { renderOptions } = await import('../../assets/js/src/engine.js')

test('smart typography is on when the settings do not say otherwise', () => {
  assert.equal(renderOptions({}).options.smartTypography, true)
})

test('smart typography follows the smartTypography setting', () => {
  assert.equal(renderOptions({ smartTypography: false, smartQuotes: true, quoteLocale: 'de' }).options.smartTypography, false)
})
