import { useId } from 'react'
import { WorkOrderBadges } from '../../workorder/WorkOrderView'
import { Badge, Button, DropdownMenu, DueText, PriorityBadge, StatusBadge, TicketKey } from '../../../components/ui'
import { formatHours, formatHoursOf } from '../../../lib/format'
import { isWaitingOnViewer } from '../../../lib/ticketStatus'
import { WaitingChip } from '../../tickets'
import { TimerButton } from '../../time'
import { useWorkspace } from '../useWorkspace'

// "Overdue" is already said by the due text ("1 day overdue"), so only a carried-over ticket needs its own badge.
const LATE = { carried_over: ['Carried over', 'warning'] }

/**
 * One ticket as a plain article, kept to a fixed shape so a list lines up: key and title, one muted line (project, hours,
 * comments), a row of chips, and on the right the timer, the main action, a menu for the rest, and Open. Nothing
 * interactive is nested inside anything else interactive, so it reads and tabs cleanly.
 */
export function TicketItem({ ticket, showProject = true }) {
  const headingId = useId()
  const { clock, openTicket, runAction, busyTicket } = useWorkspace()
  const actions = (ticket.allowed_actions ?? []).filter((action) => !action.requires_comment)
  const needsComment = (ticket.allowed_actions ?? []).some((action) => action.requires_comment)
  const [primary, ...rest] = actions
  const menu = [
    ...rest.map((action) => ({ label: action.label, onClick: () => runAction(ticket, action) })),
    ...(needsComment ? [{ label: 'More actions', to: `/tickets/${ticket.key}` }] : []),
  ]
  const late = LATE[ticket.late]
  const comments = Number(ticket.comments_count) || 0
  const meta = [
    showProject ? [ticket.project_title, ticket.agency_name].filter(Boolean).join(' · ') : null,
    formatHoursOf(ticket.logged_hours, ticket.estimated_hours, { between: ' / ' }),
    comments > 0 ? `${comments} ${comments === 1 ? 'comment' : 'comments'}` : null,
  ].filter(Boolean)

  return (
    <article className="ew-ticket" aria-labelledby={headingId}>
      <div className="ew-ticket-main">
        <div className="ew-ticket-head">
          <TicketKey ticketKey={ticket.key} />
          <h3 id={headingId} className="ew-ticket-title">{ticket.title}</h3>
        </div>
        <p className="ew-muted ew-ticket-meta">
          {meta.join(' · ')}
          {ticket.over_estimate && <> · <strong className="ew-over">Over estimate</strong></>}
        </p>
        <div className="ew-ticket-badges">
          <StatusBadge status={ticket.status} role="employee" />
          {/* Everything on this screen is the employee's own work, so "Waiting on you" on every row says nothing. */}
          {!isWaitingOnViewer(ticket.waiting_on, 'employee') && <WaitingChip ticket={ticket} role="employee" />}
          <PriorityBadge priority={ticket.priority} />
          <WorkOrderBadges summary={ticket.details_summary} />
          {late && <Badge variant={late[1]}>{late[0]}</Badge>}
          {ticket.helper && <Badge variant="info">{ticket.helper.is_you ? `Support for ${ticket.agency_name ?? 'another agency'}` : `With ${ticket.helper.name}`}</Badge>}
          {ticket.hours_request && <Badge variant="info">Asked for +{formatHours(ticket.hours_request.hours)}</Badge>}
          <DueText dueDate={ticket.due_date} status={ticket.status} today={clock.today} />
        </div>
        {ticket.status_reason && ['blocked', 'waiting_on_client', 'changes_requested'].includes(ticket.status) && (
          <p className="ew-ticket-reason"><strong>Reason:</strong> {ticket.status_reason}</p>
        )}
      </div>
      <div className="ew-ticket-actions">
        <TimerButton ticket={ticket} />
        {primary && (
          <Button type="button" size="sm" loading={busyTicket === ticket.id} onClick={() => runAction(ticket, primary)}>{primary.label}</Button>
        )}
        <Button type="button" size="sm" variant="secondary" aria-label={`Open ${ticket.key ?? ''} ${ticket.title}`.trim()} onClick={() => openTicket(ticket)}>Open</Button>
        {menu.length > 0 && <DropdownMenu label={`More actions for ${ticket.key ?? ticket.title}`} items={menu} />}
      </div>
    </article>
  )
}

export function TicketList({ tickets, label, showProject = true }) {
  return (
    <ul className="ew-ticket-list" aria-label={label}>
      {tickets.map((ticket) => <li key={ticket.id}><TicketItem ticket={ticket} showProject={showProject} /></li>)}
    </ul>
  )
}
