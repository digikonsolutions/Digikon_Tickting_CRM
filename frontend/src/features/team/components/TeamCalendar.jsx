import { useState } from 'react'
import { Button } from '../../../components/ui'
import { calendarWeeks, isOverdue, shiftMonth, statusLabel, today } from '../teamTasks'
import { appLocale } from '../../../lib/locale'

const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
// Dates are plain days, so they are read and written in UTC to keep the viewer's time zone out of them.
const written = (date, options) => new Date(`${date}T00:00:00Z`).toLocaleDateString(appLocale(), { timeZone: 'UTC', ...options })

/** A month of tasks on their due dates. On a phone it becomes a list of the days that have something. */
export function TeamCalendar({ tasks, onOpen }) {
  const now = today()
  const [month, setMonth] = useState(now.slice(0, 7))
  const days = calendarWeeks(month)
  const due = new Map()
  for (const task of tasks) if (task.due_date) due.set(task.due_date, [...(due.get(task.due_date) ?? []), task])
  const inMonth = days.filter((date) => date.startsWith(month)).reduce((count, date) => count + (due.get(date)?.length ?? 0), 0)
  const undated = tasks.filter((task) => !task.due_date).length
  const name = written(`${month}-01`, { month: 'long', year: 'numeric' })

  return (
    <section className="team-calendar" aria-label="Calendar">
      <div className="team-actions">
        <h3 aria-live="polite">{name}</h3>
        <Button type="button" size="sm" variant="secondary" onClick={() => setMonth(shiftMonth(month, -1))}>Previous month</Button>
        <Button type="button" size="sm" variant="secondary" disabled={month === now.slice(0, 7)} onClick={() => setMonth(now.slice(0, 7))}>This month</Button>
        <Button type="button" size="sm" variant="secondary" onClick={() => setMonth(shiftMonth(month, 1))}>Next month</Button>
      </div>
      <p className="team-meta">
        {inMonth === 0 ? 'Nothing is due this month.' : `${inMonth} ${inMonth === 1 ? 'task is' : 'tasks are'} due this month.`}
        {undated > 0 && ` ${undated} without a due date ${undated === 1 ? 'is' : 'are'} not on the calendar.`}
      </p>
      <div className="team-weekdays" aria-hidden="true">{WEEKDAYS.map((day) => <span key={day}>{day}</span>)}</div>
      <ol className="team-month">
        {days.map((date) => {
          const items = date.startsWith(month) ? due.get(date) ?? [] : []
          return (
            <li
              key={date}
              className={['team-day', !date.startsWith(month) && 'is-outside', date === now && 'is-today', items.length === 0 && 'is-empty'].filter(Boolean).join(' ')}
              aria-hidden={date.startsWith(month) ? undefined : true}
            >
              <span className="team-date">
                <span className="team-date-short">{Number(date.slice(8))}</span>
                <span className="team-date-long">{written(date, { weekday: 'long', day: 'numeric', month: 'long' })}</span>
                {date === now && <span className="team-meta"> Today</span>}
              </span>
              {items.length > 0 && (
                <ul>
                  {items.map((task) => (
                    <li key={task.id} className={`team-due${task.status === 'done' ? ' is-done' : ''}${isOverdue(task) ? ' is-overdue' : ''}`} data-status={isOverdue(task) ? 'overdue' : task.status}>
                      <button type="button" className="team-link" onClick={() => onOpen(task.id)}>{task.title}</button>
                      <span className="team-meta">{isOverdue(task) ? 'Overdue · ' : ''}{statusLabel(task.status)}{task.assignees.length > 0 && ` · ${task.assignees.map((person) => person.name.split(' ')[0]).join(', ')}`}</span>
                    </li>
                  ))}
                </ul>
              )}
            </li>
          )
        })}
      </ol>
    </section>
  )
}
