import { Link } from 'react-router-dom'
import { Card, Icon } from '../../../../../components/ui'
import { formatHours } from '../../../../../lib/format'
import './adminOverview.css'

const TONE_ICON = { danger: 'alert', warning: 'alert' }

/** The eight numbers as tiles. A tile is coloured only when its number needs action. */
export function KpiTiles({ data }) {
  const { support, employees, agencies, work_summary: work } = data
  const active = work.projects.scheduled + work.projects.in_progress
  const util = employees.avg_utilization_percent
  const tiles = [
    ...(support ? [
      { label: 'Open tickets', value: support.open, hint: `${support.resolved_today} resolved today`, to: '/staff/tickets', icon: 'inbox' },
      { label: 'Unassigned', value: support.unassigned, hint: support.unassigned > 0 ? 'Need an owner' : 'All have an owner', tone: support.unassigned > 0 ? 'warning' : null, to: '/staff/tickets?view=unassigned', icon: 'users' },
      { label: 'Critical', value: support.critical, hint: support.critical > 0 ? 'P1 still open' : 'No P1 open', tone: support.critical > 0 ? 'danger' : null, to: '/staff/tickets?view=critical', icon: 'alert' },
      { label: 'SLA overdue', value: support.breached_sla, hint: support.breached_sla > 0 ? 'Past deadline' : 'All on time', tone: support.breached_sla > 0 ? 'danger' : null, to: '/staff/tickets?sort=sla', icon: 'clock' },
    ] : []),
    { label: 'Projects', value: work.projects.total, hint: `${active} active`, to: '/admin/projects', icon: 'briefcase' },
    { label: 'Utilization', value: `${util}%`, hint: 'Of weekly capacity', tone: util >= 100 ? 'danger' : util >= 85 ? 'warning' : null, to: '/admin/assignments', icon: 'chart' },
    { label: 'Employees', value: employees.total, hint: `${employees.available} available · ${employees.held} held`, to: '/admin/employees', icon: 'users' },
    { label: 'Agencies', value: agencies.total, hint: `${agencies.active} active · ${agencies.suspended} suspended`, tone: agencies.suspended > 0 ? 'warning' : null, to: '/admin/agencies', icon: 'building' },
  ]
  return (
    <ul className="ad-tiles" aria-label="Key numbers">
      {tiles.map((tile) => (
        <li key={tile.label}>
          <Link className={`ad-tile${tile.tone ? ` is-${tile.tone}` : ''}`} to={tile.to}>
            <span className="ad-tile-icon" aria-hidden="true"><Icon name={tile.tone ? TONE_ICON[tile.tone] : tile.icon} size={18} /></span>
            <span className="ad-tile-label">{tile.label}</span>
            <strong>{tile.value}</strong>
            <small>{tile.hint}</small>
          </Link>
        </li>
      ))}
    </ul>
  )
}

const STAGES = [
  { key: 'scheduled', label: 'Scheduled', className: 'is-scheduled' },
  { key: 'in_progress', label: 'In progress', className: 'is-progress' },
  { key: 'completed', label: 'Completed', className: 'is-done' },
  { key: 'cancelled', label: 'Cancelled', className: 'is-cancelled' },
]

/** Project delivery: one segmented bar of every project by stage, with the share that is done. */
export function DeliveryCard({ work, agencies = [] }) {
  const { projects } = work
  const topAgencies = [...agencies].sort((a, b) => (Number(b.hours_booked_this_week) || 0) - (Number(a.hours_booked_this_week) || 0)).slice(0, 4)
  const topMax = Math.max(...topAgencies.map((row) => Number(row.hours_booked_this_week) || 0), 1)
  const total = projects.total || 0
  const done = total ? Math.round((projects.completed / total) * 100) : 0
  return (
    <Card className="ad-card">
      <div className="ad-card-head">
        <div><h2>Project delivery</h2><p>Every project by stage</p></div>
        <Link className="adm-link" to="/admin/projects">All projects</Link>
      </div>
      {total === 0 ? <p className="adm-empty">No projects yet. They appear here once an agency creates one.</p> : (
        <>
          <p className="ad-figure"><strong>{done}%</strong> <span>completed · {projects.completed} of {total}</span></p>
          <div className="ad-stack" role="img" aria-label={STAGES.map((stage) => `${stage.label} ${projects[stage.key]}`).join(', ')}>
            {STAGES.map((stage) => projects[stage.key] > 0 && <span key={stage.key} className={stage.className} style={{ flexGrow: projects[stage.key] }} />)}
          </div>
          <ul className="ad-legend">
            {STAGES.map((stage) => (
              <li key={stage.key}><i className={stage.className} aria-hidden="true" /><span>{stage.label}</span><strong>{projects[stage.key]}</strong></li>
            ))}
          </ul>
          {topAgencies.length > 0 && (
            <div className="ad-rank">
              <h3>Agencies by hours this week</h3>
              <ul aria-label="Agencies by hours this week">
                {topAgencies.map((row) => {
                  const used = Number(row.hours_booked_this_week) || 0
                  return (
                    <li key={row.id}>
                      <Link to={`/admin/agencies/${row.id}`}>{row.name}</Link>
                      <span className="ad-rank-bar" aria-hidden="true"><i style={{ width: `${Math.max(3, (used / topMax) * 100)}%` }} /></span>
                      <strong>{formatHours(used)}</strong>
                    </li>
                  )
                })}
              </ul>
            </div>
          )}
        </>
      )}
    </Card>
  )
}

const dayName = (iso) => {
  const [year, month, day] = String(iso).split('-').map(Number)
  return new Date(year, month - 1, day).toLocaleDateString([], { weekday: 'short' })
}

/** Scheduled hours for the next seven days, as bars. The tallest bar sets the scale. */
export function HoursCard({ days, budget, employees, people = [] }) {
  const busiest = [...people].sort((a, b) => (Number(b.utilization_percent) || 0) - (Number(a.utilization_percent) || 0)).slice(0, 4)
  const rows = (days ?? []).map((day) => ({ date: day.date, hours: Number(day.hours) || 0 }))
  const total = rows.reduce((sum, row) => sum + row.hours, 0)
  const max = Math.max(...rows.map((row) => row.hours), 1)
  return (
    <Card className="ad-card">
      <div className="ad-card-head">
        <div><h2>Scheduled hours</h2><p>Booked across all employees in the next 7 days</p></div>
        <Link className="adm-link" to="/admin/assignments">Assignments</Link>
      </div>
      {rows.length === 0 || total === 0 ? <p className="adm-empty">Nothing is booked in the next 7 days.</p> : (
        <>
          <p className="ad-figure"><strong>{formatHours(total)}</strong> <span>booked · {employees.active} active employees × {budget} h budget a week</span></p>
          <ol className="ad-bars" aria-label="Hours booked per day">
            {rows.map((row) => (
              <li key={row.date} title={`${row.date}: ${formatHours(row.hours)}`}>
                <span className="ad-bar-value">{row.hours ? row.hours.toFixed(row.hours % 1 === 0 ? 0 : 1) : ''}</span>
                <span className="ad-bar" style={{ height: `${Math.max(4, (row.hours / max) * 100)}%` }} />
                <span className="ad-bar-day">{dayName(row.date)}</span>
              </li>
            ))}
          </ol>
          {busiest.length > 0 && (
            <div className="ad-rank">
              <h3>Busiest employees this week</h3>
              <ul aria-label="Busiest employees this week">
                {busiest.map((row) => (
                  <li key={row.id}>
                    <Link to={`/admin/employees/${row.id}`}>{row.name}</Link>
                    <span className="ad-rank-bar" aria-hidden="true"><i className={row.utilization_percent >= 100 ? "is-hot" : row.utilization_percent >= 85 ? "is-warm" : undefined} style={{ width: `${Math.max(3, Math.min(100, row.utilization_percent))}%` }} /></span>
                    <strong>{row.utilization_percent}%</strong>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </>
      )}
    </Card>
  )
}

const QUICK = [
  { label: 'Support queue', hint: 'Answer waiting agencies', to: '/staff/tickets', icon: 'inbox' },
  { label: 'Timeline reviews', hint: 'Confirm schedules', to: '/admin/timeline-reviews', icon: 'calendar' },
  { label: 'Assignments', hint: 'Who works for whom', to: '/admin/assignments', icon: 'users' },
  { label: 'New employee', hint: 'Add to the team', to: '/admin/employees/new', icon: 'plus' },
  { label: 'New agency owner', hint: 'Invite an agency', to: '/admin/agency-owners/new', icon: 'building' },
  { label: 'Reports', hint: 'Hours and delivery', to: '/admin/reports', icon: 'chart' },
]

/** One-tap links to the things an administrator does every day. */
export function QuickActions() {
  return (
    <Card className="ad-card">
      <div className="ad-card-head"><div><h2>Quick actions</h2><p>Jump straight to the work</p></div></div>
      <ul className="ad-quick" aria-label="Quick actions">
        {QUICK.map((item) => (
          <li key={item.label}>
            <Link to={item.to}>
              <span className="ad-quick-icon" aria-hidden="true"><Icon name={item.icon} size={18} /></span>
              <span><strong>{item.label}</strong><small>{item.hint}</small></span>
            </Link>
          </li>
        ))}
      </ul>
    </Card>
  )
}
