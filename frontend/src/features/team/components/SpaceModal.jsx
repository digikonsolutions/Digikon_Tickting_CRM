import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, Input, Modal, Skeleton } from '../../../components/ui'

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
    run(() => (space ? authService.updateTeamSpace(space.id, payload) : authService.createTeamSpace(payload)))
  }

  return (
    <Modal open onClose={onClose} title={space ? `Manage ${space.name}` : 'New space'}>
      <form className="ui-form" onSubmit={save} noValidate>
        <Input label="Name" required maxLength={80} value={name} onChange={(event) => setName(event.target.value)} />
        <Input label="What it is for" maxLength={500} value={description} onChange={(event) => setDescription(event.target.value)} />
        <fieldset className="team-members">
          <legend>Members and team leads</legend>
          {people.isLoading && !people.data ? <Skeleton /> : everyone.map((person) => (
            <div key={person.id} className="team-member-row">
              <label><input type="checkbox" checked={person.id in members} onChange={(event) => toggle(person.id, event.target.checked)} /> {person.name}</label>
              {person.id in members && (
                <label className="team-lead-box"><input type="checkbox" aria-label={`${person.name} is team lead`} checked={members[person.id]} onChange={(event) => setMembers({ ...members, [person.id]: event.target.checked })} /> Team lead</label>
              )}
            </div>
          ))}
        </fieldset>
        <ApiErrorMessage error={people.error ?? failure} />
        <div className="team-actions">
          <Button type="submit" loading={busy} disabled={!name.trim()}>{space ? 'Save space' : 'Create space'}</Button>
          {space && <Button type="button" variant="ghost" disabled={busy} onClick={() => run(() => authService.updateTeamSpace(space.id, { archived: !space.archived }))}>{space.archived ? 'Restore space' : 'Archive space'}</Button>}
        </div>
      </form>
    </Modal>
  )
}
