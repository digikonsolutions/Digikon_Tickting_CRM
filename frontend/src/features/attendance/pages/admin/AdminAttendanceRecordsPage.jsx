import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { Alert, Avatar, Button, Card, EmptyState, FilterChips, Input, Pagination, Skeleton } from '../../../../components/ui'
import { addDays, dateLabel, minutesLabel, timeLabel, todayIn } from '../../attendanceFormat'
import { StatusPill } from '../../components/AttendanceParts'
import { AdminRecordModal } from '../../components/AdminModals'

const STATUS_FILTERS = [
  { value: '', label: 'All statuses' },
  { value: 'present', label: 'Present' },
  { value: 'late', label: 'Late' },
  { value: 'half_day', label: 'Half day' },
  { value: 'incomplete', label: 'Incomplete' },
]

/** Every recorded day, newest first. Absences and leave live on the board, the employee page and the reports. */
export function AdminAttendanceRecordsPage() {
  const zone = Intl.DateTimeFormat().resolvedOptions().timeZone
  const today = todayIn(zone)
  const [filters, setFilters] = useState({ search: '', status: '', from: addDays(today, -29), to: today, adjusted: false })
  const [typed, setTyped] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState(null)

  // Search as you type, but not on every key.
  useEffect(() => {
    const id = window.setTimeout(() => { setFilters((current) => (current.search === typed ? current : { ...current, search: typed })); setPage(1) }, 300)
    return () => window.clearTimeout(id)
  }, [typed])

  const load = useCallback(() => authService.listAdminAttendanceRecords({ ...filters, adjusted: filters.adjusted ? 1 : undefined, page }), [filters, page])
  const { data, error, isLoading, reload } = useAsync(load)
  const update = (patch) => { setFilters((current) => ({ ...current, ...patch })); setPage(1) }

  return (
    <div className="att-stack">
      <Card>
        <div className="att-filters">
          <div className="att-form-row att-board-tools">
            <Input id="rec-search" label="Search employee" type="search" value={typed} placeholder="Name or email" onChange={(event) => setTyped(event.target.value)} />
            <Input id="rec-from" label="From" type="date" value={filters.from} max={filters.to} onChange={(event) => update({ from: event.target.value })} />
            <Input id="rec-to" label="To" type="date" value={filters.to} min={filters.from} onChange={(event) => update({ to: event.target.value })} />
          </div>
          <FilterChips label="Status" options={STATUS_FILTERS} value={filters.status} onChange={(value) => update({ status: value })} />
          <label className="att-check"><input type="checkbox" checked={filters.adjusted} onChange={(event) => update({ adjusted: event.target.checked })} /> Only days that were adjusted</label>
        </div>
      </Card>

      {error && <Alert variant="error" title="Could not load records">{error.message} <Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></Alert>}
      {!data && !error && <Skeleton variant="card" className="att-skeleton-tall" />}
      {data && (
        <Card className="att-table-card" aria-busy={isLoading}>
          {data.records.length === 0 ? <EmptyState title="No records">No recorded days match these filters.</EmptyState> : (
            <div className="att-table-scroll" role="region" aria-label="Attendance records" tabIndex={0}>
              <table className="att-table">
                <thead><tr><th scope="col">Date</th><th scope="col">Employee</th><th scope="col">Status</th><th scope="col">In</th><th scope="col">Out</th><th scope="col">Breaks</th><th scope="col">Working</th><th scope="col">Overtime</th><th scope="col"><span className="sr-only">Actions</span></th></tr></thead>
                <tbody>
                  {data.records.map((row) => (
                    <tr key={row.id}>
                      <th scope="row" data-label="Date">{dateLabel(row.work_date)}{row.adjusted && <small title="Adjusted"> ✎</small>}</th>
                      <td data-label="Employee"><Link className="att-person" to={`/admin/attendance/employees/${row.employee.id}?month=${row.work_date.slice(0, 7)}`}><Avatar name={row.employee.name} src={row.employee.photo_url} size="sm" /><span>{row.employee.name}</span></Link></td>
                      <td data-label="Status"><StatusPill status={row.status} late={row.is_late} /></td>
                      <td data-label="In">{timeLabel(row.check_in_at, row.timezone)}</td>
                      <td data-label="Out">{row.check_out_at ? timeLabel(row.check_out_at, row.timezone) : 'Open'}</td>
                      <td data-label="Breaks">{minutesLabel(row.break_minutes)}</td>
                      <td data-label="Working"><strong>{minutesLabel(row.worked_minutes)}</strong></td>
                      <td data-label="Overtime">{row.overtime_minutes ? minutesLabel(row.overtime_minutes) : '–'}</td>
                      <td className="att-row-actions"><button type="button" className="adm-link att-link-button" onClick={() => setEditing(row)} aria-label={`Edit ${row.employee.name}, ${dateLabel(row.work_date)}`}>Edit</button></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <p className="att-fine">Times are in each employee's own timezone.</p>
        </Card>
      )}
      {data && <Pagination page={data.pagination.current_page} lastPage={data.pagination.last_page} total={data.pagination.total} noun="record" loading={isLoading} onPrevious={() => setPage((value) => value - 1)} onNext={() => setPage((value) => value + 1)} />}

      {editing && (
        <AdminRecordModal open employee={editing.employee} date={editing.work_date} record={editing} timezone={editing.timezone} today={today} onClose={() => setEditing(null)} onDone={() => { setEditing(null); reload() }} />
      )}
    </div>
  )
}
