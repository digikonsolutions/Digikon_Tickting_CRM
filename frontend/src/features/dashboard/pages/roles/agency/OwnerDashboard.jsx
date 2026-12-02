import { useCallback, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useAuth } from '../../../../../auth/useAuth'
import { useBranding } from '../../../../../branding/useBranding'
import { authService } from '../../../../../auth/authService'
import { useAsync } from '../../../../../hooks/useAsync'
import { formatDate } from '../../../../../lib/format'
import { Alert, Avatar, Button, CapacityBar, Card, DropdownMenu, RelativeTime } from '../../../../../components/ui'
import { EmployeeProfileDrawer } from '../../../../agency/components/EmployeeProfileDrawer'
import { RequestModal } from '../../../../agency/components/RequestModal'
import { EditWorkCard } from '../../../../agency/components/EditWorkCard'
import { AgencyDashboardSkeleton } from './AgencyDashboardCards'
import { Panel, StatStrip } from './DashboardParts'
import { ContractCard, UrgentCard } from './PriorityCards'
import { TodayCard } from './TodayCard'
import { HelperResultsCard } from './HelperResultsCard'
import { AiHelperSwitch } from './AiHelperSwitch'
import './agencyDashboard.css'
import './ownerDashboard.css'

const hours = (value) => `${Number(value).toFixed(Number(value) % 1 === 0 ? 0 : 1)} h`

const HEALTH = { on_track: ['On track', 'ok'], at_risk: ['At risk', 'warn'], overdue: ['Overdue', 'bad'] }
const ACTIVITY_SHOWN = 6

function greeting() {
  const hour = new Date().getHours()
  return hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening'
}

function Overview({ dashboard }) {
  const { kpis, limits, seats } = dashboard
  const of = (limit, value) => (limit?.allowed != null ? `of ${limit.allowed} allowed` : value)

  return (
    <Card aria-label="Overview">
      <StatStrip
        label="Key numbers"
        stats={[
          { label: 'Open projects', value: kpis.open_projects, hint: 'Scheduled or in progress', to: '/agency/projects' },
          { label: 'Tickets in progress', value: kpis.tickets_in_progress, hint: 'Being worked on', to: '/agency/tickets?status=in_progress' },
          { label: 'Waiting on you', value: kpis.tickets_waiting_on_you, hint: kpis.tickets_waiting_on_you > 0 ? 'Review or answer' : 'Nothing to answer', tone: kpis.tickets_waiting_on_you > 0 ? 'warning' : null, to: '/agency/tickets?waiting=you' },
          { label: 'Employees', value: limits.employees?.used ?? seats.used, hint: of(limits.employees, 'assigned to you'), to: '/agency/employees' },
          { label: 'Clients', value: kpis.clients, hint: of(limits.client_accounts, 'client accounts'), to: '/agency/clients' },
        ]}
      />
    </Card>
  )
}

// One line per employee: booked hours of the plan month (the week when the plan sets no hours). Their browsing and snapshots live on the Work history page.
function Team({ employees, onProfile, onRequest }) {
  return (
    <Panel title="Your team" subtitle={employees.some((employee) => employee.plan_month) ? 'Hours booked from the plan month; bars show this week by day' : 'Hours booked this week'} link={{ to: '/agency/employees', label: 'Manage employees' }}>
      {employees.length === 0 ? (
        <div className="od-empty"><p><strong>No employees yet.</strong> Employees are assigned by your account manager.</p><Button type="button" size="sm" onClick={() => onRequest('employee')}>Request an employee</Button></div>
      ) : (
        <ul className="od-list" aria-label="Employees">
          {employees.map((employee) => (
            <li key={employee.id} className="od-member">
              <span className="od-member-name">
                <Avatar name={employee.name} src={employee.photo_url} />
                <button type="button" className="ui-link-button" onClick={() => onProfile(employee.id)}>{employee.name}</button>
              </span>
              <CapacityBar used={employee.plan_month?.used ?? employee.used_hours} budget={employee.plan_month?.budget ?? employee.budget_hours} showRemaining={false} ariaLabel={`${employee.name}: ${employee.plan_month?.used ?? employee.used_hours} of ${employee.plan_month?.budget ?? employee.budget_hours} hours ${employee.plan_month ? 'this plan month' : 'this week'}`} />
              <span className="od-days" role="img" aria-label={`Hours per day: ${employee.days.map((day) => `${formatDate(day.date)} ${hours(day.hours)}`).join(', ')}`}>
                {employee.days.map((day) => <span key={day.date} title={`${formatDate(day.date)}: ${hours(day.hours)}`}><i style={{ height: `${Math.min(100, (day.hours / 6) * 100)}%` }} /></span>)}
              </span>
              <Link className="adm-link" to={`/agency/work-history?employee=${employee.id}`} aria-label={`Work history of ${employee.name}`}>History</Link>
            </li>
          ))}
        </ul>
      )}
    </Panel>
  )
}

function ActiveProjects({ projects }) {
  return (
    <Panel title="Active projects" subtitle="Soonest due first" link={{ to: '/agency/projects', label: 'View all' }}>
      {projects.length === 0 ? (
        <p className="od-empty"><strong>No active projects.</strong> Create a project to schedule work with your employee.</p>
      ) : (
        <ul className="od-list" aria-label="Active projects">
          {projects.map((project) => {
            const [healthLabel, healthTone] = HEALTH[project.health]
            return (
              <li key={project.id}>
                <Link to={`/agency/projects/${project.id}`} className="od-project">
                  <span className="od-project-main">
                    <strong>{project.title}</strong>
                    <small>{project.client_name ?? 'No client'}{project.due_date ? ` · due ${formatDate(project.due_date)}` : ''}</small>
                  </span>
                  <span className={`od-health is-${healthTone}`}>{healthLabel}</span>
                  <span className="od-progress" role="progressbar" aria-label={`${project.title}: ${project.progress_percent}% of ticket hours done`} aria-valuemin="0" aria-valuemax="100" aria-valuenow={project.progress_percent}>
                    <span style={{ width: `${project.progress_percent}%` }} />
                  </span>
                  <small className="od-progress-text">{project.ticket_hours_total > 0 ? `${project.progress_percent}% · ${hours(project.ticket_hours_done)} of ${hours(project.ticket_hours_total)}` : 'No ticket hours yet'}</small>
                </Link>
              </li>
            )
          })}
        </ul>
      )}
    </Panel>
  )
}

function Activity({ items }) {
  return (
    <Panel title="Recent activity" subtitle="Ticket updates, comments and new clients">
      {items.length === 0 ? <p className="od-empty">No activity yet.</p> : (
        <ul className="od-list" aria-label="Recent activity">
          {items.slice(0, ACTIVITY_SHOWN).map((item) => (
            <li key={item.key} className="od-activity">
              {item.to ? <Link to={item.to}>{item.text}</Link> : <span>{item.text}</span>}
              <RelativeTime date={item.at} />
            </li>
          ))}
        </ul>
      )}
    </Panel>
  )
}

// The agency owner's home: what needs doing and the contract first, then key numbers, the team's hours, and projects.
export function OwnerDashboard() {
  const { user } = useAuth()
  const navigate = useNavigate()
  // The tagline and welcome message set on the Branding page.
  const { tagline, welcomeMessage } = useBranding()
  const load = useCallback(() => authService.getAgencyDashboard(), [])
  const { data, error, isLoading, reload } = useAsync(load)
  const [requestType, setRequestType] = useState(null)
  const [profileId, setProfileId] = useState(null)
  const dashboard = data?.dashboard
  const firstName = user.name?.split(' ')[0] ?? 'there'

  if (!dashboard) {
    return (
      <section className="page dashboard agency-dashboard owner-dashboard">
        <div className="od-top"><div><h1>{greeting()}, {firstName}</h1><p>Loading your workspace…</p></div></div>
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
      <div className="od-top">
        <div>
          {tagline && <p className="od-eyebrow">{tagline}</p>}
          <h1>{greeting()}, {firstName}</h1>
          <p>{welcomeMessage || dashboard.agency.name}</p>
        </div>
        <div className="od-top-actions">
          <Link className={`ui-button ui-button-primary ui-button-md${projectsFull || hoursUsedUp ? ' is-disabled' : ''}`} to="/agency/projects?new=1" aria-disabled={projectsFull || hoursUsedUp} title={projectsFull ? 'Open project limit reached' : hoursUsedUp ? 'All included hours are used' : undefined}>Create project</Link>
          <Link className="ui-button ui-button-secondary ui-button-md" to="/agency/support/help">Get support</Link>
          <DropdownMenu
            label="More actions"
            items={[
              { label: 'Create ticket', onClick: () => navigate('/agency/tickets?new=1') },
              { label: 'Request more hours', onClick: () => setRequestType('more_hours') },
              { label: 'Request an employee', onClick: () => setRequestType('employee') },
            ]}
          />
        </div>
      </div>
      {error && <Alert variant="warning" title="Could not refresh">Showing the last data we loaded. {error.message}<div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div></Alert>}

      <div className="od-priority">
        <UrgentCard items={dashboard.needs_attention} onRequest={setRequestType} />
        <ContractCard dashboard={dashboard} onRequest={setRequestType} />
      </div>
      <TodayCard />
      <HelperResultsCard />
      <AiHelperSwitch />
      <Overview dashboard={dashboard} />
      <Team employees={dashboard.employees} onProfile={setProfileId} onRequest={setRequestType} />

      <div className="od-grid">
        <ActiveProjects projects={dashboard.active_projects} />
        <Activity items={dashboard.activity} />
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
