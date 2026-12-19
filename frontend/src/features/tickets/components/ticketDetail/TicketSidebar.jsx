import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Avatar, Button, Card, DueText, PriorityBadge } from '../../../../components/ui'
import { PRIORITIES } from '../../../briefs/briefData'
import { formatDate, formatHours } from '../../../../lib/format'
import { TimeProgress } from '../../../time'

/**
 * Sticky right-hand context card for a ticket: assignee, project, creator,
 * priority (inline-editable for open agency tickets), delivery date urgency,
 * time progress (with inline estimate edit), and schedule summary.
 */
export function TicketSidebar({
  ticket,
  project,
  role,
  labels,
  projectUrl,
  helping,
  canQuickEdit = false,
  onQuickUpdate,
  onOpenSchedule,
}) {
  const [editingEstimate, setEditingEstimate] = useState(false)
  const [estimateDraft, setEstimateDraft] = useState(String(ticket.estimated_hours ?? ''))
  const [savingField, setSavingField] = useState(null)
  const [fieldError, setFieldError] = useState(null)

  const scheduledDays = ticket.schedule ?? []
  const scheduledHours = scheduledDays.reduce((sum, day) => sum + (Number(day.hours) || 0), 0)
  const assignee = ticket.helper && !ticket.helper.is_you
    ? ticket.helper
    : project.employee

  async function savePriority(nextPriority) {
    if (!onQuickUpdate || nextPriority === ticket.priority || savingField) return
    setSavingField('priority')
    setFieldError(null)
    try {
      await onQuickUpdate({ priority: nextPriority }, 'Priority updated.')
    } catch (reason) {
      setFieldError(reason?.errors?.priority?.[0] ?? reason?.message ?? 'Could not update priority.')
    } finally {
      setSavingField(null)
    }
  }

  async function saveEstimate(event) {
    event.preventDefault()
    const nextHours = Number(estimateDraft)
    if (!onQuickUpdate || !Number.isFinite(nextHours) || nextHours < 0.01 || savingField) return
    setSavingField('estimated_hours')
    setFieldError(null)
    try {
      await onQuickUpdate({ estimated_hours: nextHours }, 'Estimate updated.')
      setEditingEstimate(false)
    } catch (reason) {
      setFieldError(reason?.errors?.estimated_hours?.[0] ?? reason?.message ?? 'Could not update estimate.')
    } finally {
      setSavingField(null)
    }
  }

  return (
    <aside className="td-side" aria-label="Ticket details">
      <Card title="Details">
        {fieldError && <p className="form-error" role="alert">{fieldError}</p>}
        <dl className="td-side-facts">
          <div>
            <dt>{labels.specialist}</dt>
            <dd>
              {assignee ? (
                <div className="td-assignee">
                  <Avatar name={assignee.name} src={assignee.photo_url} size="sm" />
                  <div className="td-assignee-text">
                    <span>{assignee.name}</span>
                    {ticket.helper && <small>Helping on this ticket</small>}
                  </div>
                </div>
              ) : (
                'Unassigned'
              )}
            </dd>
          </div>
          <div>
            <dt>Project</dt>
            <dd>
              {helping ? project.title : <Link to={projectUrl}>{project.title}</Link>}
            </dd>
          </div>
          <div>
            <dt>Created by</dt>
            <dd>{ticket.creator?.name ?? 'Account removed'}</dd>
          </div>
          <div>
            <dt>Priority</dt>
            <dd>
              {canQuickEdit ? (
                <div className="td-inline-meta-row">
                  <PriorityBadge priority={ticket.priority} />
                  <select
                    aria-label="Change priority"
                    className="td-inline-select"
                    value={ticket.priority}
                    disabled={savingField !== null}
                    onChange={(event) => savePriority(event.target.value)}
                  >
                    {PRIORITIES.map((item) => (
                      <option key={item} value={item}>{item}</option>
                    ))}
                  </select>
                </div>
              ) : (
                <PriorityBadge priority={ticket.priority} />
              )}
            </dd>
          </div>
          <div>
            <dt>{labels.dueDate}</dt>
            <dd className="td-due-stack">
              <span>{formatDate(ticket.due_date)}</span>
              {ticket.due_date && <DueText dueDate={ticket.due_date} status={ticket.status} />}
            </dd>
          </div>
          <div>
            <dt>Time</dt>
            <dd>
              <div className="td-inline-meta-row">
                <TimeProgress logged={ticket.logged_hours} estimated={ticket.estimated_hours} />
                {canQuickEdit && !editingEstimate && (
                  <button
                    type="button"
                    className="inline-link"
                    onClick={() => {
                      setEstimateDraft(String(ticket.estimated_hours ?? ''))
                      setFieldError(null)
                      setEditingEstimate(true)
                    }}
                  >
                    Edit estimate
                  </button>
                )}
              </div>
              {editingEstimate && (
                <form className="td-inline-estimate-form" onSubmit={saveEstimate}>
                  <div className="td-inline-actions">
                    <input
                      type="number"
                      min="0.01"
                      step="0.01"
                      inputMode="decimal"
                      aria-label="Estimated hours"
                      className="td-inline-estimate-input"
                      value={estimateDraft}
                      disabled={savingField !== null}
                      onChange={(event) => setEstimateDraft(event.target.value)}
                      required
                    />
                    <Button type="submit" size="sm" loading={savingField === 'estimated_hours'}>Save</Button>
                    <Button type="button" size="sm" variant="ghost" disabled={savingField !== null} onClick={() => setEditingEstimate(false)}>
                      Cancel
                    </Button>
                  </div>
                </form>
              )}
            </dd>
          </div>
          <div>
            <dt>Schedule</dt>
            <dd className="td-schedule-row">
              <span>
                {scheduledDays.length > 0
                  ? `${scheduledDays.length} day${scheduledDays.length === 1 ? '' : 's'} · ${formatHours(scheduledHours)}`
                  : 'Not scheduled yet'}
              </span>
              <button type="button" className="inline-link" onClick={onOpenSchedule}>View</button>
            </dd>
          </div>
        </dl>

        {role === 'admin' && (
          <div className="td-admin-link">
            <Link to={`/admin/history?ticket_id=${ticket.id}`}>
              Browser activity recorded while in progress
            </Link>
          </div>
        )}
      </Card>
    </aside>
  )
}
