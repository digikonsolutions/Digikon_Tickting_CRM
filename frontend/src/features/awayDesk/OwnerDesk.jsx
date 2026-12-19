import { useCallback, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { authService, getErrorMessage } from '../../auth/authService'
import { Alert, Badge, Button, Card, PageHeader, Spinner } from '../../components/ui'
import { useAsync } from '../../hooks/useAsync'
import { AskSupportModal } from './AskSupportModal'
import { DeskConversation } from './DeskConversation'
import { DeskSettings } from './DeskSettings'
import { usePolling } from './usePolling'

function Report({ report }) {
  const items = [
    ['Waiting for you', report.waiting], ['Urgent', report.urgent], ['Client messages, 24 h', report.messages_24h], ['Answered by assistant, 24 h', report.answered_24h],
  ]
  return (
    <dl className="desk-report">
      {items.map(([label, value]) => (
        <div key={label} className={label === 'Urgent' && value > 0 ? 'is-urgent' : undefined}><dt>{label}</dt><dd>{value}</dd></div>
      ))}
    </dl>
  )
}

function Thread({ id, onChanged }) {
  const load = useCallback(() => authService.getDeskThread(id), [id])
  const { data, error, reload } = useAsync(load)
  const [changed, setChanged] = useState(null)
  const [failed, setFailed] = useState(null)
  const [asking, setAsking] = useState(false)
  const shown = changed && changed.after === data ? changed.view : data

  usePolling(reload)

  // While another conversation's data is still held, show loading rather than the wrong messages.
  if (!shown || shown.thread.id !== id) return error ? <Alert variant="error">Could not load this conversation.</Alert> : <Spinner label="Loading the conversation" />

  const { thread, messages } = shown
  const apply = async (view) => {
    setChanged({ after: data, view })
    await onChanged()
  }
  const HANDOVER = { owner: 'Waiting for you', support: 'Waiting for support', answered: 'Support has answered' }
  const canAskSupport = thread.handover !== 'support'

  async function finish() {
    setFailed(null)
    try {
      await apply(await authService.finishDeskThread(id))
    } catch (reason) {
      setFailed(getErrorMessage(reason))
    }
  }

  return (
    <Card title={thread.client} description={thread.bot_quiet_until ? 'You replied, so the assistant stays quiet here for now.' : undefined}>
      <div className="desk-thread-body">
        <div className="desk-thread-actions">
          {HANDOVER[thread.handover] && <Badge variant={thread.handover === 'answered' ? 'green' : 'warning'}>{HANDOVER[thread.handover]}</Badge>}
          {thread.support && <Link to={thread.support.link}>Support ticket {thread.support.ref}</Link>}
          {(thread.needs_owner || thread.bot_quiet_until) && <Button type="button" size="sm" variant="secondary" onClick={finish}>Mark as done</Button>}
          {canAskSupport && <Button type="button" size="sm" variant="secondary" onClick={() => setAsking(true)}>Ask support about this</Button>}
        </div>
        {asking && (
          <AskSupportModal
            threadId={id}
            onClose={() => setAsking(false)}
            onSent={async (result) => { setAsking(false); await apply({ thread: result.thread, messages: result.messages, suggest: result.suggest }) }}
          />
        )}
        {failed && <Alert variant="error">{failed}</Alert>}
        <DeskConversation
          key={id}
          messages={messages}
          me="owner"
          label={`Reply to ${thread.client}`}
          placeholder="Write your reply"
          emptyText="No messages."
          onSend={async (text) => apply(await authService.replyDeskThread(id, text))}
          suggestReply={shown.suggest?.available ? () => authService.suggestDeskReply(id) : undefined}
        />
      </div>
    </Card>
  )
}

/** The owner's away desk: the morning report, conversations (urgent first), replies and the away settings. */
export function OwnerDesk() {
  const load = useCallback(() => authService.getDeskInbox(), [])
  const { data, error, reload } = useAsync(load)
  const [params, setParams] = useSearchParams()
  const selected = Number(params.get('thread')) || null

  usePolling(reload)

  if (!data) {
    return (
      <section className="page">
        <PageHeader eyebrow="Client conversations" title="Messages" />
        {error ? <Alert variant="error">Could not load your messages. <Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></Alert> : <Spinner label="Loading messages" />}
      </section>
    )
  }

  const { settings, report, threads } = data

  return (
    <section className="page desk-page">
      <PageHeader
        eyebrow="Client conversations"
        title="Messages"
        subtitle={!settings.enabled ? 'Client messages are switched off.' : settings.away ? 'You are away now: the assistant replies to clients.' : 'You are available now: messages wait for you.'}
      />
      <Report report={report} />
      <div className="desk-columns">
        <Card title="Conversations">
          {threads.length === 0 ? <p className="desk-note">No client has written yet.</p> : (
            <ul className="desk-threads">
              {threads.map((thread) => (
                <li key={thread.id}>
                  <button type="button" className={selected === thread.id ? 'is-open' : undefined} aria-current={selected === thread.id ? 'true' : undefined} onClick={() => setParams({ thread: String(thread.id) })}>
                    <span className="desk-thread-head">
                      <strong>{thread.client}</strong>
                      {thread.urgent ? <Badge variant="danger">Urgent</Badge> : thread.needs_owner ? <Badge variant="warning">Waiting</Badge> : null}
                    </span>
                    <span className="desk-thread-text">{thread.last_text}</span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </Card>
        {selected ? <Thread id={selected} onChanged={reload} /> : <Card><p className="desk-note">Choose a conversation to read and reply.</p></Card>}
      </div>
      <DeskSettings settings={settings} onSaved={reload} />
    </section>
  )
}
