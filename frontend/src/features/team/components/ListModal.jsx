import { useState } from 'react'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, Input, Modal, Select, Textarea } from '../../../components/ui'

/** The colours a list can wear; they mark it in the department's list picker and on its header. */
export const LIST_COLORS = ['#2f6f5e', '#2b6cb0', '#6b46c1', '#c05621', '#b83280', '#b7791f', '#2c7a7b', '#4a5568']

/** Create a list or change one: a name, what it is for, a colour, who owns it and when it should be finished. */
export function ListModal({ list, members = [], onSubmit, onClose }) {
  const [form, setForm] = useState({
    name: list?.name ?? '', description: list?.description ?? '', color: list?.color ?? LIST_COLORS[0],
    owner_id: list?.owner_id ? String(list.owner_id) : '', due_date: list?.due_date ?? '',
  })
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const set = (key) => (event) => setForm({ ...form, [key]: event.target.value })

  async function save(event) {
    event.preventDefault()
    setBusy(true)
    setFailure(null)
    try {
      await onSubmit({
        name: form.name.trim(), description: form.description.trim() || null, color: form.color,
        owner_id: form.owner_id ? Number(form.owner_id) : null, due_date: form.due_date || null,
      })
    } catch (reason) {
      setFailure(reason)
      setBusy(false)
    }
  }

  return (
    <Modal open onClose={onClose} title={list ? 'Edit list' : 'New list'}>
      <form className="ui-form tlist-form" onSubmit={save} noValidate>
        <Input label="List name" required maxLength={120} placeholder="For example: Meta Ads – Q1 launch" value={form.name} onChange={set('name')} />
        <Textarea label="What is this list for?" rows={3} maxLength={500} placeholder="The goal, the client or campaign, and what done looks like." helperText="Shown at the top of the list so everyone works toward the same thing." value={form.description} onChange={set('description')} />
        <fieldset className="tlist-colors">
          <legend>Colour</legend>
          <div role="radiogroup" aria-label="Colour">
            {LIST_COLORS.map((color) => (
              <button key={color} type="button" role="radio" aria-checked={form.color === color} aria-label={color} className={form.color === color ? 'is-picked' : ''} style={{ background: color }} onClick={() => setForm({ ...form, color })} />
            ))}
          </div>
        </fieldset>
        <div className="tlist-row">
          <Select label="Owner" value={form.owner_id} onChange={set('owner_id')} helperText="Who answers for this list.">
            <option value="">No owner</option>
            {members.filter((person) => person.is_active !== false).map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
          </Select>
          <Input label="Target date" type="date" value={form.due_date} onChange={set('due_date')} helperText="Optional." />
        </div>
        <ApiErrorMessage error={failure} />
        <div className="team-actions"><Button type="submit" loading={busy} disabled={!form.name.trim()}>{list ? 'Save list' : 'Create list'}</Button></div>
      </form>
    </Modal>
  )
}
