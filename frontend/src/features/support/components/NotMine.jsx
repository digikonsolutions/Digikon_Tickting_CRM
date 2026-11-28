import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { Alert, Button, Modal, Textarea } from '../../../components/ui'

/** "Not mine": the owner sends the ticket back to the administrators, saying why. */
export function NotMine({ ticketRef, onDone }) {
  const [open, setOpen] = useState(false)
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)

  async function send() {
    setBusy(true)
    setError(null)
    try {
      await authService.returnStaffTicket(ticketRef, reason.trim())
      setOpen(false)
      onDone()
    } catch (failure) {
      setError(failure)
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <Button type="button" size="sm" variant="ghost" onClick={() => setOpen(true)}>Not mine…</Button>
      <Modal
        open={open}
        onClose={() => !busy && setOpen(false)}
        title="Send this ticket back?"
        footer={(
          <>
            <Button type="button" variant="secondary" disabled={busy} onClick={() => setOpen(false)}>Keep it</Button>
            <Button type="button" loading={busy} loadingText="Sending…" disabled={reason.trim().length < 5} onClick={send}>Send back</Button>
          </>
        )}
      >
        <p>It leaves your list and an administrator assigns it again. A running timer on it is stopped. The agency does not see your reason.</p>
        {error && <Alert variant="error">{Object.values(error.errors ?? {}).flat()[0] ?? error.message}</Alert>}
        <Textarea id="not-mine-reason" label="Why is it not yours?" rows={3} maxLength={1000} value={reason} onChange={(event) => setReason(event.target.value)} />
      </Modal>
    </>
  )
}
