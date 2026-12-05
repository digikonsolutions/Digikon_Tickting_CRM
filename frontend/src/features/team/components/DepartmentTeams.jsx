import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Badge, Button, Card, Input, Modal, Select, Skeleton, useToast } from '../../../components/ui'
import { PersonPicker } from './PersonPicker'

/**
 * The teams inside a department. The department lead (who manages the department) or the administrator sets them up. A
 * team lead assigns work to their people, reviews it first, and sees their load.
 */
export function DepartmentTeams({ spaceId, members }) {
  const { data, error, isLoading, reload } = useAsync(useCallback(async () => (await authService.getTeamGroups?.(spaceId)) ?? { teams: [], can_manage: false }, [spaceId]))
  const [editing, setEditing] = useState(null)
  const teams = data?.teams ?? []

  if (!data) {
    return (
      <>
        <ApiErrorMessage error={error} />
        {isLoading && <Skeleton />}
      </>
    )
  }
  if (teams.length === 0 && !data.can_manage) return null

  return (
    <Card title="Teams">
      <p className="team-meta">A smaller group inside the department. Its team lead assigns work to its people, reviews it first and sees their load.</p>
      {teams.length === 0 && <p className="team-meta">No teams yet.</p>}
      <ul className="team-rows">
        {teams.map((team) => (
          <li key={team.id}>
            <div>
              <strong>{team.name}</strong>
              <span className="team-meta">Team lead: {team.lead?.name ?? 'nobody yet'}</span>
              <ul className="tgroup-people">
                {team.members.map((person) => (
                  <li key={person.id}>
                    <span>{person.name}</span>
                    {team.sees_load && (
                      <span className="team-meta">
                        {person.open_tasks} open{person.in_review > 0 && `, ${person.in_review} in review`}, {person.estimated_hours} h of {person.capacity_hours} h
                        {person.days_off > 0 && `, away ${person.days_off} ${person.days_off === 1 ? 'day' : 'days'} in the next 7`}
                      </span>
                    )}
                    {team.sees_load && person.load != null && person.load > 100 && <Badge variant="danger">{person.load}%</Badge>}
                  </li>
                ))}
                {team.members.length === 0 && <li className="team-meta">Nobody in it yet.</li>}
              </ul>
            </div>
            {data.can_manage && <Button type="button" variant="secondary" size="sm" aria-label={`Change ${team.name}`} onClick={() => setEditing(team)}>Change</Button>}
          </li>
        ))}
      </ul>
      {data.can_manage && <div className="team-actions"><Button type="button" variant="secondary" onClick={() => setEditing({})}>New team</Button></div>}
      {editing && <TeamModal spaceId={spaceId} team={editing} members={members.filter((person) => person.is_active)} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); reload() }} />}
    </Card>
  )
}

function TeamModal({ spaceId, team, members, onClose, onSaved }) {
  const { showToast } = useToast()
  const [name, setName] = useState(team.name ?? '')
  const [lead, setLead] = useState(String(team.lead?.id ?? ''))
  const [ids, setIds] = useState((team.members ?? []).map((person) => person.id))
  const [removing, setRemoving] = useState(false)
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)

  async function run(action, message) {
    setBusy(true)
    setFailure(null)
    try {
      await action()
      showToast(message)
      onSaved()
    } catch (reason) {
      setFailure(reason)
      setBusy(false)
    }
  }

  function save(event) {
    event.preventDefault()
    const body = { name: name.trim(), lead_id: lead ? Number(lead) : null, member_ids: ids.filter((id) => members.some((person) => person.id === id)) }
    run(() => (team.id ? authService.updateTeamGroup(team.id, body) : authService.createTeamGroup(spaceId, body)), 'Team saved.')
  }

  return (
    <Modal open onClose={onClose} title={team.id ? 'Change the team' : 'New team'}>
      <form className="ui-form" onSubmit={save} noValidate>
        <Input label="Team name" required maxLength={80} value={name} onChange={(event) => setName(event.target.value)} />
        <Select label="Team lead" value={lead} onChange={(event) => setLead(event.target.value)}>
          <option value="">Nobody yet</option>
          {members.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
        </Select>
        <PersonPicker
          label="People in the team"
          chosen={members.filter((person) => ids.includes(person.id))}
          options={members}
          onAdd={(person) => setIds([...ids, person.id])}
          onRemove={(person) => setIds(ids.filter((id) => id !== person.id))}
          placeholder="Add a person"
          emptyText="No one else in this department."
        />
        <ApiErrorMessage error={failure} />
        <div className="team-actions">
          <Button type="submit" loading={busy} disabled={!name.trim()}>Save team</Button>
          <Button type="button" variant="ghost" disabled={busy} onClick={onClose}>Cancel</Button>
          {team.id && (removing
            ? <Button type="button" variant="danger" disabled={busy} onClick={() => run(() => authService.deleteTeamGroup(team.id), 'Team removed. Its tasks stay as they are.')}>Yes, remove the team</Button>
            : <Button type="button" variant="ghost" disabled={busy} onClick={() => setRemoving(true)}>Remove team</Button>)}
        </div>
      </form>
    </Modal>
  )
}
