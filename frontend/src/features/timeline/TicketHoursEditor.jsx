import { Badge, StatusBadge } from '../../components/ui'
import { formatHours, formatShortDate } from '../../lib/format'
import { MIN_TICKET_HOURS } from './scheduleDraft'

const dates = (ticket) => (ticket.start_date ? `${formatShortDate(ticket.start_date)}${ticket.due_date && ticket.due_date !== ticket.start_date ? ` – ${formatShortDate(ticket.due_date)}` : ''}` : 'Not dated yet')

// Step 2: each ticket's own hours, set by the admin, always measured against the one project total.
export function TicketHoursEditor({ summary, locked, errorFor, onHours }) {
  const { rows, inTickets, projectTotal, remaining, over } = summary
  if (rows.length === 0) return <p className="ui-muted">No tickets on this project yet. Its {formatHours(projectTotal)} are general project work.</p>

  return (
    <>
      <ul className="sch-tickets" aria-label="Ticket hours">
        {rows.map((ticket) => {
          const error = errorFor(ticket.id) ?? ticket.problem
          const name = ticket.key ?? ticket.title
          return (
            <li key={ticket.id} className={`sch-ticket${ticket.changed ? ' is-changed' : ''}${error ? ' is-bad' : ''}`}>
              <div className="sch-ticket-name">
                <strong>{ticket.key && <span className="sch-key">{ticket.key}</span>} {ticket.title}</strong>
                <span className="sch-ticket-meta">
                  <StatusBadge status={ticket.status} />
                  {ticket.service && <Badge variant="info">{ticket.service}</Badge>}
                  {ticket.timeline_status !== 'confirmed' && <Badge variant="warning">Not confirmed</Badge>}
                  <small>{dates(ticket)}{ticket.logged > 0 && ` · ${formatHours(ticket.logged)} logged`}</small>
                </span>
              </div>
              <div className="sch-ticket-hours">
                <span className="sch-input">
                  <input type="number" min={MIN_TICKET_HOURS} step="0.25" inputMode="decimal" value={ticket.value} disabled={locked || ticket.closed} onChange={(event) => onHours(ticket.id, event.target.value)} aria-label={`Hours for ${name}`} aria-invalid={Boolean(error)} />
                  <span aria-hidden="true">h</span>
                </span>
                {ticket.closed ? <small>Finished: keeps its hours</small> : ticket.changed && <small>Was {formatHours(ticket.estimated_hours)}</small>}
                {error && <small className="tl-warn" role="alert">{error}</small>}
              </div>
            </li>
          )
        })}
      </ul>
      <p className={`sch-ticket-sum${over ? ' is-over' : ''}`}>
        <span>Tickets <strong>{formatHours(inTickets)}</strong> of <strong>{formatHours(projectTotal)}</strong></span>
        <strong>{over ? `${formatHours(-remaining)} over` : `${formatHours(remaining)} remaining`}</strong>
      </p>
    </>
  )
}
