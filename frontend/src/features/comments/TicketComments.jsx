import { useCallback, useState } from 'react'
import { useAuth } from '../../auth/useAuth'
import { authService } from '../../auth/authService'
import { useAsync } from '../../hooks/useAsync'
import { CommentForm, CommentThread, useToast } from '../../components/ui'
import { Conversation } from '../conversation/Conversation'

// Loads a ticket's comment thread and lets the viewer reply. Mount it only when the thread is
// visible (an opened drawer or expanded card) and key it by ticket id so state resets per ticket.
// New comments are appended locally instead of refetching the whole thread.
// With `conversation`, it is the thread shared with the client: no internal notes, and shown as a chat.
export function TicketComments({ ticketId, onPosted, conversation = false }) {
  const { user } = useAuth()
  const { showToast } = useToast()
  const [added, setAdded] = useState([])
  const load = useCallback(() => authService.listTicketComments(ticketId), [ticketId])
  const { data, error, isLoading, reload } = useAsync(load)

  const loaded = data?.comments ?? []
  const loadedIds = new Set(loaded.map((comment) => comment.id))
  const all = [...loaded, ...added.filter((comment) => !loadedIds.has(comment.id))]
  const comments = conversation ? all.filter((comment) => !comment.is_internal) : all

  // Resolves to true when the account manager has to check the message first.
  const post = useCallback(async (body, { isInternal = false, topic = '' } = {}) => {
    const result = await authService.createTicketComment(ticketId, body, { isInternal, topic })
    if (result.held) {
      showToast(result.message)
      return true
    }
    setAdded((current) => [...current, result.comment])
    showToast(conversation ? 'Message sent.' : 'Comment posted.')
    onPosted?.(result.comment)
    return false
  }, [ticketId, conversation, onPosted, showToast])

  if (conversation) {
    return (
      <Conversation
        comments={comments}
        isLoading={isLoading}
        error={error && !comments.length ? error : null}
        onRetry={reload}
        viewer={user}
        onSend={(body, topic) => post(body, { topic })}
      />
    )
  }

  return (
    <div className="ticket-comments">
      <CommentThread
        comments={comments}
        isLoading={isLoading}
        error={error && !comments.length ? error : null}
        onRetry={reload}
        currentUserId={user?.id}
      />
      <CommentForm onSubmit={post} allowInternal={user?.role === 'admin' || user?.role === 'employee'} />
    </div>
  )
}
