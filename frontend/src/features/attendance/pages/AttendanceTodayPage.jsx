import { useCallback, useEffect, useState } from 'react'
import { usePunch } from '../usePunch'
import { DevicesCard } from '../components/AccessParts'
import { Link, useLocation } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Button, Card, Skeleton, useToast } from '../../../components/ui'
import { addDays, minutesLabel, monthRange, timeLabel, weekStart } from '../attendanceFormat'
import { DayTimeline, ProgressBar, StatusLegend, SummaryTiles, WeekBars } from '../components/AttendanceParts'
import { useServerNow } from '../useServerNow'
import { CorrectionModal, LeaveModal } from '../components/RequestModals'
import { PunchCard } from '../components/PunchCard'
import { WorkStatus } from '../../self-service/WorkStatus'
import { LeaveWork } from '../components/LeaveWork'
import { UnsentPunch } from '../components/UnsentPunch'
import { PhoneCard } from '../components/PhoneCard'
import { ComputerCard } from '../components/ComputerCard'
import { COMPUTER_ANCHOR, PHONE_ANCHOR } from '../components/DeviceStatus'
import { rememberUnsent } from '../unsent'

const DONE_COPY = {
  'check-in': (today) => `Checked in at ${timeLabel(today.record?.check_in_at, today.timezone)}.`,
  'check-out': (today) => `Checked out. You worked ${minutesLabel(today.record?.worked_minutes ?? 0)} today.`,
  'break/start': () => 'Break started.',
  'break/end': () => 'Welcome back. Your working time is counting again.',
}

export function AttendanceTodayPage() {
  const { showToast } = useToast()
  const [actionError, setActionError] = useState(null)
  const [fresh, setFresh] = useState(null)
  const [modal, setModal] = useState(null)

  const load = useCallback(async () => {
    const today = await authService.getAttendanceToday()
    const month = monthRange(today.work_date.slice(0, 7))
    const monday = weekStart(today.work_date)
    const [week, monthData] = await Promise.all([
      authService.getAttendanceDays({ from: monday, to: addDays(monday, 6) }),
      authService.getAttendanceDays(month),
    ])
    return { today, week, month: monthData, monday }
  }, [])
  const { data, error, reload } = useAsync(load)

  // A second device or the auto-close may have changed the day: re-read it every minute and when the tab comes back.
  useEffect(() => {
    const refresh = () => { if (document.visibilityState !== 'hidden') reload() }
    const id = window.setInterval(refresh, 60_000)
    document.addEventListener('visibilitychange', refresh)
    window.addEventListener('focus', refresh)
    return () => { window.clearInterval(id); document.removeEventListener('visibilitychange', refresh); window.removeEventListener('focus', refresh) }
  }, [reload])

  // Arriving from "My devices" on the home page: scroll to the set-up card that was asked for once the page has loaded.
  const { hash } = useLocation()
  const loaded = Boolean(data)
  useEffect(() => {
    if (!loaded || !hash) return
    document.getElementById(hash.slice(1))?.scrollIntoView?.({ block: 'center' })
  }, [loaded, hash])

  // The server's answer to an action shows at once; the next full reload replaces it.
  const today = fresh && fresh.base === data ? fresh.today : data?.today
  const now = useServerNow(today?.server_time)

  const onDone = useCallback((next, action) => {
    setFresh({ base: data, today: next })
    showToast(next.repeated ? 'That was already done. Showing your current status.' : DONE_COPY[action](next))
    reload()
  }, [data, reload, showToast])
  // The request may or may not have reached the server: show what it says now.
  const workDate = today?.work_date
  const onError = useCallback((reason, action) => {
    // No answer at all (not a refusal): keep the attempt so it is not forgotten.
    if (!reason.status && action) rememberUnsent(action, workDate)
    setActionError(reason)
    reload()
  }, [reload, workDate])
  const { busy, run: runPunch, prompt } = usePunch({ onDone, onError })
  const run = (action) => { setActionError(null); runPunch(action) }

  if (error && !data) {
    return (
      <Alert variant="error" title="Could not load your attendance">
        {error.message}
        <div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div>
      </Alert>
    )
  }
  if (!today || !data) {
    return <div className="att-grid" role="status" aria-label="Loading your attendance"><Skeleton variant="card" className="att-skeleton-tall" /><Skeleton variant="card" className="att-skeleton-tall" /></div>
  }

  const weekDays = data.week.days
  // The week is measured in normal hours against its full target; extra time is shown beside it, never inside it.
  const weekly = data.week.summary
  const weekWorked = weekly.normal_minutes ?? weekly.worked_minutes
  const weekExpected = weekly.target_minutes ?? weekly.expected_minutes
  const extras = [
    weekly.overtime_approved_minutes && `${minutesLabel(weekly.overtime_approved_minutes)} overtime`,
    weekly.day_off_approved_minutes && `${minutesLabel(weekly.day_off_approved_minutes)} day-off work`,
    weekly.extra_pending_minutes && `${minutesLabel(weekly.extra_pending_minutes)} waiting for approval`,
  ].filter(Boolean)

  return (
    <>
      {(actionError || (error && data)) && (
        <Alert variant="error" title={actionError ? 'That did not go through' : 'Could not refresh'}>
          {actionError ? (Object.values(actionError.errors ?? {}).flat()[0] ?? actionError.message) : error.message}
          {actionError && !actionError.status && <> Check your connection, then try again: it is safe to repeat.</>}
        </Alert>
      )}
      <UnsentPunch today={today} busy={busy} onRetry={run} />
      <WorkStatus />
      <div className="att-grid">
        <div className="att-col">
          <PunchCard today={today} now={now} busy={busy} onAction={run} />
          {today.leave && <LeaveWork leave={today.leave} onSent={reload} />}
          {prompt}
          <Card title="Your day" description={`Shift ${today.schedule.start_time}–${today.schedule.end_time} · ${today.schedule.timezone}`}>
            <DayTimeline record={today.record} schedule={today.schedule} now={now} timeZone={today.timezone} />
            {today.tracked_minutes > 0 && <p className="att-muted att-tracked">Tracked on tickets today: <strong>{minutesLabel(today.tracked_minutes)}</strong> (separate from attendance).</p>}
          </Card>
        </div>
        <aside className="att-col" aria-label="Summaries">
          <Card title="This week" description={`${minutesLabel(weekWorked)} of ${minutesLabel(weekExpected)} normal hours`}>
            <WeekBars days={weekDays} expected={today.schedule.expected_minutes} today={today.work_date} />
            <ProgressBar value={weekWorked} max={weekExpected} label="Working time this week against the expected time" />
            {extras.length > 0 && <p className="att-muted">Extra: {extras.join(', ')}.</p>}
            <StatusLegend statuses={['present', 'late', 'half_day', 'absent', 'on_leave']} />
          </Card>
          <Card title="This month" description="Your totals so far" footer={<Link className="adm-link" to="/my-work/attendance/calendar">Open the calendar</Link>}>
            <SummaryTiles summary={data.month.summary} compact />
          </Card>
          <div id={PHONE_ANCHOR}><PhoneCard onChanged={reload} /></div>
          <div id={COMPUTER_ANCHOR}><ComputerCard onChanged={reload} /></div>
          <DevicesCard access={today.access} />
          <Card title="Need something fixed?">
            <p className="att-muted">Forgot to check in or out, or need time off?</p>
            <div className="att-quick">
              <Button type="button" variant="secondary" onClick={() => setModal('correction')}>Request a correction</Button>
              <Button type="button" variant="secondary" onClick={() => setModal('leave')}>Request leave</Button>
            </div>
          </Card>
        </aside>
      </div>

      {modal === 'correction' && <CorrectionModal open onClose={() => setModal(null)} onDone={() => { setModal(null); reload() }} schedule={today.schedule} timezone={today.timezone} today={today.work_date} />}
      {modal === 'leave' && <LeaveModalLoader today={today.work_date} onClose={() => setModal(null)} />}
    </>
  )
}

/** The leave form needs the types and balances, so it loads them when it opens. */
export function LeaveModalLoader({ today, onClose, onDone }) {
  const load = useCallback(() => authService.getLeave(), [])
  const { data } = useAsync(load)
  if (!data) return null
  return <LeaveModal open types={data.types} balances={data.balances} today={today} onClose={onClose} onDone={() => { onDone?.(); onClose() }} />
}
