import { useState } from 'react'
import { ApiErrorMessage } from '../auth/components/ApiErrorMessage'
import { Alert, Badge, Button, RelativeTime, Textarea } from '../../components/ui'
import './selfService.css'

const CHIPS = {
  open: ['Waiting for a reply', 'info'], needs_info: ['More information needed', 'danger'], approved: ['Approved', 'success'],
  refused: ['Refused', 'danger'], done: ['Done', 'slate'], cancelled: ['Withdrawn', 'slate'],
  observed: ['Observed', 'slate'], reminded: ['Reminder', 'warning'], flagged: ['Please explain', 'danger'], explained: ['Explained', 'info'],
  accepted: ['Accepted', 'success'], corrected: ['Corrected', 'success'], noticed: ['Notice issued', 'danger'], cleared: ['Cleared', 'slate'],
}

export function StatusChip({ status }) {
  const [label, variant] = CHIPS[status] ?? [status, 'slate']
  return <Badge variant={variant}>{label}</Badge>
}

/** The server's own reason, preferring the first field message. */
export function Problem({ error }) {
  if (!error) return null
  const first = Object.values(error.errors ?? {}).flat()[0]
  return first ? <Alert variant="error">{first}</Alert> : <ApiErrorMessage error={error} />
}

export function Thread({ messages, isMine, nameOf }) {
  if (!messages.length) return null
  return (
    <ol className="ss-thread" aria-label="Messages">
      {messages.map((message) => (
        <li key={message.id} className={isMine(message) ? 'is-mine' : undefined}>
          <strong>{nameOf(message)}</strong>
          <p>{message.body}</p>
          <small className="ss-muted"><RelativeTime date={message.created_at} /></small>
        </li>
      ))}
    </ol>
  )
}

export function FilePicker({ id, files, onChange, max = 3 }) {
  return (
    <div className="ss-files">
      <label htmlFor={id}>Attach files (PDF, JPG or PNG, up to {max})</label>
      <input id={id} type="file" multiple accept=".pdf,.jpg,.jpeg,.png" onChange={(event) => onChange(Array.from(event.target.files ?? []).slice(0, max))} />
      {files.length > 0 && <small className="ss-muted">{files.map((file) => file.name).join(', ')}</small>}
    </div>
  )
}

/** A one-box form: write, send, and the box empties only when it was accepted. */
export function WriteBox({ id, label, button, busy, onSend, minimum = 2, children }) {
  const [text, setText] = useState('')
  return (
    <form
      className="ui-form"
      onSubmit={async (event) => { event.preventDefault(); if (await onSend(text.trim())) setText('') }}
    >
      <Textarea id={id} label={label} rows={3} maxLength={5000} value={text} onChange={(event) => setText(event.target.value)} />
      {children}
      <div className="ss-actions"><Button type="submit" size="sm" loading={busy} loadingText="Sending…" disabled={text.trim().length < minimum}>{button}</Button></div>
    </form>
  )
}
