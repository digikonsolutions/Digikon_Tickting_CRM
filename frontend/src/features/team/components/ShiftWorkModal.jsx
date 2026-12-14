import { useCallback, useState } from 'react'
import { authService, getErrorMessage } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Avatar, Button, DueText, Modal, Select, Skeleton } from '../../../components/ui'
import { canTakeFrom } from '../teamTasks'

const round = (value) => Math.round(value * 10) / 10
const hours = (value) => `${round(value)} h`
const estimateOf = (task) => Number(task.estimate_hours ?? 0) / Math.max(1, task.assignees?.length ?? 1)

function roomText(row) {
  if (row.away) return 'away all week'
  if (row.over > 0) return `${hours(row.over)} over this week`
  return `${hours(row.free)} free this week`
}

/**
 * Shift work: pick some of one person's open tasks and hand them to someone with room. For a department lead in the
 * departments they lead, and for the administrator everywhere. A task goes only to someone in its department.
 */
export function ShiftWorkModal({ from, people, initialTo = '', onClose, onDone }) {
  const { data, error, isLoading } = useAsync(useCallback(() => authService.getTeamTasks({ assignee: from.user.id, led: 1, sort: 'due' }), [from.user.id]))
  const takers = people.filter((row) => row.user.id !== from.user.id && !row.away).sort((a, b) => a.percent - b.percent)
  // Starts on the person with the most room who is in a department where this work is.
  const [to, setTo] = useState(String(initialTo || (takers.find((row) => canTakeFrom(from, row)) ?? takers[0])?.user.id || ''))
  const [nothingFits, setNothingFits] = useState(false)
  const [picked, setPicked] = useState(() => new Set())
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState('')
  const [result, setResult] = useState(null)

  const target = takers.find((row) => String(row.user.id) === to)
  const tasks = data?.tasks ?? []
  const canTake = (task) => Boolean(target) && (data?.assignable?.[task.space.id] ?? []).some((person) => person.id === target.user.id)
  const chosen = tasks.filter((task) => picked.has(task.id) && canTake(task))
  const moving = round(chosen.reduce((sum, task) => sum + estimateOf(task), 0))

  const toggle = (id) => {
    setNothingFits(false)
    setPicked((current) => {
      const next = new Set(current)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })
  }

  // Picks the tasks due last first until the overload is covered, and never more than the new person has room for.
  const suggest = () => {
    const room = target?.free ?? 0
    const aim = from.over > 0 ? from.over : room
    const order = tasks.filter(canTake).filter((task) => estimateOf(task) > 0).sort((a, b) => (b.due_date ?? '9999').localeCompare(a.due_date ?? '9999'))
    const next = new Set()
    let sum = 0
    for (const task of order) {
      if (sum >= aim) break
      if (sum + estimateOf(task) > room) continue
      next.add(task.id)
      sum += estimateOf(task)
    }
    setNothingFits(next.size === 0)
    setPicked(next)
  }

  async function submit() {
    setBusy(true)
    setFailure('')
    try {
      setResult(await authService.shiftTeamWork({ fromUserId: from.user.id, toUserId: target.user.id, taskIds: chosen.map((task) => task.id) }))
    } catch (problem) {
      setFailure(getErrorMessage(problem))
    } finally {
      setBusy(false)
    }
  }

  const finish = () => {
    onDone?.(result)
    onClose()
  }

  if (result) {
    return (
      <Modal open onClose={finish} title="Work shifted" footer={<Button type="button" onClick={finish}>Done</Button>}>
        <div className="tshift-done">
          <Alert variant={result.moved.length > 0 ? 'success' : 'warning'}>
            {result.moved.length > 0
              ? `${result.moved.length} ${result.moved.length === 1 ? 'task' : 'tasks'} (${hours(result.hours)}) moved from ${from.user.name} to ${target.user.name}. They were told.`
              : 'Nothing was moved.'}
          </Alert>
          {result.skipped.length > 0 && (
            <ul className="tshift-skipped" aria-label="Not moved">
              {result.skipped.map((row) => <li key={row.id}><b>{row.title ?? 'A task'}</b><span>{row.reason}</span></li>)}
            </ul>
          )}
        </div>
      </Modal>
    )
  }

  return (
    <Modal
      open
      onClose={onClose}
      title={`Shift work from ${from.user.name}`}
      className="tshift"
      footer={(
        <>
          <Button type="button" variant="ghost" disabled={busy} onClick={onClose}>Cancel</Button>
          <Button type="button" loading={busy} disabled={!target || chosen.length === 0} onClick={submit}>
            {chosen.length > 0 ? `Move ${chosen.length} ${chosen.length === 1 ? 'task' : 'tasks'}` : 'Move tasks'}
          </Button>
        </>
      )}
    >
      <div className="tshift-people">
        <div className={`tshift-who is-${from.level}`}>
          <Avatar name={from.user.name} size="sm" />
          <span><b>{from.user.name}</b><small>{roomText(from)}</small></span>
        </div>
        <span className="tshift-arrow" aria-hidden="true">→</span>
        <div className="tshift-to">
          <Select label="Give it to" value={to} onChange={(event) => { setTo(event.target.value); setNothingFits(false) }}>
            {takers.length === 0 && <option value="">Nobody else is in</option>}
            {takers.map((row) => <option key={row.user.id} value={row.user.id}>{row.user.name} · {roomText(row)}</option>)}
          </Select>
        </div>
      </div>

      {(error || failure) && <Alert variant="error">{failure || getErrorMessage(error)}</Alert>}
      {isLoading && !data && <Skeleton />}
      {data && tasks.length === 0 && <p className="team-meta">{from.user.name} has no open tasks in the departments you manage.</p>}
      {tasks.length > 0 && (
        <>
          <div className="tshift-listhead">
            <span>{tasks.length} open {tasks.length === 1 ? 'task' : 'tasks'}</span>
            <Button type="button" size="sm" variant="secondary" disabled={!target} onClick={suggest}>{from.over > 0 ? 'Pick enough to cover the overload' : 'Pick what fits'}</Button>
          </div>
          {nothingFits && target && <p className="tshift-warn" role="status">No task fits in the {hours(target.free)} {target.user.name} has free. Choose someone with more room, or tick a task yourself.</p>}
          <ul className="tshift-tasks">
            {tasks.map((task) => {
              const ok = canTake(task)
              return (
                <li key={task.id} className={ok ? '' : 'is-blocked'}>
                  <label>
                    <input type="checkbox" checked={ok && picked.has(task.id)} disabled={!ok} onChange={() => toggle(task.id)} />
                    <span className="tshift-task">
                      <b>{task.title}</b>
                      <small>
                        {task.space.name}
                        {task.assignees.length > 1 && ` · shared with ${task.assignees.length - 1}`}
                        {!ok && target && ` · ${target.user.name} is not in ${task.space.name}`}
                      </small>
                    </span>
                    <span className="tshift-meta">
                      <b>{task.estimate_hours ? hours(estimateOf(task)) : 'No estimate'}</b>
                      {task.due_date && <DueText dueDate={task.due_date} status={task.status} />}
                    </span>
                  </label>
                </li>
              )
            })}
          </ul>
        </>
      )}

      {target && (
        <div className="tshift-after" aria-live="polite">
          <div><span>{from.user.name}</span><b>{hours(from.estimated_hours)} → {hours(from.estimated_hours - moving)}</b><small>of {hours(from.capacity_hours)}</small></div>
          <div><span>{target.user.name}</span><b>{hours(target.estimated_hours)} → {hours(target.estimated_hours + moving)}</b><small>of {hours(target.capacity_hours)}</small></div>
          {target.estimated_hours + moving > target.capacity_hours && <p className="tshift-warn">This puts {target.user.name} over their week.</p>}
        </div>
      )}
    </Modal>
  )
}
