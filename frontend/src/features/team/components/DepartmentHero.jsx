import { Avatar, Badge } from '../../../components/ui'
import { isOverdue } from '../teamTasks'

const SHOWN = 6

/** Who and how much: the department's name, its people and a strip of counts by status. */
export function DepartmentHero({ space, tasks, actions }) {
  const top = tasks.filter((task) => !task.parent_id)
  const count = (status) => top.filter((task) => task.status === status).length
  const stats = [
    ['Open', top.filter((task) => task.status !== 'done').length, ''],
    ['In progress', count('in_progress'), ''],
    ['In review', count('in_review'), ''],
    ['Blocked', count('blocked'), count('blocked') > 0 ? 'is-danger' : ''],
    ['Overdue', top.filter(isOverdue).length, top.some(isOverdue) ? 'is-danger' : ''],
    ['Done', count('done'), 'is-done'],
  ]
  const leads = space.members.filter((person) => person.is_lead && person.is_active !== false)

  return (
    <header className="team-hero">
      <div className="team-hero-top">
        <span className="team-space-tile team-hero-tile" aria-hidden="true">{space.name.slice(0, 1).toUpperCase()}</span>
        <div className="team-hero-title">
          <h1>{space.name}</h1>
          {space.description && <p>{space.description}</p>}
          <div className="team-hero-people">
            {space.members.length === 0 ? <span className="team-meta">No members yet.</span> : (
              <>
                {[...space.members].filter((person) => person.is_active !== false).sort((a, b) => Number(b.is_lead) - Number(a.is_lead)).slice(0, SHOWN).map((person) => (
                  <span key={person.id} className={`team-person${person.is_lead ? ' is-lead' : ''}`}>
                    <Avatar name={person.name} size="sm" />
                    <span><b>{person.name}</b><small>{person.is_lead ? 'Department lead' : person.headline || 'Member'}</small></span>
                  </span>
                ))}
                {space.members.length > SHOWN && <span className="team-person-more">+{space.members.length - SHOWN} more</span>}
                {leads.length === 0 && <Badge variant="warning">No department lead</Badge>}
                {space.archived && <Badge>Archived</Badge>}
              </>
            )}
          </div>
        </div>
        <div className="team-hero-actions">{actions}</div>
      </div>
      <dl className="team-stats" aria-label="Tasks by status">
        {stats.map(([label, value, tone]) => <div key={label} className={tone}><dt>{label}</dt><dd>{value}</dd></div>)}
      </dl>
    </header>
  )
}
