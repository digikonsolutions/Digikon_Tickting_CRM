import { Avatar, Button } from '../../../components/ui'
import { LIST_COLORS } from './ListModal'
import { appLocale } from '../../../lib/locale'

const colorOf = (list) => list.color ?? LIST_COLORS[list.id % LIST_COLORS.length]
const isOpen = (task) => task.status !== 'done' && !task.parent_id

/** The department's lists as tabs with their open-task counts, so a project is one click away. */
export function ListStrip({ lists, tasks, value, onChange, onNew }) {
  const counts = new Map()
  tasks.forEach((task) => { if (isOpen(task)) counts.set(task.list_id, (counts.get(task.list_id) ?? 0) + 1) })
  const total = [...counts.values()].reduce((sum, count) => sum + count, 0)

  return (
    <nav className="tlists" aria-label="Lists">
      <button type="button" className={`tlists-tab${value === 'all' ? ' is-active' : ''}`} aria-pressed={value === 'all'} onClick={() => onChange('all')}>
        <span>All lists</span><small>{total}</small>
      </button>
      {lists.map((list) => (
        <button key={list.id} type="button" className={`tlists-tab${String(list.id) === value ? ' is-active' : ''}`} aria-pressed={String(list.id) === value} onClick={() => onChange(String(list.id))}>
          <i style={{ background: colorOf(list) }} aria-hidden="true" />
          <span>{list.name}</span>{list.archived ? <em>archived</em> : <small>{counts.get(list.id) ?? 0}</small>}
        </button>
      ))}
      {onNew && <button type="button" className="tlists-new" onClick={onNew}>＋ New list</button>}
    </nav>
  )
}

/** What the chosen list is for: its purpose, owner, target date and how far along it is. */
export function ListBanner({ list, tasks, members, canEdit, canArchive, busy, onEdit, onArchive, onStatuses }) {
  const own = tasks.filter((task) => task.list_id === list.id && !task.parent_id)
  const done = own.filter((task) => task.status === 'done').length
  const percent = own.length ? Math.round((done / own.length) * 100) : 0
  const owner = members.find((person) => person.id === list.owner_id)
  const target = list.due_date ? new Date(`${list.due_date}T00:00:00`) : null
  const late = target && target < new Date(new Date().toDateString()) && done < own.length

  return (
    <section className="tlist-banner" style={{ '--list-color': colorOf(list) }} aria-label={`About ${list.name}`}>
      <div className="tlist-banner-main">
        <h2>{list.name}</h2>
        <p>{list.description || (canEdit ? 'No description yet. Edit the list to say what it is for.' : 'No description yet.')}</p>
      </div>
      <dl className="tlist-banner-facts">
        <div><dt>Owner</dt><dd>{owner ? <><Avatar name={owner.name} size="sm" /> {owner.name}</> : 'No owner'}</dd></div>
        <div><dt>Target</dt><dd className={late ? 'is-late' : ''}>{target ? target.toLocaleDateString(appLocale(), { day: 'numeric', month: 'short', year: 'numeric' }) : 'No date'}</dd></div>
        <div className="tlist-progress"><dt>Progress</dt><dd><span className="tlist-bar" role="img" aria-label={`${percent}% done`}><b style={{ width: `${percent}%` }} /></span>{done} of {own.length} done</dd></div>
      </dl>
      {(canEdit || canArchive) && (
        <div className="team-actions">
          {canEdit && !list.archived && <Button type="button" variant="secondary" size="sm" onClick={onEdit}>Edit list</Button>}
          {canEdit && !list.archived && onStatuses && <Button type="button" variant="secondary" size="sm" onClick={onStatuses}>Statuses</Button>}
          {canArchive && <Button type="button" variant="ghost" size="sm" disabled={busy} onClick={onArchive}>{list.archived ? 'Restore list' : 'Archive list'}</Button>}
        </div>
      )}
    </section>
  )
}
