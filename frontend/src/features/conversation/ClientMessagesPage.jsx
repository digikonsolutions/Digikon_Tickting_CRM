import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../auth/authService'
import { useAsync } from '../../hooks/useAsync'
import { Alert, Avatar, Button, EmptyState, PageHeader, RelativeTime, Skeleton, useToast } from '../../components/ui'
import { topicLabel } from '../../lib/conversation'
import { TicketComments } from '../comments'
import { AccessBox } from './AccessBox'
import './conversation.css'

const awaiting = (thread) => thread.waiting_on_client && Boolean(thread.topic)

// A held or stopped message, with who wrote it, why it was caught and (for held ones) what to do.
function CaughtMessage({ item, children }) {
  return (
    <li>
      <div className="review-head">
        <Avatar name={item.author} size="sm" />
        <p>
          <strong>{item.author}</strong>{item.from_agency ? ' (agency)' : ''}
          <small><Link to={`/tickets/${item.key}`}>{item.key}</Link> · {item.agency} · <RelativeTime date={item.at} /></small>
        </p>
      </div>
      <blockquote>{item.body}</blockquote>
      <div className="review-foot">
        <div className="review-reasons">{item.reasons.map((reason) => <span key={reason}>{reason}</span>)}</div>
        {children}
      </div>
    </li>
  )
}

function Inbox({ threads }) {
  const [picked, setPicked] = useState(null)
  const current = threads.find((thread) => thread.ticket_id === picked) ?? threads[0]

  if (!current) return <EmptyState title="No messages yet">Conversations appear here once someone writes on a ticket.</EmptyState>

  return (
    <div className="inbox">
      <ul className="inbox-list" aria-label="Conversations">
        {threads.map((thread) => (
          <li key={thread.ticket_id}>
            <button type="button" aria-current={thread === current} onClick={() => setPicked(thread.ticket_id)}>
              <Avatar name={thread.agency} size="sm" />
              <span>
                <span className="inbox-top"><strong>{thread.title}</strong><small><RelativeTime date={thread.at} /></small></span>
                <span className="inbox-sub">{thread.key} · {thread.agency}</span>
                <span className="inbox-excerpt">{thread.author}: {topicLabel(thread.topic) ? `${topicLabel(thread.topic)}. ` : ''}{thread.excerpt}</span>
                {awaiting(thread) && <span className="inbox-tag">Awaiting reply</span>}
              </span>
            </button>
          </li>
        ))}
      </ul>
      <div className="inbox-thread">
        <header>
          <div>
            <h2>{current.title}</h2>
            <p>{current.key} · {current.agency}</p>
          </div>
          <Link className="ui-button ui-button-secondary ui-button-sm" to={`/tickets/${current.key}`}>Open ticket</Link>
        </header>
        <AccessBox key={`access-${current.ticket_id}`} ticketId={current.ticket_id} />
        <TicketComments key={current.ticket_id} ticketId={current.ticket_id} conversation />
      </div>
    </div>
  )
}

// For the admin and account managers: messages waiting for a check, every client conversation, and what was stopped.
export function ClientMessagesPage() {
  const { showToast } = useToast()
  const load = useCallback(() => authService.getClientConversations(), [])
  const { data, error, isLoading, reload } = useAsync(load)
  const [chosen, setChosen] = useState(null)
  const [busy, setBusy] = useState(null)
  const [actionError, setActionError] = useState(null)
  const view = chosen ?? (data?.held.length ? 'held' : 'threads')

  async function decide(item, approve) {
    setBusy(item.id)
    setActionError(null)
    try {
      await authService.decideClientMessage(item.id, approve)
      showToast(approve ? 'Message sent.' : 'Message rejected.')
      await reload()
    } catch (reason) {
      setActionError(reason)
    } finally {
      setBusy(null)
    }
  }

  return (
    <section className="page">
      <PageHeader eyebrow="Clients" title="Client messages" subtitle="Conversations between employees and the agencies you look after." />
      {error && <Alert variant="error">{error.message}</Alert>}
      {actionError && <Alert variant="error">{actionError.message}</Alert>}
      {isLoading && !data && <div role="status" aria-label="Loading messages"><Skeleton variant="card" /></div>}

      {data && (
        <>
          <div className="inbox-views" role="group" aria-label="Show">
            {[
              ['threads', 'Conversations', data.threads.length],
              ['held', 'Waiting for your check', data.held.length],
              ['blocked', 'Stopped', data.blocked.length],
              ['files', 'Files shared', data.files?.length ?? 0],
            ].map(([id, label, count]) => (
              <button key={id} type="button" aria-pressed={view === id} onClick={() => setChosen(id)}><strong>{count}</strong>{label}</button>
            ))}
          </div>

          {view === 'threads' && <Inbox threads={data.threads} />}

          {view === 'held' && (data.held.length === 0 ? <EmptyState title="Nothing to check">Messages that may carry contact details wait here before they are sent.</EmptyState> : (
            <ul className="review-list">
              {data.held.map((item) => (
                <CaughtMessage key={item.id} item={item}>
                  {item.own
                    ? <p className="review-own">Someone else has to check your own message.</p>
                    : (
                      <div className="review-actions">
                        <Button type="button" size="sm" variant="secondary" disabled={busy !== null} onClick={() => decide(item, false)}>Reject</Button>
                        <Button type="button" size="sm" loading={busy === item.id} disabled={busy !== null} onClick={() => decide(item, true)}>Send it</Button>
                      </div>
                    )}
                </CaughtMessage>
              ))}
            </ul>
          ))}

          {view === 'files' && (!data.files?.length ? <EmptyState title="No files yet">Files and links shared on tickets are listed here for a look.</EmptyState> : (
            <ul className="file-list">
              {data.files.map((file) => (
                <li key={file.id}>
                  <div>
                    <a href={file.link ?? authService.attachmentUrl(file.id)} target="_blank" rel="noreferrer">{file.name}</a>
                    <small>{file.author}{file.from_agency ? ' (agency)' : ''} · <Link to={`/tickets/${file.key}`}>{file.key}</Link> · {file.agency} · <RelativeTime date={file.at} /></small>
                  </div>
                </li>
              ))}
            </ul>
          ))}

          {view === 'blocked' && (data.blocked.length === 0 ? <EmptyState title="Nothing stopped">Messages with clear contact details are refused and listed here.</EmptyState> : (
            <ul className="review-list is-stopped">
              {data.blocked.map((item) => <CaughtMessage key={item.id} item={item} />)}
            </ul>
          ))}
        </>
      )}
    </section>
  )
}
