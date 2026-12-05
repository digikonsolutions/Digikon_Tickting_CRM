import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Badge, Button, Card, EmptyState, KpiCard, Skeleton } from '../../../components/ui'
import { formatDate, formatShortDate } from '../../../lib/format'
import { formatMinutes } from '../../time/timeEvents'
import { taskLink } from '../teamTasks'

const DAY = {
  present: ['On time', 'success'], late: ['Late', 'warning'], half_day: ['Half day', 'warning'], incomplete: ['Not checked out', 'warning'],
  absent: ['Absent', 'danger'], on_leave: ['On leave', 'info'], holiday: ['Holiday', 'slate'], weekly_off: ['Day off', 'slate'],
}
const time = (iso) => (iso ? new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '-')
const monthOf = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`
const shiftMonth = (month, by) => {
  const [year, number] = month.split('-').map(Number)
  return monthOf(new Date(year, number - 1 + by, 1))
}

/** Tasks finished over the last eight weeks, how many by their due date, and the latest ones. */
export function PersonProgress({ progress }) {
  if (!progress) return <EmptyState title="No progress yet">Finished tasks appear here.</EmptyState>
  const most = Math.max(1, ...progress.weeks.map((week) => week.done))
  return (
    <>
      <div className="team-summary" aria-label="Their progress">
        <KpiCard title="Finished, 8 weeks" value={progress.done_total} icon="check" />
        <KpiCard title="On time" value={progress.on_time_rate === null ? '-' : `${progress.on_time_rate}%`} subtext={`${progress.on_time} of ${progress.with_due_date} with a date`} icon="clock" tone={progress.on_time_rate !== null && progress.on_time_rate < 60 ? 'warning' : 'teal'} />
      </div>
      <Card title="Finished per week" description="Tasks this person is on that reached Done, by the week they were finished.">
        <ol className="tprog-bars" aria-label="Tasks finished per week">
          {progress.weeks.map((week) => (
            <li key={week.week_start} title={`Week of ${formatDate(week.week_start)}: ${week.done} finished`}>
              <span className="tprog-count">{week.done}</span>
              <span className="tprog-bar"><i style={{ height: `${Math.round((week.done / most) * 100)}%` }} /></span>
              <span className="tprog-label">{formatShortDate(week.week_start)}</span>
            </li>
          ))}
        </ol>
      </Card>
      <Card title="Recently finished">
        {progress.recent.length === 0 ? <p className="team-meta">Nothing finished in the last eight weeks.</p> : (
          <ul className="team-rows">
            {progress.recent.map((task) => (
              <li key={task.id}>
                <div>
                  <Link className="team-title" to={taskLink(task.space_id, task.id)}>{task.title}</Link>
                  <span className="team-meta">{task.space} · finished {formatDate(task.completed_at)}</span>
                </div>
                {task.on_time === null ? <Badge>No date</Badge> : <Badge variant={task.on_time ? 'success' : 'warning'}>{task.on_time ? 'On time' : 'Late'}</Badge>}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </>
  )
}

/** A month of attendance for one employee. Only the administrator has it: attendance is not shown to department leads. */
export function PersonAttendance({ personId }) {
  const [month, setMonth] = useState(() => monthOf(new Date()))
  const { data, error, isLoading } = useAsync(useCallback(() => authService.getAdminAttendanceMonth(personId, month), [personId, month]))
  const notEmployee = error?.status === 404

  return (
    <>
      <div className="tprog-month">
        <Button type="button" variant="secondary" size="sm" onClick={() => setMonth(shiftMonth(month, -1))}>Previous month</Button>
        <strong>{new Date(`${month}-01T00:00:00`).toLocaleDateString([], { month: 'long', year: 'numeric' })}</strong>
        <Button type="button" variant="secondary" size="sm" disabled={month >= monthOf(new Date())} onClick={() => setMonth(shiftMonth(month, 1))}>Next month</Button>
      </div>
      {notEmployee && <EmptyState title="No attendance for this person">Attendance is kept for employees, not administrators.</EmptyState>}
      {!notEmployee && <ApiErrorMessage error={error} />}
      {isLoading && !data && <Skeleton />}
      {data && data.month === month && (
        <>
          <div className="team-summary" aria-label="Attendance this month">
            <KpiCard title="Present" value={data.summary.present} subtext={`of ${data.summary.scheduled_days} scheduled`} icon="check" />
            <KpiCard title="Late" value={data.summary.late} icon="clock" tone={data.summary.late > 0 ? 'warning' : 'teal'} />
            <KpiCard title="Absent" value={data.summary.absent} icon="alert" tone={data.summary.absent > 0 ? 'danger' : 'teal'} />
            <KpiCard title="On leave" value={data.summary.on_leave} icon="calendar" />
            <KpiCard title="Hours worked" value={formatMinutes(data.summary.normal_minutes)} subtext={`of ${formatMinutes(data.summary.target_minutes)}`} icon="clock" />
          </div>
          <Card title="Days">
            {data.days.every((day) => !day.status || day.is_future) && <p className="team-meta">Nothing recorded this month yet.</p>}
            <div className="temp-table-wrap">
              <table className="temp-table">
                <thead><tr><th>Date</th><th>Status</th><th>In</th><th>Out</th><th className="temp-num">Worked</th><th className="temp-num">On tasks</th></tr></thead>
                <tbody>
                  {data.days.filter((day) => day.status && !day.is_future).map((day) => {
                    const label = DAY[day.status] ?? [day.status, 'slate']
                    return (
                      <tr key={day.date}>
                        <td>{formatDate(day.date)}</td>
                        <td><Badge variant={label[1]}>{label[0]}</Badge>{day.holiday && <span className="team-meta"> {day.holiday}</span>}</td>
                        <td>{time(day.record?.check_in_at)}</td>
                        <td>{time(day.record?.check_out_at)}</td>
                        <td className="temp-num">{day.record ? formatMinutes(day.record.worked_minutes) : '-'}</td>
                        <td className="temp-num">{day.tracked_minutes ? formatMinutes(day.tracked_minutes) : '-'}</td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>
          </Card>
        </>
      )}
    </>
  )
}
