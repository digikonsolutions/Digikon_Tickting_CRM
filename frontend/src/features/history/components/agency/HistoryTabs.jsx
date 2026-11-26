import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { Alert, Avatar, Button, Card, EmptyState, Icon, Input, Pagination, RelativeTime, Select, Skeleton } from '../../../../components/ui'
import { formatDate, pluralize } from '../../../../lib/format'
import { ACTIVITY_ICONS, describeActivity, EVENT_TYPES } from '../../../activity/describeActivity'
import { formatDuration, groupByDay } from '../../historyData'
import { SiteIcon } from '../SiteIcon'
import { SiteBars } from './SiteBars'
import { SnapshotWall } from './SnapshotWall'
import './workHistory.css'

const clock = (iso) => new Date(iso).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })

// One paged list of the history API, with its loading, error and paging states.
function usePaged(section, filters) {
  const key = JSON.stringify(filters)
  const [state, setState] = useState({ key, page: 1 })
  // A change of filters starts again from the first page.
  const page = state.key === key ? state.page : 1
  const load = useCallback(() => authService.getAgencyMonitoring(section, { ...JSON.parse(key), page }), [section, key, page])
  const result = useAsync(load)
  return { ...result, page, setPage: (next) => setState({ key, page: next }) }
}

function Paged({ result, noun, items, empty, children }) {
  const { data, error, isLoading, reload, page, setPage } = result
  return (
    <>
      {error && <Alert variant="error" title="Could not load this">{error.message}<div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div></Alert>}
      {isLoading && !data && <div role="status" aria-label="Loading history"><Skeleton variant="row" /><Skeleton variant="row" /><Skeleton variant="row" /></div>}
      {data && items.length === 0 && <EmptyState title={empty}>Try another period or employee.</EmptyState>}
      {items.length > 0 && children}
      {data?.pagination && data.pagination.last_page > 1 && (
        <Pagination page={page} lastPage={data.pagination.last_page} total={data.pagination.total} noun={noun} loading={isLoading} onPrevious={() => setPage(page - 1)} onNext={() => setPage(page + 1)} />
      )}
    </>
  )
}

const Day = ({ day, count, noun, children }) => (
  <section className="wh-day">
    <h3>{formatDate(day)} <span>{count} {pluralize(count, noun)}</span></h3>
    {children}
  </section>
)

export function BrowsingTab({ filters }) {
  const [typed, setTyped] = useState('')
  const [q, setQ] = useState('')
  const result = usePaged('browsing', { ...filters, q })
  const visits = result.data?.visits ?? []

  return (
    <div className="wh-stack">
      <form className="wh-search" role="search" onSubmit={(event) => { event.preventDefault(); setQ(typed.trim()) }}>
        <Input label="Search pages" type="search" placeholder="Website, page title or address" value={typed} onChange={(event) => { setTyped(event.target.value); if (!event.target.value) setQ('') }} />
        <Button type="submit" variant="secondary">Search</Button>
      </form>
      {result.data && visits.length > 0 && <Card title="Where the time went"><SiteBars sites={result.data.top_sites} /></Card>}
      <Paged result={result} noun="page visit" items={visits} empty="No browsing to show">
        <Card>
          {groupByDay(visits).map((group) => (
            <Day key={group.key} day={group.key} count={group.events.length} noun="visit">
              <ul className="wh-rows">
                {group.events.map((visit) => (
                  <li key={visit.id} className="wh-visit">
                    <time dateTime={visit.occurred_at}>{clock(visit.occurred_at)}</time>
                    <SiteIcon domain={visit.domain} size="sm" />
                    <span className="wh-main">
                      <a href={visit.url} target="_blank" rel="noopener noreferrer nofollow">{visit.title || visit.url}</a>
                      <small>{visit.domain}{visit.ticket ? ` · ${visit.ticket.key}` : visit.project ? ` · ${visit.project.title}` : ''}</small>
                    </span>
                    <span className="wh-who">{visit.employee.name}</span>
                    <span className="wh-duration">{formatDuration(visit.duration_seconds)}</span>
                  </li>
                ))}
              </ul>
            </Day>
          ))}
        </Card>
      </Paged>
    </div>
  )
}

export function SnapshotsTab({ filters }) {
  const result = usePaged('snapshots', filters)
  const snapshots = (result.data?.snapshots ?? []).map((item) => ({ ...item, occurred_at: item.captured_at }))

  return (
    <div className="wh-stack">
      <p className="wh-note"><Icon name="lock" size={15} /> Pictures of the browser tab in front, taken now and then in working hours. Each one you open is recorded.</p>
      <Paged result={result} noun="snapshot" items={snapshots} empty="No snapshots to show">
        <Card>
          {groupByDay(snapshots).map((group) => (
            <Day key={group.key} day={group.key} count={group.events.length} noun="snapshot">
              <SnapshotWall snapshots={group.events} label={`Snapshots on ${formatDate(group.key)}`} />
            </Day>
          ))}
        </Card>
      </Paged>
    </div>
  )
}

export function ActivityTab({ filters }) {
  const [type, setType] = useState('')
  const result = usePaged('activity', { ...filters, event_type: type })
  const events = result.data?.events ?? []

  return (
    <div className="wh-stack">
      <div className="wh-search">
        <Select label="Event type" value={type} onChange={(event) => setType(event.target.value)}>{EVENT_TYPES.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</Select>
      </div>
      <Paged result={result} noun="event" items={events} empty="No work activity to show">
        <Card>
          {groupByDay(events).map((group) => (
            <Day key={group.key} day={group.key} count={group.events.length} noun="event">
              <ul className="wh-rows">
                {group.events.map((event) => (
                  <li key={event.id} className="wh-event">
                    <time dateTime={event.occurred_at}>{clock(event.occurred_at)}</time>
                    <span className="wh-icon" aria-hidden="true"><Icon name={ACTIVITY_ICONS[event.event_type] ?? 'info'} size={14} /></span>
                    <span className="wh-main">
                      <span>{describeActivity(event)}</span>
                      {(event.ticket || event.project) && <small>{event.ticket ? <Link to={`/tickets/${event.ticket.key}`}>{event.ticket.key} · {event.ticket.title}</Link> : <Link to={`/agency/projects/${event.project.id}`}>{event.project.title}</Link>}</small>}
                    </span>
                    <span className="wh-who">{event.employee.name}</span>
                  </li>
                ))}
              </ul>
            </Day>
          ))}
        </Card>
      </Paged>
    </div>
  )
}

// The report: the period in five numbers, one line per employee, where the time went and the latest pictures.
export function ReportTab({ report }) {
  const { totals, employees } = report
  const stats = [
    ['Active time', formatDuration(totals.active_seconds)], ['Idle time', formatDuration(totals.idle_seconds)], ['Browsing time', formatDuration(totals.browsing_seconds)],
    ['Pages visited', totals.pages], ['Snapshots', totals.snapshots],
  ]

  return (
    <div className="wh-stack">
      <Card>
        <dl className="wh-totals">{stats.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}</dl>
      </Card>
      <Card title="By employee" description={`${formatDate(report.range.from)} to ${formatDate(report.range.to)}`}>
        <div className="wh-table-scroll">
          <table className="wh-table">
            <thead><tr><th scope="col">Employee</th><th scope="col">Active</th><th scope="col">Idle</th><th scope="col">Browsing</th><th scope="col">Pages</th><th scope="col">Snapshots</th><th scope="col">Last activity</th></tr></thead>
            <tbody>
              {employees.map((person) => (
                <tr key={person.id}>
                  <th scope="row"><span className="wh-person"><Avatar name={person.name} src={person.photo_url} size="sm" /><span>{person.name}{!person.shared_since && <small>Browsing and snapshots not available yet</small>}</span></span></th>
                  <td data-label="Active">{formatDuration(person.active_seconds)}</td>
                  <td data-label="Idle">{formatDuration(person.idle_seconds)}</td>
                  <td data-label="Browsing">{person.shared_since ? formatDuration(person.browsing_seconds) : '—'}</td>
                  <td data-label="Pages">{person.shared_since ? person.pages : '—'}</td>
                  <td data-label="Snapshots">{person.shared_since ? person.snapshots : '—'}</td>
                  <td data-label="Last activity">{person.last_activity_at ? <RelativeTime date={person.last_activity_at} /> : 'None'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
      <div className="wh-columns">
        <Card title="Most visited sites"><SiteBars sites={report.top_sites} /></Card>
        <Card title="Latest snapshots">
          {report.latest_snapshots.length === 0
            ? <p className="wh-empty">{report.snapshots_enabled ? 'No snapshots in this period.' : 'Work snapshots are switched off.'}</p>
            : <SnapshotWall snapshots={report.latest_snapshots} label="Latest snapshots" />}
        </Card>
      </div>
    </div>
  )
}
