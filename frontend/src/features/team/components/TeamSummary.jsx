import { Link } from 'react-router-dom'
import { statusLabel, taskLink } from '../teamTasks'

const STATUS_COLORS = { todo: '#94a3b8', in_progress: '#3b82f6', in_review: '#8b5cf6', blocked: '#dc2626', done: '#16a34a' }
const PRIORITY_COLORS = { urgent: '#dc2626', high: '#ea8a1c', normal: '#3b82f6', low: '#94a3b8' }
const PRIORITY_LABELS = { urgent: 'Urgent', high: 'High', normal: 'Normal', low: 'Low' }

/** A ring split by status, with the total in the middle. */
function Donut({ parts, total, label }) {
  const radius = 54
  const circumference = 2 * Math.PI * radius
  let offset = 0
  return (
    <svg className="tsum-donut" viewBox="0 0 140 140" role="img" aria-label={`${total} ${label}`}>
      <circle cx="70" cy="70" r={radius} fill="none" stroke="var(--color-border-soft)" strokeWidth="18" />
      {total > 0 && parts.filter((part) => part.count > 0).map((part) => {
        const length = (part.count / total) * circumference
        const circle = <circle key={part.key} cx="70" cy="70" r={radius} fill="none" stroke={part.color} strokeWidth="18" strokeDasharray={`${length} ${circumference - length}`} strokeDashoffset={-offset} transform="rotate(-90 70 70)" />
        offset += length
        return circle
      })}
      <text x="70" y="68" textAnchor="middle" className="tsum-donut-total">{total}</text>
      <text x="70" y="86" textAnchor="middle" className="tsum-donut-label">{label}</text>
    </svg>
  )
}

function Bars({ rows, color, empty }) {
  const max = Math.max(1, ...rows.map((row) => row.count))
  if (rows.every((row) => row.count === 0)) return <p className="team-meta">{empty}</p>
  return (
    <ul className="tsum-bars">
      {rows.map((row) => (
        <li key={row.key ?? row.name}>
          <span>{row.label ?? row.name}</span>
          <span className="tsum-track"><b style={{ width: `${(row.count / max) * 100}%`, background: row.color ?? color }} /></span>
          <em>{row.count}</em>
        </li>
      ))}
    </ul>
  )
}

const ago = (iso) => {
  const minutes = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000))
  if (minutes < 1) return 'just now'
  if (minutes < 60) return `${minutes} min ago`
  if (minutes < 1440) return `${Math.round(minutes / 60)} h ago`
  return `${Math.round(minutes / 1440)} d ago`
}

/**
 * The picture of a department, or of all of them: the last week in four numbers, where the work stands, what is
 * urgent, what kinds of work there are, who carries it and what happened lately.
 */
export function TeamSummary({ summary, departments }) {
  const { week, statuses, priorities, kinds, load, activity } = summary
  const cards = [
    ['Completed', week.completed, 'in the last 7 days', ''],
    ['Updated', week.updated, 'in the last 7 days', ''],
    ['Created', week.created, 'in the last 7 days', ''],
    ['Due soon', week.due_soon, 'in the next 7 days', week.due_soon > 0 ? 'is-warn' : ''],
  ]

  return (
    <div className="tsum">
      <dl className="tsum-cards" aria-label="The last 7 days">
        {cards.map(([label, value, note, tone]) => <div key={label} className={tone}><dd>{value ?? 0}</dd><dt>{label}<small>{note}</small></dt></div>)}
      </dl>

      <div className="tsum-grid">
        <section className="tsum-panel">
          <h3>Status overview</h3>
          <p className="team-meta">Where the work stands today.</p>
          <div className="tsum-split">
            <Donut parts={statuses.map((row) => ({ ...row, color: STATUS_COLORS[row.key] }))} total={summary.total} label="tasks" />
            <ul className="tsum-legend">
              {statuses.map((row) => <li key={row.key}><i style={{ background: STATUS_COLORS[row.key] }} />{statusLabel(row.key)}<b>{row.count}</b></li>)}
              {summary.overdue > 0 && <li className="is-late"><i style={{ background: '#dc2626' }} />Overdue<b>{summary.overdue}</b></li>}
            </ul>
          </div>
        </section>

        <section className="tsum-panel">
          <h3>Recent activity</h3>
          <p className="team-meta">What happened lately.</p>
          {activity.length === 0 ? <p className="team-meta">Nothing yet.</p> : (
            <ul className="tsum-activity">
              {activity.map((event) => (
                <li key={event.id}>
                  <b>{event.actor ?? 'Someone'}</b> {event.what} <Link to={taskLink(event.space_id, event.task_id)}>{event.task}</Link>
                  <small>{ago(event.at)}</small>
                </li>
              ))}
            </ul>
          )}
        </section>

        <section className="tsum-panel">
          <h3>Priority breakdown</h3>
          <p className="team-meta">Open tasks by how urgent they are.</p>
          <Bars rows={priorities.map((row) => ({ ...row, label: PRIORITY_LABELS[row.key], color: PRIORITY_COLORS[row.key] }))} empty="No open tasks." />
        </section>

        <section className="tsum-panel">
          <h3>Types of work</h3>
          <p className="team-meta">Every task by its kind.</p>
          <Bars rows={kinds} color="var(--color-accent-600)" empty="No tasks yet." />
        </section>

        <section className="tsum-panel">
          <h3>Workload</h3>
          <p className="team-meta">Open tasks per person.</p>
          <Bars rows={load.map((person) => ({ name: person.name, count: person.open }))} color="var(--color-accent-600)" empty="No open tasks are assigned." />
        </section>

        {departments && (
          <section className="tsum-panel">
            <h3>Departments</h3>
            <p className="team-meta">Open work in each.</p>
            <ul className="tsum-depts">
              {departments.map((department) => (
                <li key={department.id}>
                  <Link to={`/team/spaces/${department.id}`}>{department.name}</Link>
                  <span>{department.open} open</span>
                  {department.blocked > 0 && <span className="is-late">{department.blocked} blocked</span>}
                  {department.overdue > 0 && <span className="is-late">{department.overdue} overdue</span>}
                </li>
              ))}
            </ul>
          </section>
        )}
      </div>
    </div>
  )
}
