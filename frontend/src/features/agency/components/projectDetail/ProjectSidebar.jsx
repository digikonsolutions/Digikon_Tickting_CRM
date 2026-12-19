import { Link } from 'react-router-dom'
import { Card, Meter, ProjectStatusBadge } from '../../../../components/ui'
import { formatDate, formatDateRange, formatHours, formatHoursOf, formatTicketProgress } from '../../../../lib/format'
import { ProjectEmployee } from '../ProjectEmployee'
import { ProjectUpdateDraft } from '../ProjectUpdateDraft'

/**
 * Sticky right-hand context column: assigned employee, hours budget meter,
 * project description & metadata, and (for owners) the AI client update draft.
 */
export function ProjectSidebar({
  project,
  isOwner,
  scheduleState,
  hoursTotal,
  projectTicketHours,
  expectedDelivery,
  onOpenProfile,
  onOpenHoursTab,
}) {
  const loggedHours = project.hours?.logged ?? null
  const remaining = hoursTotal != null ? Math.max(0, hoursTotal - projectTicketHours) : null
  const showPlannedHours = scheduleState === 'confirmed'
    && Math.abs(Number(project.planned_hours ?? project.estimated_hours) - Number(project.estimated_hours)) >= 0.005

  return (
    <aside className="pd-side" aria-label="Project details and context">
      <Card title="Assigned team">
        <ProjectEmployee
          employee={project.employee}
          onProfile={project.employee ? () => onOpenProfile(project.employee.id) : null}
          feedbackTo={isOwner && project.assignment_id ? `/agency/employees/${project.assignment_id}?tab=feedback` : null}
        />
      </Card>

      <Card
        title="Hours budget"
        header={(
          <div className="project-tickets-header">
            <div><h2>Hours budget</h2></div>
            <button type="button" className="inline-link" onClick={onOpenHoursTab}>Breakdown</button>
          </div>
        )}
      >
        <div className="pd-budget">
          {hoursTotal ? (
            <>
              <div className="pd-budget-row">
                <span>Allocated to tickets</span>
                <strong>{formatHoursOf(projectTicketHours, hoursTotal, { between: ' / ', alone: '' })}</strong>
              </div>
              <Meter value={projectTicketHours} max={hoursTotal} label="Ticket hours versus project hours" />
              <div className="pd-budget-row">
                <span>Left to allocate</span>
                <strong>{formatHours(remaining)}</strong>
              </div>
            </>
          ) : (
            <p className="pd-budget-note">No hours are planned for this project yet.</p>
          )}
          {loggedHours != null && (
            <div className="pd-budget-row">
              <span>Logged so far</span>
              <strong>{formatHours(loggedHours)}</strong>
            </div>
          )}
          <p className="pd-budget-note">{formatTicketProgress(project)}</p>
        </div>
      </Card>

      <Card title="About this project">
        {project.description
          ? <p className="pd-about-desc">{project.description}</p>
          : <p className="pd-budget-note">No description provided.</p>}
        <dl className="pd-about-facts">
          <div>
            <dt>Status</dt>
            <dd><ProjectStatusBadge project={project} /></dd>
          </div>
          <div>
            <dt>Dates</dt>
            <dd>
              {scheduleState === 'confirmed'
                ? formatDateRange(project.start_date, project.due_date)
                : (scheduleState === 'awaiting' ? 'Awaiting schedule' : 'To be confirmed')}
            </dd>
          </div>
          <div>
            <dt>Estimated</dt>
            <dd>{Number(project.estimated_hours) > 0 ? formatHours(project.estimated_hours) : 'Not given'}</dd>
          </div>
          {showPlannedHours && (
            <div>
              <dt>Planned</dt>
              <dd>{formatHours(project.planned_hours)}</dd>
            </div>
          )}
          <div>
            <dt>Expected delivery</dt>
            <dd>{expectedDelivery ? formatDate(expectedDelivery) : '—'}</dd>
          </div>
          <div>
            <dt>Report</dt>
            <dd><Link to={`/agency/projects/${project.id}/report`}>View report</Link></dd>
          </div>
        </dl>
      </Card>

      {isOwner && <ProjectUpdateDraft projectId={project.id} />}
    </aside>
  )
}
