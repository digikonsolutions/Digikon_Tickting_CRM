import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Button, Card, Textarea } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { AVAILABILITY, DEPARTMENTS, EMPLOYMENT_STATUSES, EMPLOYMENT_TYPES, labelOf } from './employeeForm'
import '../../agency/components/ticketSuggestions.css'

const LABELS = {
  name: 'Name', email: 'Email', personal_email: 'Personal email', phone: 'Phone', whatsapp: 'WhatsApp', city: 'City', headline: 'Headline',
  department: 'Department', employment_type: 'Employment type', employment_status: 'Employment status', availability: 'Availability',
  join_date: 'Join date', probation_end_date: 'Probation ends', contract_end_date: 'Contract ends', weekly_capacity_hours: 'Hours a week', skills: 'Skills',
}
const OPTIONS = { department: DEPARTMENTS, employment_type: EMPLOYMENT_TYPES, employment_status: EMPLOYMENT_STATUSES, availability: AVAILABILITY }

function shown(key, value) {
  if (key === 'skills') return value.map((skill) => `${skill.name} (${skill.level})`).join(', ')
  return OPTIONS[key] ? labelOf(OPTIONS[key], value) : String(value)
}

// "Describe the new employee": shows what was understood, and only on "Use these details" fills the form below. The
// employee is created by the form's own button. Not drawn unless the server offers it.
export function EmployeeAssistant({ onUse }) {
  const status = useAsync(useCallback(async () => (await authService.getEmployeeAssistantStatus?.()) ?? { available: false }, [])).data
  const [prompt, setPrompt] = useState('')
  const [answer, setAnswer] = useState(null)
  const [error, setError] = useState(null)
  const [loading, setLoading] = useState(false)
  const [filled, setFilled] = useState(false)
  // The counts that came back with the latest reply; until then, the ones read when the page opened.
  const [used, setUsed] = useState(null)
  const usage = used ?? status?.usage ?? null

  if (!status?.available) return null

  async function ask() {
    if (loading || prompt.trim() === '') return
    setLoading(true)
    setError(null)
    setAnswer(null)
    setFilled(false)
    try {
      const result = await authService.askEmployeeAssistant(prompt.trim())
      setAnswer(result)
      if (result.usage) setUsed(result.usage)
    } catch (reason) {
      setError(reason)
    } finally {
      setLoading(false)
    }
  }

  const found = Object.entries(answer?.fields ?? {}).filter(([key]) => LABELS[key])

  return (
    <Card title="Describe the new employee">
      <div className="tk-suggest">
        <Textarea
          label="Who are you adding?" rows={3} maxLength={2000} value={prompt} onChange={(event) => setPrompt(event.target.value)}
          placeholder="Add Sara Khan, sara@example.com, UI designer in design, full time, starting Monday. Skills: Figma, Webflow."
          helperText="Never include passwords, CNIC, bank or pay details: type those on the form yourself."
          error={error?.errors?.prompt?.[0]}
        />
        <div className="tk-suggest-ask">
          <Button type="button" variant="secondary" onClick={ask} disabled={prompt.trim() === ''} loading={loading} loadingText="Reading…">Prepare the form</Button>
        </div>
        <p className="ui-field-help">
          {status.test_mode
            ? 'Test mode: replies are samples made by simple rules, not by AI.'
            : 'Pressing the button sends your description to Anthropic, an AI company. Email addresses and phone numbers are taken out first.'}
        </p>
        {usage && <p className="tk-usage" role="status">{usage.paused ? 'AI help is paused for now.' : `AI help today: ${usage.used} used, ${usage.left} left (limit ${usage.limit} a day).`}</p>}
        {!error?.errors?.prompt && <ApiErrorMessage error={error} />}
        <div aria-live="polite">
          {filled && <Alert variant="success">The form below is filled in. Check every tab, then press Create employee. Nothing has been created yet.</Alert>}
          {answer?.message && <Alert variant="info">{answer.message}</Alert>}
          {answer?.fields && (
            <section className="tk-suggest-item" aria-label="What was understood">
              {found.length === 0 && <p className="tk-draft-text">No details were found. Say the name and email at least.</p>}
              {found.map(([key, value]) => <p key={key} className="tk-draft-text"><strong>{LABELS[key]}:</strong> {shown(key, value)}</p>)}
              {answer.missing.length > 0 && <p className="tk-draft-text" role="note">Still needed: {answer.missing.map((key) => LABELS[key].toLowerCase()).join(' and ')}.</p>}
              {answer.problems.length > 0 && <ul className="tk-suggest-warnings" aria-label="Problems">{answer.problems.map((text) => <li key={text}>{text}</li>)}</ul>}
              {answer.questions.length > 0 && <ul className="tk-suggest-reasons" aria-label="Questions">{answer.questions.map((text) => <li key={text}>{text}</li>)}</ul>}
              <div className="tk-suggest-ask">
                {found.length > 0 && <Button type="button" size="sm" onClick={() => { onUse(answer.fields); setAnswer(null); setFilled(true) }}>Use these details</Button>}
                <Button type="button" size="sm" variant="secondary" onClick={() => setAnswer(null)}>Dismiss</Button>
              </div>
            </section>
          )}
        </div>
      </div>
    </Card>
  )
}
