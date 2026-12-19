import { useState } from 'react'
import { Button, EmptyState } from '../../../components/ui'
import { addDays, daysBetween, isOverdue, statusLabel, today, weekStart } from '../teamTasks'
import { appLocale } from '../../../lib/locale'

const WEEKS = 4
const DAYS = WEEKS * 7
const short = (date) => new Date(`${date}T00:00:00Z`).toLocaleDateString(appLocale(), { timeZone: 'UTC', day: 'numeric', month: 'short' })
const LEGEND = [['todo', 'To do'], ['in_progress', 'In progress'], ['in_review', 'In review'], ['blocked', 'Blocked'], ['done', 'Done']]

/** Tasks as bars from their start to their due date, coloured by status. A task with only one of the two is a single day. */
export function TeamTimeline({ tasks, onOpen }) {
  const now = today()
  const first = addDays(weekStart(now), -7)
  const [from, setFrom] = useState(first)
  const [showDone, setShowDone] = useState(false)
  const to = addDays(from, DAYS - 1)
  const names = new Map(tasks.map((task) => [task.id, task.title]))
  const dated = tasks
    .filter((task) => task.start_date || task.due_date)
    .filter((task) => showDone || task.status !== 'done')
    .map((task) => ({ task, start: task.start_date ?? task.due_date, end: task.due_date ?? task.start_date }))
    .filter(({ start, end }) => start <= to && end >= from)
    .sort((a, b) => a.start.localeCompare(b.start) || a.end.localeCompare(b.end))
  const finished = tasks.filter((task) => task.status === 'done' && (task.start_date || task.due_date)).length
  const undated = tasks.filter((task) => !task.start_date && !task.due_date).length
  const percent = (days) => `${(days / DAYS) * 100}%`
  const todayOffset = daysBetween(from, now)

  return (
    <section className="team-timeline" aria-label="Timeline">
      <div className="team-actions">
        <h3 aria-live="polite">{short(from)} to {short(to)}</h3>
        <Button type="button" size="sm" variant="secondary" onClick={() => setFrom(addDays(from, -28))}>Earlier</Button>
        <Button type="button" size="sm" variant="secondary" disabled={from === first} onClick={() => setFrom(first)}>Around today</Button>
        <Button type="button" size="sm" variant="secondary" onClick={() => setFrom(addDays(from, 28))}>Later</Button>
      </div>
      <div className="ttl-meta">
        <ul className="ttl-legend" aria-label="Colours">
          {LEGEND.map(([key, label]) => <li key={key}><i data-status={key} />{label}</li>)}
          <li><i data-status="overdue" />Overdue</li>
        </ul>
        {finished > 0 && (
          <label className="ttl-toggle"><input type="checkbox" checked={showDone} onChange={(event) => setShowDone(event.target.checked)} /> Show completed ({finished})</label>
        )}
      </div>
      {undated > 0 && <p className="team-meta">{undated} without dates {undated === 1 ? 'is' : 'are'} not on the timeline.</p>}
      {dated.length === 0 ? <EmptyState title="Nothing in these weeks">Give tasks a start or due date to see them here.</EmptyState> : (
        <div className="ttl">
          <div className="team-weeks" aria-hidden="true">
            <span />
            <div>{Array.from({ length: WEEKS }, (_, week) => <span key={week}>{short(addDays(from, week * 7))}</span>)}</div>
          </div>
          <ul>
            {dated.map(({ task, start, end }) => {
              const left = Math.max(0, daysBetween(from, start))
              const right = Math.min(DAYS - 1, daysBetween(from, end))
              const waits = (task.waits_for_ids ?? []).map((id) => names.get(id)).filter(Boolean)
              const overdue = isOverdue(task)
              const who = task.assignees.map((person) => person.name.split(' ')[0]).join(', ')
              return (
                <li key={task.id} className="team-bar-row">
                  <div>
                    <button type="button" className="team-link team-title" onClick={() => onOpen(task.id)}>{task.title}</button>
                    <span className="team-meta">{start === end ? short(end) : `${short(start)} to ${short(end)}`} · {overdue ? 'Overdue · ' : ''}{task.step?.name ?? statusLabel(task.status)}{who && ` · ${who}`}</span>
                    {waits.length > 0 && <span className="team-meta">Waits for: {waits.join(', ')}</span>}
                  </div>
                  <div className="team-track" aria-hidden="true">
                    {todayOffset >= 0 && todayOffset < DAYS && <i style={{ left: percent(todayOffset + 0.5) }} />}
                    <span className="team-bar" data-status={overdue ? 'overdue' : task.status} style={{ left: percent(left), width: percent(right - left + 1) }} />
                  </div>
                </li>
              )
            })}
          </ul>
        </div>
      )}
    </section>
  )
}
