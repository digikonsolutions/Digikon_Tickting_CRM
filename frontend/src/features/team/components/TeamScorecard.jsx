import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Card, Select, Skeleton } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'

const days = (hours) => (hours >= 48 ? `${Math.round(hours / 2.4) / 10} days` : `${hours} h`)
const none = <span className="team-meta">No data yet</span>

const MEASURES = [
  ['Finished on time', (d) => (d.on_time.rate === null ? none : <><b>{d.on_time.rate}%</b><small>{d.on_time.on_time} of {d.on_time.with_due_date} with a due date</small></>), 'Tasks finished in the period on or before their due date, out of those finished that had one.'],
  ['Overdue now', (d) => <><b>{d.overdue.count}</b>{d.overdue.count > 0 && <small>days late: {d.overdue.average_days} on average, {d.overdue.oldest_days} at most</small>}</>, 'Open tasks past their due date today, and how many days past.'],
  ['Sent back after review', (d) => (d.rework.rate === null ? none : <><b>{d.rework.rate}%</b><small>{d.rework.sent_back} of {d.rework.reviewed} decisions</small></>), 'Times a task left In review for anything but Done, out of all times one left In review in the period.'],
  ['Time in review', (d) => (d.review_hours === null ? none : <b>{days(d.review_hours)}</b>), 'Average clock time a task waited in In review before a decision, nights and weekends included.'],
  ['Blocked', (d) => <><b>{d.blocked.now} now</b>{d.blocked.cleared > 0 && <small>{d.blocked.cleared} cleared{d.blocked.average_hours !== null && `, after ${days(d.blocked.average_hours)} on average`}</small>}</>, 'Tasks blocked today, and how long the blocks cleared in the period had lasted.'],
  ['Time against estimate', (d) => (d.estimate.used_percent === null ? none : <><b>{d.estimate.used_percent}%</b><small>across {d.estimate.tasks} finished {d.estimate.tasks === 1 ? 'task' : 'tasks'}</small></>), 'Logged time as a share of the estimate, for finished tasks that have both. Over 100% took longer than planned.'],
  ['How work is spread', (d) => <><b>{d.balance.over} over</b><small>{d.balance.without_work} with no open task, of {d.balance.people}</small></>, 'People whose planned hours here exceed what they can take on in the next 7 days, and people with nothing open here.'],
]

/** The manager scorecard: one card a department, several measures side by side and no single score. */
export function TeamScorecard() {
  const [period, setPeriod] = useState(30)
  const { data, error, isLoading } = useAsync(useCallback(async () => (await authService.getTeamScorecard?.(period)) ?? { departments: [] }, [period]))
  // Only department leads and the administrator have a scorecard.
  if (error?.status === 403) return null
  if (data && data.departments.length === 0) return null

  return (
    <section className="tscore" aria-label="Manager scorecard">
      <div className="tscore-head">
        <div>
          <h2>Manager scorecard</h2>
          <p className="team-meta">{data?.from ? `${data.from} to ${data.to} (${data.timezone}), counted just now from team tasks.` : 'Counted from team tasks.'} Read the measures together; none of them alone judges anyone.</p>
        </div>
        <Select label="Period" value={String(period)} onChange={(event) => setPeriod(Number(event.target.value))}>
          <option value="30">Last 30 days</option>
          <option value="90">Last 90 days</option>
        </Select>
      </div>
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data?.departments.map((department) => (
        <Card key={department.id} title={department.name} description={department.managers.length > 0 ? `Managed by ${department.managers.join(', ')}` : 'No department lead'}>
          <dl className="tscore-grid">
            {MEASURES.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value(department)}</dd></div>)}
          </dl>
          <p><Link to={`/team/spaces/${department.id}`}>Open the department</Link></p>
        </Card>
      ))}
      {data?.departments.length > 0 && (
        <details className="tscore-notes">
          <summary>How each measure is counted</summary>
          <dl>{MEASURES.map(([label, , how]) => <div key={label}><dt>{label}</dt><dd>{how}</dd></div>)}</dl>
          <p className="team-meta">Subtasks, archived lists and deleted tasks are left out. Client milestones, escalations and team feedback are not recorded in team tasks, so they are not measured.</p>
        </details>
      )}
    </section>
  )
}
