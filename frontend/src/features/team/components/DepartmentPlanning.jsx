import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Badge, Button, EmptyState, Input, Modal, Select, Skeleton, Textarea, useToast } from '../../../components/ui'
import { addDays, daysBetween, statusLabel, today } from '../teamTasks'
import { appLocale } from '../../../lib/locale'

const day = (date) => new Date(`${date}T00:00:00Z`).toLocaleDateString(appLocale(), { timeZone: 'UTC', day: 'numeric', month: 'short' })
const percent = (done, total) => (total > 0 ? Math.round((done / total) * 100) : 0)

function Progress({ done, total, label }) {
  const value = percent(done, total)
  return (
    <div className="tplan-progress">
      <div className="tplan-bar" role="progressbar" aria-label={label} aria-valuenow={value} aria-valuemin={0} aria-valuemax={100}><span style={{ width: `${value}%` }} /></div>
      <span>{done} of {total} done · {value}%</span>
    </div>
  )
}

/** Runs a change, then refreshes; shows what the server refused. */
function useAction(reload, onChanged) {
  const { showToast } = useToast()
  const [failure, setFailure] = useState(null)
  const [busy, setBusy] = useState(false)
  const run = async (work, message) => {
    setBusy(true)
    setFailure(null)
    try {
      await work()
      if (message) showToast(message)
      reload()
      onChanged?.()
    } catch (reason) {
      setFailure(reason)
    } finally {
      setBusy(false)
    }
  }
  return { run, busy, failure }
}

function SprintModal({ sprint, onSubmit, onClose }) {
  const start = today()
  const [form, setForm] = useState({ name: sprint?.name ?? '', goal: sprint?.goal ?? '', start_date: sprint?.start_date ?? start, end_date: sprint?.end_date ?? addDays(start, 13) })
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const set = (key) => (event) => setForm({ ...form, [key]: event.target.value })
  async function save(event) {
    event.preventDefault()
    setBusy(true)
    setFailure(null)
    try {
      await onSubmit({ name: form.name.trim(), goal: form.goal.trim() || null, start_date: form.start_date, end_date: form.end_date })
    } catch (reason) {
      setFailure(reason)
      setBusy(false)
    }
  }
  return (
    <Modal open onClose={onClose} title={sprint ? 'Edit sprint' : 'New sprint'}>
      <form className="ui-form" onSubmit={save} noValidate>
        <Input label="Sprint name" required maxLength={120} placeholder="For example: Sprint 12" value={form.name} onChange={set('name')} />
        <Textarea label="Sprint goal" rows={2} maxLength={500} placeholder="What should be true when this sprint ends?" value={form.goal} onChange={set('goal')} />
        <div className="team-form-grid">
          <Input label="Starts" type="date" value={form.start_date} onChange={set('start_date')} />
          <Input label="Ends" type="date" min={form.start_date} value={form.end_date} onChange={set('end_date')} />
        </div>
        <ApiErrorMessage error={failure} />
        <div className="team-actions"><Button type="submit" loading={busy} disabled={!form.name.trim() || !form.start_date || !form.end_date || form.end_date < form.start_date}>{sprint ? 'Save sprint' : 'Create sprint'}</Button></div>
      </form>
    </Modal>
  )
}

function CompleteModal({ sprint, others, left, onSubmit, onClose }) {
  const [moveTo, setMoveTo] = useState(others[0] ? String(others[0].id) : '')
  const [busy, setBusy] = useState(false)
  return (
    <Modal open onClose={onClose} title={`Finish ${sprint.name}`}>
      <div className="ui-form">
        <p>{sprint.done} of {sprint.total} tasks are done.{left > 0 ? ` ${left} ${left === 1 ? 'is' : 'are'} not finished.` : ' Everything is finished.'}</p>
        {left > 0 && (
          <Select label="Move what is left to" value={moveTo} onChange={(event) => setMoveTo(event.target.value)}>
            {others.map((other) => <option key={other.id} value={other.id}>{other.name}</option>)}
            <option value="">Back to the backlog</option>
          </Select>
        )}
        <div className="team-actions">
          <Button type="button" loading={busy} onClick={async () => { setBusy(true); await onSubmit(moveTo ? Number(moveTo) : null) }}>Finish sprint</Button>
          <Button type="button" variant="ghost" disabled={busy} onClick={onClose}>Cancel</Button>
        </div>
      </div>
    </Modal>
  )
}

function TaskRows({ tasks, onOpen, extra }) {
  if (tasks.length === 0) return <p className="team-meta">Nothing here yet.</p>
  return (
    <ul className="tplan-tasks">
      {tasks.map((task) => (
        <li key={task.id}>
          <button type="button" className="team-link" onClick={() => onOpen(task.id)}>{task.title}</button>
          <span className="team-meta">{task.step?.name ?? statusLabel(task.status)}{task.assignees.length > 0 && ` · ${task.assignees.map((person) => person.name.split(' ')[0]).join(', ')}`}</span>
          {extra?.(task)}
        </li>
      ))}
    </ul>
  )
}

/** Sprints: the running one with its progress, the ones planned, the backlog and the finished ones. */
export function DepartmentSprints({ space, tasks, onOpen, onChanged }) {
  const { data, error, isLoading, reload } = useAsync(useCallback(() => authService.getTeamPlanning(space.id), [space.id]))
  const { run, busy, failure } = useAction(reload, onChanged)
  const [editing, setEditing] = useState(undefined)
  const [finishing, setFinishing] = useState(null)
  const sprints = data?.sprints ?? []
  const canPlan = Boolean(data?.can_plan)
  const active = sprints.find((sprint) => sprint.status === 'active')
  const planned = sprints.filter((sprint) => sprint.status === 'planned')
  const completed = sprints.filter((sprint) => sprint.status === 'completed')
  const top = tasks.filter((task) => !task.parent_id)
  const inSprint = (id) => top.filter((task) => task.sprint_id === id)
  const backlog = top.filter((task) => !task.sprint_id && task.status !== 'done')
  const open = [...sprints.filter((sprint) => sprint.status !== 'completed')]
  const move = (task, sprintId) => run(() => authService.setTeamTaskPlanning(task.id, { sprint_id: sprintId }))

  return (
    <section className="tplan" aria-label="Sprints">
      <div className="tplan-head">
        <div><h2>Sprints</h2><p className="team-meta">Work in short, fixed time boxes. Plan it, run it, finish it.</p></div>
        {canPlan && <Button type="button" onClick={() => setEditing(null)}>New sprint</Button>}
      </div>
      <ApiErrorMessage error={failure ?? error} />
      {isLoading && !data && <Skeleton />}
      {data && sprints.length === 0 && (
        <EmptyState title="No sprints yet">{canPlan ? 'Create a sprint, move tasks into it from the backlog, then start it.' : 'A department lead plans the sprints.'}</EmptyState>
      )}

      {active && (
        <article className="tplan-card is-active" aria-label={`Running sprint ${active.name}`}>
          <header>
            <div>
              <Badge variant="success">Running</Badge>
              <h3>{active.name}</h3>
              <span className="team-meta">{day(active.start_date)} to {day(active.end_date)} · {daysBetween(today(), active.end_date) >= 0 ? `${daysBetween(today(), active.end_date)} days left` : `${Math.abs(daysBetween(today(), active.end_date))} days over`}</span>
            </div>
            {canPlan && (
              <div className="team-actions">
                <Button type="button" variant="secondary" size="sm" onClick={() => setEditing(active)}>Edit</Button>
                <Button type="button" size="sm" onClick={() => setFinishing(active)}>Finish sprint</Button>
              </div>
            )}
          </header>
          {active.goal && <p className="tplan-goal">{active.goal}</p>}
          <Progress done={active.done} total={active.total} label={`${active.name} progress`} />
          <TaskRows tasks={inSprint(active.id)} onOpen={onOpen} extra={canPlan ? (task) => <Button type="button" variant="ghost" size="sm" disabled={busy} onClick={() => move(task, null)}>Remove</Button> : undefined} />
        </article>
      )}

      {planned.map((sprint) => (
        <article key={sprint.id} className="tplan-card" aria-label={`Planned sprint ${sprint.name}`}>
          <header>
            <div>
              <Badge>Planned</Badge>
              <h3>{sprint.name}</h3>
              <span className="team-meta">{day(sprint.start_date)} to {day(sprint.end_date)} · {sprint.total} {sprint.total === 1 ? 'task' : 'tasks'}{sprint.hours > 0 && ` · ${sprint.hours} h planned`}</span>
            </div>
            {canPlan && (
              <div className="team-actions">
                <Button type="button" size="sm" disabled={busy || Boolean(active)} title={active ? 'Finish the running sprint first' : undefined} onClick={() => run(() => authService.startTeamSprint(sprint.id), 'Sprint started.')}>Start</Button>
                <Button type="button" variant="secondary" size="sm" onClick={() => setEditing(sprint)}>Edit</Button>
                <Button type="button" variant="ghost" size="sm" disabled={busy} onClick={() => run(() => authService.deleteTeamSprint(sprint.id), 'Sprint deleted. Its tasks are back in the backlog.')}>Delete</Button>
              </div>
            )}
          </header>
          {sprint.goal && <p className="tplan-goal">{sprint.goal}</p>}
          <TaskRows tasks={inSprint(sprint.id)} onOpen={onOpen} extra={canPlan ? (task) => <Button type="button" variant="ghost" size="sm" disabled={busy} onClick={() => move(task, null)}>Remove</Button> : undefined} />
        </article>
      ))}

      {data && (
        <article className="tplan-card" aria-label="Backlog">
          <header><div><h3>Backlog</h3><span className="team-meta">{backlog.length} open {backlog.length === 1 ? 'task' : 'tasks'} not in a sprint</span></div></header>
          <TaskRows
            tasks={backlog}
            onOpen={onOpen}
            extra={canPlan && open.length > 0 ? (task) => (
              <select className="ui-select tplan-move" aria-label={`Add ${task.title} to a sprint`} value="" disabled={busy} onChange={(event) => event.target.value && move(task, Number(event.target.value))}>
                <option value="">Add to sprint…</option>
                {open.map((sprint) => <option key={sprint.id} value={sprint.id}>{sprint.name}</option>)}
              </select>
            ) : undefined}
          />
        </article>
      )}

      {completed.length > 0 && (
        <details className="tplan-done">
          <summary>Finished sprints ({completed.length})</summary>
          <ul>
            {completed.map((sprint) => (
              <li key={sprint.id}>
                <b>{sprint.name}</b>
                <span className="team-meta">{day(sprint.start_date)} to {day(sprint.end_date)} · {sprint.done} of {sprint.total} done ({percent(sprint.done, sprint.total)}%)</span>
              </li>
            ))}
          </ul>
        </details>
      )}

      {editing !== undefined && (
        <SprintModal
          sprint={editing}
          onClose={() => setEditing(undefined)}
          onSubmit={async (values) => {
            await (editing ? authService.updateTeamSprint(editing.id, values) : authService.createTeamSprint(space.id, values))
            setEditing(undefined)
            reload()
          }}
        />
      )}
      {finishing && (
        <CompleteModal
          sprint={finishing}
          others={planned}
          left={inSprint(finishing.id).filter((task) => task.status !== 'done').length}
          onClose={() => setFinishing(null)}
          onSubmit={async (moveTo) => { await run(() => authService.completeTeamSprint(finishing.id, moveTo), 'Sprint finished.'); setFinishing(null) }}
        />
      )}
    </section>
  )
}

const GOAL_STATUS = { active: ['Active', 'info'], achieved: ['Achieved', 'success'], dropped: ['Dropped', 'slate'] }

function GoalModal({ goal, members, onSubmit, onClose }) {
  const [form, setForm] = useState({ title: goal?.title ?? '', description: goal?.description ?? '', owner_id: goal?.owner ? String(goal.owner.id) : '', due_date: goal?.due_date ?? '' })
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const set = (key) => (event) => setForm({ ...form, [key]: event.target.value })
  async function save(event) {
    event.preventDefault()
    setBusy(true)
    setFailure(null)
    try {
      await onSubmit({ title: form.title.trim(), description: form.description.trim() || null, owner_id: form.owner_id ? Number(form.owner_id) : null, due_date: form.due_date || null })
    } catch (reason) {
      setFailure(reason)
      setBusy(false)
    }
  }
  return (
    <Modal open onClose={onClose} title={goal ? 'Edit goal' : 'New goal'}>
      <form className="ui-form" onSubmit={save} noValidate>
        <Input label="Goal" required maxLength={160} placeholder="For example: Launch the new website" value={form.title} onChange={set('title')} />
        <Textarea label="What does success look like?" rows={3} maxLength={2000} value={form.description} onChange={set('description')} />
        <div className="team-form-grid">
          <Select label="Owner" value={form.owner_id} onChange={set('owner_id')}>
            <option value="">No owner</option>
            {members.filter((person) => person.is_active !== false).map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
          </Select>
          <Input label="Target date" type="date" value={form.due_date} onChange={set('due_date')} />
        </div>
        <ApiErrorMessage error={failure} />
        <div className="team-actions"><Button type="submit" loading={busy} disabled={!form.title.trim()}>{goal ? 'Save goal' : 'Create goal'}</Button></div>
      </form>
    </Modal>
  )
}

/** Goals: what the department works towards. Progress is the share of linked tasks that are done. */
export function DepartmentGoals({ space, tasks, onOpen, onChanged }) {
  const { data, error, isLoading, reload } = useAsync(useCallback(() => authService.getTeamPlanning(space.id), [space.id]))
  const { run, busy, failure } = useAction(reload, onChanged)
  const [editing, setEditing] = useState(undefined)
  const [openId, setOpenId] = useState(null)
  const canPlan = Boolean(data?.can_plan)
  const goals = data?.goals ?? []
  const linked = (id) => tasks.filter((task) => !task.parent_id && task.goal_id === id)

  return (
    <section className="tplan" aria-label="Goals">
      <div className="tplan-head">
        <div><h2>Goals</h2><p className="team-meta">What {space.name} is working towards. Link tasks to a goal in the task panel.</p></div>
        {canPlan && <Button type="button" onClick={() => setEditing(null)}>New goal</Button>}
      </div>
      <ApiErrorMessage error={failure ?? error} />
      {isLoading && !data && <Skeleton />}
      {data && goals.length === 0 && <EmptyState title="No goals yet">{canPlan ? 'Add a goal, then link the tasks that move it forward.' : 'A department lead sets the goals.'}</EmptyState>}
      <div className="tplan-goals">
        {goals.map((goal) => {
          const [label, variant] = GOAL_STATUS[goal.status] ?? GOAL_STATUS.active
          const overdue = goal.status === 'active' && goal.due_date && goal.due_date < today()
          return (
            <article key={goal.id} className="tplan-card" aria-label={goal.title}>
              <header>
                <div>
                  <Badge variant={variant}>{label}</Badge>{overdue && <Badge variant="danger">Past its date</Badge>}
                  <h3>{goal.title}</h3>
                  <span className="team-meta">{goal.owner ? `Owner ${goal.owner.name}` : 'No owner'}{goal.due_date && ` · by ${day(goal.due_date)}`}</span>
                </div>
              </header>
              {goal.description && <p className="tplan-goal">{goal.description}</p>}
              <Progress done={goal.done} total={goal.total} label={`${goal.title} progress`} />
              <div className="team-actions">
                <Button type="button" variant="ghost" size="sm" aria-expanded={openId === goal.id} onClick={() => setOpenId(openId === goal.id ? null : goal.id)}>{goal.total} linked {goal.total === 1 ? 'task' : 'tasks'}</Button>
                {canPlan && goal.status === 'active' && <Button type="button" variant="secondary" size="sm" disabled={busy} onClick={() => run(() => authService.updateTeamGoal(goal.id, { status: 'achieved' }), 'Goal achieved.')}>Mark achieved</Button>}
                {canPlan && goal.status !== 'active' && <Button type="button" variant="secondary" size="sm" disabled={busy} onClick={() => run(() => authService.updateTeamGoal(goal.id, { status: 'active' }))}>Reopen</Button>}
                {canPlan && goal.status === 'active' && <Button type="button" variant="ghost" size="sm" disabled={busy} onClick={() => run(() => authService.updateTeamGoal(goal.id, { status: 'dropped' }))}>Drop</Button>}
                {canPlan && <Button type="button" variant="ghost" size="sm" onClick={() => setEditing(goal)}>Edit</Button>}
                {canPlan && <Button type="button" variant="ghost" size="sm" disabled={busy} onClick={() => run(() => authService.deleteTeamGoal(goal.id), 'Goal deleted.')}>Delete</Button>}
              </div>
              {openId === goal.id && <TaskRows tasks={linked(goal.id)} onOpen={onOpen} />}
            </article>
          )
        })}
      </div>
      {editing !== undefined && (
        <GoalModal
          goal={editing}
          members={space.members}
          onClose={() => setEditing(undefined)}
          onSubmit={async (values) => {
            await (editing ? authService.updateTeamGoal(editing.id, values) : authService.createTeamGoal(space.id, values))
            setEditing(undefined)
            reload()
          }}
        />
      )}
    </section>
  )
}

/** In the task panel: which sprint and goal a task belongs to. Only leads see it. */
export function TaskPlanningFields({ spaceId, task, onChanged }) {
  const { data } = useAsync(useCallback(() => authService.getTeamPlanning(spaceId), [spaceId]))
  const { run, busy, failure } = useAction(() => {}, onChanged)
  if (!data?.can_plan || task.parent_id) return null
  const sprints = data.sprints.filter((sprint) => sprint.status !== 'completed' || sprint.id === task.sprint_id)
  const goals = data.goals.filter((goal) => goal.status === 'active' || goal.id === task.goal_id)
  if (sprints.length === 0 && goals.length === 0) return null
  const change = (key) => (event) => run(() => authService.setTeamTaskPlanning(task.id, { [key]: event.target.value ? Number(event.target.value) : null }), 'Saved.')
  return (
    <div className="tplan-fields team-form-grid">
      <Select label="Sprint" value={task.sprint_id ? String(task.sprint_id) : ''} disabled={busy} onChange={change('sprint_id')}>
        <option value="">Backlog</option>
        {sprints.map((sprint) => <option key={sprint.id} value={sprint.id}>{sprint.name}{sprint.status === 'active' ? ' (running)' : ''}</option>)}
      </Select>
      <Select label="Goal" value={task.goal_id ? String(task.goal_id) : ''} disabled={busy} onChange={change('goal_id')}>
        <option value="">No goal</option>
        {goals.map((goal) => <option key={goal.id} value={goal.id}>{goal.title}</option>)}
      </Select>
      <ApiErrorMessage error={failure} />
    </div>
  )
}