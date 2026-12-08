import { Link } from 'react-router-dom'
import { useAuth } from '../../../auth/useAuth'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Badge, Card, DueText, EmptyState, Icon, KpiCard, Skeleton } from '../../../components/ui'
import { formatMinutes } from '../../time/timeEvents'
import { ReviewQueue } from '../components/ReviewQueue'
import { TeamAssistant } from '../components/TeamAssistant'
import { TeamHeader } from '../components/TeamHeader'
import { TeamToday } from '../components/TeamToday'
import { taskLink } from '../teamTasks'
import { useTeamDashboard } from '../useTeamDashboard'
import '../team.css'

const UP_NEXT = 6

const hours = (value) => `${Math.round((value ?? 0) * 10) / 10} h`

/** A summary figure that opens the list behind it. */
function CardLink({ to, label, children }) {
  return <Link className="team-kpi-link" to={to} aria-label={label}>{children}</Link>
}

/** The team's week in hours: who is over, how many hours are planned beyond people's weeks, and how many are still free. */
function CapacityCard({ summary }) {
  const over = summary.over_capacity ?? 0
  return (
    <CardLink to="/team/workload" label={`Workload: ${over} over capacity, ${hours(summary.free_hours)} left, ${hours(summary.overload_hours)} overload`}>
      <KpiCard title="Capacity, next 7 days" value={over > 0 ? `${over} over` : 'All within'} icon="clock" tone={over > 0 ? 'warning' : 'teal'} className="team-capacity-card">
        <dl className="team-capacity">
          <div className="is-free"><dt>Hours left</dt><dd>{hours(summary.free_hours)}</dd></div>
          <div className={summary.overload_hours > 0 ? 'is-over' : ''}><dt>Overload</dt><dd>{hours(summary.overload_hours)}</dd></div>
          <div className="is-planned"><dt>Planned</dt><dd>{hours(summary.planned_hours)} of {hours(summary.capacity_hours)}</dd></div>
        </dl>
      </KpiCard>
    </CardLink>
  )
}

function greeting(name) {
  const hour = new Date().getHours()
  return `Good ${hour < 12 ? 'morning' : hour < 18 ? 'afternoon' : 'evening'}, ${name.split(' ')[0]}`
}

/** One department's open work as a bar next to the busiest one, with what is stuck. */
function DepartmentRow({ row, most }) {
  const percent = most > 0 ? Math.round((row.open / most) * 100) : 0
  return (
    <li className="team-progress">
      <div className="team-progress-head">
        <Link to={`/team/spaces/${row.id}`}><strong>{row.name}</strong><span className="team-meta">{row.members} {row.members === 1 ? 'member' : 'members'}</span></Link>
        <span className="team-progress-count"><strong>{row.open}</strong> open</span>
      </div>
      <div className="team-bar-track" role="progressbar" aria-label={`${row.name} open tasks`} aria-valuenow={row.open} aria-valuemin={0} aria-valuemax={most}><span style={{ width: `${percent}%` }} /></div>
      {(row.blocked > 0 || row.overdue > 0) && (
        <p className="team-progress-flags">
          {row.blocked > 0 && <Badge variant="danger">{row.blocked} blocked</Badge>}
          {row.overdue > 0 && <Badge variant="warning">{row.overdue} overdue</Badge>}
        </p>
      )}
    </li>
  )
}

/** What only the owner can fix, as a short checklist with a link to the place that fixes it. Hidden when all is well. */
function NeedsYou({ data }) {
  const needs = data.needs_you
  if (!needs) return null
  const names = (rows) => rows.slice(0, 3).map((row) => row.name).join(', ') + (rows.length > 3 ? ` and ${rows.length - 3} more` : '')
  const rows = [
    data.spaces_without_lead?.length > 0 && { key: 'lead', icon: 'user', title: `${data.spaces_without_lead.length} ${data.spaces_without_lead.length === 1 ? 'department has' : 'departments have'} no department lead`, body: `${names(data.spaces_without_lead)}: nobody plans or approves work there.`, to: '/team/spaces?show=attention', action: 'Choose leads' },
    needs.empty_spaces.length > 0 && { key: 'empty', icon: 'users', title: `${needs.empty_spaces.length} ${needs.empty_spaces.length === 1 ? 'department has' : 'departments have'} no members`, body: names(needs.empty_spaces), to: '/team/spaces?show=attention', action: 'Add members' },
    needs.unassigned_tasks > 0 && { key: 'unassigned', icon: 'alert', title: `${needs.unassigned_tasks} open ${needs.unassigned_tasks === 1 ? 'task has' : 'tasks have'} nobody assigned`, body: (needs.unassigned_by_space ?? []).slice(0, 4).map((row) => `${row.name} ${row.count}`).join(' · '), to: `/team/spaces/${needs.unassigned_by_space?.[0]?.id ?? ''}?assignee=none`, action: needs.unassigned_by_space?.[0] ? `Open ${needs.unassigned_by_space[0].name}` : 'Open departments' },
    needs.overloaded.length > 0 && { key: 'load', icon: 'clock', title: `${needs.overloaded.length} ${needs.overloaded.length === 1 ? 'person is' : 'people are'} planned beyond their week`, body: needs.overloaded.map((row) => `${row.name} ${row.hours} h of ${row.capacity} h`).join(' · '), to: '/team/workload', action: 'See workload' },
  ].filter(Boolean)
  if (rows.length === 0) return null
  return (
    <Card title="Needs you" className="tneeds">
      <ul className="tneeds-list">
        {rows.map((row) => (
          <li key={row.key}>
            <span className="tneeds-icon" aria-hidden="true"><Icon name={row.icon} size={18} /></span>
            <div><b>{row.title}</b><span>{row.body}</span></div>
            <Link className="ui-button ui-button-secondary ui-button-sm" to={row.to}>{row.action}</Link>
          </li>
        ))}
      </ul>
    </Card>
  )
}
/** The Team home: what needs a decision or attention now. Everything else lives one tab away. */
export function TeamDashboardPage() {
  const { user } = useAuth()
  const { data, error, isLoading, reload } = useTeamDashboard()

  const mine = data ? [...(data.my_tasks?.overdue ?? []), ...(data.my_tasks?.today ?? []), ...(data.my_tasks?.week ?? [])] : []
  const subtitle = data?.sees_team ? 'What needs a decision or attention across the team today.' : 'What is on your plate, and how the team’s lists are going.'

  return (
    <section className="team-page">
      <TeamHeader title={greeting(user.name)} subtitle={subtitle} seesTeam={data?.sees_team} action={<Link className="ui-button ui-button-primary ui-button-md" to="/team/assign">Assign a task</Link>} />
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && (
        <>
          {data.summary ? (
            <div className="team-summary" aria-label="Team summary">
              <CardLink to="/team/tasks?led=1" label={`Open tasks: ${data.summary.open}`}><KpiCard title="Open tasks" value={data.summary.open} subtext={data.summary.due_today > 0 ? `${data.summary.due_today} due today` : 'See all'} icon="check" /></CardLink>
              <CardLink to="/team/tasks?view=in_review&led=1" label={`In review: ${data.summary.in_review ?? 0}`}><KpiCard title="In review" value={data.summary.in_review ?? 0} subtext="Waiting for a decision" icon="check" tone={data.summary.in_review > 0 ? 'warning' : 'teal'} /></CardLink>
              <CardLink to="/team/tasks?view=blocked&led=1" label={`Blocked: ${data.summary.blocked}`}><KpiCard title="Blocked" value={data.summary.blocked} subtext="Need something to move" icon="alert" tone={data.summary.blocked > 0 ? 'danger' : 'teal'} /></CardLink>
              <CardLink to="/team/tasks?view=overdue&led=1" label={`Overdue: ${data.summary.overdue}`}><KpiCard title="Overdue" value={data.summary.overdue} subtext="Past their due date" icon="calendar" tone={data.summary.overdue > 0 ? 'danger' : 'teal'} /></CardLink>
              <CapacityCard summary={data.summary} />
            </div>
          ) : data.me && (
            <div className="team-cards">
              <KpiCard title="Logged today" value={formatMinutes(data.me.today_minutes)} subtext={`${formatMinutes(data.me.today_team_minutes)} on team tasks`} icon="clock" />
              <KpiCard title="Logged this week" value={formatMinutes(data.me.week_minutes)} subtext={`${formatMinutes(data.me.week_team_minutes)} on team tasks`} icon="calendar" />
              <CardLink to="/team/tasks?assignee=me" label="My open tasks"><KpiCard title="My open tasks" value={mine.length + (data.my_tasks?.later?.length ?? 0) + (data.my_tasks?.none?.length ?? 0)} subtext="See them all" icon="check" /></CardLink>
            </div>
          )}

          {data.sees_team && <TeamAssistant onChanged={reload} />}

          <NeedsYou data={data} />

          <div className="team-split">
            <div className="team-split-main">
              {(data.sees_team || data.review?.length > 0) && <ReviewQueue tasks={data.review ?? []} onChanged={reload} />}

              {data.sees_team && (data.attention.blocked.length > 0 || data.attention.overdue.length > 0) && (
                <Card title="Needs attention">
                  {[['blocked', 'Blocked'], ['overdue', 'Overdue']].filter(([key]) => data.attention[key].length > 0).map(([key, label]) => (
                    <div key={key} className={`team-group${key === 'overdue' ? ' is-overdue' : ''}`}>
                      <h3>{label} ({data.attention[key].length})</h3>
                      <ul className="team-rows">
                        {data.attention[key].map((task) => (
                          <li key={task.id}>
                            <div>
                              <Link className="team-title" to={taskLink(task.space.id, task.id)}>{task.title}</Link>
                              <span className="team-meta">{[task.space.name, task.list_name, task.assignees.length ? task.assignees.map((who) => who.name).join(', ') : 'Nobody assigned'].join(' · ')}</span>
                              {task.blocked_reason && <span className="team-blocked">Blocked by: {task.blocked_reason}</span>}
                            </div>
                            {task.due_date && <DueText dueDate={task.due_date} status={task.status} />}
                          </li>
                        ))}
                      </ul>
                    </div>
                  ))}
                </Card>
              )}

              {(data.me || mine.length > 0) && (
                <Card title="Up next for you" footer={<Link to="/team/my-work">See all my work</Link>}>
                  {mine.length === 0 ? (
                    <EmptyState title="Nothing due soon">Tasks assigned to you with a date this week appear here.</EmptyState>
                  ) : (
                    <ul className="team-rows">
                      {mine.slice(0, UP_NEXT).map((task) => (
                        <li key={task.id}>
                          <div>
                            <Link className="team-title" to={taskLink(task.space.id, task.id)}>{task.title}</Link>
                            <span className="team-meta">{task.space.name} · {task.list_name}</span>
                          </div>
                          {task.due_date && <DueText dueDate={task.due_date} status={task.status} />}
                        </li>
                      ))}
                    </ul>
                  )}
                </Card>
              )}
            </div>

            <aside className="team-split-side">
              {data.sees_team && <TeamToday workload={data.workload ?? []} />}
              <Card title="Busiest departments" footer={<Link to="/team/spaces">All {data.departments?.total ?? 0} departments</Link>}>
                {(data.departments?.top ?? []).length === 0 ? <p className="team-meta">Departments with open tasks appear here.</p> : (
                  <ul className="team-progress-list">
                    {data.departments.top.map((row) => <DepartmentRow key={row.id} row={row} most={data.departments.top[0].open} />)}
                  </ul>
                )}
              </Card>
            </aside>
          </div>
        </>
      )}
    </section>
  )
}
