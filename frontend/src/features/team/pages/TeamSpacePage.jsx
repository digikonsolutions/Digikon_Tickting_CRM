import { useCallback, useEffect, useState } from 'react'
import { useParams, useSearchParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, Badge, Button, DropdownMenu, DueText, EmptyState, Icon, Input, PriorityBadge, Select, Skeleton, useToast } from '../../../components/ui'
import { announceTimerChanged, formatMinutes, useTimerChanged } from '../../time/timeEvents'
import { ListModal } from '../components/ListModal'
import { ListBanner, ListStrip } from '../components/ListStrip'
import { ListStatusesModal } from '../components/ListStatusesModal'
import { NewTaskModal } from '../components/NewTaskModal'
import { DepartmentHero } from '../components/DepartmentHero'
import { DepartmentPeople } from '../components/DepartmentPeople'
import { DepartmentTeams } from '../components/DepartmentTeams'
import { GroupedTasks } from '../components/GroupedTasks'
import { SpaceModal } from '../components/SpaceModal'
import { TeamSummary } from '../components/TeamSummary'
import { TrashModal } from '../components/TrashModal'
import { SpaceSetupModal } from '../components/SpaceSetupModal'
import { SavedViews } from '../components/SavedViews'
import { DepartmentGoals, DepartmentSprints } from '../components/DepartmentPlanning'
import { StatusSelect } from '../components/StatusSelect'
import { StatusModal } from '../components/StatusModal'
import { TeamAssistant } from '../components/TeamAssistant'
import { TaskPanel } from '../components/TaskPanel'
import { TaskTags } from '../components/TaskTags'
import { TeamBoard } from '../components/TeamBoard'
import { TeamCalendar } from '../components/TeamCalendar'
import { TeamTimeline } from '../components/TeamTimeline'
import { TaskTimerButton } from '../components/TaskTimerButton'
import { baseOf, filterTasks, NO_FILTERS, openSubtasks, PRIORITIES, repeatLabel, statusChange, statusLabel, STATUSES, statusValue, stepsFor } from '../teamTasks'
import '../team.css'

const PAGE_SIZE = 200

/** The Summary tab: fetched on its own so the task list does not wait for it. */
function DepartmentSummary({ spaceId }) {
  const { data, error, isLoading } = useAsync(useCallback(() => authService.getTeamSummary(spaceId), [spaceId]))
  if (isLoading) return <Skeleton />
  if (error) return <ApiErrorMessage error={error} />
  return data ? <TeamSummary summary={data} /> : null
}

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
  const view = ['board', 'calendar', 'timeline', 'people', 'summary', 'sprints', 'goals'].includes(params.get('view')) ? params.get('view') : 'list'
  // People and Summary are whole pictures of the department, not views of its task list.
  const isPanel = ['people', 'summary', 'sprints', 'goals'].includes(view)
  // A big department loads its newest tasks first and the rest on request, so the page opens fast whatever its size.
  const { data, error, isLoading, reload } = useAsync(useCallback(() => authService.getTeamSpace(id, { limit: PAGE_SIZE }), [id]))
  const [more, setMore] = useState({ source: null, tasks: [], cursor: null })
  const [loadingMore, setLoadingMore] = useState(false)
  const [filters, setFilters] = useState(NO_FILTERS)
  const [title, setTitle] = useState('')
  const [target, setTarget] = useState('')
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const [pending, setPending] = useState(null)
  // undefined: closed; null: a new list; a list: renaming it.
  const [listEditing, setListEditing] = useState(undefined)
  const [isManaging, setManaging] = useState(false)
  const [isStatusing, setStatusing] = useState(false)
  const [isSettingUp, setSettingUp] = useState(false)
  const [isTrashing, setTrashing] = useState(false)
  const [isCreating, setCreating] = useState(false)
  const [template, setTemplate] = useState('')
  const [moreFilters, setMoreFilters] = useState(false)
  useTimerChanged(reload)
  // The sidebar links to a department's list as ?list=: opening one picks that list here.
  const listParam = params.get('list')
  useEffect(() => { if (listParam) setFilters((current) => ({ ...current, list: listParam })) }, [listParam])
  const assigneeParam = params.get('assignee')
  useEffect(() => { if (assigneeParam) setFilters((current) => ({ ...current, assignee: assigneeParam, status: 'open' })) }, [assigneeParam])

  if (!data) {
    return (
      <section className="team-page">
        {isLoading && <Skeleton />}
        {error && <EmptyState title={error.status === 404 ? 'Department not found' : 'This department could not be loaded'}>{error.message}</EmptyState>}
      </section>
    )
  }

  // Extra pages belong to the load they were fetched after; a reload starts again from the first page.
  const extra = more.source === data ? more : { tasks: [], cursor: data.next_cursor ?? null }
  const nextCursor = extra.tasks.length > 0 ? extra.cursor : data.next_cursor ?? null
  const loadMore = async () => {
    setLoadingMore(true)
    try {
      const page = await authService.getTeamSpace(id, { limit: PAGE_SIZE, cursor: nextCursor })
      setMore({ source: data, tasks: [...extra.tasks, ...page.tasks], cursor: page.next_cursor ?? null })
    } catch (reason) {
      setFailure(reason)
    } finally {
      setLoadingMore(false)
    }
  }
  const { space, lists, kinds, tags = [], setup = { statuses: [], fields: [], templates: [], automations: [] } } = data
  const tasks = extra.tasks.length > 0 ? [...data.tasks, ...extra.tasks] : data.tasks
  const openLists = lists.filter((list) => !list.archived)
  const chosen = lists.find((list) => String(list.id) === filters.list) ?? null
  const addTo = chosen ? (chosen.archived ? null : chosen) : openLists.find((list) => String(list.id) === target) ?? openLists[0] ?? null
  // The board's columns are the statuses, and the calendar is arranged by date, so those filters are for the list.
  const shown = filterTasks(tasks, view === 'list' ? filters : { ...filters, status: 'all', ...(view === 'board' ? {} : { due: 'all' }) }, user.id)
  const openTaskId = Number(params.get('task')) || null
  const set = (key) => (event) => setFilters({ ...filters, [key]: event.target.value })
  // The rarely used actions sit in one menu; "New list" stays in view.
  const moreActions = [
    space.permissions.export && { label: 'Export tasks (CSV)', href: authService.teamTasksCsvUrl(space.id) },
    space.permissions.setup && { label: 'Set up', onClick: () => setSettingUp(true) },
    space.permissions.trash && { label: 'Deleted tasks', onClick: () => setTrashing(true) },
    space.permissions.manage && { label: 'Members', onClick: () => setManaging(true) },
  ].filter(Boolean)
  // Quick filters only change filters that the current view uses.
  const quickFilters = [['mine', 'Mine', { assignee: 'me' }], ['overdue', 'Overdue', { due: 'overdue' }], ...(view === 'list' ? [['blocked', 'Blocked', { status: 'blocked' }]] : []), ['week', 'Due this week', { due: 'week' }]]
  const isQuick = (changes) => Object.entries(changes).every(([key, value]) => filters[key] === value)
  const resetOf = (changes) => Object.fromEntries(Object.keys(changes).map((key) => [key, NO_FILTERS[key]]))
  const isFiltered = Object.keys(NO_FILTERS).some((key) => filters[key] !== NO_FILTERS[key])
  // A filter that is set is never tucked away.
  const hiddenSet = ['priority', 'kind', 'tag', 'due'].filter((key) => filters[key] !== NO_FILTERS[key]).length
  const showMore = moreFilters || hiddenSet > 0
  const address = (nextView, taskId) => setParams({ ...(nextView !== 'list' ? { view: nextView } : {}), ...(taskId ? { task: String(taskId) } : {}), ...(filters.list !== 'all' ? { list: filters.list } : {}) }, { replace: true })
  // The chosen list is kept in the address too, so the sidebar can show where you are.
  const chooseList = (list) => {
    setFilters({ ...filters, list })
    const next = new URLSearchParams(params)
    if (list === 'all') next.delete('list')
    else next.set('list', list)
    setParams(next, { replace: true })
  }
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
    const name = title.trim()
    if (await run(() => authService.createTeamTask(addTo.id, { title: name }))) {
      setTitle('')
      showToast(`“${name}” added to ${addTo.name}.`)
    }
  }

  const apply = (task, changes) => run(async () => {
    await authService.updateTeamTask(task.id, changes)
    setPending(null)
    const moved = changes.status ?? setup.statuses.find((step) => step.id === changes.team_status_id)?.base
    if (moved === 'done') announceTimerChanged()
    showToast(`Moved to ${setup.statuses.find((step) => step.id === changes.team_status_id)?.name ?? statusLabel(moved)}.`)
  })

  // The value is a status, or one of the space's own steps inside it.
  function changeStatus(task, value) {
    const status = baseOf(value)
    if (status === 'blocked' || (status === 'done' && openSubtasks(task) > 0)) setPending({ task, status, value })
    else apply(task, statusChange(value))
  }

  const fromTemplate = () => run(async () => {
    const { task } = await authService.useTeamTemplate(addTo.id, { template_id: Number(template), title: title.trim() || null })
    setTitle('')
    setTemplate('')
    openTask(task.id)
  })

  async function saveList(details) {
    if (listEditing) await authService.updateTeamList(listEditing.id, details)
    else {
      const { list } = await authService.createTeamList(space.id, details)
      setFilters({ ...filters, list: String(list.id) })
    }
    setListEditing(undefined)
    reload()
  }

  const columns = [
    {
      key: 'title', label: 'Task', width: 'minmax(15rem, 3fr)', render: (_value, task) => (
        <div>
          <button type="button" className="team-link team-title" onClick={() => openTask(task.id)}>{task.title}</button>
          {task.blocked_reason && <span className="team-blocked">Blocked by: {task.blocked_reason}</span>}
          <span className="team-chips">
            {[
              !chosen && lists.find((list) => list.id === task.list_id)?.name,
              task.kind?.name,
              task.repeat_every && repeatLabel(task.repeat_every),
              task.subtasks_total > 0 && `${task.subtasks_done}/${task.subtasks_total} subtasks`,
              task.checklist_total > 0 && `${task.checklist_done}/${task.checklist_total} checklist`,
              task.waiting_on > 0 && `Waits for ${task.waiting_on} ${task.waiting_on === 1 ? 'task' : 'tasks'}`,
            ].filter(Boolean).map((chip) => <span key={chip}>{chip}</span>)}
          </span>
          <TaskTags tags={task.tags} />
        </div>
      ),
    },
    {
      key: 'assignees', label: 'Assigned to', width: 'minmax(8rem, 1.2fr)', render: (people) => (people.length ? (
        <span className="team-assigned" title={people.map((person) => (person.role ? `${person.name} (${person.role})` : person.name)).join(', ')}>
          <span className="team-avatars">{people.slice(0, 3).map((person) => <Avatar key={person.id} name={person.name} size="sm" />)}</span>
          <span>{people.length === 1 ? people[0].name : `${people[0].name.split(' ')[0]} +${people.length - 1}`}{people.length === 1 && people[0].role && <small className="trole-tag">{people[0].role}</small>}</span>
        </span>
      ) : <span className="team-meta">Nobody</span>),
    },
    { key: 'priority', label: 'Priority', width: '6rem', render: (priority) => <PriorityBadge priority={priority} /> },
    { key: 'due_date', label: 'Due', width: 'minmax(7rem, .9fr)', render: (due, task) => (due ? <DueText dueDate={due} status={task.status} /> : <span className="team-meta">No date</span>) },
    {
      key: 'logged_minutes', label: 'Time', width: 'minmax(7rem, .9fr)', render: (minutes, task) => (
        <div className="team-actions">
          <span className="team-meta">{minutes ? formatMinutes(minutes) : '—'}{task.estimate_hours ? ` / ${task.estimate_hours} h` : ''}</span>
          {!space.archived && <TaskTimerButton task={task} />}
        </div>
      ),
    },
    {
      key: 'status', label: 'Status', width: '10rem', render: (status, task) => (
        task.permissions.change_status && !space.archived ? (
          <StatusSelect steps={stepsFor(setup.statuses, task.list_id)} aria-label={`Status of ${task.title}`} value={statusValue(task)} disabled={busy} onChange={(event) => changeStatus(task, event.target.value)} />
        ) : <Badge status={status}>{task.step?.name ?? statusLabel(status)}</Badge>
      ),
    },
  ]

  return (
    <section className="team-page">
      <DepartmentHero
        space={space}
        tasks={tasks}
        actions={(
          <div className="team-actions">
            {addTo && !space.archived && <Button type="button" onClick={() => setCreating(true)}>New task</Button>}
            {moreActions.length > 0 && <DropdownMenu label="More actions" items={moreActions} />}
          </div>
        )}
      />
      {nextCursor && (
        <div className="team-paging" role="status">
          <span>Showing the newest {tasks.length} of {data.tasks_total} tasks. The counts above cover these.</span>
          <Button type="button" variant="secondary" size="sm" loading={loadingMore} onClick={loadMore}>Load more</Button>
        </div>
      )}
      {space.permissions.create_list && <TeamAssistant spaceId={space.id} onChanged={reload} />}
      <div className="team-controls">
      <div className="team-actions team-segment" role="group" aria-label="View">
        {[['summary', 'Summary'], ['list', 'List'], ['board', 'Board'], ['calendar', 'Calendar'], ['timeline', 'Timeline'], ['sprints', 'Sprints'], ['goals', 'Goals'], ['people', 'People']].map(([key, label]) => (
          <Button key={key} type="button" size="sm" variant={view === key ? 'primary' : 'secondary'} aria-pressed={view === key} onClick={() => address(key, openTaskId)}>{label}</Button>
        ))}
      </div>

      {lists.length > 0 && !isPanel && (
      <div className="team-actions" role="group" aria-label="Quick filters">
        {(view === 'list' || view === 'board') && quickFilters.map(([key, label, changes]) => (
          <Button key={key} type="button" size="sm" variant={isQuick(changes) ? 'primary' : 'secondary'} aria-pressed={isQuick(changes)} onClick={() => setFilters(isQuick(changes) ? { ...filters, ...resetOf(changes) } : { ...filters, ...changes })}>{label}</Button>
        ))}
        {isFiltered && <Button type="button" variant="ghost" size="sm" onClick={() => setFilters(NO_FILTERS)}>Clear filters</Button>}
        <SavedViews spaceId={space.id} filters={filters} view={view} canSave={isFiltered} onApply={(saved, savedView) => { setFilters({ ...NO_FILTERS, ...saved }); address(savedView, null) }} />
      </div>
      )}
      </div>

      {!isPanel && lists.length > 0 && (
        <ListStrip lists={lists} tasks={tasks} value={filters.list} onChange={chooseList} onNew={space.permissions.create_list ? () => setListEditing(null) : null} />
      )}
      {!isPanel && chosen && (
        <ListBanner
          list={chosen} tasks={tasks} members={space.members} busy={busy}
          canEdit={space.permissions.create_list} canArchive={space.permissions.manage}
          onEdit={() => setListEditing(chosen)} onStatuses={space.permissions.setup ? () => setStatusing(true) : null} onArchive={() => run(() => authService.updateTeamList(chosen.id, { archived: !chosen.archived }))}
        />
      )}

      {lists.length > 0 && !isPanel && <>
      <div className="team-filters team-toolbar">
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
        {showMore && (
          <>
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
            {(view === 'list' || view === 'board') && (
              <Select label="Due date" value={filters.due} onChange={set('due')}>
                <option value="all">Any</option>
                <option value="overdue">Overdue</option>
                <option value="today">Today</option>
                <option value="week">Next 7 days</option>
                <option value="none">No date</option>
              </Select>
            )}
          </>
        )}
        <Button type="button" variant="ghost" size="sm" className="team-more" aria-expanded={showMore} onClick={() => setMoreFilters(!moreFilters)}>
          {showMore ? 'Fewer filters' : `More filters${hiddenSet > 0 ? ` (${hiddenSet} set)` : ''}`}
        </Button>
      </div>
      </>}

      {!isPanel && addTo && !space.archived && (
        <form className="tadd" onSubmit={addTask}>
          <Icon name="plus" size={18} className="tadd-plus" />
          <input className="tadd-input" aria-label="New task" placeholder={`Add a task${chosen ? ` to ${chosen.name}` : ''} and press Enter`} maxLength={160} autoComplete="off" value={title} onChange={(event) => setTitle(event.target.value)} />
          {!chosen && openLists.length > 1 && (
            <select className="tadd-list" aria-label="Add to list" value={String(addTo.id)} onChange={(event) => setTarget(event.target.value)}>
              {openLists.map((list) => <option key={list.id} value={list.id}>{list.name}</option>)}
            </select>
          )}
          <button type="submit" className="tadd-submit" disabled={busy || !title.trim()}>{busy ? 'Adding…' : 'Add task'}</button>
        </form>
      )}

      {!isPanel && addTo && !space.archived && setup.templates.length > 0 && (
        <div className="team-inline">
          <Select aria-label="Template" value={template} onChange={(event) => setTemplate(event.target.value)}>
            <option value="">Start from a template</option>
            {setup.templates.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
          </Select>
          <Button type="button" variant="secondary" disabled={busy || !template} onClick={fromTemplate}>Create</Button>
        </div>
      )}

      <ApiErrorMessage error={failure ?? error} />

      {view === 'summary' ? (
        <DepartmentSummary spaceId={space.id} />
      ) : view === 'sprints' ? (
        <DepartmentSprints space={space} tasks={tasks} onOpen={openTask} onChanged={reload} />
      ) : view === 'goals' ? (
        <DepartmentGoals space={space} tasks={tasks} onOpen={openTask} onChanged={reload} />
      ) : view === 'people' ? (
        <>
          <DepartmentPeople spaceId={space.id} />
          <DepartmentTeams spaceId={space.id} members={space.members} />
        </>
      ) : openLists.length === 0 && !chosen ? (
        <section className="tstart" aria-label="Get this department started">
          <h2>Get {space.name} started</h2>
          <p>{space.permissions.create_list ? 'Three steps and the team can start working.' : 'A department lead creates the lists tasks are added to.'}</p>
          <ol>
            <li className={space.members.length > 0 ? 'is-done' : ''}>
              <span className="tstart-no">{space.members.length > 0 ? '✓' : 1}</span>
              <div><b>Add the people</b><span>{space.members.length > 0 ? `${space.members.length} on the team.` : 'Choose who works here and who leads.'}</span></div>
              {space.members.length === 0 && space.permissions.manage && <Button type="button" variant="secondary" size="sm" onClick={() => setManaging(true)}>Add members</Button>}
            </li>
            <li>
              <span className="tstart-no">2</span>
              <div><b>Create a list</b><span>A list is a project or stream of work, such as a campaign.</span></div>
              {space.permissions.create_list && <Button type="button" size="sm" onClick={() => setListEditing(null)}>New list</Button>}
            </li>
            <li>
              <span className="tstart-no">3</span>
              <div><b>Add tasks and assign them</b><span>Give each person a role on the task, such as Designer or QA tester.</span></div>
            </li>
          </ol>
        </section>
      ) : chosen?.archived ? (
        <EmptyState title="This list is archived">Restore it to see its tasks.</EmptyState>
      ) : view === 'calendar' ? (
        <TeamCalendar tasks={shown} onOpen={openTask} />
      ) : view === 'timeline' ? (
        <TeamTimeline tasks={shown} onOpen={openTask} />
      ) : view === 'board' ? (
        <TeamBoard tasks={shown} steps={setup.statuses} archived={space.archived} busy={busy} onOpen={openTask} onMove={changeStatus} />
      ) : (
        <GroupedTasks tasks={shown} columns={columns} emptyText={tasks.length ? 'Nothing matches these filters.' : 'Add the first task above.'} />
      )}

      {pending && <StatusModal task={pending.task} status={pending.status} busy={busy} onClose={() => setPending(null)} onConfirm={({ blocked_reason }) => apply(pending.task, { ...statusChange(pending.value), ...(blocked_reason ? { blocked_reason } : {}) })} />}
      {listEditing !== undefined && <ListModal list={listEditing} members={space.members} onSubmit={saveList} onClose={() => setListEditing(undefined)} />}
      {isStatusing && chosen && <ListStatusesModal list={chosen} spaceId={space.id} steps={setup.statuses} onChanged={reload} onClose={() => setStatusing(false)} />}
      {isManaging && <SpaceModal space={space} onClose={() => setManaging(false)} onSaved={() => { setManaging(false); showToast('Department saved.'); reload() }} />}
      {isCreating && addTo && (
        <NewTaskModal lists={openLists} defaultListId={addTo.id} people={space.members.filter((person) => person.is_active)} userId={user.id} canAssignOthers={space.permissions.assign_others} assignableIds={space.assignable_ids} spaceId={space.id} kinds={kinds}
          onClose={() => setCreating(false)}
          onCreated={(task, name) => { setCreating(false); showToast(`“${name}” added.`); reload(); openTask(task.id) }} />
      )}
      {isTrashing && <TrashModal space={space} onClose={() => setTrashing(false)} onRestored={reload} />}
      {isSettingUp && <SpaceSetupModal space={space} setup={setup} onClose={() => setSettingUp(false)} onChanged={reload} />}
      {openTaskId && <TaskPanel taskId={openTaskId} space={space} lists={lists} kinds={kinds} tags={tags} setup={setup} tasks={tasks} userId={user.id} onOpen={openTask} onClose={() => openTask(null)} onChanged={reload} />}
    </section>
  )
}
