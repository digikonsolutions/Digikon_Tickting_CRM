import { useCallback, useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, EmptyState, Icon, Input, SlaIndicator, LifecyclePriorityBadge, LifecycleStatusBadge, LIFECYCLE_STATUSES, PageHeader, Pagination, PRIORITY_OPTIONS, RelativeTime, SavedViewTabs, Select, Skeleton, TypeBadge } from '../../../components/ui'
import { SearchField } from '../components/SearchField'
import { StaffBoard } from '../components/StaffBoard'
import { TransitionModal } from '../components/TransitionModal'
import '../support.css'

// The tabs people use all day. Every other view is one click away in the "More views" menu, and shows as a tab while it is open.
const PRIMARY_VIEWS = [
  { id: 'all', label: 'All' }, { id: 'my', label: 'My tickets' }, { id: 'unassigned', label: 'Unassigned' }, { id: 'critical', label: 'Critical' }, { id: 'waiting_agency', label: 'Waiting for agency' },
]
const MORE_VIEWS = [
  { id: 'new', label: 'New' }, { id: 'waiting_third_party', label: 'Waiting for third party' }, { id: 'qa', label: 'In QA' }, { id: 'resolved', label: 'Resolved' }, { id: 'reopened', label: 'Recently reopened' },
]
// Someone who only works their own tickets has no use for the routing views.
const ROUTING_VIEWS = ['unassigned', 'new', 'my']
// Steps that need nothing more than a click. QA and the waiting, resolving and rejecting steps ask questions, so they are done one ticket at a time.
const BULK_STATUSES = ['triage', 'assigned', 'in_progress']
const FILTER_KEYS = ['q', 'status', 'priority', 'service', 'assigned_to_id']

// The clock that matters next: the response clock until a first reply is sent, then the resolution clock.
const nextClock = (sla) => (sla.response && sla.response.state !== 'met' ? { clock: sla.response, kind: 'response' } : { clock: sla.resolution, kind: 'resolution' })
const finished = (ticket) => ['resolved', 'closed', 'rejected'].includes(ticket.status)

// The staff queue: view tabs with live counts, filters kept in the address, and a table that turns into cards on a phone.
// Saved filters live in a collapsed section so the page opens on the tickets, not on controls.
export function StaffQueuePage() {
  const [params, setParams] = useSearchParams()
  const query = Object.fromEntries(params.entries())
  const view = query.view ?? 'all'
  const page = Number(query.page ?? 1)
  const board = query.layout === 'board'
  const load = useCallback(() => authService.listStaffTickets({ ...query, view, page, ...(board ? { per_page: 100 } : {}) }), [query.q, query.status, query.priority, query.service, query.type, query.sort, query.assigned_to_id, view, page, board]) // eslint-disable-line react-hooks/exhaustive-deps
  const { data, error, isLoading, reload } = useAsync(load)
  const [selected, setSelected] = useState([])
  const [bulk, setBulk] = useState({ action: '', value: '' })
  const [bulkResult, setBulkResult] = useState(null)
  const [views, setViews] = useState([])
  const [viewName, setViewName] = useState('')
  const [viewError, setViewError] = useState(null)
  const [people, setPeople] = useState([])
  const [services, setServices] = useState([])
  const [moving, setMoving] = useState(null)
  const [moveError, setMoveError] = useState(null)
  useEffect(() => {
    authService.listSavedViews().then((result) => setViews(result.views)).catch(() => {})
    authService.listStaffPeople().then((result) => { setPeople(result.people); setServices(result.services ?? []) }).catch(() => {})
  }, [])

  // A selection only ever covers tickets that are on screen, so a change of list starts a new one.
  const listKey = [view, page, ...FILTER_KEYS.map((key) => query[key])].join('|')
  const [selectionFor, setSelectionFor] = useState(listKey)
  if (selectionFor !== listKey) {
    setSelectionFor(listKey)
    setSelected([])
    setBulkResult(null)
  }

  const set = (patch) => setParams((current) => {
    const next = new URLSearchParams(current)
    Object.entries({ page: undefined, ...patch }).forEach(([key, value]) => (value ? next.set(key, value) : next.delete(key)))
    return next
  }, { replace: true })
  const clearFilters = () => set(Object.fromEntries(FILTER_KEYS.map((key) => [key, undefined])))
  const toggle = (ref) => setSelected((current) => (current.includes(ref) ? current.filter((item) => item !== ref) : [...current, ref]))

  async function runBulk() {
    const body = { refs: selected, action: bulk.action }
    if (bulk.action === 'assign') body.assigned_to_id = Number(bulk.value)
    if (bulk.action === 'priority') body.priority = bulk.value
    if (bulk.action === 'transition') body.to = bulk.value
    try {
      const result = await authService.bulkStaffTickets(body)
      setBulkResult(result)
      setSelected([])
      reload()
    } catch (reason) {
      setBulkResult({ results: [], done: 0, error: reason.message })
    }
  }
  async function changeViews(call) {
    setViewError(null)
    try {
      const result = await call()
      setViews(result.views)
      return true
    } catch (reason) {
      setViewError(Object.values(reason.errors ?? {}).flat()[0] ?? reason.message)
      return false
    }
  }
  async function saveView() {
    const filters = Object.fromEntries(['view', 'q', 'status', 'priority', 'service', 'sort', 'layout'].map((key) => [key, query[key] ?? '']))
    if (await changeViews(() => authService.saveSavedView({ name: viewName.trim(), filters }))) setViewName('')
  }
  // A move (drag or menu) opens the same dialog as the ticket page, with exactly the fields that step needs.
  async function startMove(ticket, to) {
    setMoveError(null)
    try {
      const [detail, meta] = await Promise.all([authService.getStaffTicket(ticket.ref), authService.listStaffPeople().catch(() => ({ people: [] }))])
      const transition = (detail.ticket.allowed_transitions ?? []).find((item) => item.to === to)
      if (!transition) { setMoveError('That move is not available to you.'); return }
      setMoving({ ticket: detail.ticket, transition, meta })
    } catch (reason) {
      setMoveError(reason.message ?? 'Could not start that move.')
    }
  }

  const tickets = data?.tickets ?? []
  const counts = data?.counts ?? {}
  // The server says whether this person routes work; until it answers, nothing for routing is offered.
  const dispatch = data?.can_dispatch === true
  const offered = (list) => (dispatch ? list : list.filter((item) => !ROUTING_VIEWS.includes(item.id)))
  const primary = offered(PRIMARY_VIEWS)
  const more = offered(MORE_VIEWS)
  const tabViews = more.some((item) => item.id === view) ? [...primary, more.find((item) => item.id === view)] : primary
  const filtered = FILTER_KEYS.some((key) => query[key])
  const owner = query.assigned_to_id ? people.find((person) => String(person.id) === query.assigned_to_id)?.name ?? 'one person' : null
  const failures = (bulkResult?.results ?? []).filter((item) => !item.ok)
  const allSelectable = tickets.filter((ticket) => !ticket.is_legacy).map((ticket) => ticket.ref)
  const allSelected = allSelectable.length > 0 && allSelectable.every((ref) => selected.includes(ref))

  return (
    <section className="page">
      <PageHeader eyebrow={data && !dispatch ? 'My work' : 'Staff'} title={data && !dispatch ? 'My support tickets' : 'Support queue'} subtitle={data && !dispatch ? 'The tickets assigned to you or waiting for your review.' : 'Everything your agencies have asked for, in one place.'} />
      <div className="sup-tabbar">
        <SavedViewTabs views={tabViews} active={view} onChange={(next) => set({ view: next === 'all' ? undefined : next })} counts={counts} label="Ticket views" />
        <Select aria-label="More views" className="sup-more-views" value="" onChange={(event) => event.target.value && set({ view: event.target.value })}>
          <option value="">More views…</option>
          {more.map((item) => <option key={item.id} value={item.id}>{item.label} ({counts[item.id] ?? 0})</option>)}
        </Select>
      </div>
      <div className="sup-filters" role="search">
        <SearchField value={query.q ?? ''} onSearch={(q) => set({ q: q || undefined })} placeholder="ID, title or text (notes too)" />
        <Select label="Status" value={query.status ?? ''} onChange={(event) => set({ status: event.target.value })}><option value="">Any status</option>{LIFECYCLE_STATUSES.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}</Select>
        <Select label="Priority" value={query.priority ?? ''} onChange={(event) => set({ priority: event.target.value })}><option value="">Any priority</option>{PRIORITY_OPTIONS.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}</Select>
        <Select label="Service" value={query.service ?? ''} onChange={(event) => set({ service: event.target.value })}><option value="">Any service</option>{services.map((item) => <option key={item.key} value={item.key}>{item.label}</option>)}</Select>
        <Select label="Sort" value={query.sort ?? 'updated'} onChange={(event) => set({ sort: event.target.value === 'updated' ? undefined : event.target.value })}><option value="updated">Recently updated</option><option value="sla">Deadline first</option><option value="priority">Priority first</option><option value="created">Newest</option></Select>
        <div className="sup-layout" role="group" aria-label="Layout">
          <Button type="button" variant={board ? 'secondary' : 'primary'} aria-pressed={!board} onClick={() => set({ layout: undefined })}>Table</Button>
          <Button type="button" variant={board ? 'primary' : 'secondary'} aria-pressed={board} onClick={() => set({ layout: 'board' })}>Board</Button>
        </div>
      </div>
      <div className="sup-queue-bar">
        <p className="sup-count" role="status">{data?.pagination ? `${data.pagination.total} ticket${data.pagination.total === 1 ? '' : 's'}` : ' '}{owner ? ` owned by ${owner}` : ''}</p>
        {filtered && <Button type="button" variant="ghost" size="sm" onClick={clearFilters}>Clear filters</Button>}
        <details className="sup-saved">
          <summary>Saved filters{views.length > 0 ? ` (${views.length})` : ''}</summary>
          <div className="sup-views" role="group" aria-label="Saved filters">
            {views.length > 0 && (
              <ul className="sup-saved-list">
                {views.map((item) => (
                  <li key={item.id}>
                    <Button type="button" variant="secondary" size="sm" onClick={() => setParams(new URLSearchParams(Object.entries(item.filters)), { replace: true })}>{item.name}</Button>
                    <Button type="button" variant="ghost" size="sm" aria-label={`Delete saved view ${item.name}`} onClick={() => changeViews(() => authService.deleteSavedView(item.id))}><Icon name="trash" size={14} /></Button>
                  </li>
                ))}
              </ul>
            )}
            <Input label="Save these filters as" maxLength={60} value={viewName} onChange={(event) => setViewName(event.target.value)} error={viewError} />
            <Button type="button" variant="secondary" disabled={!viewName.trim()} onClick={saveView}>Save view</Button>
          </div>
        </details>
      </div>
      <ApiErrorMessage error={error} />
      {dispatch && selected.length > 0 && (
        <div className="sup-bulk" role="region" aria-label="Bulk actions">
          <strong>{selected.length} selected</strong>
          <Select label="Action" value={bulk.action} onChange={(event) => setBulk({ action: event.target.value, value: '' })}><option value="">Choose…</option><option value="assign">Assign to</option><option value="priority">Change priority</option><option value="transition">Change status</option></Select>
          {bulk.action === 'assign' && <Select label="Person" value={bulk.value} onChange={(event) => setBulk({ ...bulk, value: event.target.value })}><option value="">Choose…</option>{people.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}</Select>}
          {bulk.action === 'priority' && <Select label="New priority" value={bulk.value} onChange={(event) => setBulk({ ...bulk, value: event.target.value })}><option value="">Choose…</option>{PRIORITY_OPTIONS.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}</Select>}
          {bulk.action === 'transition' && <Select label="New status" value={bulk.value} onChange={(event) => setBulk({ ...bulk, value: event.target.value })} helperText="Other steps ask for details, so open the ticket for those."><option value="">Choose…</option>{BULK_STATUSES.map((value) => <option key={value} value={value}>{LIFECYCLE_STATUSES.find((item) => item.value === value)?.label}</option>)}</Select>}
          <Button type="button" disabled={!bulk.action || !bulk.value} onClick={runBulk}>Apply to {selected.length}</Button>
          <Button type="button" variant="ghost" onClick={() => setSelected([])}>Clear</Button>
        </div>
      )}
      {bulkResult && (
        <div className="sup-bulk-result" role="status">
          <strong>{bulkResult.error ?? `Done for ${bulkResult.done} of ${bulkResult.results.length}.`}</strong>
          {failures.length > 0 && <ul>{failures.map((item) => <li key={item.ref}>{item.ref}: {item.error}</li>)}</ul>}
        </div>
      )}
      {moveError && <p className="ui-field-error" role="alert">{moveError}</p>}
      {error && <Button type="button" variant="secondary" onClick={reload}>Try again</Button>}
      {isLoading && !data
        ? <div role="status" aria-label="Loading the queue"><Skeleton variant="row" /><Skeleton variant="row" /><Skeleton variant="row" /></div>
        : tickets.length === 0
          ? (
            <EmptyState title="Nothing here" action={filtered ? <Button type="button" variant="secondary" size="sm" onClick={clearFilters}>Clear filters</Button> : null}>
              {filtered ? 'No tickets match these filters.' : 'No tickets are in this view.'}
            </EmptyState>
          )
          : board ? <StaffBoard tickets={tickets} onMove={startMove} />
          : (
            <div className="sup-table-scroll"><table className="sup-queue sup-queue-main">
              <caption className="visually-hidden">Tickets</caption>
              <thead><tr>{dispatch && <th scope="col"><input type="checkbox" aria-label="Select all tickets on this page" checked={allSelected} disabled={allSelectable.length === 0} onChange={() => setSelected(allSelected ? [] : allSelectable)} /></th>}<th scope="col">Ticket</th><th scope="col">Priority</th><th scope="col">Status</th><th scope="col">Deadline</th><th scope="col">Owner</th><th scope="col">Updated</th></tr></thead>
              <tbody>
                {tickets.map((ticket) => (
                  <tr key={ticket.id} className={ticket.priority === 'urgent' && !finished(ticket) ? 'is-critical' : undefined}>
                    {dispatch && <td className="sup-cell-select"><input type="checkbox" aria-label={`Select ${ticket.ref}`} checked={selected.includes(ticket.ref)} disabled={ticket.is_legacy} onChange={() => toggle(ticket.ref)} /></td>}
                    <td className="sup-cell-ticket">
                      <Link className="sup-row-title" to={`/staff/tickets/${ticket.ref}`}>{ticket.title}</Link>{ticket.secret_flagged && <span className="sup-flag" title="Possible password or key in the text"> <Icon name="alert" size={14} /><span className="visually-hidden">Possible password or key in the text</span></span>}
                      <span className="sup-row-sub"><Link className="sup-ref" to={`/staff/tickets/${ticket.ref}`}>{ticket.ref}</Link><span>{ticket.agency?.name}{ticket.end_client ? ` · ${ticket.end_client.name}` : ''}</span><TypeBadge label={ticket.type_label ?? 'Project work'} /></span>
                    </td>
                    <td data-label="Priority"><LifecyclePriorityBadge priority={ticket.priority} label={ticket.priority_label} /></td>
                    <td data-label="Status"><LifecycleStatusBadge status={ticket.status} label={ticket.status_label} /></td>
                    <td data-label="Deadline">{ticket.sla && !finished(ticket) ? <SlaIndicator clock={nextClock(ticket.sla).clock} kind={nextClock(ticket.sla).kind} /> : <span className="sup-none">None running</span>}</td>
                    <td data-label="Owner">{ticket.assigned_to?.name ?? <span className="sup-none">{dispatch ? 'Unassigned' : 'Your project'}</span>}</td>
                    <td data-label="Updated"><RelativeTime date={ticket.updated_at} /></td>
                  </tr>
                ))}
              </tbody>
            </table></div>
          )}
      {data?.pagination && data.pagination.last_page > 1 && (
        <Pagination page={data.pagination.current_page} lastPage={data.pagination.last_page} total={data.pagination.total} noun="ticket" onPrevious={() => set({ page: String(page - 1) })} onNext={() => set({ page: String(page + 1) })} />
      )}
      {moving && <TransitionModal ticket={moving.ticket} transition={moving.transition} meta={moving.meta} onClose={() => setMoving(null)} onDone={() => { setMoving(null); reload() }} />}
    </section>
  )
}
