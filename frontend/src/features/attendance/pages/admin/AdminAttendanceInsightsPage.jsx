import { useCallback } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { Alert, Badge, Card, EmptyState, Skeleton } from '../../../../components/ui'
import { dateLabel, minutesLabel } from '../../attendanceFormat'

const evidence = (item) => item.evidence.map((value) => (/^\d{4}-\d{2}-\d{2}$/.test(value) ? dateLabel(value) : value)).join(', ')

/** Warnings from the last two weeks, attendance beside ticket time, and eight weeks of trends. Information only. */
export function AdminAttendanceInsightsPage() {
  const load = useCallback(() => authService.getAttendanceInsights(), [])
  const { data, error } = useAsync(load)

  if (error && !data) return <Alert variant="error" title="Could not load the insights">{error.message}</Alert>
  if (!data) return <Skeleton variant="card" className="att-skeleton-tall" />

  return (
    <div className="att-stack">
      <Card title="Worth a look" description={`${dateLabel(data.from)} to ${dateLabel(data.to)}. A warning is a reason to ask, not proof of anything.`}>
        {data.alerts.length === 0 ? <EmptyState title="Nothing to look at">No warnings in the last two weeks.</EmptyState> : (
          <ul className="att-audit">
            {data.alerts.map((item) => (
              <li key={`${item.kind}-${item.employee.id ?? item.employee.name}`}>
                <strong>{item.employee.id ? <Link className="adm-link" to={`/admin/attendance/employees/${item.employee.id}`}>{item.employee.name}</Link> : item.employee.name}: {item.title}</strong>
                <small>{evidence(item)}</small>
              </li>
            ))}
          </ul>
        )}
      </Card>

      <Card title="Attendance and ticket time" description="The same two weeks. Time not logged on tickets is normal for meetings and other work.">
        <div className="att-table-scroll">
          <table className="att-table">
            <thead><tr><th scope="col">Employee</th><th scope="col">Attended</th><th scope="col">On tickets</th><th scope="col">Share</th></tr></thead>
            <tbody>
              {data.comparison.map((row) => (
                <tr key={row.employee.id}>
                  <th scope="row">{row.employee.name}</th>
                  <td>{minutesLabel(row.worked_minutes)}</td>
                  <td>{minutesLabel(row.tracked_minutes)}</td>
                  <td>{row.tracked_percent === null ? '–' : <Badge variant={row.tracked_percent > 110 ? 'warning' : 'slate'}>{row.tracked_percent}%</Badge>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>

      <Card title="Eight weeks" description="Whole team, week starting Monday. This week is not finished.">
        <div className="att-table-scroll">
          <table className="att-table">
            <thead><tr><th scope="col">Week of</th><th scope="col">Attendance</th><th scope="col">Late</th><th scope="col">Absent</th><th scope="col">Attended</th><th scope="col">On tickets</th></tr></thead>
            <tbody>
              {data.trends.map((week) => (
                <tr key={week.week}>
                  <th scope="row">{dateLabel(week.week)}</th>
                  <td>{week.attendance_percent === null ? '–' : (
                    <span className="att-trend"><span className="att-trend-bar" aria-hidden="true"><span style={{ width: `${week.attendance_percent}%` }} /></span>{week.attendance_percent}%</span>
                  )}</td>
                  <td>{week.late}</td>
                  <td>{week.absent}</td>
                  <td>{minutesLabel(week.worked_minutes)}</td>
                  <td>{minutesLabel(week.tracked_minutes)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
    </div>
  )
}
