import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Alert, Button, Drawer, FieldRow, Input, RelativeTime, Select, Skeleton, Tabs, Textarea, useToast } from '../../../components/ui'
import { announceTimerChanged, useTimerChanged } from '../../time/timeEvents'
import { TaskChecklist, TaskComments, TaskFiles } from './TaskExtras'
import { StatusSelect } from './StatusSelect'
import { PersonPicker } from './PersonPicker'
import { AssignmentWarnings } from './AssignmentWarnings'
import { TaskPlanningFields } from './DepartmentPlanning'
import { MoveTask, SaveTemplate, TaskWaits } from './TaskPlanning'
import { TaskTime } from './TaskTime'
import { TaskReview } from './TaskReview'
import { ROLE_SUGGESTIONS, baseOf, draftChanges, openSubtasks, PRIORITIES, REPEATS, repeatLabel, STATUSES, stepsFor, taskRecordsLink, toDraft } from '../teamTasks'

/** One task: every field, its subtasks and its history. */
export function TaskPanel({ taskId, space, lists, kinds, tags, setup, tasks, userId, onOpen, onClose, onChanged }) {
  const { data, error, reload } = useAsync(useCallback(() => authService.getTeamTask(taskId), [taskId]))
  const task = data?.task?.id === taskId ? data.task : null
  useTimerChanged(() => { reload(); onChanged() })

  return (
    <Drawer open onClose={onClose} title={task?.parent ? 'Subtask' : 'Task'} width="lg">
      <ApiErrorMessage error={error} />
      {!task && !error && <Skeleton />}
      {task && (
        // A new status starts the form afresh, so a review decision shows at once.
        <TaskDetail key={`${task.id}-${task.status}`} task={task} space={space} lists={lists} kinds={kinds} tags={tags} setup={setup} tasks={tasks} userId={userId} onOpen={onOpen} onClose={onClose}
          onChanged={() => { reload(); onChanged() }} />
      )}
    </Drawer>
  )
}

function TaskDetail({ task, space, lists, kinds, tags = [], setup, tasks = [], userId, onOpen, onClose, onChanged }) {
  const isAdmin = space.standing === 'admin'
  const { showToast } = useToast()
  const [saved, setSaved] = useState(() => toDraft(task))
  const [draft, setDraft] = useState(saved)
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const [isWarning, setWarning] = useState(false)
  const [isDeleting, setDeleting] = useState(false)
  const [subtitle, setSubtitle] = useState('')
  const [showDetails, setDetails] = useState(false)
  const [tab, setTab] = useState(task.parent ? 'checklist' : 'subtasks')

  const closed = space.archived || task.list.archived
  const canStatus = !closed && task.permissions.change_status
  const changes = draftChanges(saved, draft)
  const isDirty = Object.keys(changes).length > 0
  const set = (key) => (event) => { setWarning(false); setDraft({ ...draft, [key]: event.target.value }) }

  async function run(action) {
    setBusy(true)
    setFailure(null)
    try {
      await action()
    } catch (reason) {
      setFailure(reason)
    } finally {
      setBusy(false)
    }
  }

  function save(event, confirmed = false) {
    event?.preventDefault()
    if ((changes.status === 'done' || 'team_status_id' in changes) && baseOf(draft.status) === 'done' && openSubtasks(task) > 0 && !confirmed) {
      setWarning(true)
      return
    }
    run(async () => {
      const result = await authService.updateTeamTask(task.id, changes)
      const next = toDraft(result.task)
      setSaved(next)
      setDraft(next)
      setWarning(false)
      showToast(saved.repeat_every && !result.task.repeat_every && baseOf(next.status) === 'done' ? 'Task saved. The next one was made.' : 'Task saved.')
      // Finishing a task, or taking someone off it, stops timers on the server.
      if ('status' in changes || 'team_status_id' in changes || 'assignee_ids' in changes) announceTimerChanged()
      onChanged()
    })
  }

  function addSubtask(event) {
    event.preventDefault()
    run(async () => {
      await authService.createTeamTask(task.list_id, { title: subtitle.trim(), parent_id: task.id })
      setSubtitle('')
      onChanged()
    })
  }

  const finishSubtask = (sub, done) => run(async () => {
    await authService.updateTeamTask(sub.id, { status: done ? 'done' : 'todo' })
    onChanged()
  })

  const remove = () => run(async () => {
    await authService.deleteTeamTask(task.id)
    showToast('Task deleted.')
    onChanged()
    if (task.parent) onOpen(task.parent.id)
    else onClose()
  })

  // A lead chooses among all members of the department; others put on or off themselves and the people of teams they lead.
  const assignable = space.assignable_ids ?? [userId]
  const choosable = space.permissions.assign_others ? space.members : space.members.filter((person) => assignable.includes(person.id))
  const leadsTeam = assignable.length > 1
  const others = task.assignees.filter((person) => !choosable.some((member) => member.id === person.id))
  const toggleAssignee = (id, on) => setDraft({ ...draft, assignee_ids: (on ? [...draft.assignee_ids, id] : draft.assignee_ids.filter((other) => other !== id)).sort((a, b) => a - b) })

  // What is under "Details", in a few words, so closing it does not hide what is set.
  const detailsSummary = [
    draft.start_date && `Starts ${draft.start_date}`,
    draft.repeat_every && repeatLabel(draft.repeat_every),
    kinds.find((kind) => String(kind.id) === String(draft.team_kind_id))?.name,
    draft.estimate_hours && `${draft.estimate_hours} h`,
    draft.tags,
  ].filter(Boolean).join(' · ') || 'Start date, repeat, kind of work, estimate, tags'
  const tabs = [
    ...(task.parent ? [] : [{ id: 'subtasks', label: 'Subtasks', count: task.subtasks_total }]),
    { id: 'checklist', label: 'Checklist', count: (task.checklist ?? []).length },
    { id: 'time', label: 'Time', count: (task.time_entries ?? []).length },
    { id: 'comments', label: 'Comments', count: (task.comments ?? []).length },
    { id: 'files', label: 'Files', count: (task.files ?? []).length },
    { id: 'waits', label: 'Waits for', count: (task.waits_for ?? []).length },
    { id: 'history', label: 'History', count: (task.history ?? []).length },
  ]

  return (
    <div className="team-panel">
      {task.parent && <p><button type="button" className="team-link" onClick={() => onOpen(task.parent.id)}>Back to “{task.parent.title}”</button></p>}
      {closed && <Alert variant="warning">This is archived. Restore it before changing it.</Alert>}
      <TaskReview task={task} userId={userId} closed={closed} onChanged={onChanged} />
      <form className="ui-form" onSubmit={save} noValidate>
        <fieldset className="team-fields" disabled={closed}>
          <Input label="Title" required maxLength={160} value={draft.title} onChange={set('title')} />
          <div className="team-form-grid3">
            <StatusSelect label="Status" steps={stepsFor(setup?.statuses, task.list_id ?? task.list?.id)} value={draft.status} disabled={!canStatus} onChange={set('status')} helperText={closed ? undefined : !canStatus ? 'Only the people on this task, its creator or a department lead can change it.' : task.permissions.approve === false ? `${task.reviewer.name} or a department lead approves it as done.` : undefined} />
            <Select label="Priority" value={draft.priority} onChange={set('priority')}>
              {PRIORITIES.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
            </Select>
            <Input label="Due date" type="date" min={draft.start_date || undefined} value={draft.due_date} onChange={set('due_date')} />
          </div>
          {baseOf(draft.status) === 'blocked' && <Input label="Blocked by" required maxLength={500} disabled={!canStatus} value={draft.blocked_reason} onChange={set('blocked_reason')} />}
          <PersonPicker
            label="Assigned to"
            chosen={[...choosable, ...others].filter((person) => draft.assignee_ids.includes(person.id))}
            options={choosable}
            nameOf={(person) => (person.id === userId ? `${person.name} (me)` : person.name)}
            canRemove={(person) => choosable.some((member) => member.id === person.id)}
            onAdd={(person) => toggleAssignee(person.id, true)}
            onRemove={(person) => toggleAssignee(person.id, false)}
            placeholder={space.permissions.assign_others || leadsTeam ? 'Add a person' : 'Add yourself'}
            emptyText={space.permissions.assign_others ? 'No one else in this department.' : leadsTeam ? 'No one else in your team.' : 'You can only assign yourself.'}
          >
            {choosable.length === 0 && <p className="team-meta">{space.permissions.assign_others ? 'This department has no members yet.' : 'You can only assign yourself, and you are not a member here.'}</p>}
          </PersonPicker>
          {draft.assignee_ids.length > 0 && (
            <div className="trole" role="group" aria-label="Role on this task">
              <p className="trole-head"><b>Role on this task</b><span className="team-meta">What each person does here, for example Frontend developer.</span></p>
              <datalist id="trole-suggestions">{ROLE_SUGGESTIONS.map((role) => <option key={role} value={role} />)}</datalist>
              {[...choosable, ...others].filter((person) => draft.assignee_ids.includes(person.id)).map((person) => (
                <label key={person.id} className="trole-row">
                  <span>{person.id === userId ? `${person.name} (me)` : person.name}</span>
                  <input
                    className="ui-input"
                    list="trole-suggestions"
                    maxLength={60}
                    placeholder="Add a role"
                    aria-label={`Role of ${person.name}`}
                    disabled={!choosable.some((member) => member.id === person.id)}
                    value={draft.assignee_roles?.[person.id] ?? ''}
                    onChange={(event) => setDraft({ ...draft, assignee_roles: { ...draft.assignee_roles, [person.id]: event.target.value } })}
                  />
                </label>
              ))}
            </div>
          )}
          {task.permissions.set_reviewer ? (
            <Select label="Reviewer" value={draft.reviewer_id} onChange={set('reviewer_id')} helperText={draft.reviewer_id ? 'Asked when the task moves to In review. Only they or a department lead can mark it done.' : 'Without one, the department leads review it.'}>
              <option value="">No named reviewer</option>
              {(task.reviewer_choices ?? []).filter((person) => !draft.assignee_ids.includes(person.id) || String(person.id) === draft.reviewer_id).map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
            </Select>
          ) : task.reviewer && <p className="team-meta">Reviewer: {task.reviewer.id === userId ? `${task.reviewer.name} (me)` : task.reviewer.name}</p>}
          <Input label="Skills needed" maxLength={300} value={draft.required_skills} onChange={set('required_skills')} placeholder="For example Figma, Webflow" helperText="Separate with commas. You are told when someone on the task does not list one." />
          {!closed && (
            <AssignmentWarnings spaceId={space.id} taskId={task.id} skills={draft.required_skills} estimate={draft.estimate_hours}
              assigneeIds={task.status === 'done' ? [] : draft.assignee_ids} />
          )}
          <TaskPlanningFields spaceId={space.id} task={task} onChanged={onChanged} />
          <Textarea label="Description" rows={3} maxLength={10000} value={draft.description} onChange={set('description')} />
          {task.permissions.edit_criteria
            ? <Textarea label="Acceptance criteria" rows={2} maxLength={5000} placeholder="What has to be true for this to count as done" value={draft.acceptance_criteria} onChange={set('acceptance_criteria')} />
            : task.acceptance_criteria && <div><b>Acceptance criteria</b><p className="team-criteria">{task.acceptance_criteria}</p></div>}
          <div className="team-actions">
            <Button type="button" variant="secondary" size="sm" aria-expanded={showDetails} onClick={() => setDetails(!showDetails)}>{showDetails ? 'Hide details' : 'Details'}</Button>
            {!showDetails && <span className="team-meta">{detailsSummary}</span>}
          </div>
          {showDetails && <div className="team-fields">
          <Input label="Start date" type="date" value={draft.start_date} onChange={set('start_date')} />
          {!task.parent && task.permissions.set_repeat && (
            <Select label="Repeats" value={draft.repeat_every} onChange={set('repeat_every')} helperText={draft.repeat_every ? 'Needs a due date. The next one is made when this is done, or the morning after it was due.' : undefined}>
              <option value="">Does not repeat</option>
              {REPEATS.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
            </Select>
          )}
          {!task.permissions.set_repeat && task.repeat_every && <p className="team-meta">Repeats: {repeatLabel(task.repeat_every)}. A department lead changes this.</p>}
          <FieldRow>
            <Select label="Kind of work" value={draft.team_kind_id} onChange={set('team_kind_id')}>
              <option value="">None</option>
              {kinds.map((kind) => <option key={kind.id} value={kind.id}>{kind.name}</option>)}
            </Select>
            <Input label="Estimate (hours)" type="number" min="0" step="0.25" value={draft.estimate_hours} onChange={set('estimate_hours')} />
          </FieldRow>
          <Input label="Tags" maxLength={300} value={draft.tags} onChange={set('tags')} helperText={tags.length > 0 ? `Separate with commas. In use here: ${tags.join(', ')}` : 'Separate with commas, for example: shop, urgent fix'} />
          {setup?.fields.map((field) => {
            const value = draft.fields?.[field.id] ?? ''
            const change = (event) => setDraft({ ...draft, fields: { ...draft.fields, [field.id]: event.target.value } })
            return field.type === 'choice' ? (
              <Select key={field.id} label={field.name} value={value} onChange={change}>
                <option value="">None</option>
                {field.options.map((option) => <option key={option} value={option}>{option}</option>)}
              </Select>
            ) : <Input key={field.id} label={field.name} type={field.type === 'text' ? 'text' : field.type} maxLength={500} value={value} onChange={change} />
          })}
          {!task.parent && lists.length > 1 && (
            <Select label="List" value={draft.team_list_id} onChange={set('team_list_id')}>
              {lists.filter((list) => !list.archived || list.id === task.list_id).map((list) => <option key={list.id} value={list.id}>{list.name}</option>)}
            </Select>
          )}
          </div>}
        </fieldset>
        <ApiErrorMessage error={failure} />
        {isWarning && (
          <Alert variant="warning" title={`${openSubtasks(task)} ${openSubtasks(task) === 1 ? 'subtask is' : 'subtasks are'} still open`}>
            <Button type="button" size="sm" loading={busy} onClick={() => save(null, true)}>Finish anyway</Button>
          </Alert>
        )}
        {!closed && <div className="team-actions team-save-bar"><Button type="submit" loading={busy} disabled={!isDirty || !draft.title.trim()}>Save changes</Button></div>}
      </form>

      <div className="team-panel-meta">
        <div className="team-bar-track" role="progressbar" aria-label="Task progress" aria-valuenow={task.progress} aria-valuemin={0} aria-valuemax={100}><span style={{ width: `${task.progress}%` }} /></div>
        <span className="team-meta">{task.progress}% · Created by {task.created_by ?? 'someone who has left'}</span>
        {isAdmin && <Link className="team-link" to={taskRecordsLink(task.id)} title="Only administrators see these.">Snapshots and activity</Link>}
      </div>

      <Tabs tabs={tabs} activeTab={tab} onChange={setTab} label="Task sections" />

      {tab === 'waits' && <TaskWaits task={task} tasks={tasks} closed={closed} onOpen={onOpen} onChanged={onChanged} />}
      {tab === 'checklist' && <TaskChecklist task={task} closed={closed} onChanged={onChanged} />}
      {tab === 'time' && <TaskTime task={task} isAdmin={isAdmin} closed={closed} onChanged={onChanged} />}

      {tab === 'subtasks' && !task.parent && (
        <section>
          <h3>Subtasks {task.subtasks_total > 0 && `(${task.subtasks_done} of ${task.subtasks_total} done)`}</h3>
          <ul className="team-subtasks">
            {task.subtasks.map((sub) => (
              <li key={sub.id}>
                <input type="checkbox" aria-label={`${sub.title} is done`} checked={sub.status === 'done'} disabled={closed || busy || !sub.permissions.change_status || (sub.status !== 'done' && sub.permissions.approve === false)} onChange={(event) => finishSubtask(sub, event.target.checked)} />
                <button type="button" className="team-link" onClick={() => onOpen(sub.id)}>{sub.title}</button>
                <span className="team-meta">{STATUSES.find(([key]) => key === sub.status)?.[1]}{sub.assignees.length > 0 && ` · ${sub.assignees.map((person) => person.name).join(', ')}`}</span>
              </li>
            ))}
          </ul>
          {!closed && (
            <form className="team-inline" onSubmit={addSubtask}>
              <Input aria-label="New subtask" placeholder="Add a subtask" maxLength={160} value={subtitle} onChange={(event) => setSubtitle(event.target.value)} />
              <Button type="submit" variant="secondary" disabled={busy || !subtitle.trim()}>Add</Button>
            </form>
          )}
        </section>
      )}

      {tab === 'files' && <TaskFiles task={task} closed={closed} onChanged={onChanged} />}

      {tab === 'comments' && <TaskComments task={task} closed={closed} onChanged={onChanged} />}

      {tab === 'history' && <section>
        <h3>History</h3>
        <ul className="team-history">
          {task.history.map((event) => (
            <li key={event.id}>
              <strong>{event.actor ?? (['next_made', 'repeated'].includes(event.action) ? 'The schedule' : 'Someone')}</strong> {describe(event)} <span className="team-meta"><RelativeTime date={event.at} /></span>
              {event.action === 'changed' && (
                <ul>{event.changes.map((change) => <li key={change.field}>{change.field}{'from' in change || 'to' in change ? `: ${change.from ?? 'none'} → ${change.to ?? 'none'}` : ' changed'}</li>)}</ul>
              )}
            </li>
          ))}
        </ul>
      </section>}

      {!closed && !task.parent && space.permissions.setup && <SaveTemplate task={task} onChanged={onChanged} />}
      {!closed && !task.parent && task.permissions.set_repeat && <MoveTask task={task} spaceId={space.id} onMoved={() => { onChanged(); onClose() }} />}

      {!closed && task.permissions.delete && (
        <div className="team-actions team-panel-foot">
          {isDeleting ? (
            <>
              <span>Delete this task{task.subtasks_total > 0 && ' and its subtasks'}? {task.repeat_every && 'It will not repeat any more. '}A department lead can bring it back from Deleted tasks within 30 days.</span>
              <Button type="button" variant="danger" size="sm" loading={busy} onClick={remove}>Delete</Button>
              <Button type="button" variant="ghost" size="sm" onClick={() => setDeleting(false)}>Keep it</Button>
            </>
          ) : <Button type="button" variant="ghost" size="sm" onClick={() => setDeleting(true)}>Delete task</Button>}
        </div>
      )}
    </div>
  )
}

function describe(event) {
  if (event.action === 'created') return 'created the task'
  if (event.action === 'automation') return `was followed by a rule: ${event.changes[0]?.to}`
  if (event.action === 'wait_added') return `made this wait for “${event.changes[0]?.to}”`
  if (event.action === 'wait_removed') return `stopped this waiting for “${event.changes[0]?.from}”`
  if (event.action === 'next_made') return `made the next one, due ${event.changes[0]?.to}`
  if (event.action === 'repeated') return `made this task from the repeating one due ${event.changes[0]?.to}`
  if (event.action === 'subtask_added') return `added the subtask “${event.changes[0]?.to}”`
  if (event.action === 'restored') return 'brought the task back from the trash'
  if (event.action === 'subtask_deleted') return `deleted the subtask “${event.changes[0]?.from}”`
  const item = event.changes[0]?.to ?? event.changes[0]?.from
  if (event.action === 'checklist_added') return `added “${item}” to the checklist`
  if (event.action === 'checklist_done') return `ticked “${item}”`
  if (event.action === 'checklist_reopened') return `unticked “${item}”`
  if (event.action === 'checklist_removed') return `removed “${item}” from the checklist`
  if (event.action === 'file_added') return `added the file “${item}”`
  if (event.action === 'file_removed') return `removed the file “${item}”`
  return 'made changes'
}
