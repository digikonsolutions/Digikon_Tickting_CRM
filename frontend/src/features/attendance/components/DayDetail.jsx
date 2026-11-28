import { Button, Drawer } from '../../../components/ui'
import { dateLabel, describeDay, extraText, minutesLabel, STATUS, timeLabel } from '../attendanceFormat'
import { StatusPill } from './AttendanceParts'

/** One day in a side panel: the status and why, the punches, the breaks and what was tracked on tickets. */
export function DayDetail({ day, timezone, onClose, onCorrect, canCorrect, extra }) {
  const record = day?.record
  return (
    <Drawer open={Boolean(day)} onClose={onClose} title={day ? dateLabel(day.date, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }) : ''} description={day?.status ? STATUS[day.status]?.hint : undefined} footer={canCorrect && day ? <Button type="button" variant="secondary" onClick={() => onCorrect(day)}>Request a correction</Button> : null}>
      {day && (
        <div className="att-day-detail">
          <StatusPill status={day.status} late={record?.is_late} />
          {describeDay(day) && <p className="att-muted">{describeDay(day)}</p>}
          {record && (
            <>
              <dl className="att-facts">
                <div><dt>Checked in</dt><dd>{timeLabel(record.check_in_at, timezone)}</dd></div>
                <div><dt>Checked out</dt><dd>{record.check_out_at ? timeLabel(record.check_out_at, timezone) : 'Not yet'}</dd></div>
                <div><dt>Attendance duration</dt><dd>{minutesLabel(record.span_minutes)}</dd></div>
                <div><dt>Breaks</dt><dd>{minutesLabel(record.break_minutes)}</dd></div>
                <div><dt>Working time</dt><dd><strong>{minutesLabel(record.worked_minutes)}</strong></dd></div>
                <div><dt>Extra time</dt><dd>{extraText(record) ?? '–'}{record.extra_note ? <small> · {record.extra_note}</small> : null}</dd></div>
              </dl>
              {record.breaks.length > 0 && (
                <section>
                  <h3>Breaks and time away</h3>
                  <ul className="att-list">
                    {record.breaks.map((item) => <li key={item.id}><span>{timeLabel(item.started_at, timezone)} – {item.ended_at ? timeLabel(item.ended_at, timezone) : 'now'}{item.away ? ' (checked out)' : ''}</span><strong>{minutesLabel(item.minutes)}</strong></li>)}
                  </ul>
                </section>
              )}
            </>
          )}
          <section>
            <h3>Tracked on tickets and projects</h3>
            <p><strong>{day.tracked_minutes ? minutesLabel(day.tracked_minutes) : 'Nothing tracked'}</strong></p>
            <p className="att-muted">This is separate from attendance. It never counts as being present.</p>
          </section>
          {extra}
        </div>
      )}
    </Drawer>
  )
}
