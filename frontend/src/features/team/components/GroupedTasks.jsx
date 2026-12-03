import { useState } from 'react'
import { EmptyState, Table } from '../../../components/ui'
import { STATUSES } from '../teamTasks'

/** The list view the way a work tracker shows it: one table per status, each with its count and able to fold away. */
export function GroupedTasks({ tasks, columns, emptyText }) {
  const [folded, setFolded] = useState({})
  const groups = STATUSES.map(([key, label]) => ({ key, label, rows: tasks.filter((task) => task.status === key) })).filter((group) => group.rows.length > 0)
  if (groups.length === 0) return <EmptyState title="No tasks here">{emptyText}</EmptyState>

  return (
    <div className="team-groups">
      {groups.map((group) => (
        <section key={group.key} className={`team-status-group is-${group.key}`}>
          <h3>
            <button type="button" aria-expanded={!folded[group.key]} aria-label={`${group.label}, ${group.rows.length}`} onClick={() => setFolded({ ...folded, [group.key]: !folded[group.key] })}>
              <i aria-hidden="true" />
              <span>{group.label}</span>
              <small>{group.rows.length}</small>
            </button>
          </h3>
          {!folded[group.key] && <Table columns={columns} rows={group.rows} emptyTitle="Nothing here" />}
        </section>
      ))}
    </div>
  )
}
