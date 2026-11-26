import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { Alert, Avatar, Button, Card, EmptyState, Icon, Pagination, RelativeTime, Select, Skeleton } from '../../../components/ui'
import { useAsync } from '../../../hooks/useAsync'
import { ACTIVITY_ICONS, describeActivity, EVENT_TYPES } from '../describeActivity'

// A project's own timeline only holds its ticket and project events.
const PROJECT_EVENT_TYPES = EVENT_TYPES.filter(([value]) => ['', 'ticket_status_changed', 'ticket_comment_added', 'project_status_changed'].includes(value))

// Paged list of recorded events for one employee, with an event-type filter. With `projectId` the same list
// is filtered to one project (Agency Owner -> Project Details) and headed by the employee's name and photo.
export function ActivityTimeline({ employeeId, range, scope = 'admin', projectId = null, title = 'Activity timeline' }) {
  const [eventType, setEventType] = useState('')
  const [page, setPage] = useState(1)
  const load = useCallback(
    () => (projectId
      ? authService.getProjectActivity(projectId, { eventType, page })
      : authService.getEmployeeActivity(employeeId, { ...range, eventType, page, scope })),
    [employeeId, range, eventType, page, scope, projectId],
  )
  const { data, error, isLoading, reload } = useAsync(load)
  const events = data?.events ?? []
  const pagination = data?.pagination ?? { current_page: page, last_page: 1, total: 0 }

  return (
    <Card title={title} description={`${pagination.total} event${pagination.total === 1 ? '' : 's'}${projectId ? ' on this project' : ' in this range'}.`}>
      {projectId && data?.employee && (
        <div className="activity-employee">
          <Avatar name={data.employee.name} src={data.employee.photo_url} size="md" />
          <strong>{data.employee.name}</strong>
        </div>
      )}
      <div className="activity-filter">
        <Select label="Event type" value={eventType} onChange={(event) => { setEventType(event.target.value); setPage(1) }}>
          {(projectId ? PROJECT_EVENT_TYPES : EVENT_TYPES).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </Select>
      </div>
      {error && (
        <Alert variant="error" title="Could not load activity">
          {error.message}
          <div className="ui-comments-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div>
        </Alert>
      )}
      {isLoading && !data && <Skeleton variant="row" />}
      {data && events.length === 0 && <EmptyState title="No activity">Nothing was recorded for these filters.</EmptyState>}
      {events.length > 0 && (
        <ol className="activity-list" aria-label="Employee activity">
          {events.map((event) => (
            <li key={event.id} className="activity-item">
              <span className="activity-icon" aria-hidden="true"><Icon name={ACTIVITY_ICONS[event.event_type] ?? 'info'} size={14} /></span>
              <div className="activity-main">
                <span className="activity-summary">
                  {describeActivity(event)}
                  {event.ticket && <> · <Link to={`/tickets/${event.ticket.key}`}>{event.ticket.key}</Link></>}
                </span>
                <span className="activity-meta">
                  <RelativeTime date={event.occurred_at} />
                  {event.ip_address && <> · {event.ip_address}</>}
                </span>
              </div>
            </li>
          ))}
        </ol>
      )}
      <Pagination page={pagination.current_page} lastPage={pagination.last_page} noun="event" loading={isLoading} onPrevious={() => setPage((value) => value - 1)} onNext={() => setPage((value) => value + 1)} />
    </Card>
  )
}
