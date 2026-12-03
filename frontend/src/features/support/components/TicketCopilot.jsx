import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { Alert, Button, Card, CopyButton } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'

// The support copilot for our own staff: a short summary of the conversation, or a draft reply to read and use. It reads the
// ticket's text and public messages only, never internal notes, and sends nothing: the person copies the draft and posts it.
export function TicketCopilot({ ticketRef }) {
  const [busy, setBusy] = useState(null)
  const [result, setResult] = useState(null)
  const [error, setError] = useState(null)

  async function run(mode) {
    if (busy) return
    setBusy(mode)
    setError(null)
    setResult(null)
    try {
      setResult({ mode, ...(await authService.askTicketCopilot(ticketRef, mode)) })
    } catch (reason) {
      setError(reason)
    } finally {
      setBusy(null)
    }
  }

  return (
    <Card title="Copilot" description="Reads this ticket and its public messages. Internal notes are never sent.">
      <div className="sup-copilot-actions">
        <Button type="button" size="sm" variant="secondary" loading={busy === 'summary'} loadingText="Reading…" disabled={busy === 'reply'} onClick={() => run('summary')}>Summarise</Button>
        <Button type="button" size="sm" variant="secondary" loading={busy === 'reply'} loadingText="Writing…" disabled={busy === 'summary'} onClick={() => run('reply')}>Suggest a reply</Button>
      </div>
      <ApiErrorMessage error={error} />
      <div aria-live="polite">
        {result?.message && <Alert variant="info">{result.message}</Alert>}
        {result?.text && (
          <div className="sup-copilot-result">
            <p><strong>{result.mode === 'summary' ? 'Summary' : 'Draft reply'}</strong>{result.reused ? ' (saved answer, nothing used)' : ''}</p>
            <p className="sup-copilot-text">{result.text}</p>
            <CopyButton value={result.text} label={result.mode === 'summary' ? 'Copy summary' : 'Copy reply'} />
            {result.mode === 'reply' && <p className="ui-field-help">Read it and change it before you post it. It is not sent for you.</p>}
          </div>
        )}
      </div>
    </Card>
  )
}
