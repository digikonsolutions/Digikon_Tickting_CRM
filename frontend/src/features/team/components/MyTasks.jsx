import { useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, Card, DueText, EmptyState, Input, PriorityBadge, Select, useToast } from '../../../components/ui'
import { announceTimerChanged } from '../../time/timeEvents'
import { baseOf, openSubtasks, statusChange, statusLabel, statusValue, stepsFor, taskLink } from '../teamTasks'
import { StatusModal } from './StatusModal'
import { StatusSelect } from './StatusSelect'
import { TaskTimerButton } from './TaskTimerButton'

const GROUPS = [['overdue', 'Overdue'], ['today', 'Today'], ['week', 'This week'], ['later', 'Later'], ['none', 'No date']]

/** Add a task from the dashboard. Someone who is a member of the space gets it themselves. */
export function QuickAdd({ lists, userId, onAdded }) {
  const { showToast } = useToast()
  const [title, setTitle] = useState('')
  const [listId, setListId] = useState('')
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const list = lists.find((item) => String(item.id) === listId) ?? lists[0]
  if (!list) return null

  async function add(event) {
    event.preventDefault()
    setBusy(true)
    setFailure(null)
    try {
      await authService.createTeamTask(list.id, { title: title.trim(), ...(list.assigns_me ? { assignee_ids: [userId] } : {}) })
      setTitle('')
      showToast(list.assigns_me ? 'Task added to your tasks.' : 'Task added.')
      onAdded()
    } catch (reason) {
      setFailure(reason)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card title="Quick add">
      <form className="team-inline team-add" onSubmit={add}>
        <Input aria-label="New task" placeholder="What needs doing?" maxLength={160} value={title} onChange={(event) => setTitle(event.target.value)} />
        <Select aria-label="Add to list" value={String(list.id)} onChange={(event) => setListId(event.target.value)}>
          {lists.map((item) => <option key={item.id} value={item.id}>{item.space}: {item.name}</option>)}
        </Select>
        <Button type="submit" loading={busy} disabled={!title.trim()}>Add task</Button>
      </form>
      <ApiErrorMessage error={failure} />
    </Card>
  )
}

/** The person's open tasks by when they are due: start a timer or change a status in one click. */
export function MyTasks({ groups, onChanged }) {
  const { showToast } = useToast()
  const [pending, setPending] = useState(null)
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const count = GROUPS.reduce((sum, [key]) => sum + groups[key].length, 0)

  async function apply(task, changes) {
    setBusy(true)
    setFailure(null)
    try {
      await authService.updateTeamTask(task.id, changes)
      setPending(null)
      const step = task.space?.steps?.find((item) => item.id === changes.team_status_id)
      showToast(`Moved to ${step?.name ?? statusLabel(changes.status)}.`)
      if ((changes.status ?? step?.base) === 'done') announceTimerChanged()
      onChanged()
    } catch (reason) {
      setFailure(reason)
      setPending(null)
    } finally {
      setBusy(false)
    }
  }

  // The value is a status, or one of the space's own steps inside it.
  function changeStatus(task, value) {
    const status = baseOf(value)
    if (status === 'blocked' || (status === 'done' && openSubtasks(task) > 0)) setPending({ task, status, value })
    else apply(task, statusChange(value))
  }

  return (
    <Card title="My tasks">
      <ApiErrorMessage error={failure} />
      {count === 0 && <EmptyState title="Nothing waiting for you">Tasks assigned to you appear here.</EmptyState>}
      {GROUPS.filter(([key]) => groups[key].length > 0).map(([key, label]) => (
        <div key={key} className={`team-group${key === 'overdue' ? ' is-overdue' : ''}`}>
          <h3>{label} ({groups[key].length})</h3>
          <ul className="team-rows">
            {groups[key].map((task) => (
              <li key={task.id}>
                <div>
                  <Link className="team-title" to={taskLink(task.space.id, task.id)}>{task.title}</Link>
                  <span className="team-meta">{[task.space.name, task.list_name, task.parent_title && `part of “${task.parent_title}”`].filter(Boolean).join(' · ')}</span>
                  {task.blocked_reason && <span className="team-blocked">Blocked by: {task.blocked_reason}</span>}
                </div>
                <div className="team-actions">
                  <PriorityBadge priority={task.priority} />
                  {task.due_date && <DueText dueDate={task.due_date} status={task.status} />}
                  <TaskTimerButton task={task} />
                  <StatusSelect steps={stepsFor(task.space.steps, task.list_id)} aria-label={`Status of ${task.title}`} value={statusValue(task)} disabled={busy} onChange={(event) => changeStatus(task, event.target.value)} />
                </div>
              </li>
            ))}
          </ul>
        </div>
      ))}
      {pending && <StatusModal task={pending.task} status={pending.status} busy={busy} onClose={() => setPending(null)} onConfirm={({ blocked_reason }) => apply(pending.task, { ...statusChange(pending.value), ...(blocked_reason ? { blocked_reason } : {}) })} />}
    </Card>
  )
}
