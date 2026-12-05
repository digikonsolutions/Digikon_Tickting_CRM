import { Link } from 'react-router-dom'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, EmptyState, Skeleton } from '../../../components/ui'
import { TeamHeader } from '../components/TeamHeader'
import { useTeamDashboard } from '../useTeamDashboard'
import { awayText } from '../teamTasks'
import '../team.css'

const level = (percent) => (percent > 100 ? 'over' : percent >= 80 ? 'near' : 'ok')
const hours = (value) => `${Math.round(value * 10) / 10} h`

/** Planned hours against each person's week, the busiest first, so work can be moved before it slips. */
export function TeamWorkloadPage() {
  const { data, error, isLoading } = useTeamDashboard()
  const rows = (data?.workload ?? [])
    // Somebody away all week with work still planned is over, not idle.
    .map((row) => ({ ...row, percent: row.capacity_hours > 0 ? Math.round((row.estimated_hours / row.capacity_hours) * 100) : row.estimated_hours > 0 ? 999 : 0 }))
    .sort((a, b) => b.percent - a.percent || a.user.name.localeCompare(b.user.name))
  const over = rows.filter((row) => row.percent > 100).length
  const free = rows.filter((row) => row.percent < 50 && row.capacity_hours > 0).length

  return (
    <section className="team-page">
      <TeamHeader title="Workload" subtitle="Hours planned on open tasks against what each person can take in the next 7 days, after approved leave and holidays. Estimates shared by several people are split between them." />
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && !data.sees_team && <EmptyState title="Only for department leads">Leads see the people in their departments. The administrator sees everyone.</EmptyState>}
      {data?.sees_team && rows.length === 0 && <EmptyState title="Nobody to show yet">Add members to a department and give their tasks estimates.</EmptyState>}
      {rows.length > 0 && (
        <>
          <div className="tdept-figures">
            <div className={`tdept-figure${over ? ' is-warn' : ' is-ok'}`}><b>{over}</b><span>Over their week</span></div>
            <div className="tdept-figure"><b>{free}</b><span>With room (under 50%)</span></div>
            <div className="tdept-figure"><b>{rows.length}</b><span>People</span></div>
          </div>
          <ul className="twl">
            {rows.map((row) => (
              <li key={row.user.id} className={`twl-row is-${level(row.percent)}`}>
                <Link className="twl-person" to={`/team/people/${row.user.id}`}><Avatar name={row.user.name} size="sm" /><b>{row.user.name}</b></Link>
                <div className="twl-track" role="progressbar" aria-label={`${row.user.name} load`} aria-valuenow={row.percent} aria-valuemin={0} aria-valuemax={100}>
                  <span style={{ width: `${Math.min(100, row.percent)}%` }} />
                </div>
                <span className="twl-figure"><b>{row.capacity_hours > 0 ? `${row.percent}%` : 'Away'}</b> {hours(row.estimated_hours)} of {hours(row.capacity_hours)}</span>
                <span className="team-meta twl-tasks">{row.open_tasks} open {row.open_tasks === 1 ? 'task' : 'tasks'}{row.unestimated > 0 && ` · ${row.unestimated} without an estimate`}{row.days_off > 0 && ` · ${awayText(row.days_off)}`}</span>
              </li>
            ))}
          </ul>
        </>
      )}
    </section>
  )
}
