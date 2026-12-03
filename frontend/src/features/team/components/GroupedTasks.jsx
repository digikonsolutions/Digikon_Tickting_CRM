import { useState } from 'react'
import { EmptyState } from '../../../components/ui'
import { STATUSES } from '../teamTasks'

/**
 * The list view the way a work tracker shows it: one header row, then a block per status with its count that can be
 * folded away. Each column is { key, label, render }; render gets the value and the task.
 */
export function GroupedTasks({ tasks, columns, emptyText }) {
  const [folded, setFolded] = useState({})
  const groups = STATUSES.map(([key, label]) => ({ key, label, rows: tasks.filter((task) => task.status === key) })).filter((group) => group.rows.length > 0)
  if (groups.length === 0) return <EmptyState title="No tasks here">{emptyText}</EmptyState>

  const template = { gridTemplateColumns: columns.map((column) => column.width ?? 'minmax(0, 1fr)').join(' ') }

  return (
    <div className="team-tasklist" role="table" aria-label="Tasks">
      <div className="team-tasklist-head" role="row" style={template}>
        {columns.map((column) => <span key={column.key} role="columnheader">{column.label}</span>)}
      </div>
      {groups.map((group) => (
        <section key={group.key} className={`team-status-group is-${group.key}`}>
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
  )
}
