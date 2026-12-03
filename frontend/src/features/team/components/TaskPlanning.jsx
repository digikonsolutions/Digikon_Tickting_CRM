import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { useAsync } from '../../../hooks/useAsync'
import { Button, Input, Select, useToast } from '../../../components/ui'
import { statusLabel } from '../teamTasks'

/** A lead moves the task to a list of another space they lead. Custom steps and fields stay behind, and people outside the new space come off the task. */
export function MoveTask({ task, spaceId, onMoved }) {
  const { showToast } = useToast()
  const { busy, failure, run } = useAction(onMoved)
  const [open, setOpen] = useState(false)
  const [target, setTarget] = useState('')
  const [listId, setListId] = useState('')
  const spaces = useAsync(useCallback(() => (open ? authService.getTeamSpaces() : Promise.resolve(null)), [open]))
  const chosen = useAsync(useCallback(() => (target ? authService.getTeamSpace(target) : Promise.resolve(null)), [target]))
  const options = (spaces.data?.spaces ?? []).filter((space) => space.id !== spaceId && !space.archived && ['admin', 'lead'].includes(space.standing))
  const lists = (chosen.data?.lists ?? []).filter((list) => !list.archived)

  if (!open) return <p><Button type="button" variant="ghost" size="sm" onClick={() => setOpen(true)}>Move to another department</Button></p>

  return (
    <form className="team-inline" onSubmit={(event) => { event.preventDefault(); run(async () => { await authService.moveTeamTask(task.id, Number(listId)); showToast('Task moved.') }) }}>
      <Select label="Move to department" value={target} onChange={(event) => { setTarget(event.target.value); setListId('') }}>
        <option value="">{spaces.isLoading ? 'Loading…' : options.length ? 'Choose a department' : 'No other department that you lead'}</option>
        {options.map((space) => <option key={space.id} value={space.id}>{space.name}</option>)}
      </Select>
      {target && (
        <Select label="List" value={listId} onChange={(event) => setListId(event.target.value)}>
          <option value="">{chosen.isLoading ? 'Loading…' : 'Choose a list'}</option>
          {lists.map((list) => <option key={list.id} value={list.id}>{list.name}</option>)}
        </Select>
      )}
      <Button type="submit" variant="secondary" loading={busy} disabled={!listId}>Move task</Button>
      <Button type="button" variant="ghost" onClick={() => setOpen(false)}>Cancel</Button>
      <ApiErrorMessage error={failure ?? spaces.error ?? chosen.error} />
    </form>
  )
}

function useAction(onChanged) {
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  async function run(action) {
    setBusy(true)
    setFailure(null)
    try {
      await action()
      onChanged()
    } catch (reason) {
      setFailure(reason)
    } finally {
      setBusy(false)
    }
  }
  return { busy, failure, run }
}

/** The tasks that have to be finished first, and the ones waiting for this one. */
export function TaskWaits({ task, tasks, closed, onOpen, onChanged }) {
  const { busy, failure, run } = useAction(onChanged)
  const [chosen, setChosen] = useState('')
  const waits = task.waits_for ?? []
  const holds = task.holds ?? []
  const editable = !closed && task.permissions.change_status
  const taken = new Set([task.id, ...waits.map((other) => other.id)])
  const options = tasks.flatMap((row) => [row, ...(row.subtasks ?? [])]).filter((row) => !taken.has(row.id) && row.status !== 'done')

  if (!editable && waits.length === 0 && holds.length === 0) return null

  const link = (other) => <><button type="button" className="team-link" onClick={() => onOpen(other.id)}>{other.title}</button> <span className="team-meta">{statusLabel(other.status)}</span></>

  return (
    <section>
      <h3>Waits for</h3>
      {waits.length === 0 && <p className="team-meta">Nothing. This task can be finished at any time.</p>}
      <ul className="team-subtasks">
        {waits.map((other) => (
          <li key={other.id}>
            {link(other)}
            {editable && <Button type="button" variant="ghost" size="sm" disabled={busy} aria-label={`Stop waiting for ${other.title}`} onClick={() => run(() => authService.removeTeamWait(task.id, other.id))}>Remove</Button>}
          </li>
        ))}
      </ul>
      {editable && options.length > 0 && (
        <div className="team-inline">
          <Select aria-label="Task to wait for" value={chosen} onChange={(event) => setChosen(event.target.value)}>
            <option value="">Choose a task</option>
            {options.map((row) => <option key={row.id} value={row.id}>{row.title}</option>)}
          </Select>
          <Button type="button" variant="secondary" disabled={busy || !chosen} onClick={() => run(async () => { await authService.addTeamWait(task.id, Number(chosen)); setChosen('') })}>Add</Button>
        </div>
      )}
      <ApiErrorMessage error={failure} />
      {holds.length > 0 && (
        <>
          <p className="team-meta">Waiting for this one:</p>
          <ul className="team-subtasks">{holds.map((other) => <li key={other.id}>{link(other)}</li>)}</ul>
        </>
      )}
    </section>
  )
}

/** Keeps this task's wording, checklist and subtasks to start new tasks from. */
export function SaveTemplate({ task, onChanged }) {
  const { showToast } = useToast()
  const { busy, failure, run } = useAction(onChanged)
  const [name, setName] = useState(null)

  if (name === null) return <p><Button type="button" variant="ghost" size="sm" onClick={() => setName(task.title.slice(0, 80))}>Save as template</Button></p>

  return (
    <form className="team-inline" onSubmit={(event) => { event.preventDefault(); run(async () => { await authService.saveTeamTemplate(task.id, name.trim()); setName(null); showToast('Template saved.') }) }}>
      <Input aria-label="Template name" maxLength={80} value={name} onChange={(event) => setName(event.target.value)} />
      <Button type="submit" variant="secondary" loading={busy} disabled={!name.trim()}>Save template</Button>
      <Button type="button" variant="ghost" onClick={() => setName(null)}>Cancel</Button>
      <ApiErrorMessage error={failure} />
    </form>
  )
}
