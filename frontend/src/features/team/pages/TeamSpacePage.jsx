import { useCallback, useState } from 'react'
import { useParams, useSearchParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Badge, Button, DueText, EmptyState, Input, PageHeader, PriorityBadge, Select, Skeleton, Table, useToast } from '../../../components/ui'
import { announceTimerChanged, formatMinutes, useTimerChanged } from '../../time/timeEvents'
import { ListModal } from '../components/ListModal'
import { SpaceModal } from '../components/SpaceModal'
import { StatusModal } from '../components/StatusModal'
import { TaskPanel } from '../components/TaskPanel'
import { TaskTags } from '../components/TaskTags'
import { TeamBoard } from '../components/TeamBoard'
import { TeamCalendar } from '../components/TeamCalendar'
import { TaskTimerButton } from '../components/TaskTimerButton'
import { filterTasks, NO_FILTERS, openSubtasks, PRIORITIES, repeatLabel, statusLabel, STATUSES } from '../teamTasks'
import '../team.css'

/** One space: its tasks as a list, with filters, adding in place and the task panel. */
export function TeamSpacePage() {
  const { id } = useParams()
  // Another space starts afresh: filters and the open task belong to the one they were chosen in.
  return <Space key={id} id={id} />
}

function Space({ id }) {
  const { user } = useAuth()
  const { showToast } = useToast()
  const [params, setParams] = useSearchParams()
  const view = ['board', 'calendar'].includes(params.get('view')) ? params.get('view') : 'list'
  const { data, error, isLoading, reload } = useAsync(useCallback(() => authService.getTeamSpace(id), [id]))
  const [filters, setFilters] = useState(NO_FILTERS)
  const [title, setTitle] = useState('')
  const [target, setTarget] = useState('')
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const [pending, setPending] = useState(null)
  // undefined: closed; null: a new list; a list: renaming it.
  const [listEditing, setListEditing] = useState(undefined)
  const [isManaging, setManaging] = useState(false)
  useTimerChanged(reload)

  if (!data) {
    return (
      <section className="team-page">
        {isLoading && <Skeleton />}
        {error && <EmptyState title={error.status === 404 ? 'Space not found' : 'This space could not be loaded'}>{error.message}</EmptyState>}
      </section>
    )
  }

  const { space, lists, tasks, kinds, tags = [] } = data
  const openLists = lists.filter((list) => !list.archived)
  const chosen = lists.find((list) => String(list.id) === filters.list) ?? null
  const addTo = chosen ? (chosen.archived ? null : chosen) : openLists.find((list) => String(list.id) === target) ?? openLists[0] ?? null
  // The board's columns are the statuses, and the calendar is arranged by date, so those filters are for the list.
  const shown = filterTasks(tasks, view === 'list' ? filters : { ...filters, status: 'all', ...(view === 'calendar' ? { due: 'all' } : {}) }, user.id)
  const openTaskId = Number(params.get('task')) || null
  const set = (key) => (event) => setFilters({ ...filters, [key]: event.target.value })
  const address = (nextView, taskId) => setParams({ ...(nextView !== 'list' ? { view: nextView } : {}), ...(taskId ? { task: String(taskId) } : {}) }, { replace: true })
  const openTask = (taskId) => address(view, taskId)

  async function run(action) {
    setBusy(true)
    setFailure(null)
    try {
      await action()
      reload()
      return true
    } catch (reason) {
      setFailure(reason)
      return false
    } finally {
      setBusy(false)
    }
  }

  async function addTask(event) {
    event.preventDefault()
    if (await run(() => authService.createTeamTask(addTo.id, { title: title.trim() }))) setTitle('')
  }

  const apply = (task, changes) => run(async () => {
    await authService.updateTeamTask(task.id, changes)
    setPending(null)
    if (changes.status === 'done') announceTimerChanged()
    showToast(`Moved to ${statusLabel(changes.status)}.`)
  })

  function changeStatus(task, status) {
    if (status === 'blocked' || (status === 'done' && openSubtasks(task) > 0)) setPending({ task, status })
    else apply(task, { status })
  }

  async function saveList(name) {
    if (listEditing) await authService.updateTeamList(listEditing.id, { name })
    else {
      const { list } = await authService.createTeamList(space.id, name)
      setFilters({ ...filters, list: String(list.id) })
    }
    setListEditing(undefined)
    reload()
  }

  const columns = [
    {
      key: 'title', label: 'Task', render: (_value, task) => (
        <div>
          <button type="button" className="team-link team-title" onClick={() => openTask(task.id)}>{task.title}</button>
          <span className="team-meta">
            {[!chosen && lists.find((list) => list.id === task.list_id)?.name, task.kind?.name, task.repeat_every && repeatLabel(task.repeat_every), task.subtasks_total > 0 && `${task.subtasks_done}/${task.subtasks_total} subtasks`, task.checklist_total > 0 && `${task.checklist_done}/${task.checklist_total} checklist`].filter(Boolean).join(' · ')}
          </span>
          <TaskTags tags={task.tags} />
          {task.blocked_reason && <span className="team-blocked">Blocked by: {task.blocked_reason}</span>}
        </div>
      ),
    },
    { key: 'assignees', label: 'Assigned to', render: (people) => (people.length ? people.map((person) => person.name).join(', ') : <span className="team-meta">Nobody</span>) },
    { key: 'priority', label: 'Priority', render: (priority) => <PriorityBadge priority={priority} /> },
    { key: 'due_date', label: 'Due', render: (due, task) => (due ? <DueText dueDate={due} status={task.status} /> : <span className="team-meta">No date</span>) },
    {
      key: 'logged_minutes', label: 'Time', render: (minutes, task) => (
        <div className="team-actions">
          <span className="team-meta">{minutes ? formatMinutes(minutes) : '—'}{task.estimate_hours ? ` / ${task.estimate_hours} h` : ''}</span>
          {!space.archived && <TaskTimerButton task={task} />}
        </div>
      ),
    },
    {
      key: 'status', label: 'Status', render: (status, task) => (
        task.permissions.change_status && !space.archived ? (
          <Select aria-label={`Status of ${task.title}`} value={status} disabled={busy} onChange={(event) => changeStatus(task, event.target.value)}>
            {STATUSES.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
          </Select>
        ) : <Badge status={status}>{statusLabel(status)}</Badge>
      ),
    },
  ]

  return (
    <section className="team-page">
      <PageHeader
        title={space.name}
        subtitle={space.description ?? undefined}
        action={(
          <div className="team-actions">
            {space.permissions.export && <a className="team-link" href={authService.teamTasksCsvUrl(space.id)}>Export tasks (CSV)</a>}
            {space.permissions.create_list && <Button type="button" variant="secondary" onClick={() => setListEditing(null)}>New list</Button>}
            {space.permissions.manage && <Button type="button" variant="secondary" onClick={() => setManaging(true)}>Members</Button>}
          </div>
        )}
      />
      <p className="team-meta">{space.members.length === 0 ? 'No members yet.' : space.members.map((person) => (person.is_lead ? `${person.name} (team lead)` : person.name)).join(', ')}</p>

      <div className="team-actions" role="group" aria-label="View">
        {[['list', 'List'], ['board', 'Board'], ['calendar', 'Calendar']].map(([key, label]) => (
          <Button key={key} type="button" size="sm" variant={view === key ? 'primary' : 'secondary'} aria-pressed={view === key} onClick={() => address(key, openTaskId)}>{label}</Button>
        ))}
      </div>

      <div className="team-filters">
        <Select label="List" value={filters.list} onChange={set('list')}>
          <option value="all">All lists</option>
          {lists.map((list) => <option key={list.id} value={list.id}>{list.name}{list.archived ? ' (archived)' : ''}</option>)}
        </Select>
        {view === 'list' && (
          <Select label="Status" value={filters.status} onChange={set('status')}>
            <option value="open">Not done</option>
            <option value="all">All</option>
            {STATUSES.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
          </Select>
        )}
        <Select label="Assigned" value={filters.assignee} onChange={set('assignee')}>
          <option value="all">Anyone</option>
          <option value="me">Me</option>
          <option value="none">Nobody</option>
          {space.members.filter((person) => person.id !== user.id).map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
        </Select>
        <Select label="Priority" value={filters.priority} onChange={set('priority')}>
          <option value="all">Any</option>
          {PRIORITIES.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
        </Select>
        <Select label="Kind of work" value={filters.kind} onChange={set('kind')}>
          <option value="all">Any</option>
          {kinds.map((kind) => <option key={kind.id} value={kind.id}>{kind.name}</option>)}
        </Select>
        {tags.length > 0 && (
          <Select label="Tag" value={filters.tag} onChange={set('tag')}>
            <option value="all">Any</option>
            {tags.map((tag) => <option key={tag} value={tag}>{tag}</option>)}
          </Select>
        )}
        {view !== 'calendar' && (
          <Select label="Due date" value={filters.due} onChange={set('due')}>
            <option value="all">Any</option>
            <option value="overdue">Overdue</option>
            <option value="today">Today</option>
            <option value="week">Next 7 days</option>
            <option value="none">No date</option>
          </Select>
        )}
      </div>

      {chosen && (
        <div className="team-actions">
          {space.permissions.create_list && !chosen.archived && <Button type="button" variant="ghost" size="sm" onClick={() => setListEditing(chosen)}>Rename list</Button>}
          {space.permissions.manage && (
            <Button type="button" variant="ghost" size="sm" disabled={busy} onClick={() => run(() => authService.updateTeamList(chosen.id, { archived: !chosen.archived }))}>
              {chosen.archived ? 'Restore list' : 'Archive list'}
            </Button>
          )}
        </div>
      )}

      {addTo && !space.archived && (
        <form className="team-inline team-add" onSubmit={addTask}>
          <Input aria-label="New task" placeholder="Add a task" maxLength={160} value={title} onChange={(event) => setTitle(event.target.value)} />
          {!chosen && openLists.length > 1 && (
            <Select aria-label="Add to list" value={String(addTo.id)} onChange={(event) => setTarget(event.target.value)}>
              {openLists.map((list) => <option key={list.id} value={list.id}>{list.name}</option>)}
            </Select>
          )}
          <Button type="submit" loading={busy} disabled={!title.trim()}>Add task</Button>
        </form>
      )}

      <ApiErrorMessage error={failure ?? error} />

      {openLists.length === 0 && !chosen ? (
        <EmptyState title="No lists yet">{space.permissions.create_list ? 'Create a list, then add tasks to it.' : 'A team lead creates the lists tasks are added to.'}</EmptyState>
      ) : chosen?.archived ? (
        <EmptyState title="This list is archived">Restore it to see its tasks.</EmptyState>
      ) : view === 'calendar' ? (
        <TeamCalendar tasks={shown} onOpen={openTask} />
      ) : view === 'board' ? (
        <TeamBoard tasks={shown} archived={space.archived} busy={busy} onOpen={openTask} onMove={changeStatus} />
      ) : (
        <Table columns={columns} rows={shown} emptyTitle="No tasks here" emptyText={tasks.length ? 'Nothing matches these filters.' : 'Add the first task above.'} />
      )}

      {pending && <StatusModal task={pending.task} status={pending.status} busy={busy} onClose={() => setPending(null)} onConfirm={(changes) => apply(pending.task, changes)} />}
      {listEditing !== undefined && <ListModal list={listEditing} onSubmit={saveList} onClose={() => setListEditing(undefined)} />}
      {isManaging && <SpaceModal space={space} onClose={() => setManaging(false)} onSaved={() => { setManaging(false); showToast('Space saved.'); reload() }} />}
      {openTaskId && <TaskPanel taskId={openTaskId} space={space} lists={lists} kinds={kinds} tags={tags} userId={user.id} onOpen={openTask} onClose={() => openTask(null)} onChanged={reload} />}
    </section>
  )
}
