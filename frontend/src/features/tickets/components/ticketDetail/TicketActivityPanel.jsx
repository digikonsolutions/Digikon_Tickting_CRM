import { useCallback, useState } from 'react'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { Alert, Button, CommentForm, Skeleton, Timeline, useToast } from '../../../../components/ui'

/** Cursor-paged ticket activity feed with inline comment/attachment posting. */
export function TicketActivityPanel({ ticket, role, onPosted }) {
  const loadFirst = useCallback(() => authService.getTicketTimeline(ticket.id), [ticket.id])
  const { data, error, isLoading, reload } = useAsync(loadFirst)
  const [more, setMore] = useState({ events: [], cursor: null, isLoading: false, error: null })
  const cursor = more.cursor ?? data?.next_cursor ?? null
  const events = [...(data?.events ?? []), ...more.events]
  const allowInternal = role === 'admin' || role === 'employee'
  const { showToast } = useToast()

  async function loadMore() {
    setMore((current) => ({ ...current, isLoading: true, error: null }))
    try {
      const page = await authService.getTicketTimeline(ticket.id, { cursor })
      setMore((current) => ({
        events: [...current.events, ...page.events],
        cursor: page.next_cursor,
        isLoading: false,
        error: null,
      }))
    } catch (reason) {
      setMore((current) => ({ ...current, isLoading: false, error: reason }))
    }
  }

  const post = useCallback(async (body, { isInternal, files = [] }) => {
    if (files.length) {
      await authService.uploadTicketAttachments(ticket.id, { files, comment: body, isInternal })
    } else {
      const result = await authService.createTicketComment(ticket.id, body, { isInternal })
      if (result?.held) return showToast(result.message)
    }
    await onPosted()
  }, [ticket.id, onPosted, showToast])

  return (
    <div className="td-activity">
      <CommentForm
        onSubmit={post}
        allowInternal={allowInternal}
        allowAttachments={!['done', 'cancelled'].includes(ticket.status)}
        label="Add a comment"
      />
      {error && (
        <Alert variant="error" title="Could not load activity">
          {error.message}
          <div className="ui-comments-retry">
            <Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button>
          </div>
        </Alert>
      )}
      {isLoading && !events.length ? (
        <div role="status" aria-label="Loading activity">
          <Skeleton variant="row" />
          <Skeleton variant="row" />
        </div>
      ) : (
        <Timeline items={events} viewerRole={role} attachmentUrl={authService.attachmentUrl}>
          {cursor && (
            <Button type="button" variant="secondary" size="sm" loading={more.isLoading} onClick={loadMore}>
              Load earlier activity
            </Button>
          )}
        </Timeline>
      )}
      {more.error && <p className="form-error" role="alert">{more.error.message}</p>}
    </div>
  )
}
