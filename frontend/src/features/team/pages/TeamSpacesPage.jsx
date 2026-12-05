import { useCallback, useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, Badge, Button, EmptyState, Skeleton, useToast } from '../../../components/ui'
import { TeamHeader } from '../components/TeamHeader'
import { announceDepartmentsChanged, tint } from '../components/TeamShell'
import { KindsModal } from '../components/KindsModal'
import { SpaceModal } from '../components/SpaceModal'
import { STANDINGS } from '../teamTasks'
import '../team.css'

const FILTERS = [['all', 'All'], ['attention', 'Needs attention'], ['mine', 'Mine'], ['archived', 'Archived']]

/** What is wrong with a department, in the words an administrator would use. */
const concern = (space) => {
  if (space.archived) return null
  if (space.members.length === 0) return 'No members yet'
  if (!space.members.some((person) => person.is_lead)) return 'No department lead yet'
  return null
}

function Figure({ label, value, hint, tone }) {
  return (
    <div className={`tdept-figure${tone ? ` is-${tone}` : ''}`}>
      <b>{value}</b>
      <span>{label}</span>
      {hint && <small>{hint}</small>}
    </div>
  )
}

function DepartmentCard({ space, canManage, onManage }) {
  const leads = space.members.filter((person) => person.is_lead)
  const issue = concern(space)
  return (
    <article className={`tdept-card${space.archived ? ' is-archived' : ''}`} aria-label={space.name}>
      <header>
        <span className="tdept-tile" aria-hidden="true" style={tint(space.id)}>{space.name.slice(0, 1).toUpperCase()}</span>
        <div className="tdept-title">
          <h2><Link to={`/team/spaces/${space.id}`}>{space.name}</Link></h2>
          <p>{space.description || 'No description yet'}</p>
        </div>
        {space.archived && <Badge>Archived</Badge>}
      </header>
      <dl className="tdept-stats">
        <div><dd>{space.open_tasks}</dd><dt>Open tasks</dt></div>
        <div><dd>{space.members.length}</dd><dt>Members</dt></div>
      </dl>
      <div className="tdept-people">
        {leads.length > 0 ? (
          <>
            <Avatar name={leads[0].name} size="sm" />
            <span><small>Department lead</small><b>{leads.map((person) => person.name).join(', ')}</b></span>
          </>
        ) : <span className="tdept-nolead"><small>Department lead</small><b>Not set</b></span>}
        {space.members.length > 0 && (
          <span className="team-avatars" aria-label={`${space.members.length} members`}>
            {space.members.slice(0, 4).map((person) => <Avatar key={person.id} name={person.name} size="sm" />)}
            {space.members.length > 4 && <span className="tdept-more">+{space.members.length - 4}</span>}
          </span>
        )}
      </div>
      {issue && <p className="tdept-issue" role="status">{issue}{canManage ? ' - set it in Manage.' : '.'}</p>}
      <footer>
        <Link className="ui-button ui-button-primary ui-button-sm" to={`/team/spaces/${space.id}`} aria-label={`Open ${space.name}`}>Open</Link>
        {canManage && <Button type="button" variant="secondary" size="sm" aria-label={`Manage ${space.name}`} onClick={() => onManage(space)}>Manage</Button>}
        {!canManage && !space.archived && <Badge variant="info">{STANDINGS[space.standing]}</Badge>}
      </footer>
    </article>
  )
}

export function TeamSpacesPage() {
  const { showToast } = useToast()
  const { data, error, isLoading, reload } = useAsync(useCallback(() => authService.getTeamSpaces(), []))
  // undefined: closed; null: a new space; a space: managing it.
  const [editing, setEditing] = useState(undefined)
  const [isKindsOpen, setKindsOpen] = useState(false)
  const [kinds, setKinds] = useState(null)
  const [params] = useSearchParams()
  const [filter, setFilter] = useState(params.get('show') === 'attention' ? 'attention' : 'all')
  const [search, setSearch] = useState('')
  const spaces = useMemo(() => data?.spaces ?? [], [data])
  const canManage = Boolean(data?.can_manage)

  const live = spaces.filter((space) => !space.archived)
  const people = new Set(live.flatMap((space) => space.members.map((person) => person.id))).size
  const attention = live.filter((space) => concern(space)).length
  const openTasks = live.reduce((sum, space) => sum + space.open_tasks, 0)

  const shown = spaces.filter((space) => {
    if (search.trim() && !space.name.toLowerCase().includes(search.trim().toLowerCase())) return false
    if (filter === 'archived') return space.archived
    if (space.archived) return false
    if (filter === 'attention') return Boolean(concern(space))
    if (filter === 'mine') return Boolean(space.mine)
    return true
  })

  return (
    <section className="team-page">
      <TeamHeader
        title="Departments"
        subtitle="Where the team's work lives. Agencies and their clients never see it."
        action={canManage && (
          <div className="team-actions">
            <Button type="button" variant="secondary" onClick={() => setKindsOpen(true)}>Kinds of work</Button>
            <Button type="button" onClick={() => setEditing(null)}>New department</Button>
          </div>
        )}
      />
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && spaces.length > 0 && (
        <>
          <div className="tdept-figures">
            <Figure value={live.length} label="Departments" />
            <Figure value={people} label="People assigned" />
            <Figure value={openTasks} label="Open tasks" />
            <Figure value={attention} label="Need attention" hint={attention ? 'No lead or no members' : 'All set'} tone={attention ? 'warn' : 'ok'} />
          </div>
          <div className="tdept-bar">
            <input type="search" className="ui-input" placeholder="Find a department" aria-label="Find a department" value={search} onChange={(event) => setSearch(event.target.value)} />
            <div className="team-actions" role="group" aria-label="Show">
              {FILTERS.map(([key, label]) => <Button key={key} type="button" size="sm" variant={filter === key ? 'primary' : 'secondary'} aria-pressed={filter === key} onClick={() => setFilter(key)}>{label}</Button>)}
            </div>
          </div>
        </>
      )}
      {data && spaces.length === 0 && (
        <EmptyState title="No departments yet">{canManage ? 'Create a department and add its members.' : 'You are not in a department yet. The administrator can add you.'}</EmptyState>
      )}
      {data && spaces.length > 0 && shown.length === 0 && <EmptyState title="Nothing matches">Try another filter or search.</EmptyState>}
      <div className="tdept-grid">
        {shown.map((space) => <DepartmentCard key={space.id} space={space} canManage={canManage} onManage={setEditing} />)}
      </div>
      {editing !== undefined && (
        <SpaceModal space={editing} onClose={() => setEditing(undefined)} onSaved={() => { setEditing(undefined); showToast('Department saved.'); reload(); announceDepartmentsChanged() }} />
      )}
      {isKindsOpen && <KindsModal kinds={kinds ?? data?.kinds ?? []} onClose={() => { setKindsOpen(false); setKinds(null); reload() }} onChanged={setKinds} />}
    </section>
  )
}
