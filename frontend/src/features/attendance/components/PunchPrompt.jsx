import { useState } from 'react'
import { Button, Modal, Textarea } from '../../../components/ui'

const COPY = {
  reason: { title: 'Why are you punching from here?', label: 'Reason', help: 'For example: visiting a client, working from the branch office. Your manager will see it.' },
  day_note: { title: 'Before you check out', label: 'Today in one or two lines', help: 'What did you finish, and is anything blocked?' },
}

/** Asks for the one thing the access rules need (a reason, or an end-of-day note), then lets the punch go through. */
export function PunchPrompt({ prompt, busy, onSubmit, onClose }) {
  const [text, setText] = useState('')
  const copy = COPY[prompt.field]
  // A very long day only needs a yes or a no.
  if (prompt.field === 'confirm_long_day') {
    return (
      <Modal open onClose={() => !busy && onClose()} title="Did you work until now?" footer={null}>
        <div className="att-form">
          <p>{prompt.message}</p>
          <div className="att-form-actions">
            <Button type="button" variant="secondary" onClick={onClose} disabled={Boolean(busy)}>Cancel</Button>
            <Button type="button" loading={Boolean(busy)} loadingText="Saving…" onClick={() => onSubmit(true)}>Yes, check me out now</Button>
          </div>
        </div>
      </Modal>
    )
  }
  return (
    <Modal open onClose={() => !busy && onClose()} title={copy.title} footer={null}>
      <form className="ui-form att-form" onSubmit={(event) => { event.preventDefault(); onSubmit(text.trim()) }}>
        <p className="att-muted">{prompt.message}</p>
        <Textarea id="punch-prompt" label={copy.label} required rows={3} maxLength={500} value={text} onChange={(event) => setText(event.target.value)} helperText={copy.help} autoFocus />
        <div className="att-form-actions">
          <Button type="button" variant="secondary" onClick={onClose} disabled={Boolean(busy)}>Cancel</Button>
          <Button type="submit" loading={Boolean(busy)} loadingText="Saving…" disabled={!text.trim()}>Continue</Button>
        </div>
      </form>
    </Modal>
  )
}

