import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Button, useToast } from '../../../components/ui'
import { clockLabel, minutesLabel, timeLabel } from '../attendanceFormat'
import { liveSeconds } from '../punchMath'
import { useServerNow } from '../useServerNow'
import { usePunch } from '../usePunch'
import { AccessLine } from './AccessParts'
import { ProgressBar, StatusPill } from './AttendanceParts'
import { DeviceStatus } from './DeviceStatus'
import '../attendance.css'

const HEADLINE = {
  not_started: 'You have not checked in yet',
  working: 'You are working',
  on_break: 'You are on a break',
  finished: 'Your day is finished',
}

const KIND_LINE = {
  holiday: 'Today is a company holiday.',
  weekly_off: 'Today is your weekly off.',
  leave: 'You are on approved leave today.',
}

/**
 * Attendance at the top of the employee overview: the state, the live counter and the actions that make sense right now,
 * so a day can be started, paused and finished without leaving the page. It never blocks the dashboard: if attendance
 * cannot be loaded it says so in one line and the rest of the page carries on.
 */
export function AttendanceSnapshot() {
  const { showToast } = useToast()
  const [problem, setProblem] = useState(null)
  const [fresh, setFresh] = useState(null)
  const load = useCallback(() => authService.getAttendanceToday(), [])
  const { data, error, reload } = useAsync(load)

  useEffect(() => {
    const refresh = () => { if (document.visibilityState !== 'hidden') reload() }
    const id = window.setInterval(refresh, 60_000)
    document.addEventListener('visibilitychange', refresh)
    return () => { window.clearInterval(id); document.removeEventListener('visibilitychange', refresh) }
  }, [reload])

  const today = fresh && fresh.base === data ? fresh.today : data
  const now = useServerNow(today?.server_time)

  const onDone = useCallback((next, action) => {
    setFresh({ base: data, today: next })
    showToast(next.repeated ? 'That was already done. Showing your current status.' : ({ 'check-in': 'Checked in.', 'check-out': 'Checked out. Have a good evening.', 'break/start': 'Break started.', 'break/end': 'Welcome back.' })[action])
    reload()
  }, [data, reload, showToast])
  const onError = useCallback((reason) => {
    setProblem(Object.values(reason.errors ?? {}).flat()[0] ?? reason.message)
    reload()
  }, [reload])
  const { busy, run: runPunch, prompt } = usePunch({ onDone, onError })
  const run = (action) => { setProblem(null); runPunch(action) }

  if (!today?.state) {
    return error ? <p className="att-snap-error" role="status">Attendance could not be loaded. <button type="button" className="adm-link att-link-button" onClick={reload}>Try again</button></p> : null
  }

  const { state, record, schedule, timezone, next_actions: actions, day_kind: kind } = today
  const { worked, onBreak } = liveSeconds(record, now)
  const can = (name) => actions.includes(name)

  return (
    <section className={`att-snap is-${state}`} aria-label="Attendance today">
      <div className="att-snap-main">
        <div className="att-snap-head">
          <h2>{HEADLINE[state]}</h2>
          {record ? <StatusPill status={record.status} late={record.is_late} /> : <StatusPill status={kind === 'holiday' ? 'holiday' : kind === 'weekly_off' ? 'weekly_off' : kind === 'leave' ? 'on_leave' : null} />}
        </div>
        <p className="att-muted">
          {state === 'not_started' && (KIND_LINE[kind] ?? `Your shift is ${schedule.start_time}–${schedule.end_time}. Expected ${minutesLabel(schedule.expected_minutes)} today.`)}
          {state === 'working' && `Checked in at ${timeLabel(record.check_in_at, timezone)}${record.is_late ? ` (${minutesLabel(record.late_minutes)} late)` : ''}.`}
          {state === 'on_break' && `Break running for ${clockLabel(onBreak)}. Your working time is paused.`}
          {state === 'finished' && `Checked out at ${timeLabel(record.check_out_at, timezone)} · ${minutesLabel(record.worked_minutes)} worked, ${minutesLabel(record.break_minutes)} on breaks.`}
        </p>
        {state !== 'not_started' && state !== 'finished' && <ProgressBar value={worked / 60} max={schedule.expected_minutes} label="Working time against the expected time" tone={worked / 60 >= schedule.expected_minutes ? 'done' : 'good'} />}
      </div>

      {state !== 'not_started' && (
        <div className="att-snap-clock" role="timer" aria-label={`Working time ${minutesLabel(worked / 60)}`}>
          <strong>{clockLabel(worked)}</strong>
          <span>Working time</span>
        </div>
      )}

      <div className="att-snap-actions">
        {can('check_in') && <Button type="button" size="lg" className="att-btn-main" loading={busy === 'check-in'} loadingText="Checking in…" disabled={Boolean(busy)} onClick={() => run('check-in')}>Check in</Button>}
        {can('break_end') && <Button type="button" size="lg" className="att-btn-main" loading={busy === 'break/end'} loadingText="Ending…" disabled={Boolean(busy)} onClick={() => run('break/end')}>End break</Button>}
        {can('break_start') && <Button type="button" size="lg" variant="secondary" loading={busy === 'break/start'} loadingText="Starting…" disabled={Boolean(busy)} onClick={() => run('break/start')}>Start break</Button>}
        {can('check_out') && <Button type="button" size="lg" variant={state === 'on_break' ? 'secondary' : 'primary'} className={state === 'on_break' ? '' : 'att-btn-main is-out'} loading={busy === 'check-out'} loadingText="Checking out…" disabled={Boolean(busy)} onClick={() => run('check-out')}>Check out</Button>}
        <Link className="adm-link att-snap-link" to="/my-work/attendance">Attendance details</Link>
      </div>

      <AccessLine access={today.access} />
      <DeviceStatus access={today.access} />
      {problem && <p className="att-snap-error" role="alert">{problem}</p>}
      {prompt}
    </section>
  )
}
