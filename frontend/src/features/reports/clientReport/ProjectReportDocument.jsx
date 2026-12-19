import { formatDate, formatDateRange } from '../../../lib/format'
import { appLocale } from '../../../lib/locale'
import { inkOn } from './ClientReportDocument'

const number = (value, unit) => {
  if (value === null || value === undefined) return '—'
  const text = new Intl.NumberFormat(appLocale(), { maximumFractionDigits: 1 }).format(value)
  return unit === 'h' ? `${text} h` : unit === '%' ? `${text}%` : text
}

const SCHEDULE = {
  on_track: ['On track', 'good'],
  late: ['Finish date at risk', 'warn'],
  overdue: ['Past due date', 'bad'],
  completed: ['Delivered', 'good'],
  cancelled: ['Cancelled', 'muted'],
}

function TicketTable({ title, items, empty, dateLabel, dateOf }) {
  return (
    <section className="crd-section">
      <h2>{title} <span className="crd-count">{items.length}</span></h2>
      {items.length === 0 ? <p className="crd-muted">{empty}</p> : (
        <table className="crd-table">
          <thead><tr><th scope="col">Task</th><th scope="col">Estimate</th><th scope="col">{dateLabel}</th></tr></thead>
          <tbody>
            {items.map((item, index) => (
              <tr key={`${item.key ?? item.title}-${index}`}>
                <td>{item.key && <span className="crd-key">{item.key}</span>}{item.title}</td>
                <td>{item.estimated_hours ? number(item.estimated_hours, 'h') : '—'}</td>
                <td>{dateOf(item) ? formatDate(dateOf(item)) : '—'}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </section>
  )
}

/**
 * One project's status report as a document, in the agency's brand: where it stands, the numbers, tasks done / in
 * progress / to do and hours per week. Shown to the owner and the client, on a shared link, and printed as a PDF.
 */
export function ProjectReportDocument({ report }) {
  const color = report.agency.color || '#0c66e4'
  const { project, numbers } = report
  const facts = report.summary ? report.summary.points : report.facts
  const [scheduleLabel, scheduleTone] = SCHEDULE[project.schedule] ?? [project.schedule, 'muted']
  const most = Math.max(1, ...report.hours_by_week.map((row) => row.hours))

  return (
    <article className="crd" style={{ '--crd-brand': color, '--crd-ink': inkOn(color) }} aria-label={`${project.title}: project report`}>
      <header className="crd-head">
        <div className="crd-brand">
          {report.agency.logo_url ? <img src={report.agency.logo_url} alt={report.agency.name} /> : <strong>{report.agency.name}</strong>}
          {report.agency.tagline && <span>{report.agency.tagline}</span>}
        </div>
        <div className="crd-title">
          <p>Project report{project.services?.length ? ` · ${project.services.join(', ')}` : ''}</p>
          <h1>{project.title}</h1>
          <p>
            {project.client ? `Prepared for ${project.client} · ` : ''}
            {project.start_date || project.due_date ? formatDateRange(project.start_date, project.due_date) : 'No dates yet'}
          </p>
        </div>
      </header>

      {facts.length > 0 && (
        <section className="crd-section crd-summary" aria-label="Summary">
          <h2>{report.summary?.headline ?? 'Where the project stands'}</h2>
          <ul>{facts.map((fact) => <li key={fact.key ?? fact.fact}>{fact.text}</li>)}</ul>
        </section>
      )}

      <section className="crd-section" aria-label="Key numbers">
        <ul className="crd-numbers">
          <li>
            <span>Status</span>
            <strong className={`crd-schedule is-${scheduleTone}`}>{scheduleLabel}</strong>
            <small>{project.due_date ? `Due ${formatDate(project.due_date)}` : 'No due date'}{project.planned_finish && project.schedule === 'late' ? ` · booked until ${formatDate(project.planned_finish)}` : ''}</small>
          </li>
          <li>
            <span>Progress</span>
            <strong>{numbers.progress === null ? '—' : `${numbers.progress}%`}</strong>
            <small>{numbers.tasks_done} of {numbers.tasks_total} tasks done</small>
          </li>
          <li>
            <span>Hours worked</span>
            <strong>{number(numbers.hours_logged, 'h')}</strong>
            <small>{numbers.hours_estimated ? `of ${number(numbers.hours_estimated, 'h')} estimated` : 'No estimate set'}</small>
          </li>
          <li>
            <span>Work left</span>
            <strong>{number(numbers.hours_left, 'h')}</strong>
            <small>Estimated on open tasks</small>
          </li>
        </ul>
        {numbers.tasks_total > 0 && (
          <span className="crd-bar crd-bar-wide" role="img" aria-label={`${numbers.progress}% of tasks done`}><i style={{ width: `${numbers.progress}%` }} /></span>
        )}
      </section>

      <div className="crd-columns">
        <div>
          <TicketTable title="Completed" items={report.tickets.done} empty="No tasks are finished yet." dateLabel="Done" dateOf={(item) => item.finished_on} />
          <TicketTable title="In progress" items={report.tickets.in_progress} empty="Nothing is in progress right now." dateLabel="Due" dateOf={(item) => item.due_date} />
          <TicketTable title="Up next" items={report.tickets.to_do} empty="No tasks are waiting." dateLabel="Due" dateOf={(item) => item.due_date} />
        </div>
        <div>
          <section className="crd-section">
            <h2>Hours per week</h2>
            {report.hours_by_week.length === 0 ? <p className="crd-muted">No hours have been recorded yet.</p> : (
              <ul className="crd-hours">
                {report.hours_by_week.map((row) => (
                  <li key={row.week}>
                    <span>Week of {formatDate(row.week)}</span>
                    <span className="crd-bar" aria-hidden="true"><i style={{ width: `${Math.max(4, Math.round((row.hours / most) * 100))}%` }} /></span>
                    <strong>{number(row.hours, 'h')}</strong>
                  </li>
                ))}
              </ul>
            )}
          </section>
        </div>
      </div>

      <footer className="crd-foot">
        <span>{report.agency.name}{report.agency.email ? ` · ${report.agency.email}` : ''}</span>
        <span>Prepared {formatDate(report.generated_at?.slice(0, 10))}</span>
      </footer>
    </article>
  )
}
