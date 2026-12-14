import { useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, Card, DueText, Modal, PriorityBadge, Textarea, useToast } from '../../../components/ui'
import { taskLink } from '../teamTasks'

/** Tasks that wait for a department lead or the admin: approve them, or send them back with a word about what to change. */
export function ReviewQueue({ tasks, onChanged }) {
  const { showToast } = useToast()
  const [sending, setSending] = useState(null)
  const [finishing, setFinishing] = useState(null)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  if (tasks.length === 0) return null

  async function run(action, done) {
    setBusy(true)
    setFailure(null)
    try {
      await action()
      showToast(done)
      setSending(null)
      setFinishing(null)
      setNote('')
      onChanged()
    } catch (reason) {
      setFailure(reason)
    } finally {
      setBusy(false)
    }
  }

  const approve = (task) => run(() => authService.updateTeamTask(task.id, { status: 'done' }), `“${task.title}” approved.`)
  // Like everywhere else, finishing a task with open subtasks needs a second look first.
  const askApprove = (task) => (openCount(task) > 0 ? setFinishing(task) : approve(task))
  const sendBack = (task) => run(async () => {
    await authService.updateTeamTask(task.id, { status: 'in_progress' })
    await authService.addTeamComment(task.id, `Sent back for changes: ${note.trim()}`)
  }, `“${task.title}” sent back.`)

  return (
    <Card title={`Waiting for my review (${tasks.length})`}>
      <ApiErrorMessage error={sending || finishing ? null : failure} />
      <ul className="team-rows">
        {tasks.map((task) => (
          <li key={task.id}>
            <div>
              <Link className="team-title" to={taskLink(task.space.id, task.id)}>{task.title}</Link>
              <span className="team-meta">{[task.space.name, task.list_name, task.assignees.length ? task.assignees.map((who) => who.name).join(', ') : 'Nobody assigned'].join(' · ')}</span>
              {openCount(task) > 0 && <span className="team-meta">{openCount(task)} {openCount(task) === 1 ? 'subtask is' : 'subtasks are'} still open</span>}
            </div>
            <div className="team-actions">
              <PriorityBadge priority={task.priority} />
              {task.due_date && <DueText dueDate={task.due_date} status={task.status} />}
              <Link className="ui-button ui-button-primary ui-button-sm" to={taskLink(task.space.id, task.id)} aria-label={`Review ${task.title}`}>Review</Link>
              <Button type="button" size="sm" variant="secondary" disabled={busy} aria-label={`Approve ${task.title}`} onClick={() => askApprove(task)}>Approve</Button>
              <Button type="button" size="sm" variant="secondary" disabled={busy} aria-label={`Send back ${task.title}`} onClick={() => { setFailure(null); setSending(task) }}>Send back</Button>
            </div>
          </li>
        ))}
      </ul>
      {finishing && (
        <Modal open onClose={() => setFinishing(null)} title="Subtasks are still open">
          <p>“{finishing.title}” still has {openCount(finishing)} open {openCount(finishing) === 1 ? 'subtask' : 'subtasks'}. Approving it finishes the task anyway.</p>
          <ApiErrorMessage error={failure} />
          <div className="team-actions">
            <Button type="button" loading={busy} onClick={() => approve(finishing)}>Approve anyway</Button>
            <Button type="button" variant="ghost" onClick={() => setFinishing(null)}>Cancel</Button>
          </div>
        </Modal>
      )}
      {sending && (
        <Modal open onClose={() => { setSending(null); setNote('') }} title="Send it back">
          <form className="ui-form" onSubmit={(event) => { event.preventDefault(); sendBack(sending) }} noValidate>
            <p>“{sending.title}” goes back to In progress. Your note is added as a comment.</p>
            <Textarea label="What should change?" required rows={3} maxLength={2000} value={note} onChange={(event) => setNote(event.target.value)} />
            <ApiErrorMessage error={failure} />
            <div className="team-actions">
              <Button type="submit" loading={busy} disabled={!note.trim()}>Send back</Button>
              <Button type="button" variant="ghost" onClick={() => { setSending(null); setNote('') }}>Cancel</Button>
            </div>
          </form>
        </Modal>
      )}
    </Card>
  )
}

const openCount = (task) => task.subtasks_total - task.subtasks_done
