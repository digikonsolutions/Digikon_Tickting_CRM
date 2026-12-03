import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { useAuth } from '../../../../../auth/useAuth'
import { authService } from '../../../../../auth/authService'
import { ROLE_LABELS } from '../../../../../auth/roles'
import { useAsync } from '../../../../../hooks/useAsync'
import { formatDate } from '../../../../../lib/format'
import { Alert, Avatar, Button, Card, EmptyState, ProjectStatusBadge } from '../../../../../components/ui'
import { RushRequestModal } from '../../../../queue/components/RushRequestModal'
import { NeedsAttentionCard } from '../../../../tickets'
import { TimelineChip } from '../../../../timeline/TimelineChip'
import { Panel, StatStrip } from './DashboardParts'
import { TodayCard } from './TodayCard'
import '../admin/adminDashboard.css'
import './agencyDashboard.css'
import './ownerDashboard.css'
import './clientDashboard.css'

const OPEN = ['scheduled', 'in_progress']

// The client's dashboard follows the work from request to delivery for the whole agency: plan it (a project and its
// timeline), start it (a confirmed schedule and an employee), deliver it. Contract, seats and hours stay with the owner.
export function ClientDashboard() {
  const { user } = useAuth()
  const firstName = user.name?.split(' ')[0] ?? 'there'
  const [rush, setRush] = useState(false)
  const [mineOnly, setMineOnly] = useState(false)
  const load = useCallback(async () => {
    const [projects, waiting, assignments] = await Promise.all([
      authService.listAgencyProjects({ perPage: 50, mine: mineOnly }),
      authService.listAgencyTickets(new URLSearchParams({ waiting: 'you', per_page: '1' })),
      authService.listMyAssignments(),
    ])
    return { projects: projects.projects ?? [], waiting: waiting.pagination?.total ?? (waiting.tickets ?? []).length, assignments: assignments.assignments ?? [] }
  }, [mineOnly])
  const { data, error, isLoading, reload } = useAsync(load)
  const projects = data?.projects ?? []
  const assignments = data?.assignments ?? []
  const open = projects.filter((project) => OPEN.includes(project.status))
  const planning = open.filter((project) => project.schedule_state !== 'confirmed')
  const scheduled = open.filter((project) => project.status === 'scheduled' && project.schedule_state === 'confirmed')
  const working = open.filter((project) => project.status === 'in_progress')
  const delivered = projects.filter((project) => project.status === 'completed')
  const nextDue = open.filter((project) => project.schedule_state === 'confirmed').sort((a, b) => a.due_date.localeCompare(b.due_date))[0]
  const listed = [...open, ...projects.filter((project) => !OPEN.includes(project.status))].slice(0, 6)
  const openFor = (employeeId) => open.filter((project) => project.employee?.id === employeeId).length

  const steps = [
    { key: 'plan', label: 'Plan', count: planning.length, hint: planning.length ? 'Waiting for the timeline to be confirmed' : 'Create a project to start a plan', to: '/agency/projects?status=open' },
    { key: 'ready', label: 'Ready to start', count: scheduled.length, hint: 'Schedule confirmed, work starts on its date', to: '/agency/projects?status=scheduled' },
    { key: 'work', label: 'In progress', count: working.length, hint: 'Your employee is working on these', to: '/agency/projects?status=in_progress' },
    { key: 'done', label: 'Delivered', count: delivered.length, hint: 'Completed projects', to: '/agency/projects?status=completed' },
  ]

  return (
    <section className="page dashboard agency-dashboard client-dashboard">
      <div className="od-top">
        <div>
          <p className="od-eyebrow">{ROLE_LABELS[user.role]}</p>
          <h1>Welcome back, {firstName}</h1>
          <p>Plan the work, assign it to your team and follow it to delivery.</p>
        </div>
        <div className="od-top-actions">
          <Link to="/agency/projects?new=1" className="ui-button ui-button-primary ui-button-md">Create project</Link>
          <Link to="/agency/tickets?new=1" className="ui-button ui-button-secondary ui-button-md">Create ticket</Link>
          <Link to="/agency/support/help" className="ui-button ui-button-secondary ui-button-md">Get support</Link>
          <Button type="button" variant="secondary" onClick={() => setRush(true)} disabled={!data || assignments.length === 0}>Request urgent help</Button>
        </div>
      </div>
      {error && (
        <Alert variant="error" title="Could not load your dashboard">
          {error.message}
          <div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div>
        </Alert>
      )}

      <TodayCard />

      <Card aria-label="Overview">
        <StatStrip
          label="Key numbers"
          stats={[
            { label: 'Open projects', value: open.length, hint: mineOnly ? 'Created by you' : 'Across your agency', to: '/agency/projects' },
            { label: 'Plans in review', value: planning.length, hint: planning.length ? 'Waiting for confirmation' : 'Nothing waiting', tone: planning.length ? 'warning' : null, to: '/agency/projects?status=open' },
            { label: 'Waiting on you', value: data?.waiting ?? 0, hint: 'Tickets to review or answer', tone: data?.waiting ? 'warning' : null, to: '/agency/tickets?waiting=you' },
            { label: 'Next due', value: nextDue ? formatDate(nextDue.due_date) : '—', hint: nextDue ? nextDue.title : 'Shown once a schedule is confirmed', to: nextDue ? `/agency/projects/${nextDue.id}` : '/agency/projects' },
          ]}
        />
      </Card>

      <Panel title="From plan to delivery" subtitle="Where your projects stand right now">
        <ol className="cd-steps" aria-label="Project stages">
          {steps.map((step, index) => (
            <li key={step.key}>
              <Link className={`cd-step${step.count ? ' has-items' : ''}`} to={step.to}>
                <span className="cd-step-no" aria-hidden="true">{index + 1}</span>
                <span className="cd-step-body"><strong>{step.label}</strong><small>{step.hint}</small></span>
                <span className="cd-step-count">{step.count}</span>
              </Link>
            </li>
          ))}
        </ol>
      </Panel>

      <div className="od-grid">
        <NeedsAttentionCard />
        <Panel title="Your team" subtitle="Employees you can give work to" link={{ to: '/agency/employees', label: 'All employees' }}>
          {assignments.length === 0 ? (
            <EmptyState title={isLoading ? 'Loading…' : 'No employees yet'}>{isLoading ? '' : 'Your account manager assigns employees to your agency.'}</EmptyState>
          ) : (
            <ul className="od-list" aria-label="Employees">
              {assignments.map((assignment) => (
                <li key={assignment.id} className="cd-member">
                  <span className="od-member-name"><Avatar name={assignment.employee.name} src={assignment.employee.photo_url} /><span><strong>{assignment.employee.name}</strong><small>{openFor(assignment.employee.id)} open project{openFor(assignment.employee.id) === 1 ? '' : 's'}</small></span></span>
                  <Link className="ui-button ui-button-secondary ui-button-sm" to="/agency/projects?new=1">Give work</Link>
                </li>
              ))}
            </ul>
          )}
        </Panel>
      </div>

      <Panel title={mineOnly ? 'My projects' : 'Agency projects'} subtitle="Open work first, with where each plan stands" link={{ to: '/agency/projects', label: 'All projects' }}>
        <div className="cd-scope" role="group" aria-label="Whose projects">
          <button type="button" className={mineOnly ? '' : 'is-active'} aria-pressed={!mineOnly} onClick={() => setMineOnly(false)}>All agency projects</button>
          <button type="button" className={mineOnly ? 'is-active' : ''} aria-pressed={mineOnly} onClick={() => setMineOnly(true)}>Created by me</button>
        </div>
        {listed.length === 0 ? (
          <EmptyState title={isLoading ? 'Loading…' : 'No projects yet'}>{isLoading ? '' : 'Create a project and our team will plan the schedule.'}</EmptyState>
        ) : (
          <ul className="adm-recent" aria-label="Projects">
            {listed.map((project) => (
              <li key={project.id}>
                <Link to={`/agency/projects/${project.id}`}>
                  <span className="adm-recent-main"><strong>{project.title}</strong><small>{project.employee?.name ?? project.employee_name ?? 'Unassigned'} · {project.schedule_state === 'confirmed' ? `due ${formatDate(project.due_date)}` : 'schedule to be confirmed'}</small></span>
                  <span className="adm-recent-meta"><ProjectStatusBadge project={project} />{OPEN.includes(project.status) && project.schedule_state !== 'awaiting' && <TimelineChip status={project.timeline_status} />}</span>
                </Link>
              </li>
            ))}
          </ul>
        )}
      </Panel>

      {rush && (
        <RushRequestModal assignments={assignments} onClose={() => setRush(false)} onSubmitted={() => { setRush(false); reload() }} />
      )}
    </section>
  )
}
