import { Link } from 'react-router-dom'
import { Avatar, Badge, DropdownMenu, DueText, ProjectStatusBadge } from '../../../components/ui'
import { formatDate, formatHours, formatTicketProgress, projectHoursTotal } from '../../../lib/format'

const firstValue = (...values) => values.find((value) => value !== null && value !== undefined && value !== '')

export function projectDates(project) {
  const dates = (project.schedule ?? []).map((day) => day.work_date).filter(Boolean).sort()
  return { start: firstValue(project.start_date, dates[0]), end: firstValue(project.end_date, project.due_date, dates.at(-1)) }
}

export function projectLoggedHours(project) { return firstValue(project.logged_hours, project.hours?.logged, project.hours_logged, project.time_logged) }

export function projectProgress(project) {
  const total = Number(project.tickets_total) || 0
  const done = Math.min(total, Number(project.tickets_done) || 0)
  return { total, done, percent: total ? Math.round((done / total) * 100) : 0 }
}

export function AdminProjectCard({ project }) {
  const employee = project.employee?.name
  const owner = firstValue(project.agency_owner?.name, project.agency?.owner?.name, project.owner?.name)
  const dates = projectDates(project); const logged = projectLoggedHours(project); const estimate = projectHoursTotal(project)
  const { total, done, percent } = projectProgress(project); const remaining = Math.max(0, total - done)
  return <article className={`apj-card is-${project.status}`}>
    <header className="apj-card-top"><div className="apj-card-statuses"><ProjectStatusBadge project={project} /><span className="apj-due"><DueText dueDate={project.due_date} status={project.status} /></span></div><div className="apj-card-menu"><DropdownMenu label={`Actions for ${project.title}`} items={[{ label: 'Open project', to: `/admin/projects/${project.id}` }]} /></div></header>
    <div className="apj-card-title"><h2><Link to={`/admin/projects/${project.id}`}>{project.title}</Link></h2><p>{project.client?.name ?? 'Account removed'} <span aria-hidden="true">·</span> {project.agency_name ?? 'Agency unavailable'}</p></div>
    <dl className="apj-project-parties"><div><dt>Agency owner</dt><dd>{owner ?? 'Not provided'}</dd></div><div><dt>Assigned to</dt><dd>{employee ? <><Avatar name={employee} size="sm" /><span>{employee}</span></> : 'Unassigned'}</dd></div></dl>
    {(project.services ?? []).length > 0 && <div className="apj-services" aria-label="Services">{project.services.slice(0, 3).map((service) => <Badge key={service.id} variant="slate">{service.label}</Badge>)}</div>}
    <div className="apj-progress"><div className="apj-progress-title"><strong>Progress</strong><strong>{percent}%</strong></div><span className="apj-bar" role="progressbar" aria-label={`Ticket progress for ${project.title}`} aria-valuemin="0" aria-valuemax={total || 1} aria-valuenow={done} aria-valuetext={formatTicketProgress(project)}><span style={{ width: `${percent}%` }} /></span><div className="apj-progress-meta"><span>{formatTicketProgress(project)}</span><span>{remaining} remaining</span></div></div>
    <dl className="apj-details"><div><dt>Start</dt><dd>{formatDate(dates.start)}</dd></div><div><dt>End</dt><dd>{formatDate(dates.end)}</dd></div><div><dt>Logged</dt><dd>{logged == null ? 'Not provided' : formatHours(logged)}</dd></div><div><dt>Estimated</dt><dd>{estimate == null ? 'Not provided' : formatHours(estimate)}</dd></div></dl>
  </article>
}
