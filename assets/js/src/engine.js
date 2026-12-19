// In-browser Carve 0.2 engine for instant editor preview and the workbench.
// Bundled by `npm run build` into ../vendor/carve.js (IIFE), exposing
// `window.wpCarveEngine.carveToHtml`. The plugin loads it before the editor
// script; when it is absent the editor falls back to the REST endpoint.
import { render, lint, parse, encodeTree, stringOffsetOfByte } from '@markup-carve/carve'
import { codeGroup, details, imgFence, listTable, semanticSpan, smartQuotes, spoiler, tabNormalize, tabs } from '@markup-carve/carve/extensions'
import { analyzeDocument, semanticChanges } from './workbench.js'

// The content extensions by the names of WpCarve\Extensions::CATALOG, so the
// preview registers what the server render registers.
const EXTENSIONS = {
  tabs,
  details,
  spoiler,
  codeGroup,
  listTable,
  // The server registers the `img` fence only.
  imgFence: () => {
    const bundle = imgFence()
    return {
      extensions: bundle.extensions.filter((d) => d.name === 'carve.imgFence.img'),
      renderers: { 'carve.imgFence.img': bundle.renderers['carve.imgFence.img'] },
    }
  },
  semanticSpan,
}

export const EXTENSION_NAMES = Object.keys(EXTENSIONS)

// The preview matches the PHP post render: heading ids on the headings
// (`sections: false`), and the typography settings the block passes in.
// Settings-dependent extras (TOC, permalinks, heading shift) stay server-side.
export function renderOptions(settings = {}) {
  const names = Array.isArray(settings.extensions) ? settings.extensions : EXTENSION_NAMES
  const bundles = names.filter((name) => Object.hasOwn(EXTENSIONS, name)).map((name) => EXTENSIONS[name]())
  const smart = settings.smartTypography ?? true
  if (smart && settings.smartQuotes && settings.quoteLocale) {
    bundles.push(smartQuotes({ locale: String(settings.quoteLocale) }))
  }
  if (Number.isInteger(settings.tabWidth)) {
    bundles.push(tabNormalize({ width: settings.tabWidth }))
  }
  const options = {
    sections: false,
    smartTypography: Boolean(smart),
    extensions: bundles.flatMap((b) => b.extensions),
    renderers: Object.assign({}, ...bundles.map((b) => b.renderers)),
  }
  if (settings.softBreak === 'space' || settings.softBreak === 'br') {
    options.softBreak = settings.softBreak
  }
  return { options, transforms: [] }
}

export function carveToHtml(source, settings) {
  const { options } = renderOptions(settings)
  return render(String(source ?? ''), options)
}

function position(source, byte) {
  const before = source.slice(0, stringOffsetOfByte(source, byte))
  const lines = before.split('\n')
  return { line: lines.length, column: lines[lines.length - 1].length + 1 }
}

// `rules` is the site's `lint_rules` setting as `{ id: 'on' | 'off' }`.
export function lintCarve(source, rules) {
  source = String(source ?? '')
  const options = rules && typeof rules === 'object' && Object.keys(rules).length ? { rules } : undefined
  const findings = lint(source, options).filter((d) => {
    if (d.code !== 'html-comment-renders-as-text' || !d.range) return true
    const start = stringOffsetOfByte(source, d.range.startOffset)
    const lineStart = source.lastIndexOf('\n', start - 1) + 1
    const lineEnd = source.indexOf('\n', start)
    return source.slice(lineStart, lineEnd < 0 ? undefined : lineEnd) !== '<!--nextpage-->'
  }).map((d) => ({
    ...(d.range && !d.file ? position(source, d.range.startOffset) : { line: 1, column: 1 }),
    rule: d.code,
    message: d.message,
    severity: d.severity,
  }))
  if (source.includes('<!--nextpage-->')) {
    const visit = (node) => {
      if (node.type === 'paragraph' && node.pos) {
        const start = stringOffsetOfByte(source, node.pos.startOffset)
        const end = stringOffsetOfByte(source, node.pos.endOffset)
        const text = source.slice(start, end)
        for (const match of text.matchAll(/^<!--nextpage-->$/gm)) {
          const before = source.slice(0, start + match.index)
          findings.push({
            line: before.split('\n').length,
            column: 1,
            rule: 'nextpage-portability',
            message: '<!--nextpage--> renders as text outside WordPress. Use {.page-break} above *** for a portable break; enable page splitting in settings for web pagination.',
            severity: 'hint',
          })
        }
      }
      for (const child of node.children ?? []) visit(child)
    }
    visit(parse(source))
  }
  return findings.sort((a, b) => a.line - b.line || a.column - b.column)
}

export function toAstJson(tree) {
  return JSON.parse(encodeTree(tree))
}

window.wpCarveEngine = {
  lintCarve: (source, rules = window.wpCarve?.lintRules) => lintCarve(source, rules),
  parse: (source) => parse(String(source ?? '')),
  toAstJson,
  analyzeDocument(source, bibliography = '') {
    return analyzeDocument(String(source ?? ''), window.wpCarveEngine, bibliography)
  },
  semanticChanges(before, after) {
    return semanticChanges(String(before ?? ''), String(after ?? ''), window.wpCarveEngine)
  },
  // `settings`: the enabled extension names and typography settings the
  // plugin localizes as `wpCarve.preview`; all extensions when omitted.
  carveToHtml,
  extensionNames: EXTENSION_NAMES,
}
