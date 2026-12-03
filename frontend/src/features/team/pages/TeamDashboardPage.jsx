import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Card, DueText, KpiCard, PageHeader, RelativeTime, Skeleton, Table } from '../../../components/ui'
import { formatMinutes, useTimerChanged } from '../../time/timeEvents'
import { MyTasks, QuickAdd } from '../components/MyTasks'
import { PeriodPicker } from '../components/PeriodPicker'
import { ReviewQueue } from '../components/ReviewQueue'
import { taskLink, today } from '../teamTasks'
import '../team.css'

/** The Team tasks home: my work first; for a team lead or the admin, then the team's. */
export function TeamDashboardPage() {
  const { user } = useAuth()
  const [range, setRange] = useState(() => ({ period: 'week', date: today() }))
  const { data, error, isLoading, reload } = useAsync(useCallback(() => authService.getTeamDashboard(range), [range]))
  useTimerChanged(reload)

  // An administrator who is not an employee has no tasks of their own, so an empty list is not shown.
  const hasMyTasks = Object.values(data?.my_tasks ?? {}).some((group) => group.length > 0)
  const person = (who) => (data?.sees_team ? <Link to={`/team/people/${who.id}`}>{who.name}</Link> : who.name)

  return (
    <section className="team-page">
      <PageHeader
        title="Team tasks"
        subtitle="The team's own work. Agencies and their clients never see it."
        action={<Link className="ui-button ui-button-secondary ui-button-md" to="/team/spaces">Spaces</Link>}
      />
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && (
        <>
          {data.me && (
            <div className="team-cards">
              <KpiCard title="Logged today" value={formatMinutes(data.me.today_minutes)} subtext={`${formatMinutes(data.me.today_team_minutes)} on team tasks`} icon="clock" />
              <KpiCard title="Logged this week" value={formatMinutes(data.me.week_minutes)} subtext={`${formatMinutes(data.me.week_team_minutes)} on team tasks`} icon="calendar" />
            </div>
          )}

          {data.summary && (
            <div className="team-summary" aria-label="Team summary">
              <KpiCard title="Open tasks" value={data.summary.open} icon="check" />
              <KpiCard title="Blocked" value={data.summary.blocked} icon="alert" tone={data.summary.blocked > 0 ? 'danger' : 'teal'} />
              <KpiCard title="Overdue" value={data.summary.overdue} icon="calendar" tone={data.summary.overdue > 0 ? 'danger' : 'teal'} />
              <KpiCard title="Due today" value={data.summary.due_today} icon="clock" tone={data.summary.due_today > 0 ? 'warning' : 'teal'} />
              <KpiCard title="Timing now" value={data.summary.timing_now} icon="clock" />
            </div>
          )}

          {data.spaces_without_lead?.length > 0 && (
            <Card title="Spaces without a team lead">
              <ul className="team-rows">
                {data.spaces_without_lead.map((space) => (
                  <li key={space.id}><Link to="/team/spaces">{space.name}</Link><span className="team-meta">Nobody leads this space. Choose a lead under Manage.</span></li>
                ))}
              </ul>
            </Card>
          )}

          {data.sees_team && <ReviewQueue tasks={data.review ?? []} onChanged={reload} />}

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

          <QuickAdd lists={data.quick_lists} userId={user.id} onAdded={reload} />
          {(data.me || hasMyTasks) && <MyTasks groups={data.my_tasks} onChanged={reload} />}

          {data.sees_team && (
            <Card title="Working now">
              <Table
                emptyTitle="Nobody is timing a team task"
                emptyText="Running timers on your team's tasks appear here."
                rows={data.working_now.map((row) => ({ ...row, id: row.user.id }))}
                columns={[
                  { key: 'user', label: 'Employee', render: person },
                  { key: 'task', label: 'Task', render: (task, row) => <Link to={taskLink(row.space.id, task.id)}>{task.title}</Link> },
                  { key: 'space', label: 'Space', render: (space) => space.name },
                  { key: 'started_at', label: 'Started', render: (value) => <RelativeTime date={value} /> },
                ]}
              />
            </Card>
          )}

          <Card title="Progress by list">
            <Table
              emptyTitle="No tasks yet"
              emptyText="Lists with tasks appear here."
              rows={data.progress.map((row) => ({ ...row, id: row.list_id }))}
              columns={[
                { key: 'list', label: 'List', render: (list, row) => <Link to={`/team/spaces/${row.space_id}`}>{row.space}: {list}</Link> },
                { key: 'done', label: 'Done', render: (done, row) => `${done} of ${row.total}` },
                { key: 'open', label: 'Open' },
                { key: 'blocked', label: 'Blocked', render: (value) => (value ? <span className="team-blocked">{value}</span> : 0) },
                { key: 'overdue', label: 'Overdue', render: (value) => (value ? <span className="team-blocked">{value}</span> : 0) },
              ]}
            />
          </Card>

          <Card title={data.sees_team ? 'Hours on team tasks' : 'My hours on team tasks'}>
            <PeriodPicker period={range.period} date={range.date} shown={data.hours} onChange={setRange} />
            <p><strong>{formatMinutes(data.hours.total_minutes)}</strong> logged{data.can_export && <> · <a href={authService.teamHoursCsvUrl(range)}>Download as CSV</a></>}</p>
            {data.sees_team && (
              <Table
                emptyTitle="No hours in this period"
                emptyText="Choose another day, week or month."
                rows={data.hours.people.map((row) => ({ ...row, id: row.user.id }))}
                columns={[
                  { key: 'user', label: 'Employee', render: person },
                  { key: 'minutes', label: 'Logged', render: formatMinutes },
                ]}
              />
            )}
            <Table
              emptyTitle="No hours in this period"
              emptyText="Time logged on tasks appears here."
              rows={data.hours.lists.map((row) => ({ ...row, id: row.list_id }))}
              columns={[
                { key: 'list', label: 'List', render: (list, row) => `${row.space}: ${list}` },
                { key: 'minutes', label: 'In this period', render: formatMinutes },
                { key: 'total_minutes', label: 'All time', render: formatMinutes },
                { key: 'estimate_hours', label: 'Estimated', render: (value) => (value ? `${value} h` : '—') },
              ]}
            />
          </Card>

          {data.sees_team && (
            <Card title="Workload">
              <p className="team-meta">Open tasks per person, counted as in the summary: subtasks are not counted on their own. An estimate shared by several people is split between them.</p>
              <Table
                emptyTitle="No members yet"
                emptyText="Add members to a space to see their workload."
                rows={data.workload.map((row) => ({ ...row, id: row.user.id }))}
                columns={[
                  { key: 'user', label: 'Employee', render: person },
                  { key: 'open_tasks', label: 'Open tasks' },
                  { key: 'estimated_hours', label: 'Estimated hours', render: (value, row) => `${value} h${row.unestimated ? ` (${row.unestimated} without an estimate)` : ''}` },
                ]}
              />
            </Card>
          )}
        </>
      )}
    </section>
  )
}
