import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Alert, Button, Input, Modal, Select, Skeleton, Textarea } from '../../../components/ui'

/** The admin creates or changes a space: its name, who is in it and who leads it. */
export function SpaceModal({ space, onClose, onSaved }) {
  const people = useAsync(useCallback(() => authService.getTeamPeople(), []))
  const [name, setName] = useState(space?.name ?? '')
  const [description, setDescription] = useState(space?.description ?? '')
  // user id -> is team lead
  const [members, setMembers] = useState(() => Object.fromEntries((space?.members ?? []).map((person) => [person.id, person.is_lead])))
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)

  // Current members stay in the list even when they can no longer be newly added, so saving does not drop them unseen.
  const offered = people.data?.people ?? []
  const everyone = [...offered, ...(space?.members ?? []).filter((person) => !offered.some((other) => other.id === person.id))]

  const [search, setSearch] = useState('')
  const memberCount = Object.keys(members).length
  // A deactivated lead no longer leads anything, so they are not counted.
  const leadCount = Object.entries(members).filter(([id, lead]) => lead && everyone.find((person) => person.id === Number(id))?.is_active !== false).length
  // Searching never hides someone who is already chosen.
  const listed = everyone.filter((person) => person.id in members || person.name.toLowerCase().includes(search.trim().toLowerCase()))

  // People being taken out of a space: the admin can hand their open tasks to someone who stays.
  const [handOver, setHandOver] = useState('')
  const leaving = (space?.members ?? []).filter((person) => !(person.id in members))
  const staying = everyone.filter((person) => person.id in members)

  function toggle(id, on) {
    setMembers((current) => {
      const next = { ...current }
      if (on) next[id] = false
      else delete next[id]
      return next
    })
  }

  async function run(action) {
    setBusy(true)
    setFailure(null)
    try {
      onSaved(await action())
    } catch (reason) {
      setFailure(reason)
      setBusy(false)
    }
  }

  function save(event) {
    event.preventDefault()
    const payload = { name: name.trim(), description: description.trim() || null, members: Object.entries(members).map(([id, lead]) => ({ user_id: Number(id), is_lead: lead })) }
    if (leaving.length > 0 && handOver) payload.hand_over_to = Number(handOver)
    run(() => (space ? authService.updateTeamSpace(space.id, payload) : authService.createTeamSpace(payload)))
  }

  return (
    <Modal open onClose={onClose} title={space ? `Manage ${space.name}` : 'New department'}>
      <form className="ui-form" onSubmit={save} noValidate>
        <Input label="Name" required maxLength={80} value={name} onChange={(event) => setName(event.target.value)} />
        <Textarea label="What it is for" rows={2} maxLength={500} placeholder="The team or area of work this department holds" value={description} onChange={(event) => setDescription(event.target.value)} />
        <fieldset className="team-members">
          <legend>Members and team leads</legend>
          <p className="team-meta">{memberCount} {memberCount === 1 ? 'member' : 'members'}, {leadCount} {leadCount === 1 ? 'team lead' : 'team leads'}. A team lead plans the work, assigns it to others and approves it.</p>
          {everyone.length > 6 && <Input aria-label="Find a person" placeholder="Find a person" value={search} onChange={(event) => setSearch(event.target.value)} />}
          {memberCount > 0 && leadCount === 0 && <Alert variant="warning">Nobody leads this department yet. Choose at least one team lead, or only you can plan and approve work in it.</Alert>}
          {people.isLoading && !people.data ? <Skeleton /> : listed.length === 0 ? <p className="team-meta">Nobody matches “{search}”.</p> : listed.map((person) => (
            <div key={person.id} className="team-member-row">
              <label><input type="checkbox" checked={person.id in members} onChange={(event) => toggle(person.id, event.target.checked)} /> {person.name}{person.is_active === false && <span className="team-meta"> (deactivated)</span>}</label>
              {person.id in members && person.is_active !== false && (
                <label className="team-lead-box"><input type="checkbox" aria-label={`${person.name} is team lead`} checked={members[person.id]} onChange={(event) => setMembers({ ...members, [person.id]: event.target.checked })} /> Team lead</label>
              )}
            </div>
          ))}
        </fieldset>
        {leaving.length > 0 && staying.length > 0 && (
          <Select label={`Give the open tasks of ${leaving.map((person) => person.name).join(', ')} to`} value={handOver} onChange={(event) => setHandOver(event.target.value)}>
            <option value="">Nobody — leave them unassigned</option>
            {staying.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
          </Select>
        )}
        <ApiErrorMessage error={people.error ?? failure} />
        <div className="team-actions">
          <Button type="submit" loading={busy} disabled={!name.trim()}>{space ? 'Save department' : 'Create department'}</Button>
          {space && <Button type="button" variant="ghost" disabled={busy} onClick={() => run(() => authService.updateTeamSpace(space.id, { archived: !space.archived }))}>{space.archived ? 'Restore department' : 'Archive department'}</Button>}
        </div>
      </form>
    </Modal>
  )
}
