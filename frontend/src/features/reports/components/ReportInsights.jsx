import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService, getErrorMessage } from '../../../auth/authService'
import { Button, Icon, Panel, RelativeTime } from '../../../components/ui'
import { formatDate, formatDateRange } from '../../../lib/format'
import { appLocale } from '../../../lib/locale'

// Which compared numbers each tab shows, in order.
const TAB_METRICS = {
  overview: ['projects_completed', 'on_time_rate', 'tickets_done', 'hours_logged'],
  projects: ['projects_completed', 'on_time_rate'],
  employees: ['hours_logged', 'hours_scheduled'],
  tickets: ['tickets_created', 'tickets_done'],
}
const SEVERITY = { danger: ['Urgent', 'danger'], warning: ['Watch', 'warning'], info: ['Info', 'info'], good: ['Good', 'success'] }
const VERDICT = { overdue: ['Late', 'danger'], late: ['At risk', 'warning'], unscheduled: ['At risk', 'warning'] }

const number = (value, unit) => {
  if (value === null || value === undefined) return '—'
  const text = new Intl.NumberFormat(appLocale(), { maximumFractionDigits: 1 }).format(value)
  return unit === 'h' ? `${text} h` : unit === '%' ? `${text}%` : text
}

/** One compared number: the value, and the change against the period before, coloured only when it is good or bad. */
function Delta({ metric }) {
  const { current, previous, change_percent: change, better, unit } = metric
  let tone = 'neutral'
  let text = 'No earlier data'
  if (previous !== null && previous !== undefined) {
    if (change === null) text = current > previous ? `Up from ${number(previous, unit)}` : current < previous ? `Down from ${number(previous, unit)}` : 'No change'
    else if (change === 0) text = 'No change'
    else text = `${change > 0 ? '▲' : '▼'} ${Math.abs(change)}% vs ${number(previous, unit)}`
    if (better && change !== null && Math.abs(change) >= 20) tone = (better === 'up') === (change > 0) ? 'good' : 'bad'
  }
  return (
    <li className="rpi-metric">
      <span className="rpi-metric-label">{metric.label}</span>
      <strong>{number(current, unit)}</strong>
      <small className={`rpi-delta is-${tone}`}>{text}</small>
    </li>
  )
}

// The same coloured dots as the Projects list: red needs action, amber to watch, green is good, grey is information.
const DOT = { danger: 'late', warning: 'at_risk', good: 'on_track', info: 'cancelled' }

function FactList({ items }) {
  return (
    <ul className="rpi-facts">
      {items.map((item) => {
        const [label] = SEVERITY[item.severity] ?? SEVERITY.info
        return (
          <li key={item.key} className={`rpi-fact is-${item.severity ?? 'info'}`}>
            <span className={`apr-dot is-${DOT[item.severity] ?? 'cancelled'}`} title={label} aria-hidden="true" />
            <span><span className="sr-only">{label}: </span>{item.text}</span>
          </li>
        )
      })}
    </ul>
  )
}

export function Summary({ insights, onSummarize, writing, footer }) {
  const { facts, ai } = insights
  const summary = ai?.summary
  const shown = summary ? summary.points.map((point) => ({ key: point.fact, severity: point.severity, text: point.text })) : facts
  return (
    <Panel
      className="rpi-summary"
      title="What this report says"
      subtitle={summary ? 'Summarised by AI from the numbers below' : 'From the numbers below'}
      action={ai?.available && !summary ? (
        <Button type="button" size="sm" variant="secondary" onClick={onSummarize} disabled={writing || facts.length === 0}>
          <Icon name="sparkle" size={14} /> {writing ? 'Writing…' : 'Summarize with AI'}
        </Button>
      ) : null}
    >
      {summary?.headline && <p className="rpi-headline">{summary.headline}</p>}
      {shown.length === 0 ? <p className="rpi-muted">Nothing stands out for this period yet.</p> : <FactList items={shown} />}
      {summary && <p className="rpi-foot"><Icon name="sparkle" size={12} /> Written <RelativeTime date={summary.written_at} /> · Every number comes from this report.</p>}
      {ai?.message && <p className="rpi-error" role="alert">{ai.message}</p>}
      {footer && <div className="rpi-summary-foot">{footer}</div>}
    </Panel>
  )
}

const days = (n) => `${n} ${n === 1 ? 'day' : 'days'}`

/** Why a project is in the at-risk list, in the same words as the Projects list's Schedule column. */
function forecastReason(project) {
  if (project.verdict === 'overdue') return `${days(project.days_late)} past the due date`
  if (project.verdict === 'late') return `Work booked ${days(project.days_late)} past the due date`
  return `${number(project.hours_unscheduled, 'h')} of work not booked yet`
}

export function ProjectForecast({ projects }) {
  return (
    <Panel title="Projects at risk" subtitle="Open projects past their due date, booked past it, or with work not booked yet">
      {projects.length === 0 ? <p className="rpi-muted">Every open project is booked to finish on time.</p> : (
        <div className="ui-table-scroll">
          <table className="ui-table rpi-table">
            <thead><tr><th scope="col">Project</th><th scope="col">Schedule</th><th scope="col">Due</th><th scope="col" className="rpi-num">Not booked</th></tr></thead>
            <tbody>
              {projects.map((project) => {
                const state = project.verdict === 'overdue' ? 'late' : 'at_risk'
                return (
                  <tr key={project.id}>
                    <td data-label="Project"><Link className="rpi-project" to={`/agency/projects/${project.id}`}>{project.title}</Link>{project.client_name && <small className="rpi-sub">{project.client_name}</small>}</td>
                    <td data-label="Schedule">
                      <span className="apr-health">
                        <span className={`apr-health-label is-${state}`}><span className={`apr-dot is-${state}`} aria-hidden="true" />{VERDICT[project.verdict]?.[0] ?? 'At risk'}</span>
                        <small>{forecastReason(project)}</small>
                      </span>
                    </td>
                    <td data-label="Due">{project.due_date ? formatDate(project.due_date) : '—'}</td>
                    <td data-label="Not booked" className="rpi-num">{project.hours_unscheduled > 0 ? number(project.hours_unscheduled, 'h') : '—'}</td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      )}
    </Panel>
  )
}

function NextWeek({ week }) {
  return (
    <Panel title="Next week" subtitle={`${formatDateRange(week.from, week.to)} · ${number(week.free, 'h')} free of ${number(week.capacity, 'h')}`}>
      {week.people.length === 0 ? <p className="rpi-muted">No employees are assigned yet.</p> : (
        <ul className="rpi-capacity" aria-label="Free time next week per person">
          {week.people.map((person) => {
            const share = person.capacity > 0 ? Math.min(100, Math.round((person.booked / person.capacity) * 100)) : 0
            return (
              <li key={person.id}>
                <span>{person.name}</span>
                <span className="rpi-bar" role="img" aria-label={`${person.name}: ${number(person.booked, 'h')} booked of ${number(person.capacity, 'h')}`}><i style={{ width: `${share}%` }} className={share >= 100 ? 'is-full' : undefined} /></span>
                <small>{person.free > 0 ? `${number(person.free, 'h')} free` : 'Fully booked'}</small>
              </li>
            )
          })}
        </ul>
      )}
    </Panel>
  )
}

function HoursForecast({ hours }) {
  if (!hours) return null
  const early = hours.runs_out_early
  return (
    <p className={`rpi-hours${early ? ' is-bad' : ''}`}>
      <Icon name="clock" size={14} />
      {number(hours.used, 'h')} of {number(hours.allowed, 'h')} included hours used.{' '}
      {hours.projected_run_out
        ? (early ? `At the recent pace they run out around ${formatDate(hours.projected_run_out)}, before the period ends on ${formatDate(hours.period_end)}.` : 'At the recent pace they last the whole period.')
        : 'No hours used recently.'}
    </p>
  )
}

/**
 * The top of each report tab: the key numbers against the period before, what stands out (with "Summarize with AI" for
 * owners when it is on), and the forecasts for that tab. All numbers come from the server; nothing here is estimated.
 */
export function ReportInsights({ tab, params }) {
  const [state, setState] = useState({ insights: null, error: null, writing: false })
  const from = params.from
  const to = params.to
  const employeeId = params.employee_id
  const clientId = params.client_id

  const query = useCallback(() => ({ from, to, employee_id: employeeId, client_id: clientId }), [from, to, employeeId, clientId])

  useEffect(() => {
    let stale = false
    setState({ insights: null, error: null, writing: false })
    authService.getReportInsights(tab, query())
      .then(({ insights }) => { if (!stale) setState({ insights, error: null, writing: false }) })
      .catch((error) => { if (!stale) setState({ insights: null, error: getErrorMessage(error), writing: false }) })
    return () => { stale = true }
  }, [tab, query])

  async function summarize() {
    setState((current) => ({ ...current, writing: true }))
    try {
      const { insights } = await authService.summarizeReport(tab, query())
      setState({ insights, error: null, writing: false })
    } catch (error) {
      setState((current) => ({ ...current, writing: false, insights: current.insights && { ...current.insights, ai: { ...current.insights.ai, message: getErrorMessage(error) } } }))
    }
  }

  const { insights, error, writing } = state
  if (error) return <p className="rpi-error" role="alert">The comparison could not be loaded: {error}</p>
  if (!insights) return <div className="rpi rpi-loading" aria-busy="true" aria-label="Loading what this report says" />

  const metrics = (TAB_METRICS[tab] ?? TAB_METRICS.overview).map((key) => insights.comparison.find((metric) => metric.key === key)).filter(Boolean)
  const showProjects = tab === 'overview' || tab === 'projects'
  const showWeek = tab === 'overview' || tab === 'employees'

  return (
    <section className="rpi" aria-label="What this report says">
      <div className="rpi-compare">
        <p className="rpi-compare-label">
          {formatDateRange(insights.range.from, insights.range.to)} <span>compared with {formatDateRange(insights.previous_range.from, insights.previous_range.to)}</span>
        </p>
        <ul className="rpi-metrics">{metrics.map((metric) => <Delta key={metric.key} metric={metric} />)}</ul>
        {showWeek && <HoursForecast hours={insights.forecasts.hours} />}
      </div>
      <div className="rpi-grid">
        <Summary insights={insights} onSummarize={summarize} writing={writing} />
        {showProjects && <ProjectForecast projects={insights.forecasts.projects} />}
        {showWeek && <NextWeek week={insights.forecasts.next_week} />}
      </div>
    </section>
  )
}
