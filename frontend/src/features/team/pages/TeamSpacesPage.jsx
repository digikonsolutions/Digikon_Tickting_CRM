import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Badge, Button, Card, EmptyState, PageHeader, Skeleton, useToast } from '../../../components/ui'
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
      <PageHeader
        title="Spaces"
        subtitle="The team's own work. Agencies and their clients never see it."
        action={canManage && (
          <div className="team-actions">
            <Button type="button" variant="secondary" onClick={() => setKindsOpen(true)}>Kinds of work</Button>
            <Button type="button" onClick={() => setEditing(null)}>New space</Button>
          </div>
        )}
      />
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && spaces.length === 0 && (
        <EmptyState title="No spaces yet">{canManage ? 'Create a space and add its members.' : 'You are not in a space yet. The administrator can add you.'}</EmptyState>
      )}
      <div className="team-spaces">
        {spaces.map((space) => {
          const leads = space.members.filter((person) => person.is_lead).map((person) => person.name)
          return (
            <Card key={space.id} title={<Link to={`/team/spaces/${space.id}`}>{space.name}</Link>}>
              {space.description && <p>{space.description}</p>}
              <p className="team-meta">
                {space.open_tasks} open {space.open_tasks === 1 ? 'task' : 'tasks'} · {space.members.length} {space.members.length === 1 ? 'member' : 'members'}
              </p>
              <p className="team-meta">{leads.length > 0 ? `Team lead: ${leads.join(', ')}` : <Badge variant="warning">No team lead yet</Badge>}</p>
              <div className="team-actions">
                <Link className="ui-button ui-button-secondary ui-button-sm" to={`/team/spaces/${space.id}`} aria-label={`Open ${space.name}`}>Open</Link>
                {space.archived ? <Badge>Archived</Badge> : !canManage && <Badge variant="info">{STANDINGS[space.standing]}</Badge>}
                {canManage && <Button type="button" variant="ghost" size="sm" aria-label={`Manage ${space.name}`} onClick={() => setEditing(space)}>Manage</Button>}
              </div>
            </Card>
          )
        })}
      </div>
      {editing !== undefined && (
        <SpaceModal space={editing} onClose={() => setEditing(undefined)} onSaved={() => { setEditing(undefined); showToast('Space saved.'); reload() }} />
      )}
      {isKindsOpen && <KindsModal kinds={kinds ?? data?.kinds ?? []} onClose={() => { setKindsOpen(false); setKinds(null); reload() }} onChanged={setKinds} />}
    </section>
  )
}
