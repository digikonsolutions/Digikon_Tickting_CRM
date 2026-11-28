import { Link } from 'react-router-dom'
import { Badge, CapacityBar, Card, EmptyState, PageHeader, ProjectStatusBadge } from '../../../components/ui'
import { formatDate, formatHours, getDueInfo } from '../../../lib/format'
import { AttendanceSnapshot } from '../../attendance/components/AttendanceSnapshot'
import { MyQueueSection } from '../../queue/components/MyQueueSection'
import { HomePanel } from '../../self-service/HomePanel'
import { WorkStatus } from '../../self-service/WorkStatus'
import { ProjectActions } from '../components/ProjectActions'
import { TicketList } from '../components/TicketItem'
import { OPEN_PROJECT, plannedByDay, sumHours, weekDays, workspaceKpis } from '../workspace'
import { useWorkspace } from '../useWorkspace'

const DAY_NAMES = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']

// Planned hours for each working day of this week as small bars; today is highlighted, overloaded days turn warm.
function WeekBars({ workspace, clock }) {
  const dates = weekDays(clock.today, clock.working_days)
  const byDay = plannedByDay(workspace, dates)
  const perDay = clock.weekly_hours / Math.max(dates.length, 1)
  const rows = dates.map((date) => ({ date, hours: sumHours(byDay.get(date) ?? []) }))
  const scale = Math.max(perDay, ...rows.map((row) => row.hours), 1)
  return (
    <Card title="This week">
      <ul className="ew-week" aria-label="Planned hours per day">
        {rows.map(({ date, hours }) => (
          <li key={date} className={`ew-week-day${date === clock.today ? ' is-today' : ''}${hours > perDay + 0.01 ? ' is-over' : ''}`}>
            <span className="ew-week-hours">{hours ? formatHours(hours) : '–'}</span>
            <span className="ew-week-bar"><span style={{ height: `${Math.round((hours / scale) * 100)}%` }} /></span>
            <span className="ew-week-name">{DAY_NAMES[new Date(`${date}T00:00:00`).getDay()]}</span>
          </li>
        ))}
      </ul>
    </Card>
  )
}

// One labelled group inside the "Today" feed. The explanation is a tooltip, not a paragraph above every list.
function Group({ title, count, hint, children }) {
  return (
    <section className="ew-group" aria-label={title}>
      <h2 title={hint}>{title}<span className="ew-count">{count}</span></h2>
      {children}
    </section>
  )
}

// /my-work: a one-line summary, then one feed of what needs me (attention, late, today), and a slim side column.
export function OverviewPage() {
  const { workspace, clock } = useWorkspace()
  const kpis = workspaceKpis(workspace, clock)
  const openProjects = workspace.projects.filter((project) => OPEN_PROJECT.includes(project.status))
  const nothingToday = !workspace.attention.length && !workspace.late.length && !workspace.todays.length
  const chips = [
    { label: 'In progress', value: kpis.inProgress, to: '/my-work/tickets?status=in_progress' },
    { label: 'In review or waiting', value: kpis.waiting, to: '/my-work/requests' },
    { label: 'Blocked', value: kpis.blocked, to: '/my-work/tickets?flag=blocked', tone: kpis.blocked ? 'warm' : null },
    { label: 'Overdue', value: kpis.overdue, to: '/my-work/tickets?flag=late', tone: kpis.overdue ? 'danger' : null },
  ]

  return (
    <section className="page ew-page">
      <PageHeader eyebrow="Employee" title="My work" subtitle={`Today is ${formatDate(clock.today)}. Here is what needs you.`} />

      <AttendanceSnapshot />

      <WorkStatus />

      <HomePanel />

      <section className="ew-summary" aria-label="This week">
        <div className="ew-summary-hours">
          <span className="ew-summary-label">Planned this week</span>
          <div className="ew-summary-figure"><strong>{formatHours(kpis.weekHours)}</strong><span>of {clock.weekly_hours} h budget</span></div>
          <CapacityBar used={kpis.weekHours} budget={clock.weekly_hours} showRemaining={false} ariaLabel="Hours planned this week" />
        </div>
        <ul className="ew-chips" aria-label="Ticket counts">
          {chips.map((chip) => (
            <li key={chip.label}>
              <Link className={`ew-chip${chip.tone ? ` is-${chip.tone}` : ''}`} to={chip.to}><strong>{chip.value}</strong><span>{chip.label}</span></Link>
            </li>
          ))}
        </ul>
      </section>

      <div className="ew-columns">
        <div className="ew-column">
          {nothingToday && (
            <Card><EmptyState title="Nothing needs you today">No tickets are planned for today and nothing is late. <Link to="/my-work/tickets">See all tickets</Link>.</EmptyState></Card>
          )}
          {!nothingToday && (
            <div className="ew-feed">
              {workspace.attention.length > 0 && (
                <Group title="Needs your attention" count={workspace.attention.length} hint="Changes were requested or you marked these blocked.">
                  <TicketList tickets={workspace.attention} label="Needs your attention" />
                </Group>
              )}
              {workspace.late.length > 0 && (
                <Group title="Overdue or carried over" count={workspace.late.length} hint="Past the due date, or planned days have passed without a start.">
                  <TicketList tickets={workspace.late} label="Overdue or carried over" />
                </Group>
              )}
              {workspace.todays.length > 0 && (
                <Group title="Today" count={workspace.todays.length} hint="Planned for today.">
                  <TicketList tickets={workspace.todays} label="Planned today" />
                </Group>
              )}
            </div>
          )}
          {openProjects.length > 0 && (
            <Card title="My projects">
              <ul className="ew-project-rows">
                {openProjects.map((project) => (
                  <li key={project.id}>
                    <span className="ew-project-row-main">
                      <Link to={`/my-work/projects/${project.id}`}><strong>{project.title}</strong></Link>
                      <small className="ew-muted">{project.agency_name ?? 'Agency'} · due {formatDate(project.due_date)}</small>
                    </span>
                    <ProjectStatusBadge project={project} />
                    <ProjectActions project={project} compact />
                  </li>
                ))}
              </ul>
            </Card>
          )}
        </div>

        <aside className="ew-column ew-side" aria-label="Deadlines, projects and queue">
          <WeekBars workspace={workspace} clock={clock} />

          <Card title="Due in the next 7 days">
            {workspace.upcoming.length === 0 ? <p className="ew-muted">No deadlines this week.</p> : (
              <ul className="ew-deadlines">
                {workspace.upcoming.slice(0, 6).map((row) => {
                  const due = getDueInfo(row.due_date, row.item.status, clock.today)
                  return (
                    <li key={`${row.kind}-${row.id}`}>
                      <span className="ew-deadline-main">
                        {row.kind === 'project'
                          ? <Link to={`/my-work/projects/${row.id}`}>{row.title}</Link>
                          : <Link to={`/tickets/${row.item.key}`}>{row.title}</Link>}
                        <small className="ew-muted">{row.kind === 'project' ? 'Project' : row.project_title}</small>
                      </span>
                      <Badge variant={due.tone === 'danger' ? 'danger' : due.tone === 'warning' ? 'warning' : 'slate'}>{due.label}</Badge>
                    </li>
                  )
                })}
              </ul>
            )}
          </Card>

          <MyQueueSection compact />
        </aside>
      </div>
    </section>
  )
}
