import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { Alert, Button, Textarea } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import './ticketSuggestions.css'

const MAX = 6000

// "Paste an email, get the work": a client's email becomes ticket drafts to read. Using one only fills the title and
// description; the project, hours and everything else are still chosen, and nothing exists until Create ticket. Not drawn at
// all unless the server offers it to this agency.
export function EmailToTickets({ status, onUse }) {
  const [text, setText] = useState('')
  const [answer, setAnswer] = useState(null)
  const [error, setError] = useState(null)
  const [loading, setLoading] = useState(false)
  const [used, setUsed] = useState(null)
  const usage = used ?? status?.usage ?? null

  if (!status?.email) return null

  async function ask() {
    if (loading || text.trim().length < 10) return
    setLoading(true)
    setError(null)
    setAnswer(null)
    try {
      const result = await authService.ticketsFromEmail(text.trim())
      setAnswer(result)
      if (result.usage) setUsed(result.usage)
    } catch (reason) {
      setError(reason)
    } finally {
      setLoading(false)
    }
  }

  return (
    <details className="tk-suggest tk-email">
      <summary>Paste a client's email</summary>
      <Textarea id="ticket-email" label="Email or message" rows={5} maxLength={MAX} value={text} onChange={(event) => setText(event.target.value)}
        helperText="Pressing the button sends this text to Anthropic, an AI company. Leave out passwords and private personal details." />
      <div className="tk-suggest-ask">
        <Button type="button" variant="secondary" onClick={ask} disabled={text.trim().length < 10} loading={loading} loadingText="Reading…">Turn it into tickets</Button>
        {usage && <span className="tk-usage" role="status">{usage.paused ? 'AI help is paused for now.' : `AI help today: ${usage.used} used, ${usage.left} left.`}</span>}
      </div>
      <ApiErrorMessage error={error} />
      <div aria-live="polite">
        {answer?.message && <Alert variant="info">{answer.message}</Alert>}
        {answer?.reused && answer.tickets.length > 0 && <p className="ui-field-help">Saved answer from before: nothing was used.</p>}
        {answer?.left_out?.length > 0 && (
          <Alert variant="warning">
            <strong>Not turned into tickets:</strong>
            <ul aria-label="Left out of the tickets">{answer.left_out.map((item) => <li key={item}>{item}</li>)}</ul>
            Paste those on their own, or write them yourself, so nothing is forgotten.
          </Alert>
        )}
        {answer?.tickets?.length > 0 && (
          <ol className="tk-suggest-list" aria-label="Tickets found in the email">
            {answer.tickets.map((ticket) => (
              <li key={ticket.title} className="tk-suggest-item">
                <div className="tk-suggest-head">
                  <div><strong>{ticket.title}</strong><span>{ticket.description}</span></div>
                  <Button type="button" size="sm" aria-label={`Use: ${ticket.title}`} onClick={() => onUse(ticket)}>Use this</Button>
                </div>
              </li>
            ))}
          </ol>
        )}
      </div>
    </details>
  )
}
