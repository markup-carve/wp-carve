// The browser side of src/GeneratedIds.php: one part's prefix goes on the ids
// the engine generates (footnotes, tabs, code groups) and on references to
// them. Heading ids and authored ids keep their name, so that links between
// blocks and anchors still work.

const NAMED = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'" }

function decode(value) {
  return value.replace(/&(?:#(\d+)|#x([\da-f]+)|(amp|lt|gt|quot|apos));/gi, (match, decimal, hex, name) =>
    name ? NAMED[name.toLowerCase()] : String.fromCodePoint(parseInt(decimal ?? hex, decimal ? 10 : 16)))
}

function keptIds(tree) {
  const kept = new Set()
  const visit = (value) => {
    if (Array.isArray(value)) {
      value.forEach(visit)
    } else if (value && typeof value === 'object') {
      if (value.attrs?.id) kept.add(value.attrs.id)
      if (value.type === 'heading' && value.generatedId) kept.add(value.generatedId)
      Object.values(value).forEach(visit)
    }
  }
  visit(tree)
  return kept
}

// `tree` is the parsed source, `render` renders that source with the engine's `idPrefix` option set to its argument.
export function prefixGeneratedIds(tree, prefix, render) {
  const token = `wpcarve-${crypto.getRandomValues(new Uint32Array(4)).join('-')}-`
  const kept = keptIds(tree)
  const html = render(token)
  const generated = new Set()
  for (const [, id] of html.matchAll(new RegExp(` id="${token}([^"]*)"`, 'g'))) {
    if (!kept.has(decode(id))) generated.add(id)
  }
  return html
    .replace(new RegExp(` ([a-zA-Z-]+)="([^"]*${token}[^"]*)"`, 'g'), (match, name, value) => {
      const mapped = value.replace(new RegExp(`${token}([^\\s]*)`, 'g'), (reference, id) =>
        (name === 'name' || generated.has(id) ? prefix : '') + id)
      return ` ${name}="${mapped}"`
    })
    .replaceAll(token, '')
}
