import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Button } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { EmailToTickets } from './EmailToTickets'
import './ticketSuggestions.css'

const label = (value) => value[0].toUpperCase() + value.slice(1)

// "Help me fill this ticket": asks for one draft when pressed and shows it to be read first. Using it only fills the
// form. The button is not drawn at all unless the server offers the helper to this agency.
export function TicketDraftHelper({ title, description, hours, serviceType, onUse, onUseEmail }) {
  const loadStatus = useCallback(async () => (await authService.getTicketDraftStatus?.()) ?? { available: false }, [])
  const status = useAsync(loadStatus).data
  const [answer, setAnswer] = useState(null)
  const [error, setError] = useState(null)
  const [loading, setLoading] = useState(false)
  // The counts that came back with the latest draft; until then, the ones read when the form opened.
  const [used, setUsed] = useState(null)
  const usage = used ?? status?.usage ?? null
  const named = title.trim() !== ''

  if (!status?.available) return null

  async function ask() {
    if (loading || !named) return
    setLoading(true)
    setError(null)
    setAnswer(null)
    try {
      const result = await authService.draftTicket({ title: title.trim(), description: description.trim().slice(0, 5000), ...(serviceType ? { service_type: serviceType } : {}) })
      setAnswer(result)
      if (result.usage) setUsed(result.usage)
    } catch (reason) {
      setError(reason)
    } finally {
      setLoading(false)
    }
  }

  const draft = answer?.draft
  // Hours the person already typed are theirs: the estimate then only informs.
  const typed = String(hours ?? '').trim()
  return (
    <div className="tk-suggest">
      {onUseEmail && <EmailToTickets status={status} onUse={onUseEmail} />}
      <div className="tk-suggest-ask">
        <Button type="button" variant="secondary" onClick={ask} disabled={!named} loading={loading} loadingText="Writing…">Help me fill this ticket</Button>
        <p className="ui-field-help">{named ? 'Writes a draft for you to check. Never include passwords.' : 'Write a few words in the title first.'}</p>
      </div>
      <p className="ui-field-help">
        {status.test_mode
          ? 'Test mode: replies are samples made by simple rules, not by AI.'
          : 'Pressing the button sends the title, description and chosen service to Anthropic, an AI company. Leave out private personal details.'}
      </p>
      {usage && (
        <p className="tk-usage" role="status">
          {usage.paused
            ? 'AI help is paused for now. Please fill in the ticket yourself.'
            : `AI help today: ${usage.used} used, ${usage.left} left (limit ${usage.limit} a day).${usage.left === 0 ? ' It starts again tomorrow.' : ''}`}
        </p>
      )}
      <ApiErrorMessage error={error} />
      <div aria-live="polite">
        {answer?.message && <Alert variant="info">{answer.message}</Alert>}
        {answer?.reused && draft && <p className="ui-field-help">Saved answer from before: nothing was used.</p>}
        {draft && (
          <section className="tk-suggest-item" aria-label="Draft ticket">
            <div className="tk-suggest-head">
              <div>
                <strong>{draft.title}</strong>
                <span>{[draft.work_type_label, `${label(draft.priority)} priority`].filter(Boolean).join(' · ')}</span>
              </div>
              <Button type="button" size="sm" onClick={() => { onUse(draft, answer.draft_id); setAnswer(null) }}>Use this draft</Button>
              <Button type="button" size="sm" variant="secondary" onClick={() => setAnswer(null)}>Dismiss</Button>
            </div>
            <p className="tk-draft-text">{draft.description}</p>
            {draft.estimated_hours ? (
              <p className="tk-draft-text">
                <strong>Estimated time: {draft.estimated_hours} h.</strong> {draft.hours_reason}{' '}
                {typed === '' ? 'Check it before you create the ticket.' : `Your ${typed} h stays unless you change it.`}
              </p>
            ) : (
              <p className="tk-draft-text">No time estimate. Enter the hours yourself.</p>
            )}
            {draft.split_hint && <p className="tk-draft-text" role="note">{draft.split_hint}</p>}
            {draft.checklist.length > 0 && <ul className="tk-suggest-reasons" aria-label="Draft checklist">{draft.checklist.map((text) => <li key={text}>{text}</li>)}</ul>}
            {draft.questions.length > 0 && (
              <>
                <strong>Answer these in the description if you can</strong>
                <ul className="tk-suggest-reasons" aria-label="Missing details">{draft.questions.map((text) => <li key={text}>{text}</li>)}</ul>
              </>
            )}
          </section>
        )}
      </div>
    </div>
  )
}
