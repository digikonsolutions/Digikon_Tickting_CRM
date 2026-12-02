import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { useAsync } from '../../../hooks/useAsync'
import { TicketCopilot } from '../components/TicketCopilot'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Alert, Button, Card, CopyButton, EmptyState, LifecyclePriorityBadge, LifecycleStatusBadge, PageHeader, PlainText, PRIORITY_OPTIONS, RelativeTime, Select, Skeleton, SlaIndicator, Tabs, TypeBadge, useToast } from '../../../components/ui'
import { formatDate } from '../../../lib/format'
import { FilesTab } from '../../tickets/components/FilesTab'
import { TimerButton } from '../../time/components/TimerButton'
import { announceTimerChanged, onTimerChanged } from '../../time/timeEvents'
import { RequestCard } from '../components/RequestCard'
import { TicketActivityTab } from '../components/TicketActivityTab'
import { TicketConversation } from '../components/TicketConversation'
import { ConvertModal } from '../components/ConvertModal'
import { QaTab } from '../components/QaTab'
import { QuotePanel } from '../components/QuotePanel'
import { ScopePanel } from '../components/ScopePanel'
import { ApprovalsPanel, RelationsPanel } from '../components/SidePanels'
import { TimeTab } from '../components/TimeTab'
import { NotMine } from '../components/NotMine'
import { AssigneeSuggestion } from '../components/AssigneeSuggestion'
import { TransitionModal } from '../components/TransitionModal'
import '../support.css'

const TABS = [{ id: 'conversation', label: 'Conversation' }, { id: 'internal', label: 'Internal notes' }, { id: 'activity', label: 'Activity' }, { id: 'files', label: 'Files' }, { id: 'time', label: 'Time' }, { id: 'qa', label: 'QA and bug' }]
const FINISHED = ['resolved', 'closed', 'rejected']
const teamName = (team) => team.replaceAll('_', ' ').replace(/^./, (first) => first.toUpperCase())

// A person list that always includes whoever holds the ticket now, so the picker never shows "nobody" by mistake.
const including = (people, current) => (current && !people.some((person) => person.id === current.id) ? [...people, { ...current, capabilities: [] }] : people)

// One ticket for staff: the status control lists only valid next steps, owner and reviewer are pickers for the people
// who route work, and the composer switches between a public reply and an internal note (always starting on public).
export function StaffTicketPage() {
  const { ref } = useParams()
  const { user } = useAuth()
  const { showToast } = useToast()
  const navigate = useNavigate()
  const [tab, setTab] = useState('conversation')
  const [transition, setTransition] = useState(null)
  const [converting, setConverting] = useState(false)
  const [error, setError] = useState(null)
  const load = useCallback(async () => {
    const [ticket, people] = await Promise.all([authService.getStaffTicket(ref), authService.listStaffPeople().catch(() => ({ people: [] }))])
    return { ticket: ticket.ticket, meta: people, copilot: Boolean(ticket.copilot?.available) }
  }, [ref])
  const { data, error: loadError, isLoading, reload } = useAsync(load)
  const ticket = data?.ticket
  const meta = data?.meta
  // A timer can be stopped from the header too, so the button and the logged time follow it.
  useEffect(() => onTimerChanged(reload), [reload])

  if (isLoading && !data) return <section className="page" role="status" aria-label="Loading ticket"><Skeleton variant="row" /><Skeleton variant="card" /></section>
  if (loadError?.status === 404 || (!ticket && !loadError)) return <section className="page"><EmptyState title="Ticket not found" action={<Link className="ui-button ui-button-primary" to="/staff/tickets">Back to the queue</Link>}>We could not find {ref}, or it is not in your queue.</EmptyState></section>
  if (loadError && !ticket) return <section className="page"><Alert variant="error" title="Could not load this ticket">{loadError.message}<div><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div></Alert></section>

  const people = meta?.people ?? []
  const myCapabilities = people.find((person) => person.id === user.id)?.capabilities ?? []
  const has = (...names) => user.role === 'admin' || myCapabilities.some((name) => names.includes(name))
  const canRoute = has('triage', 'delivery_manager')
  const closed = ['closed', 'rejected'].includes(ticket.status)
  const finished = FINISHED.includes(ticket.status)
  const transitions = ticket.allowed_transitions ?? []
  // While we wait for the agency both clocks are paused, which only needs saying once.
  const showResponse = ticket.sla?.response && ticket.sla.response.state !== 'met' && !(ticket.sla.response.state === 'paused' && ticket.sla.resolution?.state === 'paused')

  async function change(call, text) {
    setError(null)
    try {
      await call()
      showToast(text)
      announceTimerChanged() // a change of owner or status can stop a running timer; this also reloads the ticket
    } catch (reason) {
      setError(reason)
    }
  }
  const assign = (patch, text) => change(() => authService.assignStaffTicket(ticket.ref, patch), text)
  const number = (value) => (value ? Number(value) : null)

  return (
    <section className="page sup-ticket">
      <PageHeader eyebrow={<Link to="/staff/tickets">Support queue</Link>} title={ticket.title} subtitle={<span className="sup-detail-head"><span className="sup-ref">{ticket.ref}</span><CopyButton value={ticket.ref} label="Copy ID" /></span>} />

      <div className="sup-summary">
        <div className="sup-detail-head">
          <LifecycleStatusBadge status={ticket.status} label={ticket.status_label} />
          <LifecyclePriorityBadge priority={ticket.priority} label={ticket.priority_label} />
          <TypeBadge label={ticket.type_label ?? 'Project work'} />
          {!finished && showResponse && <SlaIndicator clock={ticket.sla.response} kind="response" />}
          {!finished && ticket.sla?.resolution && <SlaIndicator clock={ticket.sla.resolution} kind="resolution" />}
        </div>
        <dl className="sup-summary-facts">
          <div><dt>Agency</dt><dd>{ticket.agency?.name}</dd></div>
          {ticket.end_client && <div><dt>End client</dt><dd>{ticket.end_client.name}</dd></div>}
          <div><dt>Opened</dt><dd><RelativeTime date={ticket.created_at} />{ticket.submitted_by?.name ? ` by ${ticket.submitted_by.name}` : ''}</dd></div>
          <div><dt>Owner</dt><dd>{ticket.assigned_to?.name ?? 'Nobody yet'}</dd></div>
          {ticket.requested_deadline && <div><dt>Wanted by</dt><dd>{formatDate(ticket.requested_deadline)}</dd></div>}
        </dl>
        {!ticket.is_legacy && (
          <div className="sup-next" role="group" aria-label="Next steps">
            <span className="sup-next-label">Next step</span>
            {transitions.map((item, index) => <Button key={item.to} type="button" size="sm" variant={item.to === 'rejected' ? 'ghost' : index === 0 || item.to === 'resolved' ? 'primary' : 'secondary'} onClick={() => setTransition(item)}>{item.label}</Button>)}
            {ticket.timer && <TimerButton ticket={{ id: ticket.id, key: ticket.ref, status: ticket.status, timer_running: ticket.timer.running }} />}
            {transitions.length === 0 && <span className="ui-field-help">No status changes are available to you right now.</span>}
            {canRoute && !ticket.converted_to && <Button type="button" size="sm" variant="ghost" onClick={() => setConverting(true)}>Convert…</Button>}
            {ticket.can_return && <NotMine ticketRef={ticket.ref} onDone={() => { showToast('Sent back to the administrators.'); navigate('/staff/tickets') }} />}
          </div>
        )}
      </div>

      {ticket.secret_flagged && <Alert variant="warning">Possible password or key in the text. Check before replying.</Alert>}
      {ticket.waiting && <Alert variant="info" title={ticket.waiting.kind === 'agency' ? 'Waiting for the agency' : 'Waiting for a third party'}>{ticket.waiting.reason}{ticket.waiting.follow_up_date && ` Follow up on ${formatDate(ticket.waiting.follow_up_date)}.`}</Alert>}
      <ApiErrorMessage error={error && !error.errors ? error : null} />
      {error?.errors && <Alert variant="error">{Object.values(error.errors).flat()[0]}</Alert>}
      {ticket.is_legacy && <Alert variant="info">This is project work. Open it in the <Link to={`/tickets/${ticket.key}`}>project ticket view</Link> to change its status.</Alert>}

      <div className="sup-detail">
        <div className="sup-main">
          <RequestCard ticket={ticket} />
          <div className="sup-tabs">
            <Tabs tabs={TABS} activeTab={tab} onChange={setTab} label="Ticket sections" />
            <div role="tabpanel" aria-label={TABS.find((item) => item.id === tab).label}>
              {tab === 'conversation' && <TicketConversation key={`c${ticket.id}`} ticket={ticket} audience="staff" recipient={ticket.submitted_by?.name ? `${ticket.submitted_by.name}, ${ticket.agency?.name}` : ticket.agency?.name} closed={closed} onAttach={() => setTab('files')} onPosted={reload} />}
              {tab === 'internal' && <TicketConversation key={`i${ticket.id}`} ticket={ticket} audience="staff" internalOnly closed={closed} />}
              {tab === 'activity' && <TicketActivityTab ticketId={ticket.id} role={user.role} />}
              {tab === 'files' && <FilesTab ticket={ticket} readOnly={closed} allowInternal />}
              {tab === 'qa' && <QaTab key={ticket.id + ticket.status} ticket={ticket} meta={meta} onChanged={reload} />}
              {tab === 'time' && <TimeTab key={`${ticket.id}-${ticket.timer?.running ? 'running' : 'stopped'}-${ticket.status}`} ticket={ticket} closed={closed} />}
            </div>
          </div>
        </div>
        <aside className="sup-side" aria-label="Ticket details">
          {data.copilot && <TicketCopilot ticketRef={ticket.ref} />}
          <Card title="Routing">
            {canRoute ? (
              <div className="sup-fields">
                <Select label="Owner" value={ticket.assigned_to?.id ?? ''} onChange={(event) => assign({ assigned_to_id: number(event.target.value) }, 'Owner changed.')}>
                  <option value="">Unassigned</option>{including(people, ticket.assigned_to).map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
                </Select>
                <Select label="Reviewer" value={ticket.reviewer?.id ?? ''} onChange={(event) => assign({ reviewer_id: number(event.target.value) }, 'Reviewer changed.')}>
                  <option value="">None</option>{including(people.filter((person) => person.capabilities.includes('qa')), ticket.reviewer).map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
                </Select>
                <Select label="Team" value={ticket.assigned_team ?? ''} onChange={(event) => assign({ assigned_team: event.target.value || null }, 'Team changed.')}>
                  <option value="">None</option>{(meta?.teams ?? []).map((team) => <option key={team} value={team}>{teamName(team)}</option>)}
                </Select>
                <Select label="Priority" value={ticket.priority} onChange={(event) => change(() => authService.updateStaffTicket(ticket.ref, { priority: event.target.value }), 'Priority changed.')}>
                  {PRIORITY_OPTIONS.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
                </Select>
                {!finished && !ticket.is_legacy && <AssigneeSuggestion key={ticket.ref} ticket={ticket} onAssign={assign} />}
              </div>
            ) : (
              <dl>
                <div><dt>Owner</dt><dd>{ticket.assigned_to?.name ?? 'Unassigned'}</dd></div>
                <div><dt>Reviewer</dt><dd>{ticket.reviewer?.name ?? 'None'}</dd></div>
                <div><dt>Team</dt><dd>{ticket.assigned_team ? teamName(ticket.assigned_team) : 'None'}</dd></div>
                <p className="ui-field-help">An administrator assigns tickets and changes routing.</p>
              </dl>
            )}
          </Card>
          <Card title="Details">
            <dl>
              {ticket.project && <div><dt>Project</dt><dd>{ticket.project.title}</dd></div>}
              {ticket.service_label && <div><dt>Service</dt><dd>{ticket.service_label}</dd></div>}
              <div><dt>First response</dt><dd>{ticket.first_response_at ? <RelativeTime date={ticket.first_response_at} /> : 'Not yet'}</dd></div>
              {ticket.reopened_count > 0 && <div><dt>Reopened</dt><dd>{ticket.reopened_count} time{ticket.reopened_count === 1 ? '' : 's'}</dd></div>}
              {ticket.resolution && <div><dt>Resolution</dt><dd><PlainText text={ticket.resolution.summary} /></dd></div>}
              {ticket.resolution?.root_cause && <div><dt>Root cause</dt><dd><PlainText text={ticket.resolution.root_cause} /></dd></div>}
              {ticket.feedback && <div><dt>Agency rating</dt><dd>{ticket.feedback.rating} of 5{ticket.feedback.comment ? `: ${ticket.feedback.comment}` : ''}</dd></div>}
            </dl>
          </Card>
          {!ticket.is_legacy && (
            <details className="sup-folded">
              <summary>Scope, quote, approvals and related tickets</summary>
              <ScopePanel key={`${ticket.id}-${ticket.scope_classification}-${ticket.scope_proposal ? 'p' : 'n'}`} ticket={ticket} canDecide={has('delivery_manager')} onChanged={reload} />
              <QuotePanel key={'q' + ticket.id + (ticket.quotes?.length ?? 0)} ticket={ticket} canSend={has('delivery_manager', 'finance')} onChanged={reload} />
              <ApprovalsPanel key={'a' + ticket.id} ticket={ticket} />
              <RelationsPanel key={'r' + ticket.id} ticket={ticket} />
            </details>
          )}
        </aside>
      </div>
      {converting && <ConvertModal ticket={ticket} onClose={() => setConverting(false)} onDone={() => { setConverting(false); reload() }} />}
      {transition && <TransitionModal ticket={ticket} transition={transition} meta={meta} onClose={() => setTransition(null)} onDone={() => { setTransition(null); showToast('Status updated.'); announceTimerChanged() }} />}
    </section>
  )
}
