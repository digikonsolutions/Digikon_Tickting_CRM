import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { Alert, Badge, Card, EmptyState, PageHeader, Spinner } from '../../../components/ui'
import { useAsync } from '../../../hooks/useAsync'
import { appLocale } from '../../../lib/locale'

const FILTERS = [
  { key: 'all', label: 'All' },
  { key: 'down', label: 'Rated No' },
  { key: 'missed', label: 'Not understood' },
  { key: 'up', label: 'Rated Yes' },
]

// What people typed in the Ask panel and how the answers were rated. The weak ones are where the rules need a fix.
export function AdminAssistantLogPage() {
  const [filter, setFilter] = useState('down')
  const load = useCallback(() => authService.getAssistantTurns(filter), [filter])
  const { data, error } = useAsync(load)

  return (
    <section className="page">
      <PageHeader eyebrow="Administration" title="Assistant chat log" subtitle="Typed messages and their answers from the last 30 days. Passwords and keys are never kept." />
      {data && (
        <p className="ui-field-help" aria-live="polite">
          {data.counts.total} messages, {data.counts.missed} not understood, {data.counts.up} rated Yes, {data.counts.down} rated No.
        </p>
      )}
      <div role="group" aria-label="Show">
        {FILTERS.map((f) => (
          <button key={f.key} type="button" className={`ui-button ui-button-sm ${filter === f.key ? 'ui-button-primary' : 'ui-button-secondary'}`} aria-pressed={filter === f.key} onClick={() => setFilter(f.key)}>{f.label}</button>
        ))}
      </div>
      {error && <Alert variant="error">Could not load the log.</Alert>}
      {!data && !error && <Spinner label="Loading the log" />}
      {data && data.turns.length === 0 && <EmptyState title="Nothing here">No messages match this filter.</EmptyState>}
      {data && data.turns.length > 0 && (
        <ul className="page-stack" aria-label="Chat messages">
          {data.turns.map((turn) => (
            <li key={turn.id}>
              <Card title={turn.message ? `“${turn.message}”` : 'Message not kept (looked like a password or key)'}>
                <p>
                  {!turn.understood && <Badge variant="warning">Not understood</Badge>}{' '}
                  {turn.rating === 'down' && <Badge variant="danger">Rated No</Badge>}
                  {turn.rating === 'up' && <Badge variant="success">Rated Yes</Badge>}
                  {turn.used_ai && <Badge variant="info">Used AI</Badge>}
                </p>
                <p className="ui-field-help">
                  {turn.person ?? 'Someone'} ({turn.role}{turn.agency ? `, ${turn.agency}` : ''}) · {new Date(turn.at).toLocaleString(appLocale())}
                </p>
                <p>Answer: {turn.answer_title ?? 'none'}</p>
                {turn.comment && <p>Comment: {turn.comment}</p>}
              </Card>
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}
