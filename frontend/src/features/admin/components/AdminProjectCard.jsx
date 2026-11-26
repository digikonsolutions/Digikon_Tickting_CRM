import { Link } from 'react-router-dom'
import { Avatar, Badge, DueText, ProjectStatusBadge, ScheduleSummary } from '../../../components/ui'
import { formatHours, formatTicketProgress, projectHoursTotal } from '../../../lib/format'

const SERVICES_SHOWN = 2

// One project in the admin grid: state and due date, what it is and for whom, how far it is, then who is on it.
// The title link covers the whole card; "Daily hours" sits above it so it can still be opened.
export function AdminProjectCard({ project }) {
  const parties = [project.agency_name, project.client?.name ?? 'Account removed'].filter(Boolean).join(' · ')
  const employee = project.employee?.name
  const services = project.services ?? []
  // Dates and the day-by-day hours only exist once the schedule is confirmed.
  const confirmed = (project.schedule_state ?? 'confirmed') === 'confirmed'
  const total = Number(project.tickets_total) || 0
  const done = Number(project.tickets_done) || 0
  // What the agency estimated; without an estimate, what has been planned since.
  const estimated = Number(project.estimated_hours) > 0 ? formatHours(project.estimated_hours) : null
  const planned = projectHoursTotal(project)

  return (
    <article className={`apj-card is-${project.status}`}>
      <div className="apj-card-top">
        <ProjectStatusBadge project={project} />
        <span className="apj-due">{confirmed ? <DueText dueDate={project.due_date} status={project.status} /> : 'Due date to be confirmed'}</span>
      </div>

      <div className="apj-card-title">
        <h2><Link to={`/admin/projects/${project.id}`}>{project.title}</Link></h2>
        <p>{parties}</p>
      </div>

      {services.length > 0 && (
        <ul className="apj-services" aria-label="Services">
          {services.slice(0, SERVICES_SHOWN).map((service) => <li key={service.id}><Badge variant="slate">{service.label}</Badge></li>)}
          {services.length > SERVICES_SHOWN && <li><Badge variant="slate" title={services.slice(SERVICES_SHOWN).map((service) => service.label).join(', ')}>+{services.length - SERVICES_SHOWN} more</Badge></li>}
        </ul>
      )}

      <div className="apj-progress">
        <span>{formatTicketProgress(project)}</span>
        <span className="apj-bar" role="progressbar" aria-label={`Ticket progress for ${project.title}`} aria-valuemin="0" aria-valuemax={total || 1} aria-valuenow={done} aria-valuetext={formatTicketProgress(project)}>
          <span style={{ width: `${total ? Math.min(100, (done / total) * 100) : 0}%` }} />
        </span>
      </div>

      {confirmed
        ? <ScheduleSummary schedule={project.schedule} />
        : <p className="apj-pending">Schedule to be confirmed</p>}

      <footer className="apj-card-foot">
        <span className="apj-person">
          {employee
            ? <><Avatar name={employee} size="sm" /><span>{employee}</span></>
            : <span className="apj-muted">Unassigned</span>}
        </span>
        <span className="apj-muted">{estimated ? `Estimate ${estimated}` : planned ? `Planned ${formatHours(planned)}` : 'No estimate'}</span>
      </footer>
    </article>
  )
}
