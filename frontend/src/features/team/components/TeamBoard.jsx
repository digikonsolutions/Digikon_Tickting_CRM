import { useState } from 'react'
import { DueText, PriorityBadge } from '../../../components/ui'
import { repeatLabel, STATUSES, statusValue, stepsFor } from '../teamTasks'
import { StatusSelect } from './StatusSelect'
import { TaskTags } from './TaskTags'
import { TaskTimerButton } from './TaskTimerButton'

/** The tasks as columns by status. A card is dragged to another column, or moved with its status box. */
export function TeamBoard({ tasks, steps, archived, busy, onOpen, onMove }) {
  const [dragged, setDragged] = useState(null)
  const [over, setOver] = useState(null)

  function drop(status) {
    const task = tasks.find((item) => item.id === dragged)
    setDragged(null)
    setOver(null)
    if (task && task.status !== status) onMove(task, status)
  }

  return (
    <div className="team-board">
      {STATUSES.map(([status, label]) => {
        const cards = tasks.filter((task) => task.status === status)
        return (
          <section
            key={status}
            aria-label={label}
            className={`team-column${over === status ? ' is-over' : ''}`}
            onDragOver={(event) => { if (dragged !== null) { event.preventDefault(); setOver(status) } }}
            onDragLeave={(event) => { if (!event.currentTarget.contains(event.relatedTarget)) setOver(null) }}
            onDrop={(event) => { event.preventDefault(); drop(status) }}
          >
            <h3>{label} <span>{cards.length}</span></h3>
            <ul>
              {cards.map((task) => {
                const movable = task.permissions.change_status && !archived
                const counts = [
                  task.subtasks_total > 0 && `${task.subtasks_done}/${task.subtasks_total} subtasks`,
                  task.checklist_total > 0 && `${task.checklist_done}/${task.checklist_total} checklist`,
                  task.repeat_every && repeatLabel(task.repeat_every),
                  task.waiting_on > 0 && `waits for ${task.waiting_on}`,
                ].filter(Boolean).join(' · ')
                return (
                  <li
                    key={task.id}
                    className="team-card"
                    draggable={movable && !busy}
                    onDragStart={(event) => { event.dataTransfer?.setData('text/plain', String(task.id)); setDragged(task.id) }}
                    onDragEnd={() => { setDragged(null); setOver(null) }}
                  >
                    <button type="button" className="team-link team-title" onClick={() => onOpen(task.id)}>{task.title}</button>
                    <span className="team-meta">{task.assignees.length ? task.assignees.map((person) => (person.role ? `${person.name} · ${person.role}` : person.name)).join(', ') : 'Nobody'}</span>
                    {counts && <span className="team-meta">{counts}</span>}
                    {task.blocked_reason && <span className="team-blocked">Blocked by: {task.blocked_reason}</span>}
                    <TaskTags tags={task.tags} />
                    <div className="team-actions">
                      <PriorityBadge priority={task.priority} />
                      {task.due_date && <DueText dueDate={task.due_date} status={task.status} />}
                      {!archived && <TaskTimerButton task={task} />}
                    </div>
                    {movable && (
                      <StatusSelect steps={stepsFor(steps, task.list_id)} aria-label={`Status of ${task.title}`} value={statusValue(task)} disabled={busy} onChange={(event) => onMove(task, event.target.value)} />
                    )}
                  </li>
                )
              })}
            </ul>
          </section>
        )
      })}
    </div>
  )
}
