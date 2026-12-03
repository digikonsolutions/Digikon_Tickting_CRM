import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link, useOutletContext } from 'react-router-dom'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { Alert, Avatar, Button, Card, EmptyState, Input, Skeleton } from '../../../../components/ui'
import { dateLabel, minutesLabel, timeLabel } from '../../attendanceFormat'
import { StatusPill } from '../../components/AttendanceParts'
import { liveMinutes } from '../../liveMinutes'
import { useServerNow } from '../../useServerNow'

const FILTERS = [
  { id: 'all', label: 'Everyone', test: () => true, stat: (c) => c.employees, tone: null },
  { id: 'in', label: 'Checked in', test: (row) => ['working', 'on_break'].includes(row.live), stat: (c) => c.checked_in, tone: 'present' },
  { id: 'break', label: 'On break', test: (row) => row.live === 'on_break', stat: (c) => c.on_break, tone: 'late' },
  { id: 'waiting', label: 'Not in yet', test: (row) => row.waiting, stat: (c) => c.not_in_yet, tone: 'half_day', alert: (c) => c.overdue > 0, hint: (c) => (c.overdue ? `${c.overdue} past the grace period` : 'Shift not started') },
  { id: 'late', label: 'Late', test: (row) => row.record?.is_late, stat: (c) => c.late, tone: 'late' },
  { id: 'absent', label: 'Absent', test: (row) => row.status === 'absent', stat: (c) => c.absent, tone: 'absent', alert: (c) => c.absent > 0 },
  { id: 'leave', label: 'On leave', test: (row) => row.status === 'on_leave', stat: (c) => c.on_leave, tone: 'on_leave' },
  { id: 'incomplete', label: 'Incomplete', test: (row) => row.status === 'incomplete', stat: (c) => c.incomplete, tone: 'incomplete', alert: (c) => c.incomplete > 0 },
]

const LIVE_TEXT = { working: 'Working', on_break: 'On break', finished: 'Finished' }

export function AdminAttendanceBoardPage() {
  const { pending } = useOutletContext()
  const [date, setDate] = useState('')
  const [filter, setFilter] = useState('all')
  const [search, setSearch] = useState('')
  const load = useCallback(() => authService.getAdminAttendanceOverview(date || undefined), [date])
  const { data, error, isLoading, reload } = useAsync(load)
  const now = useServerNow(data?.generated_at)

  // The board is live: re-read it every minute while the tab is open.
  useEffect(() => {
    const refresh = () => { if (document.visibilityState !== 'hidden') reload() }
    const id = window.setInterval(refresh, 60_000)
    window.addEventListener('focus', refresh)
    return () => { window.clearInterval(id); window.removeEventListener('focus', refresh) }
  }, [reload])

  const active = FILTERS.find((item) => item.id === filter) ?? FILTERS[0]
  const rows = useMemo(() => (data?.rows ?? [])
    .filter((row) => active.test(row))
    .filter((row) => !search.trim() || row.employee.name.toLowerCase().includes(search.trim().toLowerCase())), [data, active, search])

  if (error && !data) return <Alert variant="error" title="Could not load attendance">{error.message}<div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div></Alert>
  if (!data) return <div className="att-stack" role="status" aria-label="Loading attendance"><Skeleton variant="card" className="att-skeleton-tall" /></div>

  const { counts } = data
  const pendingTotal = pending.corrections + pending.leave
  const isToday = !date

  return (
    <div className="att-stack">
      {data.scheduler?.running === false && (
        <Alert variant="warning" title="Scheduled jobs are not running">Reminders, automatic closing of forgotten days and presence checks are waiting. On the server run <code>php artisan schedule:work</code>, or set up the scheduled task.</Alert>
      )}
      {pendingTotal > 0 && (
        <div className="att-pending-banner" role="status">
          <span>{pending.corrections ? `${pending.corrections} correction${pending.corrections === 1 ? '' : 's'}` : ''}{pending.corrections && pending.leave ? ' and ' : ''}{pending.leave ? `${pending.leave} leave request${pending.leave === 1 ? '' : 's'}` : ''} waiting for you</span>
          <Link className="ui-button ui-button-secondary ui-button-sm" to="/admin/attendance/requests">Review</Link>
        </div>
      )}

      <Card>
        <div className="att-board-tools">
          <Input id="board-date" label="Date" type="date" value={date || data.date} onChange={(event) => setDate(event.target.value)} />
          <Input id="board-search" label="Find an employee" type="search" value={search} placeholder="Name" onChange={(event) => setSearch(event.target.value)} />
          <Button type="button" variant="secondary" loading={isLoading} loadingText="Refreshing…" onClick={reload}>Refresh</Button>
          {date && <Button type="button" variant="ghost" onClick={() => setDate('')}>Back to today</Button>}
        </div>
        <p className="att-muted att-board-line">
          {dateLabel(data.date, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })}
          {data.holiday && <> · <strong>Holiday: {data.holiday}</strong></>}
          {isToday && <> · <span className="att-live">Live</span></>}
          {' · '}{minutesLabel(counts.worked_minutes)} worked so far
        </p>
      </Card>

      <ul className="att-kpis" aria-label="Filter the list by status">
        {FILTERS.map((item) => (
          <li key={item.id}>
            <button type="button" className={`att-kpi att-s-${item.tone ?? 'none'}${item.alert?.(counts) ? ' is-alert' : ''}`} aria-pressed={filter === item.id} onClick={() => setFilter(item.id)}>
              <span>{item.label}</span>
              <strong>{item.stat(counts)}</strong>
              <small>{item.hint ? item.hint(counts) : (item.id === 'all' ? `${counts.finished} finished, ${counts.day_off} day off` : ' ')}</small>
            </button>
          </li>
        ))}
      </ul>

      <Card className="att-table-card" aria-busy={isLoading}>
        {rows.length === 0 ? (
          <EmptyState title="Nobody here">No employee matches this filter{search ? ' and search' : ''}.</EmptyState>
        ) : (
          <div className="att-table-scroll" role="region" aria-label="Employees today" tabIndex={0}>
            <table className="att-table">
              <thead><tr><th scope="col">Employee</th><th scope="col">Status</th><th scope="col">In</th><th scope="col">Out</th><th scope="col">Working</th><th scope="col">Breaks</th><th scope="col">Shift</th></tr></thead>
              <tbody>
                {rows.map((row) => {
                  const r = row.record
                  const worked = r ? liveMinutes(r, now) : null
                  return (
                    <tr key={row.employee.id}>
                      <th scope="row" data-label="Employee">
                        <Link className="att-person" to={`/admin/attendance/employees/${row.employee.id}`}>
                          <Avatar name={row.employee.name} src={row.employee.photo_url} size="sm" />
                          <span>{row.employee.name}</span>
                        </Link>
                      </th>
                      <td data-label="Status">
                        {row.status ? <StatusPill status={row.status} late={r?.is_late} /> : <span className={row.overdue ? 'att-overdue' : 'att-muted'}>{row.overdue ? 'Overdue to check in' : 'Not in yet'}</span>}
                        {row.live && row.live !== 'finished' && <small className="att-live-state"> {LIVE_TEXT[row.live]}</small>}
                        {row.leave_type && <small> {row.leave_type}</small>}
                      </td>
                      <td data-label="In">{r ? timeLabel(r.check_in_at, row.shift.timezone) : '–'}</td>
                      <td data-label="Out">{r?.check_out_at ? timeLabel(r.check_out_at, row.shift.timezone) : r ? 'Open' : '–'}</td>
                      <td data-label="Working"><strong>{worked === null ? '–' : minutesLabel(worked.worked)}</strong></td>
                      <td data-label="Breaks">{worked === null ? '–' : minutesLabel(worked.breaks)}</td>
                      <td data-label="Shift">{row.shift.start}–{row.shift.end}<small> {row.shift.timezone}</small></td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </div>
  )
}
