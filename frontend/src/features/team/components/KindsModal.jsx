import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, Input, Modal } from '../../../components/ui'

/** The admin's labels for kinds of work. Removing one takes the label off its tasks, nothing else. */
export function KindsModal({ kinds, onClose, onChanged }) {
  const [names, setNames] = useState({})
  const [added, setAdded] = useState('')
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)

  async function run(action) {
    setBusy(true)
    setFailure(null)
    try {
      const { kinds: next } = await action()
      setNames({})
      onChanged(next)
    } catch (reason) {
      setFailure(reason)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open onClose={onClose} title="Kinds of work">
      <ul className="team-kinds">
        {kinds.map((kind) => {
          const value = names[kind.id] ?? kind.name
          return (
            <li key={kind.id}>
              <Input aria-label={`Name of ${kind.name}`} maxLength={40} value={value} onChange={(event) => setNames({ ...names, [kind.id]: event.target.value })} />
              <Button type="button" variant="secondary" size="sm" disabled={busy || !value.trim() || value === kind.name} onClick={() => run(() => authService.updateTeamKind(kind.id, value.trim()))}>Rename</Button>
              <Button type="button" variant="ghost" size="sm" disabled={busy} aria-label={`Remove ${kind.name}`} onClick={() => run(() => authService.deleteTeamKind(kind.id))}>Remove</Button>
            </li>
          )
        })}
      </ul>
      <form className="team-inline" onSubmit={(event) => { event.preventDefault(); run(async () => { const result = await authService.createTeamKind(added.trim()); setAdded(''); return result }) }}>
        <Input aria-label="New kind of work" placeholder="New kind of work" maxLength={40} value={added} onChange={(event) => setAdded(event.target.value)} />
        <Button type="submit" disabled={busy || !added.trim()}>Add</Button>
      </form>
      <ApiErrorMessage error={failure} />
    </Modal>
  )
}
