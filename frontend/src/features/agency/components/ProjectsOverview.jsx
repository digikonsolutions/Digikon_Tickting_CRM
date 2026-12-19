import { useEffect, useState } from 'react'
import { authService, getErrorMessage } from '../../../auth/authService'
import { Summary } from '../../reports/components/ReportInsights'
import { appLocale } from '../../../lib/locale'
import { Button, Icon, KpiCard } from '../../../components/ui'
import '../../reports/components/reportInsights.css'

const isoDay = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`

function lastThirtyDays() {
  const to = new Date()
  const from = new Date(to)
  from.setDate(from.getDate() - 29)
  return { from: isoDay(from), to: isoDay(to) }
}

const number = (value) => (value === null || value === undefined ? '—' : new Intl.NumberFormat(appLocale()).format(value))

/** "▲ 25% vs prior 30 days", green or red only when the move is clearly good or bad. */
function Trend({ metric, suffix = '' }) {
  if (!metric || metric.previous === null || metric.previous === undefined) return <small className="pov-trend">No earlier data</small>
  const change = metric.change_percent
  if (change === null) {
    if (metric.current === metric.previous) return <small className="pov-trend">Same as prior 30 days</small>
    return <small className="pov-trend">{metric.current > metric.previous ? 'Up' : 'Down'} from {number(metric.previous)}{suffix}</small>
  }
  const tone = Math.abs(change) >= 20 ? (change > 0 ? 'good' : 'bad') : 'neutral'
  return <small className={`pov-trend is-${tone}`}>{change === 0 ? 'Same as' : `${change > 0 ? '▲' : '▼'} ${Math.abs(change)}% vs`} prior 30 days</small>
}

// The same card as the dashboard's key numbers; here each one is a button that filters the list below.
export function Kpi({ label, value, hint, icon, tone, active, onClick }) {
  const card = <KpiCard title={label} value={value} subtext={hint} icon={icon} tone={tone ?? 'teal'} />
  return (
    <li className={active ? 'is-active' : undefined}>
      {onClick ? <button type="button" className="pov-kpi-button" onClick={onClick} aria-pressed={active}>{card}</button> : card}
    </li>
  )
}

/**
 * The top of the owner's Projects page: five numbers that answer "how is delivery going?" (each clickable to filter the
 * list below), then what stands out in plain sentences with "Summarize with AI" and one button that shows the projects
 * needing attention in the list (the list itself is the at-risk table, so it is not repeated here). The numbers come
 * from the list's own counts and from the projects report for the last 30 days, so every figure matches Reports.
 */
export function ProjectsOverview({ summary, filters, onFilter }) {
  const [state, setState] = useState({ insights: null, error: null, writing: false })
  const [range] = useState(lastThirtyDays)

  useEffect(() => {
    let stale = false
    authService.getReportInsights('projects', range)
      .then(({ insights }) => { if (!stale) setState({ insights, error: null, writing: false }) })
      .catch((error) => { if (!stale) setState({ insights: null, error: getErrorMessage(error), writing: false }) })
    return () => { stale = true }
  }, [range])

  async function summarize() {
    setState((current) => ({ ...current, writing: true }))
    try {
      const { insights } = await authService.summarizeReport('projects', range)
      setState({ insights, error: null, writing: false })
    } catch (error) {
      setState((current) => ({ ...current, writing: false, insights: current.insights && { ...current.insights, ai: { ...current.insights.ai, message: getErrorMessage(error) } } }))
    }
  }

  const { insights } = state
  const metric = (key) => insights?.comparison.find((item) => item.key === key)
  const delivered = metric('projects_completed')
  const onTime = metric('on_time_rate')
  const attention = summary ? (summary.at_risk ?? 0) + (summary.late ?? 0) : 0
  const attentionOn = filters.health === 'attention'
  // Hours of open ticket work not booked on any day, across the projects at risk.
  const unbooked = Math.round((insights?.forecasts.projects ?? []).reduce((sum, project) => sum + (project.hours_unscheduled || 0), 0) * 10) / 10
  const toggle = (changes, isActive) => onFilter(isActive ? Object.fromEntries(Object.keys(changes).map((key) => [key, ''])) : changes)
  const activeOnly = filters.status === 'open' && !filters.deadline
  const dueWeek = filters.deadline === 'this_week'
  const overdueOn = filters.deadline === 'overdue'

  return (
    <section className="pov" aria-label="Delivery overview">
      <ul className="pov-kpis" aria-label="Key numbers">
        <Kpi
          label="Active projects"
          icon="briefcase"
          value={number(summary?.active)}
          hint={summary ? `${number(summary.in_progress)} in progress · ${number(summary.scheduled)} scheduled` : ' '}
          active={activeOnly}
          onClick={() => toggle({ status: 'open', deadline: '' }, activeOnly)}
        />
        <Kpi
          label="Due in next 7 days"
          icon="calendar"
          value={number(summary?.due_this_week)}
          hint="Open projects due this week"
          tone={summary?.due_this_week > 0 ? 'warning' : undefined}
          active={dueWeek}
          onClick={() => toggle({ deadline: 'this_week', status: '' }, dueWeek)}
        />
        <Kpi
          label="Past due"
          icon="alert"
          value={number(summary?.overdue)}
          hint={summary?.overdue > 0 ? 'Need a new date or a push' : 'Nothing is late'}
          tone={summary?.overdue > 0 ? 'danger' : undefined}
          active={overdueOn}
          onClick={() => toggle({ deadline: 'overdue', status: '' }, overdueOn)}
        />
        <Kpi icon="check" label="Delivered · last 30 days" value={number(delivered?.current)} hint={<Trend metric={delivered} />} />
        <Kpi icon="clock" label="On-time delivery" value={onTime?.current === null || onTime?.current === undefined ? '—' : `${onTime.current}%`} hint={<Trend metric={onTime} />} />
      </ul>

      {state.error && <p className="pov-error" role="alert">The delivery summary could not be loaded: {state.error}</p>}
      {insights && (
        <Summary
          insights={insights}
          onSummarize={summarize}
          writing={state.writing}
          footer={attention > 0 ? (
            <>
              <Button type="button" size="sm" variant={attentionOn ? 'primary' : 'secondary'} aria-pressed={attentionOn} onClick={() => onFilter(attentionOn ? { health: '', status: '', deadline: '' } : { health: 'attention', status: '', deadline: '', from: '', to: '' })}>
                <span className="apr-dot is-late" aria-hidden="true" /> {attentionOn ? 'Showing' : 'Show'} the {attention} {attention === 1 ? 'project' : 'projects'} that need attention
              </Button>
              {unbooked > 0 && <span className="pov-foot-note"><Icon name="calendar" size={13} /> {number(unbooked)} h of ticket work is not booked on any day yet.</span>}
            </>
          ) : <span className="pov-foot-note"><span className="apr-dot is-on_track" aria-hidden="true" /> Every open project is on schedule.</span>}
        />
      )}
    </section>
  )
}
