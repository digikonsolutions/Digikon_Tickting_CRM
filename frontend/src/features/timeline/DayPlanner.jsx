import { useState } from 'react'
import { formatDate, formatHours, formatShortDate } from '../../lib/format'
import { planWeeks } from './scheduleDraft'
import { appLocale } from '../../lib/locale'

const weekday = (date) => new Date(`${date}T00:00:00`).toLocaleDateString(appLocale(), { weekday: 'short' })

// Step 1: the project's total is the sum of these days. One input per day, with what is still free that day.
export function DayPlanner({ days, hours, dueDate, savedDueDate, capacity, locked, errorFor, onHours, onDueDate }) {
  const [openWeeks, setOpenWeeks] = useState({})
  const weeks = planWeeks(days, hours, dueDate)
  const firstOpen = weeks.find((week) => week.days.some((day) => !day.past))

  return (
    <>
      <div className="sch-due">
        <label htmlFor="sch-due-date">Due date</label>
        <input id="sch-due-date" type="date" value={dueDate} disabled={locked} onChange={(event) => onDueDate(event.target.value)} />
        {!locked && <small>Days up to this date are listed.{savedDueDate && dueDate !== savedDueDate ? ` Was ${formatShortDate(savedDueDate)}.` : ''}</small>}
      </div>
      {weeks.length === 0 && <p className="ui-muted">No days to plan. Choose a later due date.</p>}
      {weeks.map((week) => {
        const mine = week.days.reduce((sum, day) => sum + Number(hours[day.date] || 0), 0)
        const booked = week.days.reduce((sum, day) => sum + Number(hours[day.date] || 0) + day.other_booked_hours, 0)
        const overWeek = booked > capacity.weekly_hours
        const wrong = week.days.some((day) => errorFor(day.date) || (!day.past && Number(hours[day.date] || 0) > day.free_hours))
        // Open when asked for, when it holds a mistake or hours, or when it is the first week still ahead.
        const open = openWeeks[week.key] ?? (week === firstOpen || mine > 0 || wrong)
        const range = `${formatShortDate(week.days[0].date)} – ${formatShortDate(week.days[week.days.length - 1].date)}`
        return (
          <div key={week.key} className="sch-week" role="group" aria-label={`Week of ${formatDate(week.key)}`}>
            <button type="button" className="sch-week-toggle" aria-expanded={open} onClick={() => setOpenWeeks((current) => ({ ...current, [week.key]: !open }))}>
              <span className="sch-week-range"><span aria-hidden="true">{open ? '▾' : '▸'}</span> {range}</span>
              {overWeek && <span className="tl-warn">Over {formatHours(capacity.weekly_hours)} a week</span>}
              <strong className={mine > 0 ? 'sch-week-hours' : 'sch-week-hours is-zero'}>{formatHours(mine)}</strong>
            </button>
            {open && (
              <ul className="sch-days">
                {week.days.map((day) => {
                  const value = hours[day.date] ?? ''
                  const number = Number(value)
                  // A day off that already holds hours stays editable, so those hours can be removed.
                  const off = day.past || (!day.working_day && !(day.hours > 0))
                  const tooMuch = !day.past && (number > day.free_hours || number > capacity.daily_hours)
                  const afterDue = Boolean(dueDate) && day.date > dueDate && number > 0
                  const message = errorFor(day.date)
                  const bad = Boolean(tooMuch || afterDue || message)
                  const note = day.past ? 'Past · locked' : day.reason === 'non_working_day' ? 'Day off' : day.reason === 'past_cutoff' ? 'Past today’s cut-off' : day.reason === 'unavailable' ? 'Leave or holiday' : `${formatHours(day.free_hours)} free`
                  const warning = message ?? (tooMuch ? (number > capacity.daily_hours ? `Over ${formatHours(capacity.daily_hours)} a day` : `Only ${formatHours(day.free_hours)} free`) : afterDue ? 'After the due date' : null)
                  return (
                    <li key={day.date} className={`sch-day${off ? ' is-off' : ''}${number > 0 ? ' is-filled' : ''}${bad ? ' is-bad' : ''}`}>
                      <label htmlFor={`sch-day-${day.date}`}><strong>{weekday(day.date)}</strong> <span>{formatShortDate(day.date)}</span></label>
                      <span className="sch-input">
                        <input id={`sch-day-${day.date}`} type="number" min="0" max={capacity.daily_hours} step="0.25" inputMode="decimal" placeholder="0" value={value} disabled={locked || off} onChange={(event) => onHours(day.date, event.target.value)} aria-label={`Hours on ${formatDate(day.date)}`} aria-invalid={bad} />
                        <span aria-hidden="true">h</span>
                      </span>
                      <small>{note}{!day.past && day.other_booked_hours > 0 && <span className="sch-other"> · {formatHours(day.other_booked_hours)} other work</span>}</small>
                      {warning && <small className="tl-warn" role={message ? 'alert' : undefined}>{warning}</small>}
                    </li>
                  )
                })}
              </ul>
            )}
          </div>
        )
      })}
    </>
  )
}
