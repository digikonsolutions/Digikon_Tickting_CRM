import { useCallback, useState } from 'react'
import { authService } from '../../auth/authService'
import { Alert, Button, PageHeader, Spinner } from '../../components/ui'
import { useAsync } from '../../hooks/useAsync'
import { DeskConversation } from './DeskConversation'
import { usePolling } from './usePolling'

/** A client's conversation with their agency. While the team is away an automated assistant replies. */
export function ClientDesk() {
  const load = useCallback(() => authService.getDesk(), [])
  const { data, error, reload } = useAsync(load)
  // What sending returned, until the next load brings something newer.
  const [sent, setSent] = useState(null)
  const desk = sent && sent.after === data ? sent.desk : data

  usePolling(reload)

  if (!desk) {
    return (
      <section className="page">
        <PageHeader title="Messages" />
        {error ? <Alert variant="error">Could not load your messages. <Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></Alert> : <Spinner label="Loading your messages" />}
      </section>
    )
  }

  return (
    <section className="page desk-page">
      <PageHeader title="Messages" subtitle={`Write to ${desk.team}.`} />
      {!desk.enabled && <Alert variant="info">{desk.team} has not switched on messages yet.</Alert>}
      {desk.enabled && (
        <Alert variant={desk.away ? 'warning' : 'info'} title={desk.away ? `${desk.team} is away` : `${desk.team} is available`}>
          {desk.away
            ? 'An automated assistant replies now. It is not a person: it shows your work and saves messages for the team.'
            : 'Your message goes to the team, and they reply here.'}
        </Alert>
      )}
      {(desk.enabled || desk.messages.length > 0) && (
        <>
          <DeskConversation
            messages={desk.messages}
            me="client"
            label="Your message"
            placeholder="Write your message"
            emptyText="No messages yet."
            suggestions={desk.away ? desk.starters : []}
            onSend={desk.enabled ? async (text) => setSent({ after: data, desk: await authService.sendDeskMessage(text) }) : null}
          />
          <p className="desk-note">{desk.team} can read this conversation. Messages are kept for {desk.retention_days} days. Do not send passwords.</p>
        </>
      )}
    </section>
  )
}
