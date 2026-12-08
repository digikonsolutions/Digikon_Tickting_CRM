import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Avatar, Card, RelativeTime } from '../../../components/ui'
import { formatMinutes } from '../../time/timeEvents'
import { loadOf, taskLink } from '../teamTasks'

const hours = (value) => `${Math.round(value * 10) / 10} h`

const TABS = [
  ['working', 'Working now', (row) => Boolean(row.working_on)],
  ['ok', 'Has room', (row) => row.level === 'ok'],
  ['near', 'Nearly full', (row) => row.level === 'near'],
  ['over', 'Over', (row) => row.level === 'over'],
  ['away', 'Away', (row) => row.level === 'away'],
]

/** The line under a person's name: what they are timing now, otherwise what they did today and how much room is left. */
function Line({ row }) {
  if (row.working_on) {
    return (
      <span className="ttoday-line">
        <i className="ttoday-live" aria-hidden="true" />Timing <Link to={taskLink(row.working_on.space.id, row.working_on.task.id)}>{row.working_on.task.title}</Link>
        {row.working_on.started_at && <> · since <RelativeTime date={row.working_on.started_at} /></>}
      </span>
    )
  }
  return <span className="ttoday-line">{row.today_minutes > 0 ? `${formatMinutes(row.today_minutes)} logged today` : 'Nothing logged today'} · {row.open_tasks} open {row.open_tasks === 1 ? 'task' : 'tasks'}</span>
}

/**
 * The team at a glance, today: who is timing a task right now, and for everyone else whether they have room, are
 * nearly full or are over their next 7 days. Replaces a bare list of running timers.
 */
export function TeamToday({ workload }) {
  const rows = workload.map(loadOf)
  const counts = Object.fromEntries(TABS.map(([key, , test]) => [key, rows.filter(test).length]))
  const [tab, setTab] = useState(() => (counts.working > 0 ? 'working' : counts.ok > 0 ? 'ok' : 'all'))
  const test = TABS.find(([key]) => key === tab)?.[2] ?? (() => true)
  const shown = rows.filter(test).sort((a, b) => Number(Boolean(b.working_on)) - Number(Boolean(a.working_on)) || (tab === 'ok' ? b.free - a.free : b.percent - a.percent))

  return (
    <Card title="Team today" footer={<Link to="/team/workload">See the whole workload</Link>}>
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
          {shown.slice(0, 8).map((row) => (
            <li key={row.user.id} className={`is-${row.level}`}>
              <Avatar name={row.user.name} size="sm" />
              <div>
                <Link to={`/team/people/${row.user.id}`}><b>{row.user.name}</b></Link>
                <Line row={row} />
              </div>
              <span className={`ttoday-room is-${row.level}`}>{row.away ? 'Away' : row.over > 0 ? `${hours(row.over)} over` : `${hours(row.free)} free`}</span>
            </li>
          ))}
        </ul>
      )}
      {shown.length > 8 && <p className="team-meta">And {shown.length - 8} more on the workload page.</p>}
    </Card>
  )
}
