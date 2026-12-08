import { Link } from 'react-router-dom'
import { Icon } from '../../../components/ui'
import { loadOf, todayOf } from '../teamTasks'

const hours = (value) => `${Math.round(value * 10) / 10} h`
const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`

/**
 * What a manager (a department lead, or the administrator, who manages every department) should do now, in order:
 * decide on reviews, move work off people who are over their week, unblock, chase what is late, give out what nobody
 * has, and use the time people still have today. Each tile has the one button that does it.
 */
export function ManagerFocus({ data, onShift }) {
  const summary = data.summary ?? {}
  const rows = (data.workload ?? []).map(loadOf)
  const over = rows.filter((row) => row.over > 0).sort((a, b) => b.over - a.over)
  const overHours = over.reduce((sum, row) => sum + row.over, 0)
  const withTime = (data.workload ?? []).map(todayOf).filter((row) => row.state === 'free')
  const timeLeft = withTime.reduce((sum, row) => sum + row.left, 0)
  const unassigned = data.needs_you?.unassigned_tasks ?? 0

  const tiles = [
    summary.in_review > 0 && { key: 'review', tone: 'warning', icon: 'check', count: summary.in_review, title: plural(summary.in_review, 'task waits for a decision', 'tasks wait for a decision'), body: 'Approve them or send them back with a note.', action: <Link className="ui-button ui-button-primary ui-button-sm" to="/team/tasks?view=in_review&led=1">Review</Link> },
    over.length > 0 && { key: 'shift', tone: 'danger', icon: 'clock', count: hours(overHours), title: `${plural(over.length, 'person is', 'people are')} over their week`, body: `${over[0].user.name} is ${hours(over[0].over)} over. Hand some of it to someone with room.`, action: <button type="button" className="ui-button ui-button-primary ui-button-sm" onClick={() => onShift(over[0])}>Shift work</button> },
    summary.blocked > 0 && { key: 'blocked', tone: 'danger', icon: 'alert', count: summary.blocked, title: plural(summary.blocked, 'task is blocked', 'tasks are blocked'), body: 'Find what each one waits for and clear it.', action: <Link className="ui-button ui-button-secondary ui-button-sm" to="/team/tasks?view=blocked&led=1">Unblock</Link> },
    summary.overdue > 0 && { key: 'overdue', tone: 'danger', icon: 'calendar', count: summary.overdue, title: `${plural(summary.overdue, 'task is', 'tasks are')} past the due date`, body: 'Ask for a new date, or move the work to someone free.', action: <Link className="ui-button ui-button-secondary ui-button-sm" to="/team/tasks?view=overdue&led=1">Chase</Link> },
    unassigned > 0 && { key: 'unassigned', tone: 'warning', icon: 'user', count: unassigned, title: `${plural(unassigned, 'open task has', 'open tasks have')} nobody on it`, body: 'Give each one to a person, or it will not get done.', action: <Link className="ui-button ui-button-secondary ui-button-sm" to="/team/tasks?view=unassigned&led=1">Give out</Link> },
    withTime.length > 0 && { key: 'today', tone: 'ok', icon: 'users', count: hours(timeLeft), title: `${plural(withTime.length, 'person has', 'people have')} time left today`, body: `${withTime.sort((a, b) => b.left - a.left).slice(0, 2).map((row) => `${row.user.name} ${hours(row.left)}`).join(', ')}.`, action: <Link className="ui-button ui-button-secondary ui-button-sm" to={`/team/assign?to=${withTime[0].user.id}`}>Assign</Link> },
  ].filter(Boolean)
  const urgent = tiles.filter((tile) => tile.tone !== 'ok').length

  return (
    <section className="tfocus" aria-label="Focus now">
      <header className="tfocus-head">
        <div>
          <h2>Focus now</h2>
          <p>{urgent === 0 ? 'Nothing needs you right now. The team is on track.' : `${plural(urgent, 'thing needs', 'things need')} you, most important first.`}</p>
        </div>
        <span className={`tfocus-score${urgent === 0 ? ' is-clear' : ''}`} aria-hidden="true">{urgent === 0 ? <Icon name="check" size={18} /> : urgent}</span>
      </header>
      {tiles.length === 0 ? (
        <p className="tfocus-clear">All clear: no reviews, nobody over their week, nothing blocked or late.</p>
      ) : (
        <ol className="tfocus-list">
          {tiles.map((tile) => (
            <li key={tile.key} className={`tfocus-tile is-${tile.tone}`}>
              <span className="tfocus-icon" aria-hidden="true"><Icon name={tile.icon} size={18} /></span>
              <div className="tfocus-text"><b>{tile.title}</b><span>{tile.body}</span></div>
              <strong className="tfocus-count">{tile.count}</strong>
              <div className="tfocus-act">{tile.action}</div>
            </li>
          ))}
        </ol>
      )}
    </section>
  )
}
