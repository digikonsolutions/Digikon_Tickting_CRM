import { STATUS, STATUS_ORDER, dateLabel, minutesLabel, monthLabel, shiftMonth, WEEKDAYS, isoWeekday } from '../attendanceFormat'

/** A status as a coloured pill with a dot. Always has the word, never colour alone. */
export function StatusPill({ status, late = false, className = '' }) {
  if (!status) return <span className={`att-pill att-s-none ${className}`.trim()}><i aria-hidden="true" />Not yet</span>
  const meta = STATUS[status]
  return (
    <span className={`att-pill att-s-${status} ${className}`.trim()} title={meta?.hint}>
      <i aria-hidden="true" />
      {meta?.label ?? status}
      {late && status !== 'late' && <small>late</small>}
    </span>
  )
}

/** The colour key for the calendar. */
export function StatusLegend({ statuses = STATUS_ORDER }) {
  return (
    <ul className="att-legend" aria-label="Status colours">
      {statuses.map((status) => <li key={status}><span className={`att-dot att-s-${status}`} aria-hidden="true" />{STATUS[status].label}</li>)}
    </ul>
  )
}

/** A big number with a caption, used in rows of summary tiles. */
export function Stat({ label, value, hint, tone = null }) {
  return (
    <div className={`att-stat${tone ? ` is-${tone}` : ''}`}>
      <span>{label}</span>
      <strong>{value}</strong>
      {hint && <small>{hint}</small>}
    </div>
  )
}

/** Totals for a list of days (the `summary` the API returns). */
export function SummaryTiles({ summary, compact = false }) {
  if (!summary) return null
  const rate = summary.scheduled_days ? Math.round((summary.present_scheduled / summary.scheduled_days) * 100) : null
  return (
    <div className={`att-stats${compact ? ' is-compact' : ''}`}>
      <Stat label="Present" value={summary.present} hint={rate === null ? 'No scheduled days' : `${rate}% of ${summary.scheduled_days} days`} tone="good" />
      <Stat label="Late" value={summary.late} hint="After the grace period" tone={summary.late ? 'warn' : null} />
      <Stat label="Absent" value={summary.absent} hint="No record, leave or holiday" tone={summary.absent ? 'bad' : null} />
      <Stat label="On leave" value={summary.on_leave} hint={`${summary.holidays} holiday${summary.holidays === 1 ? '' : 's'}`} />
      <Stat label="Normal hours" value={minutesLabel(summary.normal_minutes ?? summary.worked_minutes)} hint={`of ${minutesLabel(summary.expected_minutes)} expected so far`} />
      <Stat label="Overtime" value={minutesLabel(summary.overtime_approved_minutes ?? 0)} hint="Approved" />
      <Stat label="Day-off work" value={minutesLabel(summary.day_off_approved_minutes ?? 0)} hint="Approved" />
      <Stat label="Waiting for approval" value={minutesLabel(summary.extra_pending_minutes ?? 0)} hint="Overtime and day-off work" tone={summary.extra_pending_minutes ? 'warn' : null} />
    </div>
  )
}

/** Worked time against the expected time, as a bar. */
export function ProgressBar({ value, max, label, tone = 'good' }) {
  const percent = max > 0 ? Math.min(100, Math.round((value / max) * 100)) : 0
  return (
    <div className="att-progress" role="progressbar" aria-label={label} aria-valuemin="0" aria-valuemax={max} aria-valuenow={Math.min(value, max)} aria-valuetext={`${minutesLabel(value)} of ${minutesLabel(max)}`}>
      <span className={`is-${tone}`} style={{ width: `${percent}%` }} />
    </div>
  )
}

/** Bars of working time for a run of days, with the expected time as a line. */
export function WeekBars({ days, expected, today }) {
  const max = Math.max(expected, ...days.map((day) => day.record?.worked_minutes ?? 0), 60)
  return (
    <ol className="att-week" aria-label="Working time this week">
      {days.map((day) => {
        const worked = day.record?.worked_minutes ?? 0
        const off = ['weekly_off', 'holiday'].includes(day.status)
        return (
          <li key={day.date} className={`${day.date === today ? 'is-today' : ''}${off ? ' is-off' : ''}`} title={`${dateLabel(day.date)}: ${worked ? minutesLabel(worked) : (day.status ? STATUS[day.status]?.label : 'Nothing yet')}`}>
            <span className="att-week-bar"><i className={`att-s-${day.status ?? 'none'}`} style={{ height: `${worked ? Math.max(6, (worked / max) * 100) : off ? 0 : 3}%` }} /></span>
            <span className="att-week-day">{WEEKDAYS[isoWeekday(day.date) - 1]}</span>
            <span className="att-week-value">{worked ? minutesLabel(worked) : off ? '·' : '–'}</span>
          </li>
        )
      })}
    </ol>
  )
}

/** Month grid, Monday first. Each cell is a button coloured by status. */
export function MonthCalendar({ month, days, today, selected, onSelect, onMonth, loading = false, canNavigate = true }) {
  const first = `${month}-01`
  const lead = isoWeekday(first) - 1
  const cells = [...Array.from({ length: lead }, () => null), ...days]
  const trail = (7 - (cells.length % 7)) % 7
  const all = [...cells, ...Array.from({ length: trail }, () => null)]

  return (
    <section className="att-calendar" aria-label={`Calendar, ${monthLabel(month)}`} aria-busy={loading}>
      <header className="att-calendar-head">
        <h2>{monthLabel(month)}</h2>
        {canNavigate && (
          <div className="att-calendar-nav">
            <button type="button" className="ui-button ui-button-secondary ui-button-sm" onClick={() => onMonth(shiftMonth(month, -1))} aria-label="Previous month">‹</button>
            <button type="button" className="ui-button ui-button-secondary ui-button-sm" onClick={() => onMonth(today.slice(0, 7))}>This month</button>
            <button type="button" className="ui-button ui-button-secondary ui-button-sm" onClick={() => onMonth(shiftMonth(month, 1))} aria-label="Next month">›</button>
          </div>
        )}
      </header>
      <div className="att-calendar-grid" role="grid" aria-label={monthLabel(month)}>
        {WEEKDAYS.map((name) => <span key={name} className="att-calendar-dow" role="columnheader">{name}</span>)}
        {all.map((day, index) => {
          if (!day) return <span key={`blank-${index}`} className="att-cell is-blank" role="gridcell" aria-hidden="true" />
          const status = day.status
          const worked = day.record?.worked_minutes
          return (
            <button
              key={day.date}
              type="button"
              role="gridcell"
              className={`att-cell att-s-${status ?? 'none'}${day.date === today ? ' is-today' : ''}${selected === day.date ? ' is-selected' : ''}${day.is_future ? ' is-future' : ''}`}
              aria-label={`${dateLabel(day.date, { weekday: 'long', month: 'long', day: 'numeric' })}: ${status ? STATUS[status]?.label : day.is_future ? 'upcoming' : 'not checked in yet'}${worked ? `, ${minutesLabel(worked)}` : ''}`}
              aria-pressed={selected === day.date}
              onClick={() => onSelect(day.date)}
            >
              <span className="att-cell-day">{Number(day.date.slice(8, 10))}</span>
              <span className="att-cell-status">{status ? STATUS[status]?.label : ''}</span>
              {worked ? <span className="att-cell-hours">{minutesLabel(worked)}</span> : null}
              {day.record?.adjusted ? <span className="att-cell-flag" title="Adjusted">✎</span> : null}
            </button>
          )
        })}
      </div>
      <p className="att-calendar-note">Select a day for the details.</p>
    </section>
  )
}

/** The shift as a bar with the day's work and breaks laid on it. */
export function DayTimeline({ record, schedule, now, timeZone }) {
  if (!record?.check_in_at) {
    return <p className="att-muted">The timeline appears once you check in.</p>
  }
  const toMs = (iso) => new Date(iso).getTime()
  const start = toMs(record.check_in_at)
  const end = record.check_out_at ? toMs(record.check_out_at) : now
  const shiftHour = (time) => {
    const [h, m] = time.split(':').map(Number)
    const base = new Date(record.check_in_at)
    const local = new Date(base.toLocaleString('en-US', { timeZone }))
    const offset = base.getTime() - local.getTime()
    local.setHours(h, m, 0, 0)
    return local.getTime() + offset
  }
  const shiftStart = shiftHour(schedule.start_time)
  let shiftEnd = shiftHour(schedule.end_time)
  if (shiftEnd <= shiftStart) shiftEnd += 24 * 3600 * 1000
  const from = Math.min(shiftStart, start) - 15 * 60 * 1000
  const to = Math.max(shiftEnd, end) + 15 * 60 * 1000
  const span = Math.max(1, to - from)
  const pos = (ms) => `${Math.max(0, Math.min(100, ((ms - from) / span) * 100))}%`
  const width = (a, b) => `${Math.max(0.6, ((Math.min(b, to) - Math.max(a, from)) / span) * 100)}%`
  const hours = []
  for (let t = Math.ceil(from / 3600000) * 3600000; t <= to; t += 3600000) hours.push(t)
  const step = hours.length > 14 ? 3 : hours.length > 8 ? 2 : 1

  return (
    <div className="att-timeline" role="img" aria-label={`Shift ${schedule.start_time} to ${schedule.end_time}. Checked in ${new Intl.DateTimeFormat([], { hour: '2-digit', minute: '2-digit', hour12: false, timeZone }).format(start)}${record.check_out_at ? `, out ${new Intl.DateTimeFormat([], { hour: '2-digit', minute: '2-digit', hour12: false, timeZone }).format(end)}` : ', still working'}.`}>
      <div className="att-timeline-track">
        <span className="att-timeline-shift" style={{ left: pos(shiftStart), width: width(shiftStart, shiftEnd) }} title="Scheduled shift" />
        <span className={`att-timeline-work${record.check_out_at ? '' : ' is-live'}`} style={{ left: pos(start), width: width(start, end) }} />
        {record.breaks.map((item) => (
          <span key={item.id} className="att-timeline-break" style={{ left: pos(toMs(item.started_at)), width: width(toMs(item.started_at), item.ended_at ? toMs(item.ended_at) : now) }} title={`${item.away ? 'Checked out' : 'Break'} ${minutesLabel(item.minutes)}`} />
        ))}
      </div>
      <div className="att-timeline-scale" aria-hidden="true">
        {hours.filter((_, index) => index % step === 0).map((t) => (
          <span key={t} style={{ left: pos(t) }}>{new Intl.DateTimeFormat([], { hour: 'numeric', hour12: false, timeZone }).format(t)}</span>
        ))}
      </div>
      <ul className="att-timeline-key">
        <li><i className="is-shift" />Scheduled shift</li>
        <li><i className="is-work" />Working</li>
        <li><i className="is-break" />Break</li>
      </ul>
    </div>
  )
}

