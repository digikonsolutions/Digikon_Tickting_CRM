import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { Alert, Button, Card, Textarea } from '../../../components/ui'

/** On a day of approved leave: "I am working today" asks an administrator to take the day out of the leave. */
export function LeaveWork({ leave, onSent }) {
  const [open, setOpen] = useState(false)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)

  async function send(event) {
    event.preventDefault()
    setBusy(true)
    setError(null)
    try {
      await authService.askToWorkOnLeave(leave.id, note.trim())
      setOpen(false)
      onSent()
    } catch (failure) {
      setError(failure)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card title="You are on approved leave today">
      {leave.work_requested ? (
        <p className="att-muted">You asked to work today. You can check in once an administrator agrees.</p>
      ) : !open ? (
        <>
          <p className="att-muted">If you are working after all, ask for today to be taken out of your leave.</p>
          <div className="att-quick"><Button type="button" variant="secondary" onClick={() => setOpen(true)}>I am working today</Button></div>
        </>
      ) : (
        <form className="ui-form" onSubmit={send}>
          {error && <Alert variant="error">{Object.values(error.errors ?? {}).flat()[0] ?? error.message}</Alert>}
          <Textarea id="leave-work-note" label="Why are you working today?" rows={3} maxLength={500} value={note} onChange={(event) => setNote(event.target.value)} />
          <div className="att-quick">
            <Button type="submit" loading={busy} loadingText="Sending…" disabled={note.trim().length < 3}>Send request</Button>
            <Button type="button" variant="ghost" disabled={busy} onClick={() => setOpen(false)}>Cancel</Button>
          </div>
        </form>
      )}
    </Card>
  )
}
