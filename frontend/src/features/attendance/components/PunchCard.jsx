import { Button } from '../../../components/ui'
import { clockLabel, dateLabel, extraText, minutesLabel, timeLabel } from '../attendanceFormat'
import { liveSeconds } from '../punchMath'
import { AccessLine } from './AccessParts'
import { ProgressBar, StatusPill } from './AttendanceParts'

const STATE_COPY = {
  not_started: { title: 'Ready when you are', line: 'Check in to start your day.' },
  working: { title: 'Working', line: 'Your working time is counting.' },
  on_break: { title: 'On a break', line: 'Your working time is paused.' },
  finished: { title: 'Day finished', line: 'Nice work. Your day is recorded.' },
}

const KIND_COPY = {
  holiday: (note) => `Today is a company holiday${note ? `: ${note}` : ''}. You can still check in if you are working.`,
  weekly_off: () => 'Today is your weekly off. You can still check in if you are working; it will be recorded as work on a day off.',
  leave: (note) => `You are on approved leave today${note ? ` (${note})` : ''}. Check-in is switched off.`,
}

function Ring({ percent, state }) {
  const radius = 54
  const length = 2 * Math.PI * radius
  const value = Math.max(0, Math.min(100, percent))
  return (
    <svg className={`att-ring is-${state}`} viewBox="0 0 128 128" aria-hidden="true">
      <circle className="att-ring-track" cx="64" cy="64" r={radius} />
      <circle className="att-ring-fill" cx="64" cy="64" r={radius} strokeDasharray={`${(value / 100) * length} ${length}`} transform="rotate(-90 64 64)" />
    </svg>
  )
}

/** The main control: the state, the live counter and the one or two actions that make sense right now. */
export function PunchCard({ today, now, busy, onAction }) {
  const { state, record, schedule, timezone, next_actions: actions, day_kind: kind, day_note: note } = today
  const copy = STATE_COPY[state]
  const { worked, onBreak } = liveSeconds(record, now)
  const expected = schedule.expected_minutes
  const percent = expected ? (worked / 60 / expected) * 100 : 0
  const busyAction = busy ?? null
  const canDo = (name) => actions.includes(name)

  return (
    <section className={`att-punch is-${state}`} aria-label="Your attendance today">
      <div className="att-punch-top">
        <div>
          <p className="att-punch-date">{dateLabel(today.work_date, { weekday: 'long', month: 'long', day: 'numeric' })}</p>
          <h2>{copy.title}</h2>
          <p className="att-muted">{copy.line}</p>
        </div>
        {record ? <StatusPill status={record.status} late={record.is_late} /> : <StatusPill status={kind === 'holiday' ? 'holiday' : kind === 'weekly_off' ? 'weekly_off' : kind === 'leave' ? 'on_leave' : null} />}
      </div>

      <div className="att-punch-body">
        <div className="att-counter">
          <Ring percent={percent} state={state} />
          <div className="att-counter-text" role="timer" aria-live="off" aria-label={`Working time ${minutesLabel(worked / 60)}`}>
            <strong>{clockLabel(state === 'not_started' ? 0 : worked)}</strong>
            <span>{state === 'on_break' ? `Break ${clockLabel(onBreak)}` : state === 'finished' ? 'Working time' : 'Working time today'}</span>
          </div>
        </div>

        <div className="att-punch-actions">
          {state === 'finished' ? (
            <div className="att-done">
              <strong>{minutesLabel(record.worked_minutes)}</strong>
              <span>worked · {minutesLabel(record.break_minutes)} on breaks</span>
              <small>Checked out at {timeLabel(record.check_out_at, timezone)}</small>
              {extraText(record) && <small className="is-warn">{extraText(record)}</small>}
              {canDo('check_in') && <Button type="button" variant="secondary" loading={busyAction === 'check-in'} loadingText="Checking in…" disabled={Boolean(busyAction)} onClick={() => onAction('check-in')}>Check in again</Button>}
            </div>
          ) : (
            <>
              {canDo('check_in') && <Button type="button" size="lg" className="att-btn-main" loading={busyAction === 'check-in'} loadingText="Checking in…" disabled={Boolean(busyAction)} onClick={() => onAction('check-in')}>Check in</Button>}
              {canDo('break_end') && <Button type="button" size="lg" className="att-btn-main" loading={busyAction === 'break/end'} loadingText="Ending break…" disabled={Boolean(busyAction)} onClick={() => onAction('break/end')}>End break</Button>}
              {canDo('break_start') && <Button type="button" size="lg" variant="secondary" loading={busyAction === 'break/start'} loadingText="Starting…" disabled={Boolean(busyAction)} onClick={() => onAction('break/start')}>Start break</Button>}
              {canDo('check_out') && <Button type="button" size="lg" variant={state === 'on_break' ? 'secondary' : 'primary'} className={state === 'on_break' ? '' : 'att-btn-main is-out'} loading={busyAction === 'check-out'} loadingText="Checking out…" disabled={Boolean(busyAction)} onClick={() => onAction('check-out')}>Check out</Button>}
              {actions.length === 0 && <p className="att-muted">No action available today.</p>}
            </>
          )}
        </div>
      </div>

      {record && (
        <dl className="att-punch-facts">
          <div><dt>Checked in</dt><dd>{timeLabel(record.check_in_at, timezone)}{record.is_late && <small className="is-warn"> · {minutesLabel(record.late_minutes)} late</small>}</dd></div>
          <div><dt>Checked out</dt><dd>{record.check_out_at ? timeLabel(record.check_out_at, timezone) : '–'}</dd></div>
          <div><dt>Breaks</dt><dd>{minutesLabel(record.break_minutes)}{schedule.break_allowed_minutes && record.break_minutes > schedule.break_allowed_minutes ? <small className="is-warn"> · over {minutesLabel(schedule.break_allowed_minutes)}</small> : null}</dd></div>
          <div><dt>Expected</dt><dd>{minutesLabel(expected)}</dd></div>
        </dl>
      )}
      {state !== 'not_started' && <ProgressBar value={worked / 60} max={expected} label="Working time against the expected time" tone={worked / 60 >= expected ? 'done' : 'good'} />}

      {state === 'not_started' && KIND_COPY[kind] && <p className="att-callout">{KIND_COPY[kind](note)}</p>}
      {note && kind === 'workday' && <p className="att-callout">{note}</p>}
      {state === 'finished' && record.auto_closed && <p className="att-callout is-warn">This day was closed automatically because there was no check-out, so no working hours are counted. Request a correction with the time you finished.</p>}
      <AccessLine access={today.access} />
      <p className="att-fine">Times use the server clock in {timezone}. Nothing is recorded about where you are or what you do on your computer.</p>
    </section>
  )
}
