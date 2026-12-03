import { useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { Badge, EmptyState, FilterChips, Icon, PriorityBadge, StatusBadge, StructuredText, TicketKey } from '../../../components/ui'
import { formatDate, formatDateRange, formatHours } from '../../../lib/format'
import { WorkOrderBadges } from '../../workorder/WorkOrderView'
import './projectTickets.css'

const FILTERS = [{ value: 'all', label: 'All' }, { value: 'open', label: 'Open' }, { value: 'done', label: 'Done' }]

// Who has the ball, in plain words. The admin payload carries the status but not `waiting_on`, so it is read from the status.
const BALL = {
  todo: 'Employee to start',
  in_progress: 'Employee is working',
  changes_requested: 'Employee to fix',
  blocked: 'Blocked',
  in_internal_review: 'Our team to review',
  in_review: 'Agency to review',
  waiting_on_client: 'Agency to answer',
  done: 'Finished',
  cancelled: 'Cancelled',
}

const isClosed = (ticket) => ['done', 'cancelled'].includes(ticket.status)

// Tickets under the service they are for (in the order the agency listed the services), then everything without one.
function groupTickets(tickets, services) {
  const groups = services.map((service) => ({ key: String(service.id), label: service.label, estimate: service.estimated_hours, tickets: [] }))
  const general = { key: 'general', label: 'General project work', estimate: null, tickets: [] }
  tickets.forEach((ticket) => {
    const group = groups.find((item) => item.key === String(ticket.project_service_id)) ?? general
    group.tickets.push(ticket)
  })
  return [...groups, general].filter((group) => group.tickets.length > 0)
}

function HoursCell({ ticket }) {
  const estimated = Number(ticket.estimated_hours)
  const logged = Number(ticket.logged_hours)
  const share = estimated > 0 ? Math.min(100, (logged / estimated) * 100) : 0
  return (
    <div className="apt-hours" title="Logged of estimated hours">
      <span>{formatHours(logged)} <small>{estimated > 0 ? `of ${formatHours(estimated)}` : 'logged · no estimate'}</small></span>
      {estimated > 0 && <span className={`apt-bar${ticket.over_estimate ? ' is-over' : ''}`} aria-hidden="true"><i style={{ width: `${share}%` }} /></span>}
      {ticket.over_estimate && <small className="apt-over">Over estimate</small>}
    </div>
  )
}

// The opened row: what the agency asked for on the left, the facts about the ticket on the right.
function TicketDetail({ ticket, serviceLabel }) {
  const days = [...(ticket.schedule ?? [])].sort((a, b) => a.work_date.localeCompare(b.work_date))
  const planned = days.reduce((sum, day) => sum + (Number(day.hours) || 0), 0)
  const comments = ticket.comments_count ?? 0

  return (
    <div className="apt-panel">
      <div className="apt-panel-main">
        <h4>Description</h4>
        <StructuredText text={ticket.description} omit={serviceLabel ? { Service: serviceLabel } : {}} empty="No description provided." />
        <WorkOrderBadges summary={ticket.details_summary} />
      </div>
      <div className="apt-panel-side">
        <h4>Schedule</h4>
        {days.length === 0 ? <p className="apt-muted">Not scheduled yet</p> : (
          <>
            <ul className="apt-days" aria-label={`Scheduled days of ${ticket.key}`}>
              {days.map((day) => <li key={day.work_date}><span>{formatDate(day.work_date)}</span><strong>{formatHours(day.hours)}</strong></li>)}
            </ul>
            {days.length > 1 && <p className="apt-days-total"><span>Total, {days.length} days</span><strong>{formatHours(planned)}</strong></p>}
          </>
        )}
        <dl className="apt-facts">
          <div><dt>Created by</dt><dd>{ticket.creator?.name ?? 'Account removed'}</dd></div>
          <div><dt>Comments</dt><dd>{comments}</dd></div>
        </dl>
        <Link className="ui-button ui-button-secondary ui-button-sm apt-panel-open" to={`/tickets/${ticket.key}`}>Open full ticket</Link>
      </div>
    </div>
  )
}

function TicketRow({ ticket, serviceLabel, open, onToggle }) {
  const when = ticket.start_date ? formatDateRange(ticket.start_date, ticket.due_date) : 'Not scheduled'
  return (
    <>
      <tr className={`apt-row${isClosed(ticket) ? ' is-closed' : ''}${open ? ' is-open' : ''}`}>
        <td data-label="Ticket">
          <div className="apt-title">
            <Link to={`/tickets/${ticket.key}`}><TicketKey ticketKey={ticket.key} /> {ticket.title}</Link>
            <small>{when}</small>
          </div>
        </td>
        <td data-label="Status">
          <StatusBadge status={ticket.status} />
          <small className="apt-ball">{BALL[ticket.status] ?? ''}</small>
        </td>
        <td data-label="Priority"><PriorityBadge priority={ticket.priority} /></td>
        <td data-label="Hours"><HoursCell ticket={ticket} /></td>
        <td data-label="Actions" className="apt-actions">
          <div className="apt-action-row">
            <button type="button" className="apt-toggle" aria-expanded={open} aria-label={`${open ? 'Hide' : 'Show'} details of ${ticket.key}`} onClick={onToggle}>
              <span>{open ? 'Hide' : 'Details'}</span>
              <Icon name="arrow" size={14} className="apt-caret" />
            </button>
            <Link className="apt-open" to={`/tickets/${ticket.key}`} aria-label={`Open ${ticket.key}`}>Open</Link>
          </div>
        </td>
      </tr>
      {open && (
        <tr className="apt-detail">
          <td colSpan={5}><TicketDetail ticket={ticket} serviceLabel={serviceLabel} /></td>
        </tr>
      )}
    </>
  )
}

// The project's tickets as one table, grouped by the service each one is for, so it is clear what every ticket is about,
// who is waiting on whom, and how many hours it has used. Each row opens for the description and schedule.
export function ProjectTicketsTable({ tickets, services = [] }) {
  const [filter, setFilter] = useState('all')
  const [openIds, setOpenIds] = useState([])
  const toggle = (id) => setOpenIds((current) => (current.includes(id) ? current.filter((item) => item !== id) : [...current, id]))

  const visible = useMemo(() => tickets.filter((ticket) => (filter === 'open' ? !isClosed(ticket) : filter === 'done' ? ticket.status === 'done' : true)), [tickets, filter])
  const groups = useMemo(() => groupTickets(visible, services), [visible, services])
  const open = tickets.filter((ticket) => !isClosed(ticket)).length

  if (tickets.length === 0) {
    return <EmptyState icon={<Icon name="ticket" size={22} />} title="No tickets yet">The agency has not broken this project into tickets yet.</EmptyState>
  }

  return (
    <div className="apt">
      <div className="apt-toolbar">
        <FilterChips label="Show tickets" options={FILTERS} value={filter} onChange={setFilter} />
        <span className="apt-count">{open} open · {tickets.length - open} closed</span>
      </div>
      {groups.length === 0 ? (
        <p className="apt-empty">No tickets match this filter.</p>
      ) : (
        <table className="apt-table">
          <thead>
            <tr><th scope="col">Ticket</th><th scope="col">Status</th><th scope="col">Priority</th><th scope="col">Hours</th><th scope="col"><span className="sr-only">Actions</span></th></tr>
          </thead>
          {groups.map((group) => {
            const hours = group.tickets.reduce((sum, ticket) => sum + (ticket.status === 'cancelled' ? 0 : Number(ticket.estimated_hours)), 0)
            return (
              <tbody key={group.key}>
                <tr className="apt-group">
                  <th scope="rowgroup" colSpan={5}>
                    <span className="apt-group-name">{group.key === 'general' ? group.label : <Badge variant="info">{group.label}</Badge>}</span>
                    <span className={`apt-group-meta${group.estimate != null && hours > Number(group.estimate) ? ' is-over' : ''}`}>{group.tickets.length} ticket{group.tickets.length === 1 ? '' : 's'} · {formatHours(hours)}{group.estimate != null ? ` of ${formatHours(group.estimate)} estimated` : ''}</span>
                  </th>
                </tr>
                {group.tickets.map((ticket) => <TicketRow key={ticket.id} ticket={ticket} serviceLabel={group.key === 'general' ? null : group.label} open={openIds.includes(ticket.id)} onToggle={() => toggle(ticket.id)} />)}
              </tbody>
            )
          })}
        </table>
      )}
    </div>
  )
}
