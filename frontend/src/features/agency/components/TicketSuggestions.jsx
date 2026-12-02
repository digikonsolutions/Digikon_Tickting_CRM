import { useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { Alert, Badge, Button } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import './ticketSuggestions.css'

const request = ({ title, description, hours, serviceType }) => ({
  title: title.trim(),
  description: description.trim().slice(0, 5000),
  ...(serviceType ? { service_type: serviceType } : {}),
  ...(Number(hours) > 0 ? { estimated_hours: Number(hours) } : {}),
})

// "Who should do this?" while a ticket is being written. The server ranks the open projects by plain rules; choosing one
// only fills the form. Nothing exists until the person presses Create ticket.
export function TicketSuggestions({ title, description, hours, serviceType, chosenProjectId, onUse, onAnswer }) {
  const [answer, setAnswer] = useState(null)
  const [error, setError] = useState(null)
  const [loading, setLoading] = useState(false)
  const current = request({ title, description, hours, serviceType })
  const outdated = answer !== null && answer.asked !== JSON.stringify(current)
  const named = current.title !== ''

  async function ask() {
    if (loading || !named) return
    setLoading(true)
    setError(null)
    try {
      const result = await authService.suggestTicketProject(current)
      setAnswer({ ...result, asked: JSON.stringify(current) })
      onAnswer?.(result)
    } catch (reason) {
      setAnswer(null)
      setError(reason)
    } finally {
      setLoading(false)
    }
  }

  return (
    <div className="tk-suggest">
      <div className="tk-suggest-ask">
        <Button type="button" variant="secondary" onClick={ask} disabled={!named} loading={loading} loadingText="Looking…">Suggest who should do this</Button>
        <p className="ui-field-help">{named ? 'Compares your open projects by topic, skills, free time and leave.' : 'Write a title first.'}</p>
      </div>
      <ApiErrorMessage error={error} />
      {answer && (
        <div aria-live="polite">
          {outdated && <p className="ui-field-help">You changed the ticket. Ask again to refresh these.</p>}
          {answer.message && <Alert variant="info">{answer.message}</Alert>}
          {answer.size_hint && <Alert variant="info">{answer.size_hint}</Alert>}
          {answer.similar?.length > 0 && (
            <Alert variant="warning">
              <strong>This may already be asked.</strong> Check these open tickets before you make another:
              <ul className="tk-suggest-similar" aria-label="Similar open tickets">
                {answer.similar.map((item) => (
                  <li key={item.link}><Link to={item.link}>{item.key ? `${item.key}: ${item.title}` : item.title}</Link></li>
                ))}
              </ul>
            </Alert>
          )}
          {answer.usual_hours && (
            <p className="ui-field-help" data-testid="usual-hours">
              {answer.usual_hours.source === 'agency'
                ? `Your finished ${answer.work_type?.label ?? 'tickets'} usually take about ${answer.usual_hours.hours} h (from ${answer.usual_hours.tickets} of your tickets).`
                : `Work like this usually takes about ${answer.usual_hours.hours} h.`}
            </p>
          )}
          <ol className="tk-suggest-list" aria-label="Suggested people and projects">
            {answer.suggestions.map((item, index) => {
              const chosen = String(item.project.id) === String(chosenProjectId)
              return (
                <li key={item.project.id} className={chosen ? 'tk-suggest-item is-chosen' : 'tk-suggest-item'}>
                  <div className="tk-suggest-head">
                    <div>
                      <strong>{item.employee.name}</strong>
                      <span>{item.project.title}</span>
                    </div>
                    {index === 0 && answer.clear && <Badge variant="green">Best match</Badge>}
                    <Button type="button" size="sm" variant={chosen ? 'primary' : 'secondary'} disabled={!item.can_create} aria-pressed={chosen}
                      aria-label={`Use ${item.employee.name}, ${item.project.title}`} onClick={() => onUse(item, answer)}>
                      {chosen ? 'Chosen' : 'Use this'}
                    </Button>
                  </div>
                  {item.warnings.length > 0 && <ul className="tk-suggest-warnings">{item.warnings.map((text) => <li key={text}>{text}</li>)}</ul>}
                  <ul className="tk-suggest-reasons">{item.reasons.map((text) => <li key={text}>{text}</li>)}</ul>
                </li>
              )
            })}
          </ol>
          {answer.record?.decided > 0 && <p className="ui-field-help">Your first suggestion was taken {answer.record.accepted} of {answer.record.decided} times so far.</p>}
        </div>
      )}
    </div>
  )
}
