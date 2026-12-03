import { useState } from 'react'
import { Button, Input, Modal } from '../../../components/ui'
import { openSubtasks } from '../teamTasks'

/** The two status changes that need a word first: what blocks the task, or that subtasks are still open. */
export function StatusModal({ task, status, busy, onConfirm, onClose }) {
  const [reason, setReason] = useState('')
  const isBlocked = status === 'blocked'

  return (
    <Modal open onClose={onClose} title={isBlocked ? 'What is it blocked by?' : 'Subtasks are still open'}>
      <form className="ui-form" onSubmit={(event) => { event.preventDefault(); onConfirm(isBlocked ? { status, blocked_reason: reason.trim() } : { status }) }} noValidate>
        {isBlocked
          ? <Input label="Blocked by" required maxLength={500} value={reason} onChange={(event) => setReason(event.target.value)} />
          : <p>“{task.title}” still has {openSubtasks(task)} open {openSubtasks(task) === 1 ? 'subtask' : 'subtasks'}.</p>}
        <div className="team-actions">
          <Button type="submit" loading={busy} disabled={isBlocked && !reason.trim()}>{isBlocked ? 'Mark blocked' : 'Finish anyway'}</Button>
          <Button type="button" variant="ghost" onClick={onClose}>Cancel</Button>
        </div>
      </form>
    </Modal>
  )
}
