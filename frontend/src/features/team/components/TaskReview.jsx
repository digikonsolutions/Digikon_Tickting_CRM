import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, Input, RelativeTime, Textarea, useToast } from '../../../components/ui'
import { announceTimerChanged } from '../../time/timeEvents'
import { formatSize, openSubtasks } from '../teamTasks'
import '../teamReview.css'

const REASONS = ['Design', 'Content', 'Not working', 'Something missing', 'Other']
const CHANGES_ASKED = 'Changes requested'

const lines = (text) => (text ?? '').split('\n').map((line) => line.replace(/^\s*[-*•]\s*/, '').trim()).filter(Boolean)
const toReview = (event) => event.action === 'changed' && event.changes.some((change) => change.field === 'Status' && change.to === 'In review')
const hoursOf = (minutes) => `${Math.round((minutes / 60) * 10) / 10} h`

/** Whether this person is the one to decide on a task in review: its reviewer, or someone who leads and is not doing it. */
function decides(task, userId) {
  if (task.permissions.approve === false || !task.permissions.change_status) return false
  return task.permissions.set_reviewer || task.reviewer?.id === userId || !task.assignees.some((person) => person.id === userId)
}

/**
 * The review step of a task. For the person doing it: hand it in, and see what to change when it comes back. For the
 * reviewer: everything needed to decide, in one place, then approve or ask for changes.
 */
export function TaskReview({ task, userId, closed, onChanged }) {
  if (closed) return null
  if (task.status === 'in_review') {
    return decides(task, userId)
      ? <Decision task={task} onChanged={onChanged} />
      : <p className="trev-wait" role="status">Waiting for {task.reviewer?.name ?? 'the department lead'} to review this.</p>
  }
  const mine = task.assignees.some((person) => person.id === userId)
  if (!mine || !task.permissions.change_status || !['todo', 'in_progress'].includes(task.status)) return null
  return <HandIn task={task} onChanged={onChanged} />
}

function useAction(onChanged) {
  const { showToast } = useToast()
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  async function run(action, done) {
    setBusy(true)
    setFailure(null)
    try {
      await action()
      showToast(done)
      announceTimerChanged()
      onChanged()
    } catch (reason) {
      setFailure(reason)
    } finally {
      setBusy(false)
    }
  }
  return { busy, failure, run }
}

function HandIn({ task, onChanged }) {
  const { busy, failure, run } = useAction(onChanged)
  const [note, setNote] = useState('')
  const asked = [...(task.comments ?? [])].reverse().find((comment) => comment.body.startsWith(CHANGES_ASKED))
  const unticked = (task.checklist ?? []).filter((item) => !item.done).length

  const submit = () => run(async () => {
    if (note.trim()) await authService.addTeamComment(task.id, `Handed in for review: ${note.trim()}`)
    await authService.updateTeamTask(task.id, { status: 'in_review' })
  }, 'Sent for review.')

  return (
    <section className="trev trev-handin" aria-label="Hand in for review">
      {asked && (
        <div className="trev-asked">
          <b>{asked.author ?? 'Your reviewer'} asked for changes</b>
          <p>{asked.body}</p>
        </div>
      )}
      <h3>Finished? Send it for review</h3>
      {unticked > 0 && <p className="trev-warn">{unticked} checklist {unticked === 1 ? 'step is' : 'steps are'} not ticked yet.</p>}
      <Textarea label="What did you do?" rows={2} maxLength={2000} placeholder="Where to find the work, and anything to look at (optional)" value={note} onChange={(event) => setNote(event.target.value)} />
      <ApiErrorMessage error={failure} />
      <div className="team-actions"><Button type="button" loading={busy} onClick={submit}>Send for review</Button></div>
    </section>
  )
}

function Decision({ task, onChanged }) {
  const { busy, failure, run } = useAction(onChanged)
  const [met, setMet] = useState({})
  const [asking, setAsking] = useState(false)
  const [reasons, setReasons] = useState([])
  const [note, setNote] = useState('')
  const [due, setDue] = useState('')
  const [confirming, setConfirming] = useState(false)

  const history = [...(task.history ?? [])].sort((a, b) => a.at.localeCompare(b.at))
  const handIns = history.filter(toReview)
  const submitted = handIns.at(-1)
  const criteria = lines(task.acceptance_criteria)
  const checklist = task.checklist ?? []
  const files = task.files ?? []
  const comments = task.comments ?? []
  const changes = history.filter((event) => event.action !== 'created').reverse()
  const open = openSubtasks(task)
  const late = Boolean(task.due_date && submitted && submitted.at.slice(0, 10) > task.due_date)
  const over = Boolean(task.estimate_hours && task.logged_minutes > task.estimate_hours * 60)
  const notMet = criteria.filter((_, index) => !met[index]).length

  const facts = [
    ['Due', task.due_date ? (late ? `${task.due_date}, handed in late` : `${task.due_date}, on time`) : 'No date', late],
    ['Time spent', `${hoursOf(task.logged_minutes ?? 0)}${task.estimate_hours ? ` of ${task.estimate_hours} h planned` : ''}`, over],
    ['Checklist', checklist.length ? `${checklist.filter((item) => item.done).length} of ${checklist.length} done` : 'None', checklist.some((item) => !item.done)],
    ['Subtasks', task.subtasks_total ? `${task.subtasks_done} of ${task.subtasks_total} done` : 'None', open > 0],
    ['Files', files.length ? `${files.length} attached` : 'None attached', false],
    ['Times sent back', String(Math.max(0, handIns.length - 1)), handIns.length > 1],
  ]

  const approve = () => {
    if (open > 0 && !confirming) return setConfirming(true)
    return run(() => authService.updateTeamTask(task.id, { status: 'done' }), 'Approved. The task is done.')
  }
  const sendBack = () => run(async () => {
    await authService.addTeamComment(task.id, `${CHANGES_ASKED}${reasons.length ? ` (${reasons.join(', ')})` : ''}: ${note.trim()}`)
    await authService.updateTeamTask(task.id, { status: 'in_progress', ...(due ? { due_date: due } : {}) })
  }, 'Sent back with your changes.')

  return (
    <section className="trev" aria-label="Review this task">
      <header className="trev-head">
        <h3>Ready for your review</h3>
        <p>
          {task.assignees.map((person) => person.name).join(', ') || 'Nobody'}
          {submitted && <> · handed in <RelativeTime date={submitted.at} /></>}
          {handIns.length > 1 && <> · round {handIns.length}</>}
        </p>
      </header>

      <dl className="trev-facts">
        {facts.map(([label, value, warn]) => <div key={label} className={warn ? 'is-warn' : ''}><dt>{label}</dt><dd>{value}</dd></div>)}
      </dl>

      <div className="trev-block">
        <h4>What was asked</h4>
        <p className="trev-text">{task.description || 'No description was written.'}</p>
      </div>

      {criteria.length > 0 && (
        <fieldset className="trev-block">
          <legend>Check each point</legend>
          {criteria.map((text, index) => (
            <label key={text} className="trev-tick"><input type="checkbox" checked={Boolean(met[index])} onChange={(event) => setMet({ ...met, [index]: event.target.checked })} /> {text}</label>
          ))}
        </fieldset>
      )}

      {checklist.length > 0 && (
        <div className="trev-block">
          <h4>Their checklist</h4>
          <ul className="trev-list">{checklist.map((item) => <li key={item.id} className={item.done ? 'is-yes' : 'is-no'}>{item.done ? '✓' : '○'} {item.title}</li>)}</ul>
        </div>
      )}

      {files.length > 0 && (
        <div className="trev-block">
          <h4>Files to check</h4>
          <ul className="trev-list">{files.map((file) => <li key={file.id}><a href={authService.teamFileUrl(file.id)}>{file.name}</a> <small>{formatSize(file.size_bytes)}{file.uploaded_by && ` · ${file.uploaded_by}`}</small></li>)}</ul>
        </div>
      )}

      {comments.length > 0 && (
        <div className="trev-block">
          <h4>Latest notes</h4>
          <ul className="trev-list">{comments.slice(-3).map((comment) => <li key={comment.id}><b>{comment.author ?? 'Someone'}:</b> {comment.body}</li>)}</ul>
        </div>
      )}

      {changes.length > 0 && (
        <details className="trev-block">
          <summary>What changed since it was created ({changes.length})</summary>
          <ul className="trev-list">
            {changes.map((event) => (
              <li key={event.id}>
                <b>{event.actor ?? 'Someone'}</b> <RelativeTime date={event.at} />
                {': '}
                {event.changes.map((change) => ('from' in change || 'to' in change ? `${change.field} ${change.from ?? 'none'} → ${change.to ?? 'none'}` : `${change.field} changed`)).join(', ') || 'made changes'}
              </li>
            ))}
          </ul>
        </details>
      )}

      <ApiErrorMessage error={failure} />
      {confirming && <p className="trev-warn" role="status">{open} {open === 1 ? 'subtask is' : 'subtasks are'} still open. Press Approve again to finish it anyway.</p>}
      {!asking ? (
        <div className="trev-decide">
          <button type="button" className="trev-approve" disabled={busy} onClick={approve}>✓ Approve task</button>
          <button type="button" className="trev-change" disabled={busy} onClick={() => setAsking(true)}>↺ Request changes</button>
          {notMet > 0 && <small>{notMet} {notMet === 1 ? 'point is' : 'points are'} not ticked.</small>}
        </div>
      ) : (
        <div className="trev-block trev-changes">
          <h4>What needs to change?</h4>
          <div className="trev-chips" role="group" aria-label="Kind of change">
            {REASONS.map((reason) => (
              <button key={reason} type="button" aria-pressed={reasons.includes(reason)} className={reasons.includes(reason) ? 'is-picked' : ''}
                onClick={() => setReasons(reasons.includes(reason) ? reasons.filter((item) => item !== reason) : [...reasons, reason])}>{reason}</button>
            ))}
          </div>
          <Textarea label="Tell them exactly what to change" required rows={3} maxLength={2000} value={note} onChange={(event) => setNote(event.target.value)} />
          <Input label="New due date (optional)" type="date" value={due} onChange={(event) => setDue(event.target.value)} />
          <div className="team-actions">
            <Button type="button" loading={busy} disabled={!note.trim()} onClick={sendBack}>Send back</Button>
            <Button type="button" variant="ghost" disabled={busy} onClick={() => setAsking(false)}>Cancel</Button>
          </div>
        </div>
      )}
    </section>
  )
}
