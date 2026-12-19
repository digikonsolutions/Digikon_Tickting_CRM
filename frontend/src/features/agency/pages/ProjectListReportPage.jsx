import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { authService, getErrorMessage } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { Alert, Button, Icon, Loader } from '../../../components/ui'
import { formatDate } from '../../../lib/format'
import { appLocale } from '../../../lib/locale'
import { inkOn } from '../../reports/clientReport/ClientReportDocument'
import { HEALTH_LABELS, apiFilters, describeFilters, healthReason, readFilters } from '../projectFilters'
import '../../reports/clientReport/clientReport.css'
import './agencyProjects.css'

const hours = (value) => (value === null || value === undefined ? '—' : `${new Intl.NumberFormat(appLocale(), { maximumFractionDigits: 1 }).format(value)} h`)

/**
 * The Projects list as a branded report, for "Download → PDF report": the same filters as the screen, a schedule summary
 * and every matching project. Opens in its own tab; Print / PDF saves it.
 */
export function ProjectListReportPage() {
  const { user } = useAuth()
  const [params] = useSearchParams()
  const filters = readFilters(params)
  const isClient = user.role === 'agency_client'
  const isOwner = user.role === 'agency_owner'
  const query = JSON.stringify(apiFilters(filters, { isOwner, isClient }))
  const [state, setState] = useState({ data: null, error: null })

  useEffect(() => {
    let stale = false
    authService.getAgencyProjectsReport(JSON.parse(query))
      .then((data) => {
        if (stale) return
        setState({ data, error: null })
        document.title = `Projects report · ${data.agency.name}`
      })
      .catch((error) => { if (!stale) setState({ data: null, error: getErrorMessage(error) }) })
    return () => { stale = true }
  }, [query])

  const data = state.data
  const rows = data?.projects ?? []
  const open = rows.filter((row) => row.health)
  const count = (state) => open.filter((row) => row.health === state).length
  const described = data ? describeFilters(filters, data.names ?? {}) : []
  const color = data?.agency.color || '#0c66e4'
  const logged = rows.reduce((sum, row) => sum + (row.hours_logged || 0), 0)
  const attention = open.filter((row) => row.health !== 'on_track').sort((a, b) => (a.health === 'late' ? -1 : 1) - (b.health === 'late' ? -1 : 1))

  return (
    <main className="crp-shared">
      <div className="crp-shared-bar">
        <Link className="ui-button ui-button-secondary ui-button-sm" to={`/agency/projects${params.toString() ? `?${params.toString()}` : ''}`}>Back to projects</Link>
        <Button type="button" size="sm" onClick={() => window.print()} disabled={!data}><Icon name="download" size={14} /> Print / PDF</Button>
      </div>
      {state.error && <Alert variant="error">{state.error}</Alert>}
      {!data && !state.error && <Loader label="Preparing the report…" />}
      {data && (
        <article className="crd" style={{ '--crd-brand': color, '--crd-ink': inkOn(color) }} aria-label="Projects report">
          <header className="crd-head">
            <div className="crd-brand">
              {data.agency.logo_url ? <img src={data.agency.logo_url} alt={data.agency.name} /> : <strong>{data.agency.name}</strong>}
              {data.agency.tagline && <span>{data.agency.tagline}</span>}
            </div>
            <div className="crd-title">
              <p>Projects report</p>
              <h1>{described.length ? described.join(' · ') : 'All projects'}</h1>
              <p>Prepared {formatDate(data.generated_at.slice(0, 10))}</p>
            </div>
          </header>

          <section className="crd-section" aria-label="Key numbers">
            <ul className="crd-numbers">
              <li><span>Projects</span><strong>{rows.length}</strong><small>{open.length} active</small></li>
              <li><span>On track</span><strong className="crd-schedule is-good">{count('on_track')}</strong><small>of the active projects</small></li>
              <li><span>At risk</span><strong className={`crd-schedule ${count('at_risk') ? 'is-warn' : 'is-muted'}`}>{count('at_risk')}</strong><small>may finish late</small></li>
              <li><span>Late</span><strong className={`crd-schedule ${count('late') ? 'is-bad' : 'is-muted'}`}>{count('late')}</strong><small>past the due date</small></li>
              <li><span>Hours worked</span><strong>{hours(logged)}</strong><small>on these projects</small></li>
            </ul>
          </section>

          {attention.length > 0 && (
            <section className="crd-section crd-summary" aria-label="Needs attention">
              <h2>Needs attention</h2>
              <ul>
                {attention.map((row) => (
                  <li key={row.id}><strong>{row.title}</strong>{row.client ? ` (${row.client})` : ''}: {HEALTH_LABELS[row.health].toLowerCase()}, {healthReason({ state: row.health, reason: row.health_reason, days: row.health_days }, row).toLowerCase()}.</li>
                ))}
              </ul>
            </section>
          )}

          <section className="crd-section">
            <h2>All projects <span className="crd-count">{rows.length}</span></h2>
            {rows.length === 0 ? <p className="crd-muted">No projects match these filters.</p> : (
              <table className="crd-table apr-print-table">
                <thead>
                  <tr>
                    <th scope="col">Project</th>
                    <th scope="col">Schedule</th>
                    {!isClient && <th scope="col">Client</th>}
                    <th scope="col">Assignee</th>
                    <th scope="col">Tasks</th>
                    <th scope="col">Due</th>
                    <th scope="col">Hours</th>
                  </tr>
                </thead>
                <tbody>
                  {rows.map((row) => (
                    <tr key={row.id}>
                      <td>{row.title}{row.services.length > 0 && <small className="apr-print-sub">{row.services.join(', ')}</small>}</td>
                      <td>
                        <span className={`apr-health-label is-${row.health ?? (row.status === 'completed' ? 'done' : 'cancelled')}`}>
                          <span className={`apr-dot is-${row.health ?? (row.status === 'completed' ? 'done' : 'cancelled')}`} aria-hidden="true" />
                          {HEALTH_LABELS[row.health] ?? (row.status === 'completed' ? 'Delivered' : 'Cancelled')}
                        </span>
                      </td>
                      {!isClient && <td>{row.client ?? '—'}</td>}
                      <td>{row.assignee ?? 'Unassigned'}</td>
                      <td>{row.tickets_total ? `${row.tickets_done}/${row.tickets_total}` : '—'}</td>
                      <td>{row.due_date ? formatDate(row.due_date) : '—'}</td>
                      <td>{hours(row.hours_logged)}{row.hours_estimated ? <small className="apr-print-sub">of {hours(row.hours_estimated)}</small> : null}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
            {data.truncated && <p className="crd-muted">Only the first {rows.length} projects are listed. Narrow the filters to see the rest.</p>}
          </section>

          <footer className="crd-foot">
            <span>{data.agency.name}{data.agency.email ? ` · ${data.agency.email}` : ''}</span>
            <span>Schedule: on track, at risk (work booked past the due date, or due soon with nothing booked), or late (past the due date).</span>
          </footer>
        </article>
      )}
    </main>
  )
}
