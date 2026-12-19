import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { authService, getErrorMessage } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { Alert, Button, Icon, Loader } from '../../../components/ui'
import { formatDate } from '../../../lib/format'
import { appLocale } from '../../../lib/locale'
import { inkOn } from '../../reports/clientReport/ClientReportDocument'
import { HEALTH_LABELS, describeTicketFilters, readTicketFilters, ticketHealthReason, ticketQuery } from '../ticketFilters'
import '../../reports/clientReport/clientReport.css'
import './agencyProjects.css'

const hours = (value) => (value === null || value === undefined ? '—' : `${new Intl.NumberFormat(appLocale(), { maximumFractionDigits: 1 }).format(value)} h`)
const label = (value) => (value ? value[0].toUpperCase() + value.slice(1).replaceAll('_', ' ') : '—')

/**
 * The Tickets list as a branded report, for "Download → PDF report": the same filters as the screen, a schedule summary
 * and every matching ticket. Opens in its own tab; Print / PDF saves it.
 */
export function TicketListReportPage() {
  const { user } = useAuth()
  const [params] = useSearchParams()
  const filters = readTicketFilters(params)
  const isOwner = user.role === 'agency_owner'
  const query = ticketQuery(filters, { isOwner }).toString()
  const [state, setState] = useState({ data: null, error: null })

  useEffect(() => {
    let stale = false
    authService.getAgencyTicketsReport(new URLSearchParams(query))
      .then((data) => {
        if (stale) return
        setState({ data, error: null })
        document.title = `Tickets report · ${data.agency.name}`
      })
      .catch((error) => { if (!stale) setState({ data: null, error: getErrorMessage(error) }) })
    return () => { stale = true }
  }, [query])

  const data = state.data
  const rows = data?.tickets ?? []
  const open = rows.filter((row) => row.health)
  const count = (health) => open.filter((row) => row.health === health).length
  const described = data ? describeTicketFilters(filters, data.names ?? {}) : []
  const color = data?.agency.color || '#0c66e4'
  const logged = rows.reduce((sum, row) => sum + (row.logged_hours || 0), 0)
  const order = { late: 0, stuck: 1, at_risk: 2 }
  const attention = open.filter((row) => row.health !== 'on_track').sort((a, b) => order[a.health] - order[b.health])

  return (
    <main className="crp-shared">
      <div className="crp-shared-bar">
        <Link className="ui-button ui-button-secondary ui-button-sm" to={`/agency/tickets${params.toString() ? `?${params.toString()}` : ''}`}>Back to tickets</Link>
        <Button type="button" size="sm" onClick={() => window.print()} disabled={!data}><Icon name="download" size={14} /> Print / PDF</Button>
      </div>
      {state.error && <Alert variant="error">{state.error}</Alert>}
      {!data && !state.error && <Loader label="Preparing the report…" />}
      {data && (
        <article className="crd" style={{ '--crd-brand': color, '--crd-ink': inkOn(color) }} aria-label="Tickets report">
          <header className="crd-head">
            <div className="crd-brand">
              {data.agency.logo_url ? <img src={data.agency.logo_url} alt={data.agency.name} /> : <strong>{data.agency.name}</strong>}
              {data.agency.tagline && <span>{data.agency.tagline}</span>}
            </div>
            <div className="crd-title">
              <p>Tickets report</p>
              <h1>{described.length ? described.join(' · ') : 'All tickets'}</h1>
              <p>Prepared {formatDate(data.generated_at.slice(0, 10))}</p>
            </div>
          </header>

          <section className="crd-section" aria-label="Key numbers">
            <ul className="crd-numbers">
              <li><span>Tickets</span><strong>{rows.length}</strong><small>{open.length} open</small></li>
              <li><span>On track</span><strong className="crd-schedule is-good">{count('on_track')}</strong><small>of the open tickets</small></li>
              <li><span>At risk</span><strong className={`crd-schedule ${count('at_risk') ? 'is-warn' : 'is-muted'}`}>{count('at_risk')}</strong><small>may finish late</small></li>
              {isOwner && <li><span>Stuck</span><strong className={`crd-schedule ${count('stuck') ? 'is-warn' : 'is-muted'}`}>{count('stuck')}</strong><small>no update for 5 days</small></li>}
              <li><span>Late</span><strong className={`crd-schedule ${count('late') ? 'is-bad' : 'is-muted'}`}>{count('late')}</strong><small>past the due date</small></li>
              <li><span>Hours worked</span><strong>{hours(logged)}</strong><small>on these tickets</small></li>
            </ul>
          </section>

          {attention.length > 0 && (
            <section className="crd-section crd-summary" aria-label="Needs attention">
              <h2>Needs attention</h2>
              <ul>
                {attention.map((row) => (
                  <li key={row.key}><strong>{row.key}</strong> {row.title}{row.project ? ` (${row.project})` : ''}: {HEALTH_LABELS[row.health].toLowerCase()}, {ticketHealthReason({ state: row.health, reason: row.health_reason, days: row.health_days, percent: null }).toLowerCase()}.</li>
                ))}
              </ul>
            </section>
          )}

          <section className="crd-section">
            <h2>All tickets <span className="crd-count">{rows.length}</span></h2>
            {rows.length === 0 ? <p className="crd-muted">No tickets match these filters.</p> : (
              <table className="crd-table apr-print-table">
                <thead>
                  <tr>
                    <th scope="col">Ticket</th>
                    <th scope="col">Schedule</th>
                    {isOwner && <th scope="col">Assignee</th>}
                    <th scope="col">Status</th>
                    <th scope="col">Priority</th>
                    <th scope="col">Due</th>
                    <th scope="col">Hours</th>
                  </tr>
                </thead>
                <tbody>
                  {rows.map((row) => {
                    const state = row.health ?? (row.status === 'cancelled' ? 'cancelled' : 'done')
                    return (
                      <tr key={row.key}>
                        <td>{row.title}<small className="apr-print-sub">{row.key} · {row.project}{isOwner && row.client ? ` · ${row.client}` : ''}</small></td>
                        <td>
                          <span className={`apr-health-label is-${state}`}>
                            <span className={`apr-dot is-${state}`} aria-hidden="true" />
                            {HEALTH_LABELS[row.health] ?? (state === 'done' ? 'Done' : 'Cancelled')}
                          </span>
                        </td>
                        {isOwner && <td>{row.assignee ?? 'Unassigned'}</td>}
                        <td>{label(row.status)}</td>
                        <td>{label(row.priority)}</td>
                        <td>{row.due_date ? formatDate(row.due_date) : '—'}</td>
                        <td>{hours(row.logged_hours)}{row.estimated_hours ? <small className="apr-print-sub">of {hours(row.estimated_hours)}</small> : null}</td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            )}
            {data.truncated && <p className="crd-muted">Only the first {rows.length} tickets are listed. Narrow the filters to see the rest.</p>}
          </section>

          <footer className="crd-foot">
            <span>{data.agency.name}{data.agency.email ? ` · ${data.agency.email}` : ''}</span>
            <span>Schedule: late (past the due date), stuck (being worked on, no update for 5 days), at risk (due within 2 days and not started, or 80% of the estimated hours used), otherwise on track.</span>
          </footer>
        </article>
      )}
    </main>
  )
}
