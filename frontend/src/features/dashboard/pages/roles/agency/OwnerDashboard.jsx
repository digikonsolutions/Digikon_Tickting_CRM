import { useCallback, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useBranding } from '../../../../../branding/useBranding'
import { authService } from '../../../../../auth/authService'
import { useAsync } from '../../../../../hooks/useAsync'
import { formatDate } from '../../../../../lib/format'
import { Alert, Avatar, Badge, Button, DropdownMenu, KpiCard, PageHeader, Panel, RelativeTime, Table, TicketKey } from '../../../../../components/ui'
import { EmployeeProfileDrawer } from '../../../../agency/components/EmployeeProfileDrawer'
import { RequestModal } from '../../../../agency/components/RequestModal'
import { EditWorkCard } from '../../../../agency/components/EditWorkCard'
import { AgencyDashboardSkeleton } from './AgencyDashboardCards'
import { NeedsActionCard, PlanUsageCard } from './PriorityCards'
import { TodaysBrief } from './TodaysBrief'
import './ownerDashboard.css'
import { appLocale } from '../../../../../lib/locale'

const hours = (value) => `${Number(value).toFixed(Number(value) % 1 === 0 ? 0 : 1)} h`

const ACTIVITY_SHOWN = 6

// "Thursday, 17 December 2026" in the reader's own locale, so the date reads naturally wherever the agency is.
const todayLabel = () => new Intl.DateTimeFormat(appLocale(), { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(new Date())

/** The key numbers, first on the page: each one opens the list behind it. Colour only where action is needed. */
function KpiRow({ dashboard }) {
  const { kpis, limits, seats } = dashboard
  const of = (limit, value) => (limit?.allowed != null ? `of ${limit.allowed} allowed` : value)
  const waiting = kpis.tickets_waiting_on_you
  const stats = [
    { title: 'Open projects', value: kpis.open_projects, subtext: 'Scheduled or in progress', icon: 'briefcase', to: '/agency/projects' },
    { title: 'Tickets in progress', value: kpis.tickets_in_progress, subtext: 'Being worked on', icon: 'ticket', to: '/agency/tickets?status=in_progress' },
    { title: 'Waiting on you', value: waiting, subtext: waiting > 0 ? 'Review or answer' : 'Nothing to answer', icon: 'inbox', tone: waiting > 0 ? 'warning' : undefined, to: '/agency/tickets?waiting=you' },
    { title: 'Employees', value: limits.employees?.used ?? seats.used, subtext: of(limits.employees, 'Assigned to you'), icon: 'users', to: '/agency/employees' },
    { title: 'Clients', value: kpis.clients, subtext: of(limits.client_accounts, 'Client accounts'), icon: 'user', to: '/agency/clients' },
  ]
  return (
    <ul className="od-kpis" aria-label="Key numbers">
      {stats.map(({ to, ...stat }) => (
        <li key={stat.title}>
          <Link to={to} className="od-kpi-link"><KpiCard {...stat} /></Link>
        </li>
      ))}
    </ul>
  )
}

// How full a day is, against an even share of the week's hours: the colour of one heatmap cell.
function dayLoad(booked, perDay) {
  if (booked <= 0) return 'none'
  if (!perDay) return 'some'
  const share = booked / perDay
  return share > 1.05 ? 'over' : share >= 0.75 ? 'full' : share >= 0.4 ? 'some' : 'light'
}
const LOAD_LABEL = { none: 'nothing booked', light: 'lightly booked', some: 'partly booked', full: 'fully booked', over: 'over capacity' }
const weekdayShort = (date) => new Intl.DateTimeFormat(appLocale(), { weekday: 'short' }).format(new Date(`${date}T12:00:00`))

/** The team's week as a heatmap, one row per person and one cell per day, like ClickUp's workload view. */
function Team({ employees, onProfile, onRequest }) {
  const preview = employees.slice(0, 5)
  const days = preview[0]?.days ?? []
  const today = new Date().toISOString().slice(0, 10)
  return (
    <Panel title="Team capacity" subtitle="Hours booked per day this week" link={{ to: '/agency/employees', label: 'Manage employees' }}>
      {employees.length === 0 ? (
        <div className="od-empty"><p><strong>No employees yet.</strong> Employees are assigned by your account manager.</p><Button type="button" size="sm" onClick={() => onRequest('employee')}>Request an employee</Button></div>
      ) : (
        <>
          <div className="ui-table-scroll">
            <table className="od-heatmap">
              <caption className="sr-only">Hours booked per person and day this week</caption>
              <thead>
                <tr>
                  <th scope="col">Person</th>
                  {days.map((day) => <th key={day.date} scope="col" className={day.date === today ? 'is-today' : undefined}><abbr title={formatDate(day.date)}>{weekdayShort(day.date)}</abbr></th>)}
                  <th scope="col" className="od-heatmap-total">{preview.some((employee) => employee.plan_month) ? 'Booked' : 'Week'}</th>
                </tr>
              </thead>
              <tbody>
                {preview.map((employee) => {
                  const working = employee.days.filter((day) => new Date(`${day.date}T12:00:00`).getDay() !== 0).length || employee.days.length
                  const perDay = Number(employee.budget_hours) > 0 ? Number(employee.budget_hours) / working : 0
                  return (
                    <tr key={employee.id}>
                      <th scope="row">
                        <span className="od-member-name">
                          <Avatar name={employee.name} src={employee.photo_url} size="sm" />
                          <button type="button" className="ui-link-button" onClick={() => onProfile(employee.id)}>{employee.name}</button>
                        </span>
                      </th>
                      {employee.days.map((day) => {
                        const booked = Number(day.hours)
                        const load = dayLoad(booked, perDay)
                        return (
                          <td key={day.date} className={`od-cell is-${load}${day.date === today ? ' is-today' : ''}`} title={`${employee.name}, ${formatDate(day.date)}: ${hours(booked)} (${LOAD_LABEL[load]})`}>
                            {booked > 0 ? hours(booked).replace(' h', '') : ''}
                            <span className="sr-only">{booked > 0 ? ` hours, ${LOAD_LABEL[load]}` : 'No hours'}</span>
                          </td>
                        )
                      })}
                      <td className="od-heatmap-total">
                        {hours(employee.plan_month?.used ?? employee.used_hours)} <small>of {hours(employee.plan_month?.budget ?? employee.budget_hours)}</small>
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
          <p className="od-heatmap-legend" aria-hidden="true">
            <span><i className="od-cell is-light" />Light</span><span><i className="od-cell is-full" />Full</span><span><i className="od-cell is-over" />Over capacity</span>
          </p>
          {employees.length > preview.length && <p className="od-preview-note">Showing 5 of {employees.length} employees. <Link to="/agency/employees">Manage employees</Link> to view the full team.</p>}
        </>
      )}
    </Panel>
  )
}

/** Active projects as a compact table, Jira-style: one row each, columns that line up and can be scanned. */
function ActiveProjects({ projects }) {
  const columns = [
    {
      key: 'title',
      label: 'Project',
      render: (title, project) => (
        <span className="od-project-main">
          <Link to={`/agency/projects/${project.id}`}>{title}</Link>
          <small>{project.client_name ?? 'No client'}</small>
        </span>
      ),
    },
    {
      key: 'employee',
      label: 'Assignee',
      render: (employee) => (employee ? <span className="od-assignee"><Avatar name={employee.name} size="sm" />{employee.name}</span> : <span className="od-muted">Unassigned</span>),
    },
    { key: 'due_date', label: 'Due', render: (due) => (due ? formatDate(due) : <span className="od-muted">No date</span>) },
    { key: 'health', label: 'Status', render: (health) => <Badge status={health} /> },
    {
      key: 'progress_percent',
      label: 'Progress',
      render: (percent, project) => (
        <span className="od-progress-cell" title={project.ticket_hours_total > 0 ? `${hours(project.ticket_hours_done)} of ${hours(project.ticket_hours_total)} of ticket hours done` : 'No ticket hours yet'}>
          <span className="od-progress" role="progressbar" aria-label={`${project.title}: ${percent}% of ticket hours done`} aria-valuemin="0" aria-valuemax="100" aria-valuenow={percent}>
            <span style={{ width: `${percent}%` }} />
          </span>
          <small>{project.ticket_hours_total > 0 ? `${percent}%` : '—'}</small>
        </span>
      ),
    },
  ]
  return (
    <Panel title="Active projects" subtitle="Soonest due first" link={{ to: '/agency/projects', label: 'View all' }}>
      {projects.length === 0 ? (
        <p className="od-empty"><strong>No active projects.</strong> Create a project to schedule work with your employee.</p>
      ) : (
        <div className="od-projects-table"><Table columns={columns} rows={projects} /></div>
      )}
    </Panel>
  )
}

/** Who did what, newest first: an avatar per person, as in Jira's and ClickUp's activity streams. */
function Activity({ items }) {
  const groups = items.slice(0, ACTIVITY_SHOWN).reduce((result, item) => {
    const key = new Date(item.at).toDateString()
    result[key] ??= []
    result[key].push(item)
    return result
  }, {})
  return (
    <Panel title="Recent activity" subtitle="Ticket updates, comments and new clients">
      {items.length === 0 ? <p className="od-empty">No activity yet.</p> : (
        <div className="od-activity-groups" aria-label="Recent activity">
          {Object.entries(groups).map(([date, entries]) => (
            <section key={date}>
              <h3>{formatDate(entries[0].at)}</h3>
              <ul className="od-list">
                {entries.map((item) => {
                  const body = item.actor
                    ? <><strong>{item.actor}</strong> {item.action}</>
                    : item.text
                  return (
                    <li key={item.key} className="od-activity">
                      <Avatar name={item.actor ?? item.text} size="sm" />
                      <span className="od-activity-text">
                        {item.to ? <Link to={item.to}>{body}</Link> : <span>{body}</span>}
                        <span className="od-activity-meta">{item.ticket_key && <TicketKey ticketKey={item.ticket_key} />}<RelativeTime date={item.at} /></span>
                      </span>
                    </li>
                  )
                })}
              </ul>
            </section>
          ))}
        </div>
      )}
    </Panel>
  )
}

// The agency owner's home: what needs doing and the contract first, then key numbers, the team's hours, and projects.
export function OwnerDashboard() {
  const navigate = useNavigate()
  // The tagline and welcome message set on the Branding page.
  const { tagline, welcomeMessage } = useBranding()
  const date = todayLabel()
  const load = useCallback(() => authService.getAgencyDashboard(), [])
  const { data, error, isLoading, reload } = useAsync(load)
  const [requestType, setRequestType] = useState(null)
  const [profileId, setProfileId] = useState(null)
  const dashboard = data?.dashboard

  if (!dashboard) {
    return (
      <section className="page dashboard agency-dashboard owner-dashboard">
        <PageHeader className="od-header" eyebrow={date} title="Dashboard" subtitle="Loading your workspace…" />
        {error
          ? <Alert variant="error" title="Could not load the dashboard">{error.message}<div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div></Alert>
          : isLoading && <AgencyDashboardSkeleton />}
      </section>
    )
  }

  const projectsFull = dashboard.limits.open_projects.reached
  const hoursUsedUp = dashboard.limits.hours.reached

  return (
    <section className="page dashboard agency-dashboard owner-dashboard">
      <PageHeader
        className="od-header"
        eyebrow={date}
        title={dashboard.agency.name}
        subtitle={welcomeMessage || tagline || 'Your projects, tickets, team and plan at a glance.'}
        action={(
          <div className="od-top-actions">
            <Link className={`ui-button ui-button-primary ui-button-md${projectsFull || hoursUsedUp ? ' is-disabled' : ''}`} to="/agency/projects?new=1" aria-disabled={projectsFull || hoursUsedUp} title={projectsFull ? 'Open project limit reached' : hoursUsedUp ? 'All included hours are used' : undefined}>Create project</Link>
            <DropdownMenu
              label="More actions"
              items={[
                { label: 'Create ticket', onClick: () => navigate('/agency/tickets?new=1') },
                { label: 'Request more hours', onClick: () => setRequestType('more_hours') },
                { label: 'Request an employee', onClick: () => setRequestType('employee') },
                { label: 'Get support', to: '/agency/support/help', separator: true },
              ]}
            />
          </div>
        )}
      />
      {error && <Alert variant="warning" title="Could not refresh">Showing the last data we loaded. {error.message}<div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div></Alert>}

      <TodaysBrief />

      <KpiRow dashboard={dashboard} />

      {/* Work on the left (what needs you, then projects, then people); the account on the right. */}
      <div className="od-layout">
        <div className="od-col-main">
          <NeedsActionCard items={dashboard.needs_attention} onRequest={setRequestType} />
          <ActiveProjects projects={dashboard.active_projects} />
          <Team employees={dashboard.employees} onProfile={setProfileId} onRequest={setRequestType} />
        </div>
        <div className="od-col-side">
          <PlanUsageCard dashboard={dashboard} onRequest={setRequestType} />
          <Activity items={dashboard.activity} />
        </div>
      </div>
      <details className="od-edit">
        <summary>Edit open projects and tickets</summary>
        <EditWorkCard isOwner onChanged={reload} />
      </details>
      <EmployeeProfileDrawer employeeId={profileId} onClose={() => setProfileId(null)} />
      <RequestModal key={requestType ?? 'none'} type={requestType} onClose={() => setRequestType(null)} />
    </section>
  )
}
