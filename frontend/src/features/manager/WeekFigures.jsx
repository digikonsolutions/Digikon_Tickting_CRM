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

const count = (n, one, many) => `${n} ${n === 1 ? one : many}`

/** One sentence for the week: was the team kept busy, and is anything late? */
function weekVerdict(figures) {
  if (figures === null) return ['This week has not begun.', 'quiet']
  if (figures.people.length === 0) return ['No one works in their agencies yet.', 'quiet']
  const { count: short, of } = figures.short_days
  if (of === 0) return ['No working days yet this week.', 'quiet']
  if (short === 0 && figures.overdue === 0) return ['A good week: every working day was full and nothing is overdue.', 'ok']
  const parts = []
  if (short > 0) parts.push(`${short} of ${of} working days had empty hours or hours without a ticket`)
  if (figures.overdue > 0) parts.push(`${count(figures.overdue, 'ticket is', 'tickets are')} overdue`)
  return [`${parts.join(', and ')}.`.replace(/^./, (c) => c.toUpperCase()), figures.overdue > 0 ? 'bad' : 'warn']
}

/** One manager's week as a plain block: a verdict, who had short days, and the figures behind it. */
export function ManagerWeekCard({ manager, figures, suffix }) {
  const [text, tone] = weekVerdict(figures)
  const link = `/admin/managers/${manager.id}${suffix}`
  const short = (figures?.people ?? []).filter((p) => p.short_days > 0).sort((a, b) => b.short_days - a.short_days)
  return (
    <article className="mgr-line" aria-label={manager.name}>
      <header className="mgr-line-head">
        <Link className="mgr-who" to={link}><Avatar name={manager.name} src={manager.photo_url} /><span><b>{manager.name}</b><small>{figures ? `${count(figures.people.length, 'person', 'people')} in their team · ${figures.complete ? 'whole week' : `up to ${shortDay(figures.to)}`}` : 'Week not started'}</small></span></Link>
        <Link className="mgr-link" to={link}>Open their week</Link>
      </header>
      <p className={`mgr-verdict is-${tone}`}>{text}</p>
      {short.length > 0 && (
        <ul className="mgr-attn">
          {short.map((p) => (
            <li key={p.employee.id}><Avatar name={p.employee.name} size="sm" /><span><b>{p.employee.name}</b>{p.short_days} of {p.working_days} days short · {hours(p.booked)} booked of {hours(p.day)} they could work · {hours(p.worked)} worked</span></li>
          ))}
        </ul>
      )}
      {figures && figures.people.length > 0 && (
        <>
          <dl className="mgr-facts">
            <div><dt>Hours worked of booked</dt><dd>{worked(figures)}</dd></div>
            <div><dt>Due tickets done on time</dt><dd>{ratio(figures.on_time, 'None due')}</dd></div>
            <div><dt>Overdue now</dt><dd>{figures.overdue}</dd></div>
            <div><dt>Sent back in review</dt><dd>{ratio(figures.rework, 'No reviews')}</dd></div>
            <div><dt>Tickets lent</dt><dd>{figures.lent}</dd></div>
          </dl>
          <p className="mgr-muted">Busiest and quietest: {balanceText(figures.balance)}.</p>
        </>
      )}
    </article>
  )
}
