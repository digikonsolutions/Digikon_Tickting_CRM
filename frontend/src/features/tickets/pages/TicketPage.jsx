import { useCallback, useState } from 'react'
import { Link, useParams, useSearchParams } from 'react-router-dom'
import { useAuth } from '../../../auth/useAuth'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import {
  Alert, Button, Card, CopyButton, DayStrip, EmptyState, Icon, Input, NeedsInputBanner,
  PriorityBadge, RelativeTime, StatusBadge, StatusStepper, StructuredText, Tabs, TicketKey, useToast,
} from '../../../components/ui'
import { formatDate, formatElapsed, formatHours } from '../../../lib/format'
import { getAgencyLabels } from '../../../lib/labels'
import { getWaitingLabel } from '../../../lib/ticketStatus'
import { FilesTab } from '../components/FilesTab'
import { HoursRequestPanel } from '../components/HoursRequestPanel'
import { ReviewPanel, SubmitPackageDialog } from '../components/ReviewPanel'
import { TicketDetailSkeleton } from '../components/ticketDetail/TicketDetailSkeleton'
import { ActionButtons, ActionDialog } from '../components/ticketDetail/TicketActionControls'
import { TicketActivityPanel } from '../components/ticketDetail/TicketActivityPanel'
import { TicketSidebar } from '../components/ticketDetail/TicketSidebar'
import { TicketBriefView } from '../../briefs'
import { GhlBriefView } from '../../workorder/BriefView'
import { WorkOrderBadges, WorkOrderPanel } from '../../workorder/WorkOrderView'
import { TimeTab, TimerButton, useTimerChanged } from '../../time'
import { TicketComments } from '../../comments'
import { AccessBox } from '../../conversation/AccessBox'
import '../components/ticketDetail/ticketDetail.css'

function projectPath(role, projectId) {
  if (role === 'admin') return `/admin/projects/${projectId}`
  if (role === 'employee') return '/my-work'
  return `/agency/projects/${projectId}`
}

// Banner shown when the ticket needs the viewer, or a muted one when it is waiting on someone else.
function describeBanner(ticket, role) {
  const hasActions = ticket.allowed_actions.length > 0
  if (hasActions) {
    switch (ticket.status) {
      case 'in_internal_review':
        return { title: `${ticket.key} is waiting for our review`, body: 'Check the package on the Review tab, then approve it for the agency or send it back.', variant: 'warning' }
      case 'in_review':
        return { title: `${ticket.key} is waiting for your review`, body: 'Approve it if it looks right, or tell us what should change.', variant: 'warning' }
      case 'waiting_on_client':
        return { title: 'Your employee needs an answer', body: ticket.status_reason, variant: 'warning' }
      case 'changes_requested':
        return { title: 'Changes requested', body: ticket.status_reason, variant: 'warning' }
      case 'blocked':
        return { title: 'This ticket is blocked', body: ticket.status_reason, variant: 'danger' }
      default:
        return null
    }
  }
  const who = getWaitingLabel(ticket.waiting_on, role)
  if (!who || !ticket.waiting_since) return null
  return {
    title: `Waiting on ${who} for ${formatElapsed(ticket.waiting_since)}`,
    body: ticket.status_reason,
    variant: 'muted',
  }
}

export function TicketPage() {
  const { key } = useParams()
  const { user } = useAuth()
  const { showToast } = useToast()
  const labels = getAgencyLabels(user.role)
  const [searchParams, setSearchParams] = useSearchParams()
  const [version, setVersion] = useState(0)
  const [busyAction, setBusyAction] = useState(null)
  const [dialogAction, setDialogAction] = useState(null)
  const [packageOpen, setPackageOpen] = useState(() => searchParams.get('package') === '1')
  const [actionError, setActionError] = useState(null)
  const [editingTitle, setEditingTitle] = useState(false)
  const [titleDraft, setTitleDraft] = useState('')
  const [savingTitle, setSavingTitle] = useState(false)
  const [titleError, setTitleError] = useState(null)
  const load = useCallback(() => authService.getTicketByKey(key), [key])
  const { data, error, isLoading, reload } = useAsync(load)

  const refresh = useCallback(async () => {
    setVersion((value) => value + 1)
    await reload()
  }, [reload])

  useTimerChanged(refresh)

  const setTab = useCallback((nextTab) => {
    setSearchParams((prev) => {
      const next = new URLSearchParams(prev)
      if (nextTab === 'overview') next.delete('tab')
      else next.set('tab', nextTab)
      return next
    }, { replace: true })
  }, [setSearchParams])

  if (isLoading && !data) {
    return (
      <section className="page td-page ticket-page">
        <TicketDetailSkeleton />
      </section>
    )
  }

  if (error?.status === 404 || (!data && !error)) {
    return (
      <section className="page td-page ticket-page">
        <EmptyState title="Ticket not found" action={<Link className="ui-button ui-button-primary" to="/">Go to home</Link>}>
          We could not find {key}. It may not exist, or you may not have access to it.
        </EmptyState>
      </section>
    )
  }

  if (error && !data) {
    return (
      <section className="page td-page ticket-page">
        <Alert variant="error" title="Could not load this ticket">
          {error.message}
          <div className="ui-comments-retry">
            <Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button>
          </div>
        </Alert>
      </section>
    )
  }

  const { ticket, project } = data
  const banner = describeBanner(ticket, user.role)
  const waitingLabel = getWaitingLabel(ticket.waiting_on, user.role)
  const isAssignedEmployee = user.role === 'employee' && (ticket.helper ? ticket.helper.is_you : project.employee?.id === user.id)
  const helping = user.role === 'employee' && Boolean(ticket.helper?.is_you)
  const isAgencyUser = user.role === 'agency_owner' || user.role === 'agency_client'
  const showWorkOrder = Boolean(ticket.details_summary || isAssignedEmployee)
  const canQuickEdit = isAgencyUser
    && !['done', 'cancelled'].includes(ticket.status)
    && (!project.status || ['scheduled', 'in_progress'].includes(project.status))
  const projectUrl = projectPath(user.role, project.id)
  const needsMyReview = (ticket.status === 'in_review' && isAgencyUser)
    || (ticket.status === 'in_internal_review' && user.role === 'admin')
  const scheduleCount = ticket.schedule?.length ?? 0
  const activityCount = data.timeline?.events?.length ?? 0

  const tabs = [
    { id: 'overview', label: 'Overview' },
    { id: 'messages', label: isAgencyUser ? 'Messages' : 'Client conversation', ...(ticket.comments_count > 0 ? { count: ticket.comments_count } : {}) },
    ...(showWorkOrder ? [{ id: 'workorder', label: 'Work order' }] : []),
    { id: 'review', label: 'Review', ...(needsMyReview ? { count: 1 } : {}) },
    { id: 'files', label: 'Files' },
    { id: 'time', label: 'Time & schedule', ...(scheduleCount > 0 ? { count: scheduleCount } : {}) },
    { id: 'activity', label: 'Activity', ...(activityCount > 0 ? { count: activityCount } : {}) },
  ]

  // Keep legacy ?tab=schedule links working by mapping them into Time & schedule.
  const rawTab = searchParams.get('tab') === 'schedule' ? 'time' : searchParams.get('tab')
  const activeTab = tabs.some((item) => item.id === rawTab) ? rawTab : 'overview'

  async function quickUpdate(patch, successMessage) {
    const result = await authService.updateTicket(ticket.id, patch)
    const moved = result?.rescheduled?.length ?? 0
    if (moved > 0) showToast(`${moved} ticket${moved === 1 ? ' was' : 's were'} rescheduled.`)
    showToast(successMessage)
    await refresh()
  }

  async function saveTitle(event) {
    event.preventDefault()
    const nextTitle = titleDraft.trim()
    if (!nextTitle || savingTitle) return
    if (nextTitle === ticket.title) {
      setEditingTitle(false)
      return
    }
    setSavingTitle(true)
    setTitleError(null)
    try {
      await quickUpdate({ title: nextTitle }, 'Title updated.')
      setEditingTitle(false)
    } catch (reason) {
      setTitleError(reason?.errors?.title?.[0] ?? reason?.message ?? 'Could not update title.')
    } finally {
      setSavingTitle(false)
    }
  }

  async function runAction(action) {
    if (action.action === 'send_to_review') {
      setPackageOpen(true)
      return
    }
    if (action.action === 'internal_review') {
      setTab('review')
      return
    }
    if (action.requires_comment) {
      setDialogAction(action)
      return
    }
    setBusyAction(action.action)
    setActionError(null)
    try {
      if (action.action === 'approve' && isAgencyUser) {
        await authService.reviewTicket(ticket.id, { stage: 'agency', decision: 'approved' })
      } else {
        await authService.transitionTicket(ticket.id, action.action)
      }
      showToast(`${ticket.key}: ${action.label.toLowerCase()} done.`)
      await refresh()
    } catch (reason) {
      setActionError(reason)
    } finally {
      setBusyAction(null)
    }
  }

  async function dialogDone(action) {
    setDialogAction(null)
    showToast(`${ticket.key}: ${action.label.toLowerCase()} done.`)
    await refresh()
  }

  async function commentPosted() {
    showToast('Comment posted.')
    await refresh()
  }

  const actionButtons = <ActionButtons actions={ticket.allowed_actions} busyAction={busyAction} onRun={runAction} />
  const inReview = ticket.status === 'in_review' || ticket.status === 'in_internal_review'
  const bannerActions = (ticket.allowed_actions.length > 0 || (inReview && activeTab !== 'review'))
    ? (
      <div className="td-banner-actions">
        {inReview && activeTab !== 'review' && (
          <Button type="button" size="sm" variant="secondary" onClick={() => setTab('review')}>
            Open review
          </Button>
        )}
        {actionButtons}
      </div>
    )
    : null

  const checklistTotal = ticket.details_summary?.checklist_total ?? 0
  const checklistDone = ticket.details_summary?.checklist_done ?? 0
  const remainingHours = ticket.remaining_hours ?? Math.max(0, Number(ticket.estimated_hours || 0) - Number(ticket.logged_hours || 0))
  const assignee = ticket.helper && !ticket.helper.is_you ? ticket.helper : project.employee

  return (
    <section className="page td-page ticket-page">
      <nav className="td-breadcrumb" aria-label="Breadcrumb">
        {helping
          ? <span>Support for {project.agency_name} · {project.title}</span>
          : <Link to={projectUrl}><Icon name="arrow" size={13} style={{ transform: 'rotate(180deg)' }} /> {project.title}</Link>}
        <span aria-hidden="true">/</span>
        <span>{ticket.key}</span>
      </nav>

      <header className="td-header">
        <div className="td-header-main">
          <div className="td-header-id">
            <TicketKey ticketKey={ticket.key} />
            <CopyButton value={ticket.key} label="Copy" />
          </div>

          {editingTitle ? (
            <form className="td-inline-title-form" onSubmit={saveTitle}>
              <Input
                label="Ticket title"
                maxLength={160}
                value={titleDraft}
                disabled={savingTitle}
                onChange={(event) => setTitleDraft(event.target.value)}
                error={titleError}
                required
              />
              <div className="td-inline-actions">
                <Button type="submit" size="sm" loading={savingTitle} disabled={!titleDraft.trim()}>Save title</Button>
                <Button type="button" size="sm" variant="ghost" disabled={savingTitle} onClick={() => setEditingTitle(false)}>Cancel</Button>
              </div>
            </form>
          ) : (
            <div className="td-title-row">
              <h1>{ticket.title}</h1>
              {canQuickEdit && (
                <button
                  type="button"
                  className="td-title-edit-btn"
                  aria-label="Edit title"
                  title="Edit title"
                  onClick={() => {
                    setTitleDraft(ticket.title)
                    setTitleError(null)
                    setEditingTitle(true)
                  }}
                >
                  <Icon name="pencil" size={15} />
                </button>
              )}
            </div>
          )}

          <div className="td-header-meta">
            <span className="td-meta-item">
              <span className="td-meta-label">Status</span>
              <StatusBadge status={ticket.status} role={user.role} />
            </span>
            <span className="td-meta-item">
              <span className="td-meta-label">Priority</span>
              <PriorityBadge priority={ticket.priority} />
            </span>
            <span className="td-meta-item td-meta-assignee">
              <span className="td-meta-label">Assigned to</span>
              <strong>{assignee ? assignee.name : 'Unassigned'}</strong>
            </span>
          </div>

          {ticket.details_summary && (
            <div className="td-header-badges">
              <WorkOrderBadges summary={ticket.details_summary} />
            </div>
          )}
        </div>
        {((!banner && ticket.allowed_actions.length > 0) || isAssignedEmployee) && (
          <div className="td-header-actions">
            {isAssignedEmployee && <TimerButton ticket={ticket} />}
            {isAssignedEmployee && activeTab !== 'messages' && (
              <Button type="button" size="sm" variant="secondary" onClick={() => setTab('messages')}>
                Message client
              </Button>
            )}
            {!banner && actionButtons}
          </div>
        )}
      </header>

      {ticket.helper && user.role === 'employee' && (
        <Alert variant="info">
          {ticket.helper.is_you
            ? `Your manager asked you to help ${project.agency_name} with this ticket.`
            : `${ticket.helper.name} is helping with this ticket. You can still read and comment on it.`}
        </Alert>
      )}

      {actionError && <Alert variant="error">{actionError.message}</Alert>}

      {(isAssignedEmployee || user.role !== 'employee') && !helping && (
        <HoursRequestPanel
          ticket={ticket}
          role={user.role}
          employeeName={project.employee?.name}
          onChanged={refresh}
          onMessage={showToast}
        />
      )}

      {banner && (
        <NeedsInputBanner
          title={banner.title}
          body={banner.body}
          variant={banner.variant}
          actions={bannerActions}
        />
      )}

      {ticket.status === 'cancelled'
        ? (
          <Alert variant="info" title="Ticket cancelled">
            {ticket.status_reason || 'This ticket has been cancelled and is no longer active.'}
          </Alert>
        )
        : <StatusStepper status={ticket.status} role={user.role} />}

      <div className="td-layout">
        <div className="td-main">
          <div className="td-tabs-wrap">
            <Tabs tabs={tabs} activeTab={activeTab} onChange={setTab} label="Ticket sections" />
            <Card>
              {activeTab === 'overview' && (
                <div className="td-overview" role="tabpanel" aria-label="Overview">
                  <dl className="td-overview-strip" aria-label="Ticket summary">
                    {ticket.service?.label && (
                      <div className="td-overview-stat">
                        <dt>Service</dt>
                        <dd>{ticket.service.label}</dd>
                      </div>
                    )}
                    {checklistTotal > 0 && (
                      <div className="td-overview-stat">
                        <dt>Checklist</dt>
                        <dd>{checklistDone} of {checklistTotal} done</dd>
                      </div>
                    )}
                    <div className="td-overview-stat">
                      <dt>Remaining hours</dt>
                      <dd>{formatHours(remainingHours)}</dd>
                    </div>
                    <div className="td-overview-stat">
                      <dt>Planned window</dt>
                      <dd>{scheduleCount > 0 ? `${scheduleCount} scheduled day${scheduleCount === 1 ? '' : 's'}` : 'Not scheduled yet'}</dd>
                    </div>
                  </dl>
                  <StructuredText text={ticket.description} />
                  <TicketBriefView brief={ticket.brief} related={data.related_tickets} />
                  {waitingLabel && ticket.waiting_since && (
                    <p className="td-waiting-note">
                      Waiting on <strong>{waitingLabel}</strong> since <RelativeTime date={ticket.waiting_since} />
                      {ticket.status_reason && <span className="td-waiting-reason"> · {ticket.status_reason}</span>}
                    </p>
                  )}
                  <div className="td-quick-links">
                    <Button type="button" size="sm" variant="secondary" onClick={() => setTab('messages')}>
                      <Icon name="chat" size={15} /> {isAgencyUser ? 'Open messages' : 'Client conversation'}
                    </Button>
                    {showWorkOrder && (
                      <Button type="button" size="sm" variant="ghost" onClick={() => setTab('workorder')}>
                        Work order
                      </Button>
                    )}
                    {inReview && (
                      <Button type="button" size="sm" variant="secondary" onClick={() => setTab('review')}>
                        Open review
                      </Button>
                    )}
                  </div>
                </div>
              )}

              {activeTab === 'messages' && (
                <div className="td-overview" role="tabpanel" aria-label={isAgencyUser ? 'Messages' : 'Client conversation'}>
                  <AccessBox ticketId={ticket.id} />
                  <TicketComments key={version} ticketId={ticket.id} conversation />
                </div>
              )}

              {activeTab === 'workorder' && (
                <div className="td-overview" role="tabpanel" aria-label="Work order">
                  <WorkOrderBadges summary={ticket.details_summary} />
                  <WorkOrderPanel
                    ghlWork={project.ghl_work !== false}
                    ticket={ticket}
                    projectEmployeeId={ticket.helper ? (ticket.helper.is_you ? user.id : null) : project.employee?.id}
                  />
                  {project.ghl_brief && (
                    <details className="tk-context">
                      <summary>Project brief</summary>
                      <GhlBriefView brief={project.ghl_brief} />
                    </details>
                  )}
                </div>
              )}

              {activeTab === 'review' && (
                <div role="tabpanel" aria-label="Review">
                  <ReviewPanel
                    ghlWork={project.ghl_work !== false}
                    key={version}
                    ticket={ticket}
                    role={user.role}
                    onChanged={refresh}
                  />
                </div>
              )}

              {activeTab === 'files' && (
                <div role="tabpanel" aria-label="Files">
                  <FilesTab
                    ticket={ticket}
                    readOnly={['done', 'cancelled'].includes(ticket.status)}
                    onChanged={() => setVersion((value) => value + 1)}
                  />
                </div>
              )}

              {activeTab === 'time' && (
                <div className="td-time-schedule" role="tabpanel" aria-label="Time and schedule">
                  <TimeTab
                    ticket={ticket}
                    role={user.role}
                    isAssignedEmployee={isAssignedEmployee}
                    version={version}
                    onChanged={refresh}
                  />
                  <section className="td-schedule-section" aria-label="Scheduled days">
                    <h3>Scheduled days</h3>
                    <DayStrip schedule={ticket.schedule} />
                    {scheduleCount > 0 && (
                      <ul className="ticket-schedule-list">
                        {ticket.schedule.map((item) => (
                          <li key={item.work_date}>
                            <span>{formatDate(item.work_date)}</span>
                            <strong>{formatHours(item.hours)}</strong>
                          </li>
                        ))}
                      </ul>
                    )}
                  </section>
                </div>
              )}

              {activeTab === 'activity' && (
                <div role="tabpanel" aria-label="Activity">
                  <TicketActivityPanel key={version} ticket={ticket} role={user.role} onPosted={commentPosted} />
                </div>
              )}
            </Card>
          </div>
        </div>

        <TicketSidebar
          ticket={ticket}
          project={project}
          role={user.role}
          labels={labels}
          projectUrl={projectUrl}
          helping={helping}
          canQuickEdit={canQuickEdit}
          onQuickUpdate={quickUpdate}
          onOpenSchedule={() => setTab('time')}
        />
      </div>

      {packageOpen && (
        <SubmitPackageDialog
          ghlWork={project.ghl_work !== false}
          ticket={ticket}
          onClose={() => setPackageOpen(false)}
          onDone={async () => {
            setPackageOpen(false)
            showToast('Sent for review.')
            await refresh()
          }}
        />
      )}

      {dialogAction && (
        <ActionDialog
          ticket={ticket}
          action={dialogAction}
          onClose={() => setDialogAction(null)}
          onDone={dialogDone}
        />
      )}
    </section>
  )
}
