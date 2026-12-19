import { formatDate, formatDateRange } from '../../../lib/format'
import { appLocale } from '../../../lib/locale'

const number = (value, unit) => {
  if (value === null || value === undefined) return '—'
  const text = new Intl.NumberFormat(appLocale(), { maximumFractionDigits: 1 }).format(value)
  return unit === 'h' ? `${text} h` : unit === '%' ? `${text}%` : text
}

// A readable colour on the brand colour, so any agency colour works as the band behind the title.
export function inkOn(hex) {
  const match = /^#?([0-9a-f]{6})$/i.exec(hex ?? '')
  if (!match) return '#ffffff'
  const value = parseInt(match[1], 16)
  const [r, g, b] = [(value >> 16) & 255, (value >> 8) & 255, value & 255]
  return (0.299 * r + 0.587 * g + 0.114 * b) / 255 > 0.6 ? '#172b4d' : '#ffffff'
}

function Change({ metric, previousLabel }) {
  if (metric.previous === null || metric.previous === undefined) return <small>No figure for {previousLabel}</small>
  return <small>{number(metric.previous, metric.unit)} in {previousLabel}</small>
}

/**
 * The client's month as a document: the agency's name, logo and colour on top, the summary, the key numbers, what was
 * finished, hours per project and what comes next. The same document is shown to the owner, to the client and on a
 * shared link, and prints as a clean PDF.
 */
export function ClientReportDocument({ report }) {
  const color = report.agency.color || '#0c66e4'
  const summary = report.summary
  const facts = summary ? summary.points : report.facts

  return (
    <article className="crd" style={{ '--crd-brand': color, '--crd-ink': inkOn(color) }} aria-label={`${report.client.name}: ${report.label} report`}>
      <header className="crd-head">
        <div className="crd-brand">
          {report.agency.logo_url ? <img src={report.agency.logo_url} alt={report.agency.name} /> : <strong>{report.agency.name}</strong>}
          {report.agency.tagline && <span>{report.agency.tagline}</span>}
        </div>
        <div className="crd-title">
          <p>Monthly report{report.partial ? ' · month to date' : ''}</p>
          <h1>{report.label}</h1>
          <p>Prepared for {report.client.name} · {formatDateRange(report.range.from, report.range.to)}</p>
        </div>
      </header>

      {facts.length > 0 && (
        <section className="crd-section crd-summary" aria-label="Summary">
          <h2>{summary?.headline ?? 'This month at a glance'}</h2>
          <ul>{facts.map((fact) => <li key={fact.key ?? fact.fact}>{fact.text}</li>)}</ul>
        </section>
      )}

      <section className="crd-section" aria-label="Key numbers">
        <ul className="crd-numbers">
          {report.numbers.map((metric) => (
            <li key={metric.key}>
              <span>{metric.label}</span>
              <strong>{number(metric.current, metric.unit)}</strong>
              <Change metric={metric} previousLabel={report.previous_label} />
            </li>
          ))}
        </ul>
      </section>

      <div className="crd-columns">
        <section className="crd-section">
          <h2>Completed this month <span className="crd-count">{report.finished.total}</span></h2>
          {report.finished.total === 0 ? <p className="crd-muted">No tasks were completed in this period.</p> : (
            <table className="crd-table">
              <thead><tr><th scope="col">Task</th><th scope="col">Project</th><th scope="col">Done</th></tr></thead>
              <tbody>
                {report.finished.items.map((item, index) => (
                  <tr key={`${item.key ?? item.title}-${index}`}>
                    <td>{item.key && <span className="crd-key">{item.key}</span>}{item.title}</td>
                    <td>{item.project}</td>
                    <td>{formatDate(item.finished_on)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
          {report.finished.total > report.finished.items.length && <p className="crd-muted">And {report.finished.total - report.finished.items.length} more.</p>}
          {report.projects_completed.length > 0 && (
            <>
              <h3>Projects delivered</h3>
              <ul className="crd-list">
                {report.projects_completed.map((project) => (
                  <li key={project.id}><strong>{project.title}</strong> <span>delivered {formatDate(project.completed_on)}{project.on_time ? ', on time' : ''}</span></li>
                ))}
              </ul>
            </>
          )}
        </section>

        <div>
          <section className="crd-section">
            <h2>Hours by project</h2>
            {report.hours_by_project.length === 0 ? <p className="crd-muted">No hours were recorded in this period.</p> : (
              <ul className="crd-hours">
                {report.hours_by_project.map((row) => {
                  const most = report.hours_by_project[0].hours || 1
                  return (
                    <li key={row.project}>
                      <span>{row.project}</span>
                      <span className="crd-bar" aria-hidden="true"><i style={{ width: `${Math.max(4, Math.round((row.hours / most) * 100))}%` }} /></span>
                      <strong>{number(row.hours, 'h')}</strong>
                    </li>
                  )
                })}
              </ul>
            )}
          </section>

          <section className="crd-section">
            <h2>Coming next</h2>
            {report.next.length === 0 ? <p className="crd-muted">No projects are in progress.</p> : (
              <ul className="crd-next">
                {report.next.map((project) => {
                  const share = project.tasks_total > 0 ? Math.round((project.tasks_done / project.tasks_total) * 100) : 0
                  return (
                    <li key={project.id}>
                      <div><strong>{project.title}</strong>{project.due_date && <span>Due {formatDate(project.due_date)}</span>}</div>
                      <span className="crd-bar" role="img" aria-label={`${project.tasks_done} of ${project.tasks_total} tasks done`}><i style={{ width: `${share}%` }} /></span>
                      <small>{project.tasks_done} of {project.tasks_total} tasks done</small>
                    </li>
                  )
                })}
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
