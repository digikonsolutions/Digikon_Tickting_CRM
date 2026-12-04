import { useState } from 'react'
import { EmptyState } from '../../../components/ui'
import { PRIORITIES, STATUSES } from '../teamTasks'

/**
 * The list view the way a work tracker shows it: one header row, then a block per status with its count that can be
 * folded away. Each column is { key, label, render }; render gets the value and the task.
 */
const GROUPINGS = [['status', 'Status'], ['assignee', 'Assignee'], ['priority', 'Priority']]

/** The blocks for a way of grouping: by status, by priority, or by assignee (a task with several holders is in each). */
function groupsFor(by, tasks) {
  if (by === 'priority') return [...PRIORITIES].reverse().map(([key, label]) => ({ key, label, rows: tasks.filter((task) => task.priority === key) }))
  if (by === 'assignee') {
    const people = new Map()
    tasks.forEach((task) => task.assignees.forEach((person) => people.set(person.id, person.name)))
    const named = [...people].sort((a, b) => a[1].localeCompare(b[1])).map(([id, label]) => ({ key: `p${id}`, label, rows: tasks.filter((task) => task.assignees.some((person) => person.id === id)) }))
    return [...named, { key: 'none', label: 'Unassigned', rows: tasks.filter((task) => task.assignees.length === 0) }]
  }
  return STATUSES.map(([key, label]) => ({ key, label, rows: tasks.filter((task) => task.status === key) }))
}

export function GroupedTasks({ tasks, columns, emptyText }) {
  const [folded, setFolded] = useState({})
  const [by, setBy] = useState('status')
  const groups = groupsFor(by, tasks).filter((group) => group.rows.length > 0)
  if (groups.length === 0) return <EmptyState title="No tasks here">{emptyText}</EmptyState>

  const template = { gridTemplateColumns: columns.map((column) => column.width ?? 'minmax(0, 1fr)').join(' ') }

  return (
    <>
    <div className="team-groupby">
      <label>Group by{' '}
        <select aria-label="Group by" value={by} onChange={(event) => { setBy(event.target.value); setFolded({}) }}>
          {GROUPINGS.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
        </select>
      </label>
    </div>
    <div className="team-tasklist" role="table" aria-label="Tasks">
      <div className="team-tasklist-head" role="row" style={template}>
        {columns.map((column) => <span key={column.key} role="columnheader">{column.label}</span>)}
      </div>
      {groups.map((group) => (
        <section key={group.key} className={`team-status-group${by === 'status' ? ` is-${group.key}` : ''}`}>
          <h3>
            <button type="button" aria-expanded={!folded[group.key]} aria-label={`${group.label}, ${group.rows.length}`} onClick={() => setFolded({ ...folded, [group.key]: !folded[group.key] })}>
              <i aria-hidden="true" />
              <span>{group.label}</span>
              <small>{group.rows.length}</small>
            </button>
          </h3>
          {!folded[group.key] && group.rows.map((task) => (
            <div key={task.id} className="team-taskrow" role="row" style={template}>
              {columns.map((column) => (
                <div key={column.key} className="team-taskcell" role="cell" data-label={column.label}>
                  {column.render ? column.render(task[column.key], task) : task[column.key]}
                </div>
              ))}
            </div>
          ))}
        </section>
      ))}
    </div>
    </>
  )
}
