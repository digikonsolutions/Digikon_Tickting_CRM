import { PlainText } from './PlainText'
import { parseStructuredText } from './parseStructuredText'

// Ticket text often arrives as "Label: value" lines (the service forms write it that way). Those lines are shown as
// an aligned list so they can be scanned; everything else stays ordinary text. `omit` drops fields that repeat
// something already on screen, e.g. { Service: 'Calendar / booking' }.
export function StructuredText({ text, omit = {}, empty = 'No description provided.', className = '' }) {
  const repeated = Object.entries(omit).map(([label, value]) => `${label}: ${value}`)
  const blocks = parseStructuredText(text)
    .map((block) => (block.type === 'fields'
      ? { ...block, fields: block.fields.filter((field) => omit[field.label] !== field.value) }
      : { ...block, text: block.text.split('\n').filter((line) => !repeated.includes(line.trim())).join('\n').trim() }))
    .filter((block) => (block.type === 'fields' ? block.fields.length > 0 : block.text !== ''))

  if (blocks.length === 0) return <p className={`ui-structured-empty ${className}`.trim()}>{empty}</p>

  return (
    <div className={`ui-structured ${className}`.trim()}>
      {blocks.map((block, index) => (block.type === 'fields'
        ? (
          <dl key={index}>
            {block.fields.map((field, position) => (
              <div key={position}><dt>{field.label}</dt><dd><PlainText text={field.value} /></dd></div>
            ))}
          </dl>
        )
        : <PlainText key={index} text={block.text} />))}
    </div>
  )
}
