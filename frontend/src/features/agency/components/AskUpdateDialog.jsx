import { useCallback, useState } from 'react'
import { authService, getErrorMessage } from '../../../auth/authService'
import { Alert, Button, Icon, Modal, Textarea } from '../../../components/ui'
import { useAsync } from '../../../hooks/useAsync'

const LIMIT = 400

/**
 * "Ask for an update": the owner reads the note first, can change it, and only then sends it. What is on screen when
 * they press Send is exactly what the employee receives. If they chose AI wording, a button offers an AI draft to edit.
 */
export function AskUpdateDialog({ target, onClose, onSent }) {
  const action = target?.action
  const suggested = action?.note ?? ''
  const name = action?.to_name ?? 'the employee'
  const [text, setText] = useState(suggested)
  const [sending, setSending] = useState(false)
  const [drafting, setDrafting] = useState(false)
  const [error, setError] = useState('')
  const loadSettings = useCallback(() => (target ? authService.getProjectAutomation() : Promise.resolve(null)), [target])
  const settings = useAsync(loadSettings).data
  // The owner has one switch for projects and one for tickets; the button only appears if the one that applies is on.
  const canDraft = Boolean((target?.ticketId ? settings?.ticket_ai_notes : settings?.ai_notes) && settings?.ai_available)

  async function send() {
    setSending(true)
    setError('')
    try {
      const result = target.ticketId
        ? await authService.applyTicketAction(target.ticketId, 'ask_update', text.trim())
        : await authService.applyProjectAction(target.projectId, 'ask_update', text.trim())
      onSent(result)
    } catch (reason) {
      setError(reason?.errors?.note?.[0] ?? getErrorMessage(reason))
    } finally {
      setSending(false)
    }
  }

  async function draft() {
    setDrafting(true)
    setError('')
    try {
      const result = target.ticketId ? await authService.draftTicketNote(target.ticketId) : await authService.draftProjectNote(target.projectId)
      setText(result.note)
    } catch (reason) {
      setError(getErrorMessage(reason))
    } finally {
      setDrafting(false)
    }
  }

  return (
    <Modal
      open={Boolean(target)}
      onClose={onClose}
      title={`Ask ${name} for an update`}
      footer={(
        <>
          <Button type="button" variant="secondary" onClick={onClose} disabled={sending}>Cancel</Button>
          <Button type="button" onClick={send} loading={sending} loadingText="Sending…" disabled={text.trim() === ''}>Send note</Button>
        </>
      )}
    >
      <div className="aud">
        <p className="aud-lead">
          {target?.title && <strong>{target.title}</strong>}
          This note goes to {name} in their app inbox, and by email if they have email on. Read it, change it if you like, then send it.
        </p>
        <Textarea
          label="Note"
          rows={5}
          maxLength={LIMIT}
          value={text}
          onChange={(event) => setText(event.target.value)}
          helperText={`${text.length}/${LIMIT} characters. Do not include passwords or keys.`}
        />
        <div className="aud-tools">
          {text !== suggested && <Button type="button" size="sm" variant="ghost" onClick={() => setText(suggested)}>Use the suggested note</Button>}
          {canDraft && (
            <Button type="button" size="sm" variant="secondary" onClick={draft} loading={drafting} loadingText="Writing…">
              <Icon name="sparkle" size={14} /> Suggest wording with AI
            </Button>
          )}
        </div>
        {error && <Alert variant="error">{error}</Alert>}
      </div>
    </Modal>
  )
}
