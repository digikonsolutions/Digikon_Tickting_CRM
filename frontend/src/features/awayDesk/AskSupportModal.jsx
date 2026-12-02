import { useCallback, useState } from 'react'
import { authService, getErrorMessage } from '../../auth/authService'
import { Alert, Button, Input, Modal, Spinner, Textarea } from '../../components/ui'
import { useAsync } from '../../hooks/useAsync'

// "Ask support about this": the conversation becomes a support ticket of the owner's own agency. It starts as a draft the
// owner reads and changes; nothing is sent until Send, and the client is told only that their agency has asked for help.
export function AskSupportModal({ threadId, onClose, onSent }) {
  const load = useCallback(() => authService.getDeskSupportDraft(threadId), [threadId])
  const { data, error } = useAsync(load)
  const [edits, setEdits] = useState({})
  const [saving, setSaving] = useState(false)
  const [failed, setFailed] = useState(null)
  const values = { ...(data ?? {}), ...edits }
  const set = (field) => (event) => setEdits((current) => ({ ...current, [field]: event.target.type === 'checkbox' ? event.target.checked : event.target.value }))

  async function send(event) {
    event.preventDefault()
    if (saving) return
    setSaving(true)
    setFailed(null)
    try {
      const result = await authService.askSupportAboutDeskThread(threadId, {
        title: values.title.trim(), description: values.description.trim(), expected_result: values.expected_result.trim(), urgent: Boolean(values.urgent),
      })
      onSent(result)
    } catch (reason) {
      setFailed(getErrorMessage(reason))
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal open onClose={() => !saving && onClose()} title="Ask support about this">
      {error && <Alert variant="error">Could not prepare the request.</Alert>}
      {!data && !error && <Spinner label="Preparing the request" />}
      {data && (
        <form className="ui-form" onSubmit={send}>
          <p className="ui-field-help">Check what will be sent. Your client is told only that you have asked for help, with no promised time.</p>
          <Input id="ask-title" label="Subject" required maxLength={160} value={values.title} onChange={set('title')} />
          <Textarea id="ask-description" label="What happened" required rows={7} value={values.description} onChange={set('description')} helperText="Never add passwords or keys." />
          <Textarea id="ask-expected" label="What you need back" required rows={2} value={values.expected_result} onChange={set('expected_result')} />
          <label className="desk-check">
            <input type="checkbox" checked={Boolean(values.urgent)} onChange={set('urgent')} /> Something is broken for the client right now
          </label>
          {failed && <Alert variant="error">{failed}</Alert>}
          <div className="ui-form-actions">
            <Button type="button" variant="secondary" onClick={onClose} disabled={saving}>Cancel</Button>
            <Button type="submit" loading={saving} loadingText="Sending…" disabled={!values.title?.trim() || !values.description?.trim() || !values.expected_result?.trim()}>Send to support</Button>
          </div>
        </form>
      )}
    </Modal>
  )
}
