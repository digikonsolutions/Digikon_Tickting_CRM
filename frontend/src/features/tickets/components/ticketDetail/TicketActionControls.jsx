import { useState } from 'react'
import { authService } from '../../../../auth/authService'
import { Alert, Button, DropdownMenu, FormActions, Modal, Textarea } from '../../../../components/ui'

const COMMENT_PROMPTS = {
  mark_blocked: { title: 'Mark as blocked', question: 'Why is this blocked?' },
  request_client_input: { title: 'Ask the client', question: 'What do you need from the client?' },
  provide_input: { title: 'Reply to your employee', question: 'What is your answer?' },
  request_changes: { title: 'Request changes', question: 'What should change?' },
}

const PRIMARY_ACTIONS = ['approve', 'start', 'restart_work', 'send_to_review', 'provide_input']
const INLINE_MAX = 3

/**
 * Renders server-allowed workflow transition buttons, keeping the primary CTA first
 * and overflowing extra actions into a DropdownMenu when there are more than three.
 */
export function ActionButtons({ actions, busyAction, onRun }) {
  if (!actions?.length) return null
  const hasExplicitPrimary = actions.some((item) => PRIMARY_ACTIONS.includes(item.action))
  const sorted = [...actions].sort((a, b) => {
    const aPrimary = PRIMARY_ACTIONS.includes(a.action) ? 0 : 1
    const bPrimary = PRIMARY_ACTIONS.includes(b.action) ? 0 : 1
    return aPrimary - bPrimary
  })
  const inline = sorted.slice(0, INLINE_MAX)
  const overflow = sorted.slice(INLINE_MAX)

  return (
    <>
      {inline.map((action, index) => {
        const isPrimary = PRIMARY_ACTIONS.includes(action.action) || (index === 0 && !hasExplicitPrimary)
        return (
          <Button
            key={action.action}
            type="button"
            size="sm"
            variant={isPrimary ? 'primary' : 'secondary'}
            loading={busyAction === action.action}
            disabled={Boolean(busyAction)}
            onClick={() => onRun(action)}
          >
            {action.label}
          </Button>
        )
      })}
      {overflow.length > 0 && (
        <DropdownMenu
          label="More ticket actions"
          triggerLabel="More"
          triggerVariant="secondary"
          disabled={Boolean(busyAction)}
          items={overflow.map((action) => ({
            label: action.label,
            onClick: () => onRun(action),
          }))}
        />
      )}
    </>
  )
}

/** Modal dialog for transitions that require a comment or feedback. */
export function ActionDialog({ ticket, action, onClose, onDone }) {
  const prompt = COMMENT_PROMPTS[action.action] ?? { title: action.label, question: 'Add a comment' }
  const [comment, setComment] = useState('')
  const [error, setError] = useState(null)
  const [isSending, setIsSending] = useState(false)

  async function submit(event) {
    event.preventDefault()
    if (!comment.trim() || isSending) return
    setIsSending(true)
    setError(null)
    try {
      if (action.action === 'request_changes') {
        await authService.reviewTicket(ticket.id, { stage: 'agency', decision: 'changes_requested', feedback: comment.trim() })
      } else {
        await authService.transitionTicket(ticket.id, action.action, comment.trim())
      }
      await onDone(action)
    } catch (reason) {
      setError(reason)
      setIsSending(false)
    }
  }

  return (
    <Modal open onClose={() => !isSending && onClose()} title={prompt.title}>
      <form className="ticket-action-form" onSubmit={submit}>
        {error && <Alert variant="error">{error.errors?.comment?.[0] ?? error.message}</Alert>}
        <Textarea
          label={prompt.question}
          rows="4"
          maxLength="10000"
          value={comment}
          onChange={(event) => setComment(event.target.value)}
          disabled={isSending}
          required
        />
        <FormActions
          submitLabel={action.label}
          loadingLabel="Sending…"
          loading={isSending}
          disabled={!comment.trim()}
          disabledReason="Write a short comment first."
          onCancel={onClose}
        />
      </form>
    </Modal>
  )
}
