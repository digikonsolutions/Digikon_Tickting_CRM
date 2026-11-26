import { useCallback, useEffect, useRef, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { formatHours, formatShortDate } from '../../../lib/format'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Alert, Button, Card, Modal, PageHeader, Skeleton, Textarea, useToast } from '../../../components/ui'
import { TimelineChip } from '../TimelineChip'
import { TimelineEvents } from '../TimelineEvents'
import { AskedCard } from '../ReviewParts'
import { DayPlanner } from '../DayPlanner'
import { HoursOverview } from '../HoursOverview'
import { TicketHoursEditor } from '../TicketHoursEditor'
import { MAX_REASON, scheduleSummary } from '../scheduleDraft'
import '../timeline.css'

const draftFrom = (data) => ({
  hours: Object.fromEntries(data.days.filter((day) => day.hours > 0).map((day) => [day.date, String(day.hours)])),
  dueDate: data.project.due_date ?? '',
  ticketHours: Object.fromEntries(data.tickets.map((ticket) => [ticket.id, String(ticket.estimated_hours)])),
  note: '',
})
const requesterLabel = (requester) => requester?.role === 'agency_client' ? 'Client' : 'Agency owner'

// The scheduling screen, for administrators only. The project has one total (the sum of its planned days) and each
// ticket has its own hours inside it. Every rule is checked on the server; the warnings here are only a head start.
export function TimelineReviewPage() {
  const { id } = useParams()
  const { showToast } = useToast()
  const load = useCallback(() => authService.getTimeline('admin', id), [id])
  const { data, error, reload } = useAsync(load)
  const [{ source, draft }, setEditor] = useState({ source: null, draft: null })
  const [busy, setBusy] = useState(null)
  const [saveError, setSaveError] = useState(null)
  const [changes, setChanges] = useState(null)
  // What the last save sent: the server names mistakes by position in these lists.
  const [sent, setSent] = useState({ days: [], tickets: [] })
  const started = useRef(false)

  // Fill the editor from the server once, and again after every save. Done while rendering, so the screen never
  // shows fresh data against an empty editor.
  if (data && data !== source) setEditor({ source: data, draft: draftFrom(data) })

  // The first admin to open a pending review becomes its project manager.
  useEffect(() => {
    if (started.current || !data?.timeline.pending) return
    started.current = true
    authService.startTimelineReview(id).then(reload).catch(() => {})
  }, [id, data, reload])

  function edit(change) {
    setEditor((current) => ({ ...current, draft: { ...current.draft, ...change(current.draft) } }))
    setSaveError(null)
  }

  const back = '/admin/timeline-reviews'
  if (error) return <section className="page"><ApiErrorMessage error={error} /><Link to={back}>Back</Link></section>
  if (!data || !draft) return <section className="page"><Skeleton variant="card" /></section>

  const { timeline, project, capacity, tickets } = data
  const summary = scheduleSummary(data, draft)
  const locked = !timeline.can_edit
  const daysLocked = !timeline.can_edit_days
  const errors = saveError?.errors ?? {}
  const messages = [...new Set(Object.values(errors).flat())]
  const dayError = (date) => {
    const index = sent.days.findIndex((entry) => entry.date === date)
    return index >= 0 ? (errors[`days.${index}.hours`]?.[0] ?? errors[`days.${index}.date`]?.[0]) : null
  }
  const ticketError = (ticketId) => {
    const index = sent.tickets.findIndex((entry) => entry.id === ticketId)
    return index >= 0 ? (errors[`tickets.${index}.hours`]?.[0] ?? errors[`tickets.${index}.id`]?.[0]) : null
  }
  const nothingPlanned = project.awaiting_schedule && summary.entries.length === 0

  async function save() {
    const days = summary.daysDirty ? summary.entries : undefined
    setSent({ days: days ?? [], tickets: summary.ticketChanges })
    setBusy('save')
    setSaveError(null)
    try {
      await authService.saveTimeline(id, {
        days,
        dueDate: days && draft.dueDate !== project.due_date ? draft.dueDate : undefined,
        tickets: summary.ticketChanges.length ? summary.ticketChanges : undefined,
        note: draft.note.trim(),
      })
      showToast('Schedule saved.')
      await reload()
      return true
    } catch (reason) {
      setSaveError(reason)
      return false
    } finally {
      setBusy(null)
    }
  }

  async function confirm() {
    if (summary.dirty && !(await save())) return
    setBusy('confirm')
    try {
      await authService.confirmTimeline(id)
      showToast('Timeline confirmed. Everyone has been told.')
      await reload()
    } catch (reason) {
      setSaveError(reason)
    } finally {
      setBusy(null)
    }
  }

  async function requestChanges(message) {
    setBusy('changes')
    try {
      await authService.requestTimelineChanges(id, message)
      showToast('Changes requested. The owner has been told.')
      setChanges(null)
      await reload()
    } catch (reason) {
      setChanges((current) => ({ ...current, error: reason }))
    } finally {
      setBusy(null)
    }
  }

  return (
    <section className="page tl-page sch-page">
      <PageHeader
        eyebrow="Scheduling"
        title={project.title}
        subtitle={`${project.agency.name}${project.client ? ` · ${project.client.name}` : ''} · ${project.employee?.name ?? 'No employee'}`}
        action={<Link className="ui-button ui-button-secondary" to={back}>All reviews</Link>}
      />
      <p className="sch-meta">
        <TimelineChip status={timeline.status} overdue={timeline.overdue} urgent={timeline.urgent} />
        <span>Project manager: <strong>{timeline.project_manager?.name ?? 'Not assigned yet'}</strong></span>
        {timeline.status === 'confirmed'
          ? timeline.confirmed_at && <span>Confirmed {formatShortDate(timeline.confirmed_at)} by {timeline.confirmed_by}</span>
          : <span>Waiting {timeline.age_hours} h</span>}
      </p>

      {timeline.requester && (
        <Alert variant="info" title={`${timeline.requester.is_reply ? 'Reply received from' : 'Timeline requested by'} ${timeline.requester.name}`}>
          <p className="tl-request-context"><strong>{requesterLabel(timeline.requester)}</strong>{timeline.requester.is_reply ? ' sent this timeline back for review.' : ' submitted this timeline for review.'}</p>
          {timeline.requester.note && <p className="tl-request-note">“{timeline.requester.note}”</p>}
        </Alert>
      )}
      {timeline.status === 'changes_requested' && (
        <Alert variant="warning" title="Changes were requested">The owner has been asked to reply. You can still confirm directly if you prefer.</Alert>
      )}

      <details className="sch-asked" open={project.awaiting_schedule || undefined}>
        <summary>What the agency asked for</summary>
        <AskedCard project={project} requester={timeline.requester} attachments={data.attachments} downloadUrl={authService.projectAttachmentUrl} />
      </details>

      <HoursOverview summary={summary} project={project} />

      <Card title="1. Plan the days" description={`The project total is the sum of these days. Up to ${formatHours(capacity.daily_hours)} a day and ${formatHours(capacity.weekly_hours)} a week for ${project.employee?.name ?? 'the employee'}.`}>
        {daysLocked && !locked && <Alert variant="info" className="tl-hours-note">Work has started, so the days are locked. You can still change ticket hours within the total.</Alert>}
        {!daysLocked && timeline.status === 'confirmed' && <Alert variant="info" className="tl-hours-note">This timeline is confirmed. Saving different days sends it back for review.</Alert>}
        <DayPlanner
          days={data.days} hours={draft.hours} dueDate={draft.dueDate} savedDueDate={project.due_date} capacity={capacity} locked={daysLocked} errorFor={dayError}
          onHours={(date, value) => edit((current) => ({ hours: { ...current.hours, [date]: value } }))}
          onDueDate={(value) => edit(() => ({ dueDate: value }))}
        />
      </Card>

      <Card title="2. Ticket hours" description={tickets.length ? 'Give each ticket its own hours. Together they cannot be more than the project total.' : undefined}>
        <TicketHoursEditor summary={summary} locked={locked} errorFor={ticketError} onHours={(ticketId, value) => edit((current) => ({ ticketHours: { ...current.ticketHours, [ticketId]: value } }))} />
      </Card>

      {!locked && (
        <Card title="3. Note and confirm">
          <Textarea
            id="tl-note" rows={3} maxLength={summary.ticketChanges.length ? MAX_REASON : 2000} value={draft.note}
            label={summary.ticketChanges.length ? 'Reason for the changes (required)' : 'Note or reason (optional)'}
            error={errors.note?.[0]}
            onChange={(event) => edit(() => ({ note: event.target.value }))}
            helperText="Shown in the activity thread. The agency can read it."
          />
        </Card>
      )}

      {saveError && (messages.length
        ? <Alert variant="error" title="Nothing was saved">{messages.map((message) => <p key={message} className="sch-message">{message}</p>)}</Alert>
        : <ApiErrorMessage error={saveError} />)}

      {!locked && (
        <div className="sch-bar" role="region" aria-label="Save and confirm">
          <p className="sch-bar-summary">
            <strong>{formatHours(summary.projectTotal)} total</strong>
            <span className={summary.over ? 'tl-warn' : ''}>{summary.over ? `${formatHours(-summary.remaining)} over` : `${formatHours(summary.remaining)} remaining`}</span>
            {summary.blocker ? <small className="tl-warn">{summary.blocker}</small>
              : <small>{summary.dirty ? 'Unsaved changes' : nothingPlanned ? 'Plan the days to confirm' : 'Nothing to save'}</small>}
          </p>
          <div className="sch-bar-actions">
            <Button type="button" variant="secondary" loading={busy === 'save'} loadingText="Saving…" disabled={!summary.dirty || Boolean(summary.blocker) || busy !== null} onClick={save}>Save draft</Button>
            {timeline.can_request_changes && <Button type="button" variant="secondary" disabled={busy !== null} onClick={() => setChanges({ message: '' })}>Request changes</Button>}
            {timeline.can_confirm && <Button type="button" loading={busy === 'confirm'} loadingText="Confirming…" disabled={busy !== null || nothingPlanned || (summary.dirty && Boolean(summary.blocker))} onClick={confirm}>Confirm timeline</Button>}
          </div>
        </div>
      )}

      <Card title="Activity"><TimelineEvents events={data.events} /></Card>

      <Modal open={Boolean(changes)} onClose={() => busy === null && setChanges(null)} title="Request changes"
        footer={<><Button type="button" variant="secondary" onClick={() => setChanges(null)}>Cancel</Button><Button type="button" loading={busy === 'changes'} loadingText="Sending…" disabled={(changes?.message ?? '').trim().length < 3} onClick={() => requestChanges(changes.message.trim())}>Send to owner</Button></>}>
        <ApiErrorMessage error={changes?.error} />
        <Textarea id="tl-changes" label="What should change?" rows={5} maxLength={2000} required value={changes?.message ?? ''} onChange={(event) => setChanges((current) => ({ ...current, message: event.target.value }))} helperText="The owner is emailed this message and can reply." />
      </Modal>
    </section>
  )
}
