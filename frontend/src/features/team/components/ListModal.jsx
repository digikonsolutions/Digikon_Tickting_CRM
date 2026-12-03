import { useState } from 'react'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, Input, Modal } from '../../../components/ui'

/** Name a new list, or rename one. */
export function ListModal({ list, onSubmit, onClose }) {
  const [name, setName] = useState(list?.name ?? '')
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)

  async function save(event) {
    event.preventDefault()
    setBusy(true)
    setFailure(null)
    try {
      await onSubmit(name.trim())
    } catch (reason) {
      setFailure(reason)
      setBusy(false)
    }
  }

  return (
    <Modal open onClose={onClose} title={list ? 'Rename list' : 'New list'}>
      <form className="ui-form" onSubmit={save} noValidate>
        <Input label="List name" required maxLength={120} placeholder="For example: Company website" helperText={list ? undefined : 'A list groups the tasks of one project or stream of work.'} value={name} onChange={(event) => setName(event.target.value)} />
        <ApiErrorMessage error={failure} />
        <div className="team-actions"><Button type="submit" loading={busy} disabled={!name.trim()}>{list ? 'Save name' : 'Create list'}</Button></div>
      </form>
    </Modal>
  )
}
