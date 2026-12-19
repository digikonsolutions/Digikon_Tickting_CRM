import { useCallback, useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useAuth } from '../../../auth/useAuth'
import { authService, getErrorMessage } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { formatDate, formatHours, formatShortDate, pluralize } from '../../../lib/format'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, Button, DownloadMenu, DropdownMenu, EmptyState, Icon, PageHeader, Pagination, PriorityBadge, Skeleton, StatusBadge, TicketKey, useToast } from '../../../components/ui'
import { TicketFormModal } from '../components/TicketFormModal'
import { TicketFilterBar } from '../components/TicketFilterBar'
import { Kpi } from '../components/ProjectsOverview'
import { AskUpdateDialog } from '../components/AskUpdateDialog'
import { ProjectDecisions } from '../components/ProjectDecisions'
import { ProjectAutomation } from '../components/ProjectAutomation'
import { NextActionCell } from './AgencyProjectsPage'
import { SaveViewButton, useSavedViews } from '../components/SavedViews'
import {
  HEALTH_LABELS, SORTS, TICKET_FILTER_KEYS, TICKET_PARAMS as P, describeTicketFilters, readTicketFilters, ticketHealthReason, ticketQuery, ticketViews, viewIsActive, viewPatch,
} from '../ticketFilters'
import '../../reports/components/reportInsights.css'
import '../../admin/pages/adminTickets.css'
import './agencyProjects.css'

const BOARD = [
  { id: 'todo', label: 'To do', statuses: ['todo'] },
  { id: 'in_progress', label: 'In progress', statuses: ['in_progress', 'in_internal_review', 'changes_requested', 'blocked'] },
  { id: 'in_review', label: 'In review', statuses: ['in_review', 'waiting_on_client'] },
  { id: 'done', label: 'Done', statuses: ['done'] },
]
const PER_PAGE = 25
const QUICK_PEOPLE = 5
const number = (value) => (value === null || value === undefined ? '—' : new Intl.NumberFormat().format(value))

/** Schedule in one word with a coloured dot and the reason under it. Done and cancelled tickets say so instead. */
export function TicketHealthCell({ ticket }) {
  const health = ticket.health
  const closed = !health?.state
  const waiting = health?.reason === 'waiting_on_you'
  const state = closed ? (ticket.status === 'cancelled' ? 'cancelled' : 'done') : waiting ? 'at_risk' : health.state
  const label = closed ? (state === 'done' ? 'Done' : 'Cancelled') : waiting ? 'Waiting on you' : HEALTH_LABELS[health.state]
  return (
    <span className="apr-health">
      <span className={`apr-health-label is-${state}`}><span className={`apr-dot is-${state}`} aria-hidden="true" />{label}</span>
      {!closed && <small>{ticketHealthReason(health)}</small>}
    </span>
  )
}

function TicketsOverview({ summary, filters, onFilter, isOwner }) {
  const toggle = (changes, isActive) => onFilter(isActive ? Object.fromEntries(Object.keys(changes).map((key) => [key, ''])) : changes)
  // A client cannot filter by schedule; "late" is the same as "past due" for them.
  const lateSet = isOwner ? { [P.health]: 'late' } : { [P.deadline]: 'overdue' }
  const lateOn = isOwner ? filters.health === 'late' : filters.deadline === 'overdue'
  const openOn = filters.status === 'open' && !filters.waiting && !filters.health && !filters.deadline
  const waitingOn = filters.waiting === 'you'
  const stuckOn = filters.health === 'stuck'
  const doneOn = filters.status === 'done'

  return (
    <section className="pov" aria-label="Ticket overview">
      <ul className="pov-kpis" aria-label="Key numbers">
        <Kpi label="Open tickets" icon="ticket" value={number(summary?.open)} hint={summary ? `${number(summary.due_this_week)} due in the next 7 days` : ' '} active={openOn} onClick={() => toggle({ [P.status]: 'open', [P.waiting]: '', [P.health]: '', [P.deadline]: '' }, openOn)} />
        <Kpi label="Waiting on you" icon="inbox" value={number(summary?.waiting)} hint={summary?.waiting_overdue > 0 ? `${summary.waiting_overdue} waiting 2 days or more` : summary?.waiting > 0 ? 'In review or needing your answer' : 'Nothing is waiting'} tone={summary?.waiting > 0 ? 'warning' : undefined} active={waitingOn} onClick={() => toggle({ [P.waiting]: 'you', [P.status]: '' }, waitingOn)} />
        <Kpi label="Late" icon="alert" value={number(summary?.late)} hint={summary?.late > 0 ? 'Past the due date' : 'Nothing is late'} tone={summary?.late > 0 ? 'danger' : undefined} active={lateOn} onClick={() => toggle({ ...lateSet, [P.status]: '' }, lateOn)} />
        {isOwner && <Kpi label="Stuck" icon="clock" value={number(summary?.stuck)} hint={summary?.stuck > 0 ? 'No update for 5 days or more' : 'Everything is moving'} tone={summary?.stuck > 0 ? 'warning' : undefined} active={stuckOn} onClick={() => toggle({ [P.health]: 'stuck', [P.status]: '' }, stuckOn)} />}
        <Kpi label="Done this week" icon="check" value={number(summary?.done_this_week)} hint={summary ? `${number(summary.done)} done in all` : ' '} active={doneOn} onClick={() => toggle({ [P.status]: 'done', [P.waiting]: '' }, doneOn)} />
      </ul>
      {isOwner && summary && (
        <p className="pov-triage">
          {(() => {
            const parts = [[summary.waiting, summary.waiting_overdue > 0 ? `waiting on you (${summary.waiting_overdue} for 2 days or more)` : 'waiting on you'], [summary.late, 'late'], [summary.stuck, 'stuck'], [summary.at_risk, 'at risk']].filter(([count]) => count > 0).map(([count, what]) => `${count} ${what}`)
            return parts.length ? <><Icon name="alert" size={14} /> {parts.join(' · ')}</> : <><span className="apr-dot is-on_track" aria-hidden="true" /> Every open ticket is on schedule.</>
          })()}
          {summary.late + summary.stuck + summary.at_risk > 0 && (
            <Button type="button" size="sm" variant={filters.health === 'attention' ? 'primary' : 'secondary'} aria-pressed={filters.health === 'attention'} onClick={() => onFilter({ [P.health]: filters.health === 'attention' ? '' : 'attention', [P.status]: '', [P.waiting]: '', [P.deadline]: '' })}>
              {filters.health === 'attention' ? 'Showing' : 'Show'} late, stuck and at risk
            </Button>
          )}
        </p>
      )}    </section>
  )
}

function BoardCard({ ticket }) {
  return (
    <li className={`tk-card${['late', 'stuck'].includes(ticket.health?.state) ? ` is-${ticket.health.state}` : ''}`}>
      <div className="tk-card-top"><TicketKey ticketKey={ticket.key} /><PriorityBadge priority={ticket.priority} /></div>
      <Link to={`/tickets/${ticket.key}`} className="tk-card-title">{ticket.title}</Link>
      <small>{ticket.project_title}{ticket.due_date ? ` · due ${formatShortDate(ticket.due_date)}` : ''}</small>
      {ticket.health?.state && ticket.health.state !== 'on_track' && <TicketHealthCell ticket={ticket} />}
      {['waiting_on_client', 'in_review'].includes(ticket.status) && <StatusBadge status={ticket.status} />}
    </li>
  )
}

function TicketTable({ tickets, isOwner, menuFor, onApply }) {
  return (
    <div className="ui-table-scroll">
      <table className="ui-table apr-table">
        <thead>
          <tr>
            <th scope="col">Ticket</th>
            <th scope="col">Schedule</th>
            {isOwner && <th scope="col">Next action</th>}
            {isOwner && <th scope="col" className="apr-col-assignee">Assignee</th>}
            <th scope="col">Status</th>
            <th scope="col" className="apr-col-created">Priority</th>
            <th scope="col">Due</th>
            <th scope="col" className="apr-num apr-col-hours">Hours</th>
            <th scope="col"><span className="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          {tickets.map((ticket) => (
            <tr key={ticket.id}>
              <td data-label="Ticket">
                <Link className="apr-title" to={`/tickets/${ticket.key}`}>{ticket.title}</Link>
                <span className="apr-sub"><TicketKey ticketKey={ticket.key} /> {ticket.project_title}{isOwner && ticket.client_name ? ` · ${ticket.client_name}` : ''}</span>
              </td>
              <td data-label="Schedule"><TicketHealthCell ticket={ticket} /></td>
              {isOwner && <td data-label="Next action"><NextActionCell project={ticket} onApply={onApply} /></td>}
              {isOwner && (
                <td data-label="Assignee" className="apr-col-assignee">
                  {ticket.assignee ? <span className="apr-person"><Avatar name={ticket.assignee.name} size="sm" />{ticket.assignee.name}</span> : <span className="apr-muted">Unassigned</span>}
                </td>
              )}
              <td data-label="Status"><StatusBadge status={ticket.status} role="agency_owner" /></td>
              <td data-label="Priority" className="apr-col-created"><PriorityBadge priority={ticket.priority} /></td>
              <td data-label="Due">{ticket.due_date ? formatDate(ticket.due_date) : <span className="apr-muted">—</span>}</td>
              <td data-label="Hours" className="apr-num apr-col-hours">
                {formatHours(ticket.logged_hours)}
                {Number(ticket.estimated_hours) > 0 && <small className="apr-muted"> / {formatHours(ticket.estimated_hours)}</small>}
              </td>
              <td className="apr-actions">{menuFor(ticket)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

export function AgencyTicketsPage() {
  const { user } = useAuth()
  const isOwner = user.role === 'agency_owner'
  const { showToast } = useToast()
  const [params, setParams] = useSearchParams()
  const filters = readTicketFilters(params)
  const layout = params.get('view') === 'board' ? 'board' : 'list'
  const page = Math.max(1, Number(params.get('page')) || 1)
  const [searchInput, setSearchInput] = useState(filters.search)
  const [barOpen, setBarOpen] = useState(null)
  const [savedViews, setSavedViews] = useSavedViews('agencyTicketViews', user.id)
  const [form, setForm] = useState({ open: params.get('new') === '1', ticket: null })

  const update = useCallback((changes) => {
    setParams((current) => {
      const next = new URLSearchParams(current)
      Object.entries(changes).forEach(([key, value]) => (value ? next.set(key, value) : next.delete(key)))
      if (!('page' in changes)) next.delete('page')
      return next
    }, { replace: true })
  }, [setParams])

  useEffect(() => {
    if (searchInput === filters.search) return undefined
    const timer = window.setTimeout(() => update({ [P.search]: searchInput.trim() }), 300)
    return () => window.clearTimeout(timer)
  }, [searchInput, filters.search, update])

  const queryString = ticketQuery(filters, { isOwner }).toString()
  const load = useCallback(() => {
    const query = new URLSearchParams(queryString)
    query.set('page', String(layout === 'board' ? 1 : page))
    query.set('per_page', String(layout === 'board' ? 100 : PER_PAGE))
    return authService.listAgencyTickets(query)
  }, [layout, page, queryString])
  const { data, error, isLoading, reload } = useAsync(load)

  const loadFeed = useCallback(() => (isOwner ? authService.getProjectActionFeed('tickets') : Promise.resolve(null)), [isOwner])
  const feedState = useAsync(loadFeed)
  const tickets = data?.tickets ?? []
  const pagination = data?.pagination ?? { current_page: page, last_page: 1, total: 0 }
  const summary = data?.summary
  const options = { projects: [], clients: [], employees: [], ...(data?.filter_options ?? {}) }
  const loading = isLoading && !data
  const names = {
    project: options.projects.find((item) => String(item.id) === filters.project)?.title,
    client: options.clients.find((item) => String(item.id) === filters.client)?.name,
    employee: options.employees.find((item) => String(item.id) === filters.employee)?.name,
  }
  const described = describeTicketFilters(filters, names)
  const hasFilters = described.length > 0
  const currentQuery = TICKET_FILTER_KEYS.filter((key) => params.get(key) && !(key === P.sort && params.get(key) === 'updated')).map((key) => `${key}=${encodeURIComponent(params.get(key))}`).join('&')
  const views = ticketViews(isOwner)
  const people = options.employees.filter((item) => item.open > 0).slice(0, QUICK_PEOPLE)
  const morePeople = Math.max(0, options.employees.length - people.length)

  function clearFilters() {
    setSearchInput('')
    setParams((current) => {
      const next = new URLSearchParams(current)
      ;[...TICKET_FILTER_KEYS, 'page'].forEach((key) => next.delete(key))
      return next
    }, { replace: true })
  }
  function openSaved(view) {
    const next = new URLSearchParams(view.query)
    if (params.get('view')) next.set('view', params.get('view'))
    setSearchInput(next.get(P.search) ?? '')
    setParams(() => next, { replace: true })
  }
  function saveView(name) {
    setSavedViews([...savedViews.filter((view) => view.name !== name), { name, query: currentQuery }].slice(-8))
    showToast(`Saved “${name}”. It is in the views row.`, 'success')
  }
  function saved(ticket, { created, uploadNotice }) {
    setForm({ open: false, ticket: null })
    update({ new: '' })
    showToast(uploadNotice ? `Ticket saved, but the files were not uploaded: ${uploadNotice}` : created ? 'Ticket created.' : 'Ticket updated.')
    reload()
  }

  // "Ask for an update" opens the note for the owner to read and change first; nothing is sent until they press Send.
  const [asking, setAsking] = useState(null)
  function applyAction(ticket, action) {
    setAsking({ ticketId: ticket.id, projectId: ticket.project_id, title: `${ticket.key} ${ticket.title}`, action })
  }
  function noteSent(result) {
    setAsking(null)
    showToast(result.applied ? `Note sent to ${result.to}. Open Recent activity on Projects to read it.` : 'Already asked today.', 'success')
    reload()
    feedState.reload()
  }
  async function undoAction(item) {
    try {
      await authService.undoProjectAction(item.id)
      showToast('Taken back.', 'success')
      reload()
      feedState.reload()
    } catch (reason) {
      showToast(getErrorMessage(reason), 'error')
    }
  }

  const menuFor = (ticket) => (
    <DropdownMenu
      label={`Actions for ${ticket.key}`}
      items={[
        { label: 'Open ticket', to: `/tickets/${ticket.key}` },
        ...(['done', 'cancelled'].includes(ticket.status) ? [] : [{ label: 'Edit ticket', onClick: () => setForm({ open: true, ticket }) }]),
      ]}
    />
  )

  return (
    <section className="page agency-tickets-page apr-page">
      <PageHeader
        eyebrow="Delivery"
        title="Tickets"
        subtitle={isOwner ? 'Every ticket across your projects: what is late, what is stuck, and what is waiting on you.' : 'Every ticket on your projects, and how each is doing.'}
        action={(
          <div className="ui-header-actions">
            <DownloadMenu
              disabled={!data || pagination.total === 0}
              onPdf={() => window.open(`/agency/tickets/print${currentQuery ? `?${currentQuery}` : ''}`, '_blank', 'noopener')}
              onCsv={() => authService.downloadAgencyTickets(new URLSearchParams(queryString))}
              pdfHint={hasFilters ? 'The tickets that match your filters, branded, ready to print' : 'Every ticket, branded, ready to print'}
              csvHint={hasFilters ? 'The tickets that match your filters' : 'Every ticket, for Excel'}
            />
            <Button type="button" onClick={() => setForm({ open: true, ticket: null })}><Icon name="plus" size={16} /> Create ticket</Button>
          </div>
        )}
      />

      {isOwner && asking && <AskUpdateDialog target={asking} onClose={() => setAsking(null)} onSent={noteSent} />}
      <TicketsOverview summary={summary} filters={filters} onFilter={update} isOwner={isOwner} />

      {isOwner && <ProjectAutomation />}
      {isOwner && <ProjectDecisions feed={feedState.data} onApply={applyAction} onUndo={undoAction} />}

      <section className="atk-table-card apr-board" aria-label="Tickets">
        {/* Views: the cuts an owner reaches for most, then the ones they saved. */}
        <div className="apr-viewbar">
          <div className="atk-tabs" role="tablist" aria-label="Views">
            {views.map((view) => {
              const active = viewIsActive(view, filters) && !savedViews.some((item) => item.query === currentQuery && currentQuery)
              const count = view.count?.(summary)
              return (
                <button key={view.id} type="button" role="tab" aria-selected={active} className={`atk-tab${active ? ' is-active' : ''}${view.alert && count ? ' is-alert' : ''}`} onClick={() => update(viewPatch(view))}>
                  {view.label}
                  {count !== undefined && count !== null && <span className="atk-tab-count">{count}</span>}
                </button>
              )
            })}
            {savedViews.map((view) => {
              const active = view.query === currentQuery
              return (
                <span key={view.name} className={`apr-saved${active ? ' is-active' : ''}`}>
                  <button type="button" role="tab" aria-selected={active} className={`atk-tab${active ? ' is-active' : ''}`} onClick={() => openSaved(view)}>{view.name}</button>
                  <button type="button" className="apr-saved-x" aria-label={`Delete the view ${view.name}`} onClick={() => setSavedViews(savedViews.filter((item) => item.name !== view.name))}><Icon name="close" size={10} /></button>
                </span>
              )
            })}
          </div>
          <SaveViewButton disabled={!currentQuery} onSave={saveView} placeholder="For example: Acme, stuck" />
        </div>

        {/* Filters as pills with "+ Add filter"; search, sort and layout on the right. */}
        <div className="atk-filter-top">
          <TicketFilterBar filters={filters} options={options} isOwner={isOwner} onChange={update} onClear={clearFilters} open={barOpen} onOpen={setBarOpen} />
          <div className="atk-filter-right">
            <label className="atk-search" role="search">
              <Icon name="search" size={15} />
              <input type="search" aria-label="Search tickets" placeholder="Title or key" value={searchInput} onChange={(event) => setSearchInput(event.target.value)} />
            </label>
            <label className="atk-sort">
              <span>Sort</span>
              <select aria-label="Sort by" value={filters.sort} onChange={(event) => update({ [P.sort]: event.target.value === 'updated' ? '' : event.target.value })}>
                {SORTS.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
              </select>
            </label>
            <span role="group" aria-label="Layout" className="apr-layout">
              <button type="button" className={`apr-layout-btn${layout === 'list' ? ' is-active' : ''}`} aria-pressed={layout === 'list'} onClick={() => update({ view: '', page: '' })}>List</button>
              <button type="button" className={`apr-layout-btn${layout === 'board' ? ' is-active' : ''}`} aria-pressed={layout === 'board'} onClick={() => update({ view: 'board', page: '' })}>Board</button>
            </span>
          </div>
        </div>

        {/* Quick filters: one tap for a schedule state or one of the busiest people. */}
        {summary && isOwner && (
          <div className="atk-quick" aria-label="Quick filters">
            <div className="atk-quick-row">
              <span className="atk-quick-label">Schedule</span>
              <ul className="atk-quick-group" aria-label="By schedule">
                {['on_track', 'at_risk', 'late', 'stuck'].map((state) => {
                  const active = filters.health === state
                  const count = summary[state] ?? 0
                  return (
                    <li key={state}>
                      <button type="button" className={`atk-chip${active ? ' is-active' : ''}`} aria-pressed={active} disabled={!count && !active} onClick={() => update({ [P.health]: active ? '' : state })}>
                        <span className={`apr-dot is-${state}`} aria-hidden="true" />
                        {HEALTH_LABELS[state]}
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
                  {people.map((person) => {
                    const active = filters.employee === String(person.id)
                    return (
                      <li key={person.id}>
                        <button type="button" className={`atk-chip${active ? ' is-active' : ''}`} aria-pressed={active} title={`${person.open} open ${pluralize(person.open, 'ticket')}`} onClick={() => update({ [P.employee]: active ? '' : String(person.id) })}>
                          <Avatar name={person.name} size="sm" />
                          {person.name}
                          <strong>{person.open}</strong>
                        </button>
                      </li>
                    )
                  })}
                  {morePeople > 0 && <li><button type="button" className="atk-chip atk-chip-more" onClick={() => setBarOpen({ anchor: 'add', field: 'assignee' })}>+ {morePeople} more</button></li>}
                </ul>
              </div>
            )}
          </div>
        )}

        <div className="apr-results">
          <p role="status">
            <strong>{loading ? 'Loading tickets…' : `${pagination.total} ${pluralize(pagination.total, 'ticket')}`}</strong>
            {!loading && hasFilters && <span className="apr-results-what">{described.join(' · ')}</span>}
          </p>
          {hasFilters && <button type="button" className="tfb-clear" onClick={clearFilters}>Clear all filters</button>}
        </div>

        {error ? (
          <div role="alert" className="apr-state"><ApiErrorMessage error={error} /><Button type="button" variant="secondary" onClick={reload}>Try again</Button></div>
        ) : loading ? (
          <div className="apr-state"><Skeleton /><Skeleton /></div>
        ) : tickets.length === 0 ? (
          <EmptyState
            title={hasFilters ? 'No tickets match these filters' : 'No tickets yet'}
            action={hasFilters ? <Button type="button" variant="secondary" size="sm" onClick={clearFilters}>Clear all filters</Button> : <Button type="button" size="sm" onClick={() => setForm({ open: true, ticket: null })}>Create the first ticket</Button>}
          >
            {hasFilters ? 'Try another view, schedule or due date.' : 'Create a ticket on one of your projects to start the work.'}
          </EmptyState>
        ) : layout === 'board' ? (
          <div className="tk-board">
            {BOARD.map((column) => {
              const items = tickets.filter((ticket) => column.statuses.includes(ticket.status))
              return (
                <section key={column.id} className="tk-column" aria-label={`${column.label}, ${items.length} tickets`}>
                  <h2>{column.label} <span>{items.length}{items.some((ticket) => ['late', 'stuck'].includes(ticket.health?.state)) && <em className="tk-column-alert"> · {items.filter((ticket) => ['late', 'stuck'].includes(ticket.health?.state)).length} behind</em>}</span></h2>
                  <ul>{items.map((ticket) => <BoardCard key={ticket.id} ticket={ticket} />)}</ul>
                </section>
              )
            })}
          </div>
        ) : (
          <>
            <TicketTable tickets={tickets} isOwner={isOwner} menuFor={menuFor} onApply={applyAction} />
            <Pagination page={pagination.current_page} lastPage={pagination.last_page} total={pagination.total} noun="ticket" loading={isLoading} onPrevious={() => update({ page: String(page - 1) })} onNext={() => update({ page: String(page + 1) })} />
          </>
        )}
      </section>
      {form.open && <TicketFormModal ticket={form.ticket} projectId={filters.project} onClose={() => { setForm({ open: false, ticket: null }); update({ new: '' }) }} onSaved={saved} />}
    </section>
  )
}
