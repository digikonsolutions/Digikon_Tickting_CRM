import { useCallback } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { Alert, Badge, Card, EmptyState, PageHeader, Spinner } from '../../../components/ui'
import { useAsync } from '../../../hooks/useAsync'

// The agencies that need a look, each with the plain reasons. Counted by rules: nothing here is a hidden score.
export function AdminAgencyHealthPage() {
  const load = useCallback(() => authService.getAgencyHealth(), [])
  const { data, error } = useAsync(load)

  return (
    <section className="page">
      <PageHeader eyebrow="Administration" title="Agency health" subtitle="Agencies with a reason to look at them. Serious reasons first. An agency with nothing wrong is not listed." />
      {error && <Alert variant="error">Could not load the list.</Alert>}
      {!data && !error && <Spinner label="Loading agencies" />}
      {data && data.agencies.length === 0 && <EmptyState title="All clear">No agency needs a look right now.</EmptyState>}
      {data && data.agencies.length > 0 && (
        <>
          <p className="ui-field-help" aria-live="polite">{data.counts.attention} need attention, {data.counts.watch} to watch.</p>
          <ul className="page-stack" aria-label="Agencies that need a look">
            {data.agencies.map((agency) => (
              <li key={agency.id}>
                <Card title={<Link to={`/admin/agencies/${agency.id}`}>{agency.name}</Link>}>
                  <p><Badge variant={agency.level === 'attention' ? 'danger' : 'warning'}>{agency.level === 'attention' ? 'Needs attention' : 'Watch'}</Badge></p>
                  <ul aria-label={`Reasons for ${agency.name}`}>
                    {agency.signals.map((signal) => <li key={signal.key}>{signal.text}</li>)}
                  </ul>
                </Card>
              </li>
            ))}
          </ul>
        </>
      )}
    </section>
  )
}
