import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Avatar, Card, RelativeTime } from '../../../components/ui'
import { taskLink, todayOf } from '../teamTasks'

const hours = (value) => `${Math.round(value * 10) / 10} h`

const TABS = [
  ['working', 'Working now'],
  ['free', 'Has time today'],
  ['full', 'Day full'],
  ['off', 'Off today'],
]

/** The line under a person's name: what they are timing now, otherwise what they logged today and what is due. */
function Line({ row }) {
  const due = row.due_today > 0 ? ` · ${row.due_today} due today` : ''
  if (row.working_on) {
    return (
      <span className="ttoday-line">
        <i className="ttoday-live" aria-hidden="true" />Timing <Link to={taskLink(row.working_on.space.id, row.working_on.task.id)}>{row.working_on.task.title}</Link>
        {row.working_on.started_at && <> · since <RelativeTime date={row.working_on.started_at} /></>}
      </span>
    )
  }
  if (row.state === 'off') return <span className="ttoday-line">Not working today{due}</span>
  return <span className="ttoday-line">{row.logged > 0 ? `${hours(row.logged)} of ${hours(row.can)} logged` : `Nothing logged yet of ${hours(row.can)}`}{due}</span>
}

function figure(row) {
  if (row.state === 'off') return 'Off today'
  if (row.left <= 0) return 'Day full'
  return `${hours(row.left)} left`
}

/** The team today and only today: hours they can work today, what is logged, what is left, and who is timing right now. */
export function TeamToday({ workload, dueToday, full = false }) {
  const rows = workload.map(todayOf)
  const counts = Object.fromEntries(TABS.map(([key]) => [key, rows.filter((row) => row.state === key).length]))
  const [tab, setTab] = useState(() => (counts.working > 0 ? 'working' : counts.free > 0 ? 'free' : 'all'))
  const shown = rows.filter((row) => tab === 'all' || row.state === tab).sort((a, b) => b.left - a.left || a.user.name.localeCompare(b.user.name))
  const total = rows.reduce((sum, row) => ({ can: sum.can + row.can, logged: sum.logged + Math.min(row.logged, row.can || row.logged), left: sum.left + row.left }), { can: 0, logged: 0, left: 0 })
  const done = total.can > 0 ? Math.min(100, (total.logged / total.can) * 100) : 0
  // Counted as tasks, like the cards: a shared task is one task, though it shows on each of its people.
  const due = dueToday ?? rows.reduce((sum, row) => sum + (row.due_today ?? 0), 0)

  return (
    <Card title="Team today" footer={full ? null : <Link to="/team/workload">See the week on the workload page</Link>}>
      <div className="ttoday-sum" aria-label="Today in hours">
        <div><span title="Hours the team can work today">Can work</span><b>{hours(total.can)}</b></div>
        <div><span>Logged</span><b>{hours(total.logged)}</b></div>
        <div className="is-left"><span>Left</span><b>{hours(total.left)}</b></div>
      </div>
      <div className="ttoday-bar" role="progressbar" aria-label="Today logged" aria-valuenow={Math.round(done)} aria-valuemin={0} aria-valuemax={100}><span style={{ width: `${done}%` }} /></div>
      <p className="ttoday-note">{counts.working} timing now · {due} {due === 1 ? 'task' : 'tasks'} due today{counts.off > 0 ? ` · ${counts.off} off` : ''}</p>

      <div className="ttoday-tabs" role="tablist" aria-label="Who to show">
        {TABS.filter(([key]) => counts[key] > 0 || key === 'working').map(([key, label]) => (
          <button key={key} type="button" role="tab" aria-selected={tab === key} className={`ttoday-tab is-${key}${tab === key ? ' is-active' : ''}`} onClick={() => setTab(key)}>
            <i aria-hidden="true" />{label} <b>{counts[key]}</b>
          </button>
        ))}
        <button type="button" role="tab" aria-selected={tab === 'all'} className={`ttoday-tab${tab === 'all' ? ' is-active' : ''}`} onClick={() => setTab('all')}>Everyone <b>{rows.length}</b></button>
      </div>
      {shown.length === 0 ? (
        <p className="team-meta">{tab === 'working' ? 'Nobody is timing a team task right now.' : 'Nobody here.'}</p>
      ) : (
        <ul className="ttoday-list">
          {(full ? shown : shown.slice(0, 8)).map((row) => (
            <li key={row.user.id} className={`is-${row.state}`}>
              <Avatar name={row.user.name} size="sm" />
              <div>
                <Link to={`/team/people/${row.user.id}`}><b>{row.user.name}</b></Link>
                <Line row={row} />
                {row.can > 0 && <span className="ttoday-mini" aria-hidden="true"><span style={{ width: `${Math.min(100, (row.logged / row.can) * 100)}%` }} /></span>}
              </div>
              <span className={`ttoday-room is-${row.state}`}>{figure(row)}</span>
            </li>
          ))}
        </ul>
      )}
      {!full && shown.length > 8 && <p className="team-meta">And {shown.length - 8} more on the workload page.</p>}
    </Card>
  )
}
