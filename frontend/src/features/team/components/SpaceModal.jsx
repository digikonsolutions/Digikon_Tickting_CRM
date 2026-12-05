import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Alert, Button, Input, Modal, Select, Textarea } from '../../../components/ui'
import { PersonPicker } from './PersonPicker'

/** The admin creates or changes a space: its name, who is in it and who leads it. */
export function SpaceModal({ space, onClose, onSaved }) {
  // People are searched on the server a few at a time: a team of a thousand is never loaded whole.
  const search = useCallback(async (q) => (await authService.getTeamPeople({ q, limit: 20 })).people, [])
  const [name, setName] = useState(space?.name ?? '')
  const [description, setDescription] = useState(space?.description ?? '')
  // user id -> is department lead
  const [members, setMembers] = useState(() => Object.fromEntries((space?.members ?? []).map((person) => [person.id, person.is_lead])))
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)

  // Everyone this dialog has seen, so a person added from a search keeps their name in the list.
  const [known, setKnown] = useState(() => Object.fromEntries((space?.members ?? []).map((person) => [person.id, person])))
  const everyone = Object.values(known)
  const memberCount = Object.keys(members).length
  // A deactivated lead no longer leads anything, so they are not counted.
  const leadCount = Object.entries(members).filter(([id, lead]) => lead && known[id]?.is_active !== false).length
  const listed = everyone.filter((person) => person.id in members).sort((a, b) => a.name.localeCompare(b.name))

  // People being taken out of a space: the admin can hand their open tasks to someone who stays.
  const [handOver, setHandOver] = useState('')
  const leaving = (space?.members ?? []).filter((person) => !(person.id in members))
  const staying = everyone.filter((person) => person.id in members)

  function add(person) {
    setKnown((current) => ({ ...current, [person.id]: person }))
    setMembers((current) => ({ ...current, [person.id]: false }))
  }

  function remove(id) {
    setMembers((current) => {
      const next = { ...current }
      delete next[id]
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
          <legend>Members and department leads</legend>
          <p className="team-meta">{memberCount} {memberCount === 1 ? 'member' : 'members'}, {leadCount} {leadCount === 1 ? 'department lead' : 'department leads'}. A department lead plans the work, assigns it to others and approves it.</p>
          <p className="team-meta">A department lead is separate from an agency manager, who looks after client agencies and their tickets (set under Managers). One person can be both.</p>
          {memberCount > 0 && leadCount === 0 && <Alert variant="warning">Nobody leads this department yet. Choose at least one department lead, or only you can plan and approve work in it.</Alert>}
          <PersonPicker
            label="Add people" hideChips chosen={everyone.filter((person) => person.id in members)} search={search}
            onAdd={add} onRemove={(person) => remove(person.id)} placeholder="Find a person by name or email" emptyText="Nobody else matches."
          />
          <div className="team-member-list">
            {listed.length === 0 && <p className="team-meta">No members yet. Search above to add people.</p>}
            {listed.map((person) => (
              <div key={person.id} className="team-member-row">
                <span>{person.name}{person.is_active === false && <span className="team-meta"> (deactivated)</span>}</span>
                {person.is_active !== false && (
                  <label className="team-lead-box"><input type="checkbox" aria-label={`${person.name} is department lead`} checked={members[person.id]} onChange={(event) => setMembers({ ...members, [person.id]: event.target.checked })} /> Department lead</label>
                )}
                <Button type="button" variant="ghost" size="sm" aria-label={`Remove ${person.name}`} onClick={() => remove(person.id)}>Remove</Button>
              </div>
            ))}
          </div>
        </fieldset>
        {leaving.length > 0 && staying.length > 0 && (
          <Select label={`Give the open tasks of ${leaving.map((person) => person.name).join(', ')} to`} value={handOver} onChange={(event) => setHandOver(event.target.value)}>
            <option value="">Nobody — leave them unassigned</option>
            {staying.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
          </Select>
        )}
        <ApiErrorMessage error={failure} />
        <div className="team-actions">
          <Button type="submit" loading={busy} disabled={!name.trim()}>{space ? 'Save department' : 'Create department'}</Button>
          {space && <Button type="button" variant="ghost" disabled={busy} onClick={() => run(() => authService.updateTeamSpace(space.id, { archived: !space.archived }))}>{space.archived ? 'Restore department' : 'Archive department'}</Button>}
        </div>
      </form>
    </Modal>
  )
}
