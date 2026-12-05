import { Button } from '../../components/ui'
import { hours } from './managerFormat'

const count = (n, one, many) => `${n} ${n === 1 ? one : many}`

/** What on this date wants a decision from the manager, worst first. Read from the day already on the screen. */
export function needs(people) {
  const items = []
  const add = (row, kind, text) => items.push({ key: `${row.employee.id}-${kind}`, kind, row, text })
  for (const row of people) {
    if (row.over > 0) add(row, 'clash', `${hours(row.over)} booked beyond the day, for example on leave. Ask the admin to move it.`)
    if (row.blocked > 0) add(row, 'blocked', `${count(row.blocked, 'ticket is', 'tickets are')} blocked.`)
    if (row.overdue > 0) add(row, 'overdue', `${count(row.overdue, 'ticket is', 'tickets are')} overdue.`)
    if (row.without_ticket > 0) add(row, 'no_tickets', `${hours(row.without_ticket)} booked without a ticket.`)
    if (row.free > 0) add(row, 'free', `${hours(row.free)} of the day not booked by any project.`)
    if (row.in_review > 0) add(row, 'in_review', `${count(row.in_review, 'ticket is', 'tickets are')} in review.`)
  }
  const order = ['clash', 'blocked', 'overdue', 'no_tickets', 'free', 'in_review']
  return items.sort((a, b) => order.indexOf(a.kind) - order.indexOf(b.kind))
}

export function NeedsYou({ people, onTickets }) {
  const items = needs(people)
  return (
    <section className="mgr-section" aria-label="Needs you">
      <h3>Needs you</h3>
      {items.length === 0 ? <p className="mgr-muted">Nothing needs you on this day.</p> : (
        <ul className="mgr-needs">
          {items.map((item) => (
            <li key={item.key} className={`is-${item.kind}`}>
              <span><b>{item.row.employee.name}</b> · {item.row.agency?.name}: {item.text}</span>
              {item.kind === 'no_tickets' && <Button type="button" variant="secondary" onClick={() => onTickets(item.row.employee)} aria-label={`Add tickets for ${item.row.employee.name}`}>Add tickets</Button>}
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}
