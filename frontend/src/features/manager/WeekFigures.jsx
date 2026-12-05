import { Link } from 'react-router-dom'
import { Avatar } from '../../components/ui'
import { hours, shortDay } from './managerFormat'

const ratio = ({ count, of }, none) => (of === 0 ? none : `${count} of ${of}`)
const balanceText = (balance) => (balance ? `${balance.most.name} ${balance.most.percent}% booked, ${balance.least.name} ${balance.least.percent}%` : 'Needs two people')
const worked = (figures) => `${hours(figures.hours.worked)} of ${hours(figures.hours.booked)}`

/** How one week went: several figures, each saying what it was counted from, and no overall score. */
export function WeekFigures({ figures }) {
  const items = [
    ['Short days', ratio(figures.short_days, 'No working days'), 'Days with time unbooked or without a ticket', figures.short_days.count > 0],
    ['Worked of booked', worked(figures), `${hours(figures.hours.day)} available`, false],
    ['Due tickets on time', ratio(figures.on_time, 'None due'), 'Finished by their date', figures.on_time.count < figures.on_time.of],
    ['Overdue now', figures.overdue, 'Open tickets past their date', figures.overdue > 0],
    ['Sent back in review', ratio(figures.rework, 'No reviews'), 'Reviews asking for changes', figures.rework.count > 0],
    ['Tickets lent', figures.lent, 'To someone with free time', false],
  ]
  return (
    <section className="mgr-section" aria-label="How the week went">
      <h3>How the week went</h3>
      <p className="mgr-muted">{figures.complete ? 'The whole week.' : `So far, up to ${shortDay(figures.to)}.`} Hours are of the people in the team now. There is no overall score.</p>
      <dl className="mgr-figures">
        {items.map(([label, value, note, warn]) => (
          <div key={label} className={warn ? 'is-warn' : undefined}><dt>{label}</dt><dd>{value}</dd><dd className="mgr-muted">{note}</dd></div>
        ))}
      </dl>
      <p className="mgr-muted">Balance: {balanceText(figures.balance)}.</p>
    </section>
  )
}

/** Every manager's week side by side, in name order. */
export function ManagersWeek({ rows, suffix }) {
  return (
    <div className="mgr-scroll">
      <table className="mgr-table">
        <thead><tr><th scope="col">Manager</th><th scope="col">Short days</th><th scope="col">Worked of booked</th><th scope="col">On time</th><th scope="col">Overdue now</th><th scope="col">Sent back</th><th scope="col">Lent</th><th scope="col">Balance</th></tr></thead>
        <tbody>
          {rows.map(({ manager, figures }) => (
            <tr key={manager.id}>
              <th scope="row"><Link className="mgr-who" to={`/admin/managers/${manager.id}${suffix}`}><Avatar name={manager.name} src={manager.photo_url} size="sm" /><b>{manager.name}</b></Link></th>
              {figures === null ? <td colSpan={7}>This week has not begun.</td> : (
                <>
                  <td className={figures.short_days.count > 0 ? 'is-warn' : undefined}>{ratio(figures.short_days, 'None')}</td>
                  <td>{worked(figures)}</td>
                  <td>{ratio(figures.on_time, 'None due')}</td>
                  <td className={figures.overdue > 0 ? 'is-warn' : undefined}>{figures.overdue}</td>
                  <td>{ratio(figures.rework, 'No reviews')}</td>
                  <td>{figures.lent}</td>
                  <td>{balanceText(figures.balance)}</td>
                </>
              )}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}
