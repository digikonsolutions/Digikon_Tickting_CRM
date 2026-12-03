import { useRef, useState } from 'react'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, Input, RelativeTime, Select, Textarea } from '../../../components/ui'
import { formatSize } from '../teamTasks'

/** Runs one change, then reloads the task; a refusal is shown where it was asked for. */
function useChange(onChanged) {
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)

  async function change(action) {
    setBusy(true)
    setFailure(null)
    try {
      await action()
      onChanged()
      return true
    } catch (reason) {
      setFailure(reason)
      return false
    } finally {
      setBusy(false)
    }
  }

  return { busy, failure, change }
}

export function TaskChecklist({ task, closed, onChanged }) {
  const { busy, failure, change } = useChange(onChanged)
  const [title, setTitle] = useState('')
  if (closed && task.checklist.length === 0) return null

  async function add(event) {
    event.preventDefault()
    if (await change(() => authService.addTeamChecklistItem(task.id, title.trim()))) setTitle('')
  }

  return (
    <section>
      <h3>Checklist {task.checklist.length > 0 && `(${task.checklist.filter((item) => item.done).length} of ${task.checklist.length})`}</h3>
      <ul className="team-subtasks">
        {task.checklist.map((item) => (
          <li key={item.id}>
            <label className="team-check">
              <input type="checkbox" checked={item.done} disabled={closed || busy} onChange={(event) => change(() => authService.updateTeamChecklistItem(item.id, { done: event.target.checked }))} />
              <span className={item.done ? 'is-done' : undefined}>{item.title}</span>
            </label>
            {!closed && <Button type="button" variant="ghost" size="sm" disabled={busy} aria-label={`Remove ${item.title}`} onClick={() => change(() => authService.deleteTeamChecklistItem(item.id))}>Remove</Button>}
          </li>
        ))}
      </ul>
      {!closed && (
        <form className="team-inline" onSubmit={add}>
          <Input aria-label="New checklist item" placeholder="Add a checklist item" maxLength={160} value={title} onChange={(event) => setTitle(event.target.value)} />
          <Button type="submit" variant="secondary" disabled={busy || !title.trim()}>Add</Button>
        </form>
      )}
      <ApiErrorMessage error={failure} />
    </section>
  )
}

export function TaskFiles({ task, closed, onChanged }) {
  const { busy, failure, change } = useChange(onChanged)
  const [removing, setRemoving] = useState(null)
  const input = useRef(null)

  async function upload(event) {
    const files = [...event.target.files]
    if (files.length === 0) return
    await change(() => authService.uploadTeamFiles(task.id, files))
    // The same file can be chosen again after a refusal.
    if (input.current) input.current.value = ''
  }

  return (
    <section>
      <h3>Files {task.files.length > 0 && `(${task.files.length})`}</h3>
      <ul className="team-subtasks">
        {task.files.map((file) => (
          <li key={file.id}>
            <a href={authService.teamFileUrl(file.id)}>{file.name}</a>
            <span className="team-meta">{formatSize(file.size_bytes)}{file.uploaded_by && ` · ${file.uploaded_by}`}</span>
            {!closed && file.can_delete && (removing === file.id ? (
              <>
                <Button type="button" variant="danger" size="sm" loading={busy} onClick={() => change(() => authService.deleteTeamFile(file.id))}>Remove it</Button>
                <Button type="button" variant="ghost" size="sm" onClick={() => setRemoving(null)}>Keep it</Button>
              </>
            ) : <Button type="button" variant="ghost" size="sm" aria-label={`Remove ${file.name}`} onClick={() => setRemoving(file.id)}>Remove</Button>)}
          </li>
        ))}
      </ul>
      {!closed && <label className="team-upload">Add files <input ref={input} type="file" multiple disabled={busy} onChange={upload} /></label>}
      {busy && <p className="team-meta" role="status">Working…</p>}
      <ApiErrorMessage error={failure} />
    </section>
  )
}

export function TaskComments({ task, closed, onChanged }) {
  const { busy, failure, change } = useChange(onChanged)
  const [body, setBody] = useState('')

  async function post(event) {
    event.preventDefault()
    if (await change(() => authService.addTeamComment(task.id, body.trim()))) setBody('')
  }

  const mention = (name) => setBody((text) => `${text}${text && !/\s$/.test(text) ? ' ' : ''}@${name} `)

  return (
    <section>
      <h3>Comments {task.comments.length > 0 && `(${task.comments.length})`}</h3>
      <ul className="team-comments">
        {task.comments.map((comment) => (
          <li key={comment.id}>
            <div><strong>{comment.author ?? 'Someone who has left'}</strong> <span className="team-meta"><RelativeTime date={comment.at} /></span></div>
            <p>{comment.body}</p>
            {!closed && comment.can_delete && <Button type="button" variant="ghost" size="sm" disabled={busy} onClick={() => change(() => authService.deleteTeamComment(comment.id))}>Remove comment</Button>}
          </li>
        ))}
      </ul>
      {!closed && (
        <form className="ui-form" onSubmit={post}>
          <Textarea aria-label="New comment" placeholder="Write a comment. Mention someone to tell them." rows={3} maxLength={5000} value={body} onChange={(event) => setBody(event.target.value)} />
          <div className="team-actions">
            {task.mentionable.length > 0 && (
              <Select aria-label="Mention someone" value="" onChange={(event) => event.target.value && mention(event.target.value)}>
                <option value="">Mention someone…</option>
                {task.mentionable.map((name) => <option key={name} value={name}>{name}</option>)}
              </Select>
            )}
            <Button type="submit" loading={busy} disabled={!body.trim()}>Comment</Button>
          </div>
        </form>
      )}
      <ApiErrorMessage error={failure} />
    </section>
  )
}
