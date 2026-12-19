import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, Button, EmptyState, Icon, Pagination, RelativeTime, Skeleton } from '../../../components/ui'
import { formatShortDate, pluralize } from '../../../lib/format'
import { getTicketStatusLabel } from '../../../lib/ticketStatus'
import { AssigneePicker } from '../components/AssigneePicker'
import { TicketFilterBar } from '../components/TicketFilterBar'
import './adminTickets.css'

const PER_PAGE = 25
const REFRESH_MS = 60_000
const STRIP_PEOPLE = 5
const EMPTY_FILTERS = {
  status: '', priority: '', waitingOn: '', agencyId: '', employeeId: '', managerId: '', search: '',
  overdue: false, dueSoon: false, period: '', createdFrom: '', createdTo: '', sort: 'recent',
}
const PRIORITIES = [['urgent', 'Urgent'], ['high', 'High'], ['normal', 'Normal'], ['low', 'Low']]
const PRIORITY_LABELS = Object.fromEntries(PRIORITIES)

// One row of tabs above the table: the views an admin reaches for most.
const VIEWS = [
  { id: 'all', label: 'All', filters: {} },
  { id: 'overdue', label: 'Overdue', filters: { overdue: true } },
  { id: 'blocked', label: 'Blocked', filters: { status: 'blocked' } },
  { id: 'client', label: 'With client', filters: { waitingOn: 'client' } },
  { id: 'done', label: 'Done', filters: { status: 'done' } },
]

async function loadFilterOptions() {
  const owners = await authService.listAdminUsers({ role: 'agency_owner', perPage: 100 })
  const agencies = new Map()
  owners.users.forEach((owner) => {
    if (owner.agency_id) agencies.set(owner.agency_id, owner.agency_name ?? `Agency ${owner.agency_id}`)
  })
  return { agencies: [...agencies.entries()] }
}

function PriorityPill({ priority }) {
  return <span className={`atk-pill is-${priority}`}><span className="atk-pill-dot" aria-hidden="true" />{PRIORITY_LABELS[priority] ?? priority}</span>
}

function StatusText({ status }) {
  return <span className={`atk-status is-${status}`}><span className="atk-pill-dot" aria-hidden="true" />{getTicketStatusLabel(status, 'admin')}</span>
}

// A date and, under it, how long ago: "Dec 16" / "2 h ago".
function DateCell({ value, ago = true }) {
  if (!value) return <span className="atk-none">—</span>
  return <span className="atk-date">{formatShortDate(value.slice(0, 10))}{ago && <RelativeTime date={value} />}</span>
}

// A plain number card: label, big number, one short line. Clicking it opens that view of the table.
function StatCard({ label, value, note, tone, onClick, active }) {
  return (
    <button type="button" className={`atk-card${tone ? ` is-${tone}` : ''}${active ? ' is-active' : ''}`} aria-pressed={active} onClick={onClick}>
      <span className="atk-card-label">{label}</span>
      <strong className="atk-card-value">{value}</strong>
      <span className="atk-card-note">{note}</span>
    </button>
  )
}

export function AdminTicketsPage() {
  const [page, setPage] = useState(1)
  const [filters, setFilters] = useState(EMPTY_FILTERS)
  const [searchInput, setSearchInput] = useState('')
  const [refreshKey, setRefreshKey] = useState(0)
  const [pickerOpen, setPickerOpen] = useState(false)
  // Names for the person and manager filters, so their chips read well even when they are not on screen.
  const [names, setNames] = useState({ employee: '', manager: '' })

  const loadTickets = useCallback(
    () => authService.listAdminTickets({ page, perPage: PER_PAGE, ...filters }),
    [page, filters, refreshKey], // eslint-disable-line react-hooks/exhaustive-deps
  )
  const loadSummary = useCallback(
    () => authService.getAdminTicketSummary({ agencyId: filters.agencyId, employeeId: filters.employeeId, managerId: filters.managerId, search: filters.search }),
    [filters.agencyId, filters.employeeId, filters.managerId, filters.search, refreshKey], // eslint-disable-line react-hooks/exhaustive-deps
  )
  const list = useAsync(loadTickets)
  const summary = useAsync(loadSummary)
  const options = useAsync(loadFilterOptions)
  const pickerScope = useMemo(() => ({ agencyId: filters.agencyId, managerId: filters.managerId, search: filters.search }), [filters.agencyId, filters.managerId, filters.search])

  useEffect(() => {
    const timer = window.setInterval(() => { if (!document.hidden) setRefreshKey((value) => value + 1) }, REFRESH_MS)
    return () => window.clearInterval(timer)
  }, [])

  const tickets = list.data?.tickets ?? []
  const pagination = list.data?.pagination ?? { current_page: page, last_page: 1, total: 0 }
  const totals = summary.data?.totals
  const byPriority = Object.fromEntries((summary.data?.by_priority ?? []).map((row) => [row.priority, row]))
  const people = (summary.data?.by_assignee ?? []).slice(0, STRIP_PEOPLE)
  const morePeople = Math.max(0, (summary.data?.assignee_total ?? 0) - people.length)
  const hasFilters = Object.entries(filters).some(([key, value]) => key !== 'sort' && Boolean(value))


  function applyFilters(next) {
    setFilters((current) => ({ ...current, ...next }))
    setPage(1)
  }

  function openView(view) {
    applyFilters({ status: '', waitingOn: '', overdue: false, dueSoon: false, ...view.filters })
  }

  function pickPerson(user) {
    setNames((current) => ({ ...current, employee: user?.name ?? '' }))
    applyFilters({ employeeId: user ? user.id : '' })
    setPickerOpen(false)
  }

  function pickManager(manager) {
    const same = String(filters.managerId) === String(manager.id)
    setNames((current) => ({ ...current, manager: same ? '' : manager.name }))
    applyFilters({ managerId: same ? '' : manager.id })
  }

  function submitSearch(event) {
    event.preventDefault()
    applyFilters({ search: searchInput.trim() })
  }

  function clearFilters() {
    setFilters(EMPTY_FILTERS)
    setSearchInput('')
    setNames({ employee: '', manager: '' })
    setPage(1)
  }

  return (
    <section className="page admin-tickets">
      <header className="atk-head">
        <div>
          <h1>Tickets</h1>
          <p>Everything across all agencies{summary.data ? <> · updated <RelativeTime date={summary.data.as_of} /></> : null}</p>
        </div>
        <div className="atk-head-actions">
          <Button type="button" variant="secondary" size="sm" onClick={() => setRefreshKey((value) => value + 1)} aria-label="Refresh">
            <Icon name="restart" size={15} />
          </Button>
          <a className="ui-button ui-button-primary ui-button-sm" href={authService.adminTicketReportUrl(filters)} download>
            <Icon name="download" size={15} /> Generate report
          </a>
        </div>
      </header>

      <ApiErrorMessage error={summary.error} />

      {/* Four numbers anyone can read at a glance. */}
      {!totals
        ? <div className="atk-cards">{Array.from({ length: 4 }, (_, i) => <Skeleton key={i} variant="card" className="atk-card-skeleton" />)}</div>
        : (
          <div className="atk-cards">
            <StatCard label="Open tickets" value={totals.open} note={`${totals.in_progress} being worked on · ${totals.created_today} new today`} onClick={() => openView(VIEWS[0])} active={!hasFilters} />
            <StatCard label="Overdue" value={totals.overdue} note={totals.overdue ? 'Past their due date' : 'Nothing is late'} tone={totals.overdue ? 'danger' : null} onClick={() => openView(VIEWS[1])} active={filters.overdue} />
            <StatCard label="Due this week" value={totals.due_this_week} note="Next 7 days" tone={totals.due_this_week ? 'warning' : null} onClick={() => applyFilters({ status: '', waitingOn: '', overdue: false, dueSoon: true })} active={filters.dueSoon} />
            <StatCard label="Done this week" value={totals.done_this_week} note="Last 7 days" tone="success" onClick={() => openView(VIEWS[4])} active={filters.status === 'done'} />
          </div>
        )}

      {/* The table. */}
      <section className="atk-table-card" aria-label="Tickets">
        {/* Filters as pills, "+ Add filter" for more, and search and sort on the right. */}
        <div className="atk-filter-top">
          <TicketFilterBar
            filters={filters}
            agencies={options.data?.agencies ?? []}
            names={names}
            scope={pickerScope}
            onChange={(patch) => (patch === null ? clearFilters() : applyFilters(patch))}
            onPickPerson={pickPerson}
            onRemoveManager={() => pickManager({ id: filters.managerId, name: names.manager })}
          />
          <div className="atk-filter-right">
            <form className="atk-search" onSubmit={submitSearch} role="search">
              <Icon name="search" size={15} />
              <input type="search" aria-label="Search tickets" placeholder="Ticket ID, title or employee" value={searchInput} onChange={(event) => setSearchInput(event.target.value)} />
              {filters.search && <button type="button" className="atk-search-clear" aria-label="Clear search" onClick={() => { setSearchInput(''); applyFilters({ search: '' }) }}><Icon name="close" size={12} /></button>}
            </form>
            <label className="atk-sort">
              <span>Sort</span>
              <select value={filters.sort} onChange={(event) => applyFilters({ sort: event.target.value })}>
                <option value="recent">Newest first</option>
                <option value="due">Due soonest</option>
              </select>
            </label>
          </div>
        </div>
        {/* Quick filters: one tap for a priority or one of the busiest people (open tickets only). */}
        {summary.data && (
          <div className="atk-quick" aria-label="Quick filters">
            <div className="atk-quick-row">
            <span className="atk-quick-label">Priority</span>
            <ul className="atk-quick-group" aria-label="By priority">
              {PRIORITIES.map(([key, label]) => {
                const count = byPriority[key]?.open ?? 0
                const active = filters.priority === key
                return (
                  <li key={key}>
                    <button type="button" className={`atk-chip${active ? ' is-active' : ''}`} aria-pressed={active} disabled={!count && !active} onClick={() => applyFilters({ priority: active ? '' : key })}>
                      <span className={`atk-chip-dot is-${key}`} aria-hidden="true" />
                      {label}
                      <strong>{count}</strong>
                    </button>
                  </li>
                )
              })}
            </ul>
            </div>
            {people.length > 0 && (
              <div className="atk-quick-row">
              <span className="atk-quick-label">People</span>
              <ul className="atk-quick-group" aria-label="Busiest people">
                {people.map((row) => {
                  const active = row.user && String(filters.employeeId) === String(row.user.id)
                  return (
                    <li key={row.user?.id ?? 'none'}>
                      <button
                        type="button"
                        className={`atk-chip${active ? ' is-active' : ''}`}
                        aria-pressed={Boolean(active)}
                        disabled={!row.user}
                        title={row.user ? `${row.open} open${row.overdue ? `, ${row.overdue} overdue` : ''}` : 'Open tickets nobody is assigned to'}
                        onClick={() => row.user && pickPerson(active ? null : row.user)}
                      >
                        {row.user ? <Avatar name={row.user.name} size="sm" /> : null}
                        {row.user?.name ?? 'Unassigned'}
                        <strong>{row.open}</strong>
                      </button>
                    </li>
                  )
                })}
                {morePeople > 0 && (
                  <li><button type="button" className="atk-chip atk-chip-more" onClick={() => setPickerOpen(true)}>+ {morePeople} more</button></li>
                )}
              </ul>
              </div>
            )}
          </div>
        )}
        <ApiErrorMessage error={list.error} />

        {list.isLoading && !list.data && <div className="atk-loading"><Skeleton variant="row" /><Skeleton variant="row" /><Skeleton variant="row" /></div>}

        {list.data && tickets.length === 0 && (
          <EmptyState title={hasFilters ? 'No tickets match' : 'No tickets yet'} action={hasFilters ? <Button type="button" variant="secondary" size="sm" onClick={clearFilters}>Clear filters</Button> : null}>
            {hasFilters ? 'Try another view, date or search.' : 'Tickets appear here when agencies add work to their projects.'}
          </EmptyState>
        )}

        {tickets.length > 0 && (
          <div className="atk-table-scroll">
            <table className="atk-table">
              <thead>
                <tr>
                  <th scope="col">Ticket ID</th>
                  <th scope="col">Subject</th>
                  <th scope="col">Assignee</th>
                  <th scope="col">Agency / manager</th>
                  <th scope="col">Priority</th>
                  <th scope="col">Status</th>
                  <th scope="col">Created on</th>
                  <th scope="col">Due</th>
                  <th scope="col">Completed on</th>
                </tr>
              </thead>
              <tbody>
                {tickets.map((ticket) => (
                  <tr key={ticket.id}>
                    <td className="atk-id" data-label="Ticket ID"><Link to={`/tickets/${ticket.key}`}>#{ticket.key}</Link></td>
                    <td className="atk-subject" data-label="Subject">
                      <Link to={`/tickets/${ticket.key}`}>{ticket.title}</Link>
                      {ticket.project_title && <span>{ticket.project_title}</span>}
                    </td>
                    <td data-label="Assignee">
                      {ticket.assignee
                        ? <span className="atk-person"><Avatar name={ticket.assignee.name} size="sm" />{ticket.assignee.name}</span>
                        : <span className="atk-unassigned">Unassigned</span>}
                    </td>
                    <td data-label="Agency" className="atk-agency">
                      <span className="atk-tag">{ticket.agency_name ?? '—'}</span>
                      {ticket.manager
                        ? <button type="button" className="atk-manager" title={`Show tickets managed by ${ticket.manager.name}`} onClick={() => pickManager(ticket.manager)}>Manager: {ticket.manager.name}</button>
                        : <span className="atk-none">No manager</span>}
                    </td>
                    <td data-label="Priority"><PriorityPill priority={ticket.priority} /></td>
                    <td data-label="Status"><StatusText status={ticket.status} /></td>
                    <td data-label="Created on"><DateCell value={ticket.created_at} /></td>
                    <td data-label="Due" className={ticket.is_overdue ? 'atk-due is-late' : 'atk-due'}>
                      {ticket.due_date ? formatShortDate(ticket.due_date) : '—'}
                      {ticket.is_overdue && <small>Late</small>}
                    </td>
                    <td data-label="Completed on"><DateCell value={ticket.completed_at} ago={false} /></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        <div className="atk-footer">
          <span>{pagination.total} {pluralize(pagination.total, 'ticket')}</span>
          <Pagination page={pagination.current_page} lastPage={pagination.last_page} loading={list.isLoading} onPrevious={() => setPage((value) => value - 1)} onNext={() => setPage((value) => value + 1)} />
        </div>
      </section>

      {pickerOpen && <AssigneePicker filters={pickerScope} selectedId={filters.employeeId} onPick={pickPerson} onClose={() => setPickerOpen(false)} />}
    </section>
  )
}
