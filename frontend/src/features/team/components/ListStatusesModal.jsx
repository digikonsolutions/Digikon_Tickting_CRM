import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, Input, Modal, Select } from '../../../components/ui'
import { STATUSES, statusLabel } from '../teamTasks'

/**
 * The statuses of one list: named steps that only this list's tasks can use, each counting as one of the five basic
 * statuses so every count and chart still works. The department's own steps stay available to the list as well.
 */
export function ListStatusesModal({ list, spaceId, steps, onChanged, onClose }) {
  const own = steps.filter((step) => step.team_list_id === list.id)
  const shared = steps.filter((step) => !step.team_list_id)
  const [name, setName] = useState('')
  const [base, setBase] = useState('in_progress')
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)

  async function run(action) {
    setBusy(true)
    setFailure(null)
    try {
      await action()
      onChanged()
      return true
    } catch (reason) {
      setFailure(reason)
      return false
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open onClose={onClose} title={`Statuses of ${list.name}`}>
      <div className="tstat">
        <p className="team-meta">Name the stages this list's work really goes through, such as “Creative review” or “Client approval”. Each one counts as a basic status, so summaries and boards stay correct.</p>

        <ul className="tstat-flow" aria-label="The flow of this list">
          {STATUSES.map(([key, label]) => (
            <li key={key}>
              <b>{label}</b>
              {[...shared, ...own].filter((step) => step.base === key).map((step) => (
                <span key={step.id} className={step.team_list_id ? 'is-own' : ''}>
                  {step.name}
                  {step.team_list_id === list.id && <button type="button" aria-label={`Remove ${step.name}`} disabled={busy} onClick={() => run(() => authService.deleteTeamStatus(step.id))}>×</button>}
                </span>
              ))}
            </li>
          ))}
        </ul>
        {shared.length > 0 && <p className="team-meta">Grey steps belong to the whole department. Steps with × belong to this list only.</p>}

        <form className="tstat-add" onSubmit={async (event) => { event.preventDefault(); if (await run(() => authService.addTeamStatus(spaceId, { name: name.trim(), base, team_list_id: list.id }))) setName('') }}>
          <Input label="New status" maxLength={30} placeholder="For example: Creative review" value={name} onChange={(event) => setName(event.target.value)} />
          <Select label="Counts as" value={base} onChange={(event) => setBase(event.target.value)}>
            {STATUSES.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
          </Select>
          <Button type="submit" loading={busy} disabled={!name.trim()}>Add status</Button>
        </form>
        <p className="team-meta">{own.length === 0 ? 'No statuses of its own yet.' : `${own.length} of its own, counting as ${[...new Set(own.map((step) => statusLabel(step.base)))].join(', ')}.`}</p>
        <ApiErrorMessage error={failure} />
      </div>
    </Modal>
  )
}
