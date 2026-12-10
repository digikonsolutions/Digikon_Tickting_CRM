import { Link } from 'react-router-dom'
import { Icon } from '../../../components/ui'
import { formatDate } from '../../../lib/format'
import { loadOf, taskLink, todayOf } from '../teamTasks'

const hours = (value) => `${Math.round(value * 10) / 10} h`
const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`
const SHOWN = 3

// A task as one readable line: its title (a link) and one plain fact about it.
const taskItem = (task, fact) => ({ key: task.id, node: <><Link to={taskLink(task.space.id, task.id)}>{task.title}</Link><small>{fact}</small></> })
const who = (task) => (task.assignees?.length ? task.assignees.map((person) => person.name).join(', ') : 'Nobody assigned')

/**
 * What a manager (a department lead, or the administrator, who manages every department) should do now, in order:
 * decide on reviews, move work off people who are over their week, unblock, chase what is late, give out what nobody
 * has, and use the time people still have today. Each step is a row in a plain list: what to do, the first few
 * specifics (who or which task), and the one button that does it.
 */
export function ManagerFocus({ data, onShift }) {
  const summary = data.summary ?? {}
  const rows = (data.workload ?? []).map(loadOf)
  const over = rows.filter((row) => row.over > 0).sort((a, b) => b.over - a.over)
  const overHours = over.reduce((sum, row) => sum + row.over, 0)
  const withTime = (data.workload ?? []).map(todayOf).filter((row) => row.state === 'free').sort((a, b) => b.left - a.left)
  const timeLeft = withTime.reduce((sum, row) => sum + row.left, 0)
  const unassigned = data.needs_you?.unassigned_tasks ?? 0
  const review = data.review ?? []
  const blocked = data.attention?.blocked ?? []
  const late = data.attention?.overdue ?? []
  const departments = data.needs_you?.unassigned_by_space ?? []

  const tiles = [
    summary.in_review > 0 && { key: 'review', tone: 'warning', count: summary.in_review, total: summary.in_review, title: plural(summary.in_review, 'task waits for a decision', 'tasks wait for a decision'), body: 'Approve each one, or send it back with a note saying what to change.', items: review.map((task) => taskItem(task, `${task.space.name} · ${who(task)}`)), action: <Link className="ui-button ui-button-primary ui-button-sm" to="/team/tasks?view=in_review&led=1">Review</Link> },
    over.length > 0 && { key: 'shift', tone: 'danger', count: hours(overHours), total: over.length, title: `${plural(over.length, 'person is', 'people are')} over their week`, body: 'They have more planned than they can do. Hand some of it to someone with room.', items: over.map((row) => ({ key: row.user.id, node: <><span>{row.user.name}</span><small>{hours(row.estimated_hours)} planned of {hours(row.capacity_hours)} · {hours(row.over)} over</small></> })), action: <button type="button" className="ui-button ui-button-primary ui-button-sm" onClick={() => onShift(over[0])}>Shift work</button> },
    summary.blocked > 0 && { key: 'blocked', tone: 'danger', count: summary.blocked, total: summary.blocked, title: plural(summary.blocked, 'task is blocked', 'tasks are blocked'), body: 'Find what each one waits for and clear it.', items: blocked.map((task) => taskItem(task, task.blocked_reason ? `Waiting for: ${task.blocked_reason}` : `No reason given · ${who(task)}`)), action: <Link className="ui-button ui-button-secondary ui-button-sm" to="/team/tasks?view=blocked&led=1">Unblock</Link> },
    summary.overdue > 0 && { key: 'overdue', tone: 'danger', count: summary.overdue, total: summary.overdue, title: `${plural(summary.overdue, 'task is', 'tasks are')} past the due date`, body: 'Ask for a new date, or move the work to someone free.', items: late.map((task) => taskItem(task, `Was due ${formatDate(task.due_date)} · ${who(task)}`)), action: <Link className="ui-button ui-button-secondary ui-button-sm" to="/team/tasks?view=overdue&led=1">Chase</Link> },
    unassigned > 0 && { key: 'unassigned', tone: 'warning', count: unassigned, total: departments.length, title: `${plural(unassigned, 'open task has', 'open tasks have')} nobody on it`, body: 'Give each one to a person, or it will not get done.', items: departments.map((department) => ({ key: department.id, node: <><span>{department.name}</span><small>{plural(department.count, 'task', 'tasks')} with nobody on them</small></> })), action: <Link className="ui-button ui-button-secondary ui-button-sm" to="/team/tasks?view=unassigned&led=1">Give out</Link> },
    withTime.length > 0 && { key: 'today', tone: 'ok', count: hours(timeLeft), total: withTime.length, title: `${plural(withTime.length, 'person has', 'people have')} time left today`, body: 'Give them a task so the time is used.', items: withTime.map((row) => ({ key: row.user.id, node: <><span>{row.user.name}</span><small>{hours(row.left)} free today</small></> })), action: <Link className="ui-button ui-button-secondary ui-button-sm" to={`/team/assign?to=${withTime[0].user.id}`}>Assign</Link> },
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
              <span className="tfocus-icon" aria-hidden="true" />
              <div className="tfocus-text">
                <b>{tile.title}</b>
                <span>{tile.body}</span>
                {tile.items.length > 0 && (
                  <ul className="tfocus-details" aria-label={`${tile.title}: the first ones`}>
                    {tile.items.slice(0, SHOWN).map((item) => <li key={item.key}>{item.node}</li>)}
                    {tile.total > SHOWN && tile.items.length >= SHOWN && <li className="tfocus-more">and {tile.total - SHOWN} more</li>}
                  </ul>
                )}
              </div>
              <strong className="tfocus-count">{tile.count}</strong>
              <div className="tfocus-act">{tile.action}</div>
            </li>
          ))}
        </ol>
      )}
    </section>
  )
}