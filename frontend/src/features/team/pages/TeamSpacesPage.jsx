import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, Badge, Button, Card, EmptyState, Skeleton, useToast } from '../../../components/ui'
import { TeamHeader } from '../components/TeamHeader'
import { announceDepartmentsChanged } from '../components/TeamShell'
import { KindsModal } from '../components/KindsModal'
import { SpaceModal } from '../components/SpaceModal'
import { STANDINGS } from '../teamTasks'
import '../team.css'

export function TeamSpacesPage() {
  const { showToast } = useToast()
  const { data, error, isLoading, reload } = useAsync(useCallback(() => authService.getTeamSpaces(), []))
  // undefined: closed; null: a new space; a space: managing it.
  const [editing, setEditing] = useState(undefined)
  const [isKindsOpen, setKindsOpen] = useState(false)
  const [kinds, setKinds] = useState(null)
  const spaces = data?.spaces ?? []
  const canManage = Boolean(data?.can_manage)

  return (
    <section className="team-page">
      <TeamHeader
        title="Departments"
        subtitle="The team's own work. Agencies and their clients never see it."
        action={canManage && (
          <div className="team-actions">
            <Button type="button" variant="secondary" onClick={() => setKindsOpen(true)}>Kinds of work</Button>
            <Button type="button" onClick={() => setEditing(null)}>New department</Button>
          </div>
        )}
      />
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && spaces.length === 0 && (
        <EmptyState title="No departments yet">{canManage ? 'Create a department and add its members.' : 'You are not in a department yet. The administrator can add you.'}</EmptyState>
      )}
      <div className="team-spaces">
        {spaces.map((space) => {
          const leads = space.members.filter((person) => person.is_lead).map((person) => person.name)
          return (
            <Card key={space.id} className="team-space-card" header={(
              <div className="team-space-head">
                <span className="team-space-tile" aria-hidden="true">{space.name.slice(0, 1).toUpperCase()}</span>
                <div>
                  <h2><Link to={`/team/spaces/${space.id}`}>{space.name}</Link></h2>
                  {space.description && <p className="team-meta">{space.description}</p>}
                </div>
              </div>
            )}>
              <dl className="team-space-stats">
                <div><dt>Open tasks</dt><dd>{space.open_tasks}</dd></div>
                <div><dt>Members</dt><dd>{space.members.length}</dd></div>
              </dl>
              <div className="team-space-people">
                {space.members.length > 0 ? <span className="team-avatars">{space.members.slice(0, 5).map((person) => <Avatar key={person.id} name={person.name} size="sm" />)}</span> : <span className="team-meta">No members yet</span>}
                {leads.length > 0 && <span className="team-meta">Led by {leads.join(', ')}</span>}
                {space.members.length > 0 && leads.length === 0 && <Badge variant="warning">No team lead yet</Badge>}
              </div>
              <div className="team-actions team-space-actions">
                <Link className="ui-button ui-button-secondary ui-button-sm" to={`/team/spaces/${space.id}`} aria-label={`Open ${space.name}`}>Open</Link>
                {canManage && <Button type="button" variant="ghost" size="sm" aria-label={`Manage ${space.name}`} onClick={() => setEditing(space)}>Manage</Button>}
                {space.archived ? <Badge>Archived</Badge> : !canManage && <Badge variant="info">{STANDINGS[space.standing]}</Badge>}
              </div>
            </Card>
          )
        })}
      </div>
      {editing !== undefined && (
        <SpaceModal space={editing} onClose={() => setEditing(undefined)} onSaved={() => { setEditing(undefined); showToast('Department saved.'); reload(); announceDepartmentsChanged() }} />
      )}
      {isKindsOpen && <KindsModal kinds={kinds ?? data?.kinds ?? []} onClose={() => { setKindsOpen(false); setKinds(null); reload() }} onChanged={setKinds} />}
    </section>
  )
}
