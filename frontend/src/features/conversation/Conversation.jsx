import { useEffect, useRef, useState } from 'react'
import { ROLE_LABELS } from '../../auth/roles'
import { Alert, Avatar, Button, Icon, PlainText, Skeleton } from '../../components/ui'
import { CONVERSATION_RULE, MESSAGE_TOPICS, topicLabel } from '../../lib/conversation'
import { formatDate, formatDateTime } from '../../lib/format'
import './conversation.css'

const AGENCY_ROLES = ['agency_owner', 'agency_member', 'agency_client', 'client']
const GROUP_MS = 5 * 60 * 1000

const fromAgency = (role) => AGENCY_ROLES.includes(role)
const authorKey = (author) => `${author?.id ?? author?.name}:${author?.role}`

function dayLabel(value) {
  const date = new Date(value)
  const today = new Date()
  const yesterday = new Date(today.getFullYear(), today.getMonth(), today.getDate() - 1)
  if (date.toDateString() === today.toDateString()) return 'Today'
  if (date.toDateString() === yesterday.toDateString()) return 'Yesterday'
  return formatDate(value)
}

const timeOf = (value) => new Date(value).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })

// An agency reader is told who is on their side of the table without our internal role names.
function roleLabel(role, viewerIsAgency) {
  if (viewerIsAgency && !fromAgency(role)) return role === 'support' ? 'Support' : 'Your team'
  if (role === 'client') return 'Client'
  return ROLE_LABELS[role] ?? null
}

function Messages({ comments, pending, viewer }) {
  const viewerIsAgency = fromAgency(viewer?.role)
  const end = useRef(null)
  const count = comments.length + pending.length

  useEffect(() => {
    const box = end.current?.parentElement
    if (box) box.scrollTop = box.scrollHeight
  }, [count])

  return (
    <ol className="chat-list" aria-label="Messages">
      {comments.map((comment, index) => {
        const author = comment.user ?? {}
        const own = viewer?.id !== undefined && String(author.id) === String(viewer.id)
        // Each side of the conversation keeps to its own edge, whoever is reading.
        const mine = fromAgency(author.role) === viewerIsAgency
        const day = dayLabel(comment.created_at)
        const key = authorKey(author)
        const before = comments[index - 1]
        const startsDay = !before || dayLabel(before.created_at) !== day
        // A run of quick messages from one person shows their name once.
        const grouped = !startsDay && authorKey(before.user) === key && !comment.topic && new Date(comment.created_at) - new Date(before.created_at) < GROUP_MS
        const role = roleLabel(author.role, viewerIsAgency)

        return (
          <li key={comment.id} className={`chat-item${mine ? ' is-mine' : ''}${grouped ? ' is-grouped' : ''}`}>
            {startsDay && <p className="chat-day"><span>{day}</span></p>}
            <div className="chat-row">
              <span className="chat-avatar" aria-hidden="true">{!grouped && <Avatar name={author.name} size="sm" />}</span>
              <div className="chat-content">
                {!grouped && (
                  <p className="chat-meta">
                    <strong>{own ? 'You' : (author.name ?? 'Deleted user')}</strong>
                    {!own && role && <span>{role}</span>}
                  </p>
                )}
                <div className="chat-bubble">
                  {topicLabel(comment.topic) && <span className="chat-topic">{topicLabel(comment.topic)}</span>}
                  <PlainText className="chat-text" text={comment.body} />
                  <time dateTime={comment.created_at} title={formatDateTime(comment.created_at)}>{timeOf(comment.created_at)}</time>
                </div>
              </div>
            </div>
          </li>
        )
      })}
      {pending.map((item, index) => (
        <li key={`pending-${index}`} className="chat-item is-mine is-pending">
          <div className="chat-row">
            <span className="chat-avatar" aria-hidden="true" />
            <div className="chat-content">
              <div className="chat-bubble">
                <PlainText className="chat-text" text={item} />
                <span className="chat-pending"><Icon name="clock" size={13} /> Waiting for a check, not sent yet</span>
              </div>
            </div>
          </div>
        </li>
      ))}
      <li ref={end} aria-hidden="true" />
    </ol>
  )
}

// `onSend(body, topic)` resolves to true when the message is being held; it throws to show an error.
function Composer({ onSend, canChooseReason }) {
  const [body, setBody] = useState('')
  const [topic, setTopic] = useState('')
  const [error, setError] = useState(null)
  const [isSending, setIsSending] = useState(false)
  const canSend = Boolean(body.trim()) && !isSending

  async function send() {
    if (!canSend) return
    setIsSending(true)
    setError(null)
    try {
      await onSend(body.trim(), topic)
      setBody('')
      setTopic('')
    } catch (reason) {
      setError(reason)
    } finally {
      setIsSending(false)
    }
  }

  return (
    <form className="chat-composer" onSubmit={(event) => { event.preventDefault(); send() }}>
      {canChooseReason && (
        <div className="chat-reasons" role="group" aria-label="Reason (optional)">
          {MESSAGE_TOPICS.map((item) => (
            <button key={item.value} type="button" aria-pressed={topic === item.value} onClick={() => setTopic(topic === item.value ? '' : item.value)}>
              {item.label}
            </button>
          ))}
        </div>
      )}
      <div className={`chat-box${error ? ' is-invalid' : ''}`}>
        <textarea
          aria-label="Your message"
          aria-invalid={Boolean(error)}
          placeholder="Write your message…"
          rows="3"
          maxLength="10000"
          value={body}
          disabled={isSending}
          onChange={(event) => { setBody(event.target.value); setError(null) }}
          onKeyDown={(event) => {
            if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
              event.preventDefault()
              send()
            }
          }}
        />
        <div className="chat-box-foot">
          <small>Ctrl+Enter to send</small>
          <Button type="submit" size="sm" disabled={!canSend} loading={isSending} loadingText="Sending…">
            Send message <Icon name="arrow" size={15} />
          </Button>
        </div>
      </div>
      {error && <p className="chat-error" role="alert"><Icon name="alert" size={15} /> {error.errors?.body?.[0] ?? error.message ?? 'Could not send the message.'}</p>}
    </form>
  )
}

export function Conversation({ comments, isLoading, error, onRetry, viewer, onSend }) {
  const [pending, setPending] = useState([])

  async function send(body, topic) {
    const held = await onSend(body, topic)
    if (held) setPending((current) => [...current, body])
  }

  return (
    <div className="chat">
      <p className="chat-guard">
        <Icon name="shield" size={18} />
        <span><strong>Protected conversation</strong>{viewer?.role === 'admin' ? 'Contact details are blocked for employees and agencies.' : CONVERSATION_RULE}</span>
      </p>
      {error && (
        <Alert variant="error" title="Could not load messages">
          {error.message}
          <div className="ui-comments-retry"><Button type="button" size="sm" variant="secondary" onClick={onRetry}>Try again</Button></div>
        </Alert>
      )}
      {isLoading && !comments.length && <div role="status" aria-label="Loading messages"><Skeleton variant="row" /><Skeleton variant="row" /></div>}
      {!isLoading && !error && !comments.length && !pending.length
        ? (
          <div className="chat-empty">
            <Icon name="chat" size={28} />
            <p><strong>No messages yet</strong>Start the conversation below.</p>
          </div>
        )
        : <Messages comments={comments} pending={pending} viewer={viewer} />}
      <Composer onSend={send} canChooseReason={viewer?.role === 'employee'} />
    </div>
  )
}
