import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { Alert, Badge, Button } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'

// "Who should take this?" for the people who route tickets. The server ranks the staff by plain rules; nothing is
// assigned until one of the buttons is pressed, and the pickers above still work as before.
export function AssigneeSuggestion({ ticket, onAssign }) {
  const [answer, setAnswer] = useState(null)
  const [error, setError] = useState(null)
  const [loading, setLoading] = useState(false)

  async function ask() {
    if (loading) return
    setLoading(true)
    setError(null)
    try {
      setAnswer(await authService.suggestAssignee(ticket.ref))
    } catch (reason) {
      setAnswer(null)
      setError(reason)
    } finally {
      setLoading(false)
    }
  }

  const owner = ticket.assigned_to?.id
  const record = answer?.record

  return (
    <div className="sup-suggest">
      <Button type="button" variant="secondary" onClick={ask} loading={loading} loadingText="Looking…">Suggest who should take this</Button>
      <ApiErrorMessage error={error} />
      {answer && (
        <div aria-live="polite">
          {answer.message && <Alert variant="info">{answer.message}</Alert>}
          <ol className="sup-suggest-list" aria-label="Suggested owners">
            {answer.suggestions.map((person, index) => (
              <li key={person.id}>
                <div className="sup-suggest-head">
                  <strong>{person.name}</strong>
                  {index === 0 && answer.clear && <Badge variant="green">Best match</Badge>}
                  <Button type="button" size="sm" variant={index === 0 ? 'primary' : 'secondary'} disabled={person.id === owner}
                    aria-label={`Make ${person.name} the owner`} onClick={() => onAssign({ assigned_to_id: person.id }, 'Owner changed.')}>
                    {person.id === owner ? 'Owner' : 'Make owner'}
                  </Button>
                </div>
                {person.warnings.length > 0 && <ul className="sup-suggest-warnings">{person.warnings.map((text) => <li key={text}>{text}</li>)}</ul>}
                <ul className="sup-suggest-reasons">{person.reasons.map((text) => <li key={text}>{text}</li>)}</ul>
              </li>
            ))}
          </ol>
          {answer.reviewer && !ticket.reviewer && (
            <div className="sup-suggest-head">
              <span>For the QA check: <strong>{answer.reviewer.name}</strong>{answer.reviewer.warnings.length > 0 && ` (${answer.reviewer.warnings.join(' ')})`}</span>
              <Button type="button" size="sm" variant="secondary" onClick={() => onAssign({ reviewer_id: answer.reviewer.id }, 'Reviewer changed.')}>Make reviewer</Button>
            </div>
          )}
          {answer.reviewer_message && <p className="ui-field-help">{answer.reviewer_message}</p>}
          {record?.decided > 0 && <p className="ui-field-help">First suggestion taken {record.accepted} of {record.decided} times so far.</p>}
        </div>
      )}
    </div>
  )
}
