import { useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { Button, Card, CreatedByChip, DropdownMenu, EmptyState, Icon, Modal, PriorityBadge, ScheduleSummary, StatusBadge, TicketKey } from '../../../../components/ui'
import { formatDate, formatHoursOf } from '../../../../lib/format'
import { isWaitingOnViewer } from '../../../../lib/ticketStatus'
import { WaitingChip } from '../../../tickets'
import { WorkOrderBadges } from '../../../workorder/WorkOrderView'

const CLOSED = ['done', 'cancelled']
const WAITING_STATUSES = ['waiting_on_client', 'in_review']

const isWaitingTicket = (ticket, role) =>
  !CLOSED.includes(ticket.status)
  && (WAITING_STATUSES.includes(ticket.status) || isWaitingOnViewer(ticket.waiting_on, role))

/**
 * Primary daily workspace for a project: filterable, searchable ticket list with compact
 * progress bars, clear waiting indicators, and streamlined row actions.
 */
export function ProjectTicketsPanel({
  project,
  tickets,
  user,
  labels,
  filter,
  onFilterChange,
  canEdit,
  canAddTicket,
  isOwner,
  isSaving,
  onAddTicket,
  onEditTicket,
  onMoveTicket,
  onDuplicateTicket,
  onAssignTicket,
  onCancelTicket,
}) {
  const [search, setSearch] = useState('')
  const [pendingCancel, setPendingCancel] = useState(null)

  const counts = useMemo(() => ({
    all: tickets.length,
    open: tickets.filter((ticket) => !CLOSED.includes(ticket.status)).length,
    waiting: tickets.filter((ticket) => isWaitingTicket(ticket, user.role)).length,
    done: tickets.filter((ticket) => CLOSED.includes(ticket.status)).length,
  }), [tickets, user.role])

  const visible = useMemo(() => {
    const query = search.trim().toLowerCase()
    return tickets.filter((ticket) => {
      if (filter === 'open' && CLOSED.includes(ticket.status)) return false
      if (filter === 'waiting' && !isWaitingTicket(ticket, user.role)) return false
      if (filter === 'done' && !CLOSED.includes(ticket.status)) return false
      if (!query) return true
      return [ticket.key, ticket.title, ticket.description]
        .filter(Boolean)
        .some((text) => String(text).toLowerCase().includes(query))
    })
  }, [tickets, filter, search, user.role])

  const canReorder = canEdit && filter === 'all' && search.trim() === ''
  const filters = [
    { id: 'all', label: 'All', count: counts.all },
    { id: 'open', label: 'Open', count: counts.open },
    { id: 'waiting', label: 'Waiting on you', count: counts.waiting },
    { id: 'done', label: 'Completed', count: counts.done },
  ]

  async function confirmCancel() {
    if (!pendingCancel) return
    const target = pendingCancel
    setPendingCancel(null)
    await onCancelTicket(target)
  }

  return (
    <Card
      title="Tickets"
      header={(
        <div className="project-tickets-header">
          <div>
            <h2>Tickets</h2>
            <p>Tickets are slices of the project’s scheduled hours and dates.</p>
          </div>
          {canAddTicket && (
            <Button type="button" size="sm" onClick={onAddTicket}>
              <Icon name="plus" size={15} /> {project.status === 'completed' ? 'Create ticket' : 'Add ticket'}
            </Button>
          )}
        </div>
      )}
    >
      {tickets.length > 0 && (
        <div className="pd-tickets-toolbar">
          <div className="pd-filter-pills" role="group" aria-label="Filter tickets">
            {filters.map((item) => (
              <button
                key={item.id}
                type="button"
                className={`pd-pill${filter === item.id ? ' is-active' : ''}`}
                aria-pressed={filter === item.id}
                onClick={() => onFilterChange(item.id)}
              >
                <span>{item.label}</span>
                <span className="pd-pill-count">{item.count}</span>
              </button>
            ))}
          </div>
          <div className="pd-search-wrap">
            <Icon name="search" size={15} />
            <input
              type="search"
              className="pd-search-input"
              aria-label="Search tickets"
              placeholder="Search key or title…"
              value={search}
              onChange={(event) => setSearch(event.target.value)}
            />
          </div>
        </div>
      )}

      {tickets.length === 0 ? (
        <EmptyState
          title="No tickets yet"
          action={canAddTicket ? <Button type="button" onClick={onAddTicket}>Add the first ticket</Button> : null}
        >
          Break the project’s hours into tickets so work can be planned.
        </EmptyState>
      ) : visible.length === 0 ? (
        <EmptyState
          title="No matching tickets"
          action={<Button type="button" variant="secondary" size="sm" onClick={() => { onFilterChange('all'); setSearch('') }}>Clear filters</Button>}
        >
          Try another filter or search term.
        </EmptyState>
      ) : (
        <ol className="pd-ticket-list">
          {visible.map((ticket, index) => {
            const isClosed = CLOSED.includes(ticket.status)
            const waiting = isWaitingTicket(ticket, user.role)
            const estimated = Number(ticket.estimated_hours) || 0
            const logged = Number(ticket.logged_hours) || 0
            const hoursPercent = estimated > 0 ? Math.min(100, Math.round((logged / estimated) * 100)) : 0
            const position = tickets.findIndex((item) => item.id === ticket.id)

            const menuItems = [
              { label: 'Open ticket', to: `/tickets/${ticket.key}` },
              ...(canEdit && !isClosed ? [
                { label: 'Duplicate', disabled: isSaving, onClick: () => onDuplicateTicket(ticket) },
                ...(ticket.status === 'todo' && (isOwner || ticket.created_by === user.id)
                  ? [{ label: 'Give to…', disabled: isSaving, onClick: () => onAssignTicket(ticket) }]
                  : []),
                { label: 'Cancel ticket', danger: true, separator: true, disabled: isSaving, onClick: () => setPendingCancel(ticket) },
              ] : []),
            ]

            return (
              <li
                key={ticket.id}
                className={`pd-ticket-row${waiting ? ' is-waiting' : ''}${isClosed ? ' is-closed' : ''}`}
              >
                <div className="pd-ticket-top">
                  <span className="pd-ticket-pos" title={`Position ${position + 1}`}>
                    {position + 1}
                  </span>
                  <div className="pd-ticket-head">
                    <div className="pd-ticket-eyebrow">
                      <TicketKey ticketKey={ticket.key} />
                      <CreatedByChip role={ticket.created_by_role} name={ticket.created_by_name} />
                    </div>
                    <h3 className="pd-ticket-title">
                      <Link to={`/tickets/${ticket.key}`}>{ticket.title}</Link>
                    </h3>
                    {ticket.description && <p className="pd-ticket-desc">{ticket.description}</p>}
                  </div>
                  <div className="pd-ticket-actions">
                    {canEdit && !isClosed && (
                      <>
                        {canReorder && (
                          <>
                            <Button
                              type="button"
                              variant="ghost"
                              size="sm"
                              disabled={index === 0 || isSaving}
                              aria-label={`Move ${ticket.title} up`}
                              onClick={() => onMoveTicket(ticket, -1)}
                            >
                              ↑
                            </Button>
                            <Button
                              type="button"
                              variant="ghost"
                              size="sm"
                              disabled={index === visible.length - 1 || isSaving}
                              aria-label={`Move ${ticket.title} down`}
                              onClick={() => onMoveTicket(ticket, 1)}
                            >
                              ↓
                            </Button>
                          </>
                        )}
                        <Button type="button" variant="secondary" size="sm" onClick={() => onEditTicket(ticket)}>
                          Edit
                        </Button>
                      </>
                    )}
                    <DropdownMenu label={`Actions for ${ticket.key}`} items={menuItems} />
                  </div>
                </div>

                <div className="pd-ticket-meta">
                  <div className="pd-ticket-badges">
                    <StatusBadge status={ticket.status} role={user.role} />
                    <PriorityBadge priority={ticket.priority} />
                    <WaitingChip ticket={ticket} role={user.role} />
                    {ticket.over_estimate && <span className="time-progress-badge">Over estimate</span>}
                    <WorkOrderBadges summary={ticket.details_summary} />
                  </div>

                  <div className="pd-ticket-stats">
                    <span className="pd-ticket-hours" title="Logged of estimated hours">
                      <strong>{formatHoursOf(ticket.logged_hours, ticket.estimated_hours, { between: ' / ' })}</strong>
                      {estimated > 0 && (
                        <span className={`pd-ticket-hours-bar${ticket.over_estimate ? ' is-over' : ''}`} aria-hidden="true">
                          <span style={{ width: `${hoursPercent}%` }} />
                        </span>
                      )}
                    </span>
                    <span>
                      <Icon name="chat" size={13} /> {ticket.comments_count ?? 0}
                    </span>
                  </div>
                </div>

                {(ticket.due_date || ticket.schedule?.length > 0) && (
                  <div className="pd-ticket-schedule">
                    {ticket.due_date && (
                      <span>{labels.dueDate} <strong>{formatDate(ticket.due_date)}</strong></span>
                    )}
                    <ScheduleSummary schedule={ticket.schedule} />
                  </div>
                )}
              </li>
            )
          })}
        </ol>
      )}

      <Modal
        open={Boolean(pendingCancel)}
        onClose={() => !isSaving && setPendingCancel(null)}
        title="Cancel ticket?"
        footer={(
          <>
            <Button type="button" variant="secondary" disabled={isSaving} onClick={() => setPendingCancel(null)}>Keep ticket</Button>
            <Button type="button" variant="danger" loading={isSaving} loadingText="Cancelling…" onClick={confirmCancel}>Cancel ticket</Button>
          </>
        )}
      >
        <p>
          <strong>{pendingCancel?.key} · {pendingCancel?.title}</strong> will be cancelled and its remaining scheduled hours released.
        </p>
      </Modal>
    </Card>
  )
}
