import { useCallback, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { Alert, Button, Card, EmptyState, FilterChips, Input, Select, Skeleton } from '../../../../components/ui'
import { addDays, minutesLabel, monthRange, shiftMonth, todayIn } from '../../attendanceFormat'

/** Totals per employee for a period, with CSV exports. The same numbers the screens show. */
export function AdminAttendanceReportsPage() {
  const today = todayIn(Intl.DateTimeFormat().resolvedOptions().timeZone)
  const [preset, setPreset] = useState('month')
  const [custom, setCustom] = useState({ from: addDays(today, -29), to: today })
  const [userId, setUserId] = useState('')

  const range = useMemo(() => {
    if (preset === 'last7') return { from: addDays(today, -6), to: today }
    if (preset === 'last-month') return monthRange(shiftMonth(today.slice(0, 7), -1))
    if (preset === 'custom') return custom
    return { from: monthRange(today.slice(0, 7)).from, to: today }
  }, [preset, custom, today])

  const employeesLoad = useCallback(() => authService.listAdminAttendanceEmployees(), [])
  const { data: employees } = useAsync(employeesLoad)
  const load = useCallback(() => authService.getAdminAttendanceReport({ ...range, userId: userId || undefined }), [range, userId])
  const { data, error, isLoading, reload } = useAsync(load)

  const totals = useMemo(() => (data?.rows ?? []).reduce((sum, row) => ({
    present: sum.present + row.present_scheduled, late: sum.late + row.late, absent: sum.absent + row.absent, leave: sum.leave + row.on_leave,
    worked: sum.worked + row.worked_minutes, overtime: sum.overtime + row.overtime_minutes, scheduled: sum.scheduled + row.scheduled_days,
  }), { present: 0, late: 0, absent: 0, leave: 0, worked: 0, overtime: 0, scheduled: 0 }), [data])

  const presets = [{ value: 'last7', label: 'Last 7 days' }, { value: 'month', label: 'This month' }, { value: 'last-month', label: 'Last month' }, { value: 'custom', label: 'Custom' }]
  const tooLong = (new Date(range.to) - new Date(range.from)) / 86400000 > 186

  return (
    <div className="att-stack">
      <Card title="Attendance report" description="Pick a period. Working time is attendance minus breaks; ticket time is shown separately in the daily export.">
        <div className="att-filters">
          <FilterChips label="Period" options={presets} value={preset} onChange={setPreset} />
          <div className="att-form-row">
            {preset === 'custom' && (
              <>
                <Input id="rep-from" label="From" type="date" value={custom.from} max={custom.to} onChange={(event) => setCustom((current) => ({ ...current, from: event.target.value }))} />
                <Input id="rep-to" label="To" type="date" value={custom.to} min={custom.from} onChange={(event) => setCustom((current) => ({ ...current, to: event.target.value }))} />
              </>
            )}
            <Select id="rep-user" label="Employee" value={userId} onChange={(event) => setUserId(event.target.value)}>
              <option value="">Everyone</option>
              {(employees?.employees ?? []).map((employee) => <option key={employee.id} value={employee.id}>{employee.name}</option>)}
            </Select>
          </div>
          {tooLong && <Alert variant="warning">Reports cover at most six months. Choose a shorter period.</Alert>}
          <div className="att-quick">
            <a className="ui-button ui-button-secondary ui-button-md" href={authService.adminAttendanceReportUrl({ ...range, userId: userId || undefined, type: 'summary' })} aria-disabled={tooLong}>Download summary (CSV)</a>
            <a className="ui-button ui-button-secondary ui-button-md" href={authService.adminAttendanceReportUrl({ ...range, userId: userId || undefined, type: 'daily' })} aria-disabled={tooLong}>Download every day (CSV)</a>
          </div>
        </div>
      </Card>

      {error && !tooLong && <Alert variant="error" title="Could not build the report">{error.message} <Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></Alert>}
      {!data && !error && <Skeleton variant="card" className="att-skeleton-tall" />}
      {data && (
        <Card className="att-table-card" aria-busy={isLoading}>
          {data.rows.length === 0 ? <EmptyState title="No employees">There is nobody to report on.</EmptyState> : (
            <div className="att-table-scroll" role="region" aria-label="Attendance report" tabIndex={0}>
              <table className="att-table">
                <thead><tr><th scope="col">Employee</th><th scope="col">Attendance</th><th scope="col">Present</th><th scope="col">Late</th><th scope="col">Absent</th><th scope="col">On leave</th><th scope="col">Working time</th><th scope="col">Overtime</th><th scope="col">On tickets</th></tr></thead>
                <tbody>
                  {data.rows.map((row) => {
                    const rate = row.scheduled_days ? Math.round((row.present_scheduled / row.scheduled_days) * 100) : null
                    return (
                      <tr key={row.employee.id}>
                        <th scope="row" data-label="Employee"><Link className="att-person" to={`/admin/attendance/employees/${row.employee.id}?month=${range.from.slice(0, 7)}`}>{row.employee.name}</Link></th>
                        <td data-label="Attendance">{rate === null ? '–' : <span className="att-rate"><span className="att-report-bar" aria-hidden="true"><i style={{ width: `${rate}%` }} /></span>{rate}%</span>}</td>
                        <td data-label="Present">{row.present_scheduled} <small>/ {row.scheduled_days}</small></td>
                        <td data-label="Late">{row.late || '–'}</td>
                        <td data-label="Absent">{row.absent ? <strong className="att-overdue">{row.absent}</strong> : '–'}</td>
                        <td data-label="On leave">{row.on_leave || '–'}</td>
                        <td data-label="Working time"><strong>{minutesLabel(row.worked_minutes)}</strong> <small>of {minutesLabel(row.expected_minutes)}</small></td>
                        <td data-label="Overtime">{row.overtime_minutes ? minutesLabel(row.overtime_minutes) : '–'}</td>
                        <td data-label="On tickets">{row.tracked_minutes ? minutesLabel(row.tracked_minutes) : '–'}</td>
                      </tr>
                    )
                  })}
                </tbody>
                {data.rows.length > 1 && (
                  <tfoot>
                    <tr><th scope="row">Total</th><td>{totals.scheduled ? `${Math.round((totals.present / totals.scheduled) * 100)}%` : '–'}</td><td>{totals.present}</td><td>{totals.late}</td><td>{totals.absent}</td><td>{totals.leave}</td><td><strong>{minutesLabel(totals.worked)}</strong></td><td>{minutesLabel(totals.overtime)}</td><td /></tr>
                  </tfoot>
                )}
              </table>
            </div>
          )}
          <p className="att-fine">Attendance % is present days out of scheduled days (weekly offs, holidays and approved leave are not scheduled days). Statuses follow the policy in Settings.</p>
        </Card>
      )}
    </div>
  )
}
