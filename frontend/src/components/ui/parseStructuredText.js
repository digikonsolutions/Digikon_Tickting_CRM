// A short label (up to six words, no sentence punctuation), a colon, a space, then the value.
const FIELD = /^([A-Z][^:.!?\n]{0,39}):[ \t]+(\S.*)$/
const MAX_LABEL_WORDS = 6
// One "Note: ..." line is ordinary writing; two or more in a row are a filled-in form.
const MIN_FIELDS = 2

function toField(line) {
  const match = FIELD.exec(line)
  if (!match || match[1].trim().split(/\s+/).length > MAX_LABEL_WORDS) return null
  return { label: match[1].trim(), value: match[2].trim() }
}

/** Splits free text into blocks: runs of "Label: value" lines become fields, the rest stays text. */
export function parseStructuredText(value) {
  const rows = String(value ?? '').split(/\r?\n/).map((line) => ({ line, field: toField(line) }))
  const blocks = []
  let lines = []
  const flushLines = () => {
    const text = lines.join('\n').replace(/^\n+|\n+$/g, '')
    if (text.trim()) blocks.push({ type: 'text', text })
    lines = []
  }

  for (let start = 0; start < rows.length;) {
    let end = start
    while (end < rows.length && rows[end].field) end += 1
    if (end - start >= MIN_FIELDS) {
      flushLines()
      blocks.push({ type: 'fields', fields: rows.slice(start, end).map((row) => row.field) })
      start = end
    } else {
      lines.push(rows[start].line)
      start += 1
    }
  }
  flushLines()
  return blocks
}
