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
  // The phone check did not happen: try again, or carry on without it where the rule allows that.
  if (prompt.field === 'phone') {
    return (
      <Modal open onClose={() => !busy && onClose()} title="Confirm with your phone" footer={null}>
        <div className="att-form">
          <p role="alert">{prompt.message}</p>
          {prompt.mode === 'block' && <p className="att-muted">Attendance needs your approved phone. If it is not available, ask an administrator.</p>}
          <div className="att-form-actions">
            <Button type="button" variant="ghost" onClick={onClose} disabled={Boolean(busy)}>Cancel</Button>
            {prompt.mode !== 'block' && <Button type="button" variant="secondary" disabled={Boolean(busy)} onClick={() => onSubmit('skip')}>Continue without it</Button>}
            <Button type="button" loading={Boolean(busy)} loadingText="Waiting for your phone…" onClick={() => onSubmit('retry')}>Try again</Button>
          </div>
        </div>
      </Modal>
    )
  }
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

